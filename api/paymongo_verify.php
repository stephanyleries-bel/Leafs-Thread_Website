<?php
/**
 * Leafs & Thread — PayMongo Return Verification Endpoint
 * GET /api/paymongo_verify.php?tracking_id=LT-XXXXXXXX[&action=cancel]
 *
 * Called automatically when PayMongo redirects the customer back to shop.html.
 * Verifies the Checkout Session server-side with PayMongo, marks the order
 * as confirmed once paid, and returns the order details for the Thank You modal.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/paymongo.php';

function pm_verify_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    pm_verify_respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$input = $method === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: $_POST) : $_GET;
if (!is_array($input)) {
    $input = [];
}

$trackingId = strtoupper(ltrim(trim((string)($input['tracking_id'] ?? '')), '# '));
$sig        = trim((string)($input['sig'] ?? ''));
$exp        = isset($input['exp']) && is_numeric($input['exp']) ? (int)$input['exp'] : 0;
$action     = strtolower(trim((string)($input['action'] ?? ($method === 'POST' ? 'cancel' : 'verify'))));

if (!in_array($action, ['verify', 'cancel'], true)) {
    pm_verify_respond(400, ['success' => false, 'message' => 'Invalid action.']);
}

// State-mutating cancellation must use POST (never GET)
if ($action === 'cancel' && $method !== 'POST') {
    header('Allow: POST');
    pm_verify_respond(405, ['success' => false, 'message' => 'Cancellation must be submitted via POST.']);
}

if ($trackingId === '' || !preg_match('/^LT-[A-Z0-9]{4,12}$/', $trackingId)) {
    pm_verify_respond(422, ['success' => false, 'message' => 'Invalid tracking ID.']);
}

if (!lt_paymongo_verify_return_sig($trackingId, $action, $sig, $exp)) {
    pm_verify_respond(403, ['success' => false, 'message' => 'Verification link is invalid or has expired. Please use Order Tracking with your Tracking ID.']);
}

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    $rl = check_rate_limit($pdo, 'paymongo_verify', 40, 300);
    if (!$rl['allowed']) {
        pm_verify_respond(429, ['success' => false, 'message' => 'Too many verification checks. Please wait a moment.']);
    }

    $sel = $pdo->prepare(
        'SELECT id, tracking_id, customer_name, customer_email, mobile_number, delivery_address, order_notes,
                items_json, total_amount, payment_method, gcash_reference, order_status,
                voucher_code, discount_amount, shipping_voucher_code, shipping_discount_amount,
                paymongo_session_id, paymongo_payment_id, created_at
         FROM orders
         WHERE tracking_id = :tid
         LIMIT 1'
    );
    $sel->execute([':tid' => $trackingId]);
    $ord = $sel->fetch();

    if (!$ord || (string)($ord['payment_method'] ?? '') !== 'PayMongo') {
        pm_verify_respond(404, ['success' => false, 'message' => 'Order not found.']);
    }

    $curStatus = (string)($ord['order_status'] ?? '');
    $sessionId = trim((string)($ord['paymongo_session_id'] ?? ''));

    // Handle explicit cancellation on return from PayMongo (only if still pending_payment and verified unpaid on PayMongo)
    if ($action === 'cancel') {
        $cancelledInDb = false;
        if ($curStatus === 'pending_payment') {
            // Confirm with PayMongo that the session was NOT already paid before cancelling
            if ($sessionId !== '' && lt_paymongo_is_enabled()) {
                $inspect = lt_paymongo_inspect_checkout_session($sessionId);
                if (!$inspect['ok']) {
                    lt_log_warning('PayMongo cancel aborted: could not inspect checkout session', [
                        'tracking_id' => $trackingId,
                        'session_id'  => $sessionId,
                        'error'       => $inspect['error'],
                    ]);
                    pm_verify_respond(502, [
                        'success' => false,
                        'paid'    => false,
                        'status'  => 'pending_payment',
                        'message' => 'Could not verify your payment status with PayMongo right now. Please try again in a moment.',
                    ]);
                }

                if ($inspect['is_paid']) {
                    $mark = lt_paymongo_mark_order_paid(
                        $pdo,
                        $trackingId,
                        $inspect['payment_id'],
                        $inspect['channel_label'],
                        $sessionId,
                        $inspect['paid_centavos'],
                        $inspect['currency']
                    );
                    if ($mark['confirmed'] && is_array($mark['order'])) {
                        pm_verify_respond(200, [
                            'success'     => true,
                            'paid'        => true,
                            'status'      => 'confirmed',
                            'tracking_id' => $trackingId,
                            'message'     => 'Your payment was already completed and your order is confirmed.',
                        ]);
                    }
                    pm_verify_respond(409, [
                        'success' => false,
                        'paid'    => false,
                        'status'  => 'pending_payment',
                        'message' => 'A payment was detected for this order and is being verified. Please check Track Order shortly.',
                    ]);
                }

                // Expire the hosted PayMongo session so it cannot be paid later
                lt_paymongo_expire_checkout_session($sessionId);
            }

            $pdo->beginTransaction();
            $lock = $pdo->prepare(
                'SELECT id, order_status, items_json, voucher_code, shipping_voucher_code
                 FROM orders WHERE id = :id FOR UPDATE'
            );
            $lock->execute([':id' => (int)$ord['id']]);
            $locked = $lock->fetch();

            if ($locked && (string)($locked['order_status'] ?? '') === 'pending_payment') {
                $decoded  = json_decode((string)($locked['items_json'] ?? ''), true);
                $ordItems = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];
                $restoreBySku = [];
                foreach ($ordItems as $ci) {
                    $sku = (string)($ci['id'] ?? '');
                    $sz  = (string)($ci['size'] ?? '');
                    $qty = (int)($ci['qty'] ?? 0);
                    if ($sku !== '' && in_array($sz, ['S', 'M', 'L', 'XL'], true) && $qty > 0) {
                        $restoreBySku[$sku][$sz] = ($restoreBySku[$sku][$sz] ?? 0) + $qty;
                    }
                }
                ksort($restoreBySku);
                $lockP = $pdo->prepare('SELECT id, price, variants_json FROM products WHERE sku = :sku FOR UPDATE');
                $updP  = $pdo->prepare('UPDATE products SET variants_json = :variants WHERE id = :id');
                foreach ($restoreBySku as $sku => $szMap) {
                    $lockP->execute([':sku' => $sku]);
                    $pRow = $lockP->fetch();
                    if ($pRow) {
                        $vars = normalize_product_variants($pRow['variants_json'] ?? null, (float)$pRow['price']);
                        foreach ($szMap as $sz => $q) {
                            $vars[$sz]['stock'] = (int)($vars[$sz]['stock'] ?? 0) + $q;
                        }
                        $updP->execute([':variants' => json_encode($vars), ':id' => (int)$pRow['id']]);
                    }
                }
                $restV = $pdo->prepare('UPDATE vouchers SET used_count = GREATEST(0, used_count - 1) WHERE code = :code');
                foreach (['voucher_code', 'shipping_voucher_code'] as $vCol) {
                    $code = trim((string)($locked[$vCol] ?? ''));
                    if ($code !== '') {
                        $restV->execute([':code' => $code]);
                    }
                }
                $pdo->prepare(
                    'UPDATE orders SET order_status = "rejected", status_note = "Customer cancelled PayMongo checkout." WHERE id = :id'
                )->execute([':id' => (int)$locked['id']]);
                $cancelledInDb = true;
            }
            $pdo->commit();

            if ($cancelledInDb) {
                log_audit_event($pdo, [
                    'actor_id'    => null,
                    'actor_name'  => (string)($ord['customer_name'] ?? 'Customer'),
                    'actor_email' => (string)($ord['customer_email'] ?? ''),
                    'actor_role'  => 'Customer',
                    'category'    => 'orders',
                    'action'      => 'Customer Cancelled PayMongo Checkout',
                    'target_type' => 'order',
                    'target_id'   => $trackingId,
                    'details'     => sprintf('Order #%s was cancelled on return from PayMongo; reserved stock and vouchers restored.', $trackingId),
                ]);
            }
        }
        pm_verify_respond(200, [
            'success' => true,
            'paid'    => false,
            'status'  => 'cancelled',
            'message' => 'PayMongo checkout was cancelled. Your cart items are still available if you would like to try again.',
        ]);
    }

    $maskName = static function (string $name): string {
        $name = trim($name);
        if ($name === '') {
            return '—';
        }
        $parts = preg_split('/\s+/u', $name) ?: [];
        $masked = [];
        foreach ($parts as $idx => $part) {
            $len = mb_strlen($part);
            if ($len <= 1) {
                $masked[] = $part . '••';
            } elseif ($idx === 0 && $len >= 3) {
                $masked[] = mb_substr($part, 0, 2) . '•••';
            } else {
                $masked[] = mb_substr($part, 0, 1) . '•••';
            }
        }
        return implode(' ', $masked);
    };

    $maskEmail = static function (string $email): string {
        $email = trim($email);
        if ($email === '' || !str_contains($email, '@')) {
            return '';
        }
        [$local, $domain] = explode('@', $email, 2);
        return mb_substr($local, 0, min(2, mb_strlen($local))) . '•••@' . $domain;
    };

    $maskMobile = static function (string $mobile): string {
        $digits = preg_replace('/\D/', '', $mobile) ?? '';
        if (strlen($digits) < 7) {
            return '••••';
        }
        return substr($digits, 0, 2) . '•••••••' . substr($digits, -2);
    };

    $maskAddress = static function (string $address): string {
        $address = trim($address);
        if ($address === '') {
            return '—';
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', $address)), static fn($p) => $p !== ''));
        if (count($parts) >= 3) {
            return '••••, ' . implode(', ', array_slice($parts, -2));
        }
        if (count($parts) === 2) {
            return '••••, ' . $parts[1];
        }
        return '•••• (Address hidden for privacy)';
    };

    $maskRef = static function (string $ref): string {
        $ref = trim($ref);
        if ($ref === '') {
            return '';
        }
        return strlen($ref) <= 4 ? '••••' : '••••' . substr($ref, -4);
    };

    $buildReceiptResponse = static function (array $row, bool $emailSent) use ($maskName, $maskEmail, $maskMobile, $maskAddress, $maskRef): array {
        $decoded = json_decode((string)($row['items_json'] ?? ''), true);
        return [
            'success'                  => true,
            'paid'                     => true,
            'tracking_id'              => (string)$row['tracking_id'],
            'order_status'             => (string)$row['order_status'],
            'customer_name'            => $maskName((string)$row['customer_name']),
            'customer_email'           => $maskEmail((string)($row['customer_email'] ?? '')),
            'mobile_number'            => $maskMobile((string)($row['mobile_number'] ?? '')),
            'delivery_address'         => $maskAddress((string)($row['delivery_address'] ?? '')),
            'order_notes'              => '',
            'payment_method'           => (string)($row['payment_method'] ?? 'PayMongo'),
            'gcash_reference'          => $maskRef((string)($row['gcash_reference'] ?? '')),
            'items'                    => is_array($decoded['items'] ?? null) ? $decoded['items'] : [],
            'subtotal'                 => (float)($decoded['subtotal'] ?? $row['total_amount']),
            'shipping'                 => (float)($decoded['shipping'] ?? 0),
            'voucher_code'             => $row['voucher_code'] ?: null,
            'voucher_label'            => $decoded['voucher_label'] ?? null,
            'discount_amount'          => (float)($row['discount_amount'] ?? 0),
            'shipping_voucher_code'    => $row['shipping_voucher_code'] ?: null,
            'shipping_voucher_label'   => $decoded['shipping_voucher_label'] ?? null,
            'shipping_discount_amount' => (float)($row['shipping_discount_amount'] ?? 0),
            'total_amount'             => (float)$row['total_amount'],
            'email_sent'               => $emailSent,
            'created_at'               => date('c', strtotime((string)$row['created_at']) ?: time()),
        ];
    };

    // Already confirmed (e.g. webhook arrived first or page refreshed)
    if (in_array($curStatus, ['confirmed', 'shipped', 'delivered'], true)) {
        pm_verify_respond(200, $buildReceiptResponse($ord, false));
    }

    if ($sessionId === '' || !lt_paymongo_is_enabled()) {
        pm_verify_respond(200, [
            'success' => true,
            'paid'    => false,
            'status'  => $curStatus,
            'message' => 'Payment is still being verified.',
        ]);
    }

    // Query PayMongo Checkout Session directly to confirm payment status
    $pmRes = lt_paymongo_request('GET', 'checkout_sessions/' . rawurlencode($sessionId));
    if (!$pmRes['ok'] || !is_array($pmRes['data'])) {
        pm_verify_respond(502, [
            'success' => false,
            'paid'    => false,
            'message' => 'Unable to verify payment with PayMongo right now. Please refresh in a moment.',
        ]);
    }

    $attrs    = $pmRes['data']['data']['attributes'] ?? [];
    $payments = is_array($attrs['payments'] ?? null) ? $attrs['payments'] : [];
    $piStatus = strtolower((string)($attrs['payment_intent']['attributes']['status'] ?? ''));

    $isPaid       = ($piStatus === 'succeeded');
    $paymentId    = '';
    $channelLabel = '';
    $paidCentavos = isset($attrs['payment_intent']['attributes']['amount']) ? (int)$attrs['payment_intent']['attributes']['amount'] : null;
    $paidCurrency = isset($attrs['payment_intent']['attributes']['currency']) ? (string)$attrs['payment_intent']['attributes']['currency'] : null;

    foreach ($payments as $p) {
        $pStatus = strtolower((string)($p['attributes']['status'] ?? ''));
        if ($pStatus === 'paid') {
            $isPaid       = true;
            $paymentId    = (string)($p['id'] ?? '');
            $channelLabel = (string)($p['attributes']['source']['type'] ?? '');
            if (isset($p['attributes']['amount']) && is_numeric($p['attributes']['amount'])) {
                $paidCentavos = (int)$p['attributes']['amount'];
            }
            if (!empty($p['attributes']['currency'])) {
                $paidCurrency = (string)$p['attributes']['currency'];
            }
            break;
        }
    }

    if (!$isPaid) {
        pm_verify_respond(200, [
            'success' => true,
            'paid'    => false,
            'status'  => 'pending_payment',
            'message' => 'Your PayMongo payment is still processing. Please wait a few seconds and refresh.',
        ]);
    }

    $mark = lt_paymongo_mark_order_paid($pdo, $trackingId, $paymentId, $channelLabel, $sessionId, $paidCentavos, $paidCurrency);
    if (!$mark['confirmed'] || !is_array($mark['order'])) {
        pm_verify_respond(409, [
            'success' => false,
            'paid'    => false,
            'message' => 'Could not finalize order confirmation.',
        ]);
    }

    pm_verify_respond(200, $buildReceiptResponse($mark['order'], (bool)$mark['email_sent']));
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    lt_log_exception($e, 'PayMongo verify error');
    pm_verify_respond(500, ['success' => false, 'message' => 'Could not verify PayMongo payment right now.']);
}

