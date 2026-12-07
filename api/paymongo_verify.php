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

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    pm_verify_respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$trackingId = strtoupper(ltrim(trim((string)($_GET['tracking_id'] ?? '')), '# '));
$sig        = trim((string)($_GET['sig'] ?? ''));
$action     = strtolower(trim((string)($_GET['action'] ?? 'verify')));

if ($trackingId === '' || !preg_match('/^LT-[A-Z0-9]{4,12}$/', $trackingId)) {
    pm_verify_respond(422, ['success' => false, 'message' => 'Invalid tracking ID.']);
}

$expectedSig = lt_paymongo_return_sig($trackingId);
if ($expectedSig === '' || $sig === '' || !hash_equals($expectedSig, $sig)) {
    pm_verify_respond(403, ['success' => false, 'message' => 'Invalid or missing verification signature.']);
}

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    $rl = check_rate_limit($pdo, 'paymongo_verify', 40, 300);
    if (!$rl['allowed']) {
        pm_verify_respond(429, ['success' => false, 'message' => 'Too many verification checks. Please wait a moment.']);
    }

    $sel = $pdo->prepare(
        'SELECT id, tracking_id, customer_name, customer_email, delivery_address,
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

    // Handle explicit cancellation on return from PayMongo (only if still pending_payment)
    if ($action === 'cancel') {
        if ($curStatus === 'pending_payment') {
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
            }
            $pdo->commit();
        }
        pm_verify_respond(200, [
            'success' => true,
            'paid'    => false,
            'status'  => 'cancelled',
            'message' => 'PayMongo checkout was cancelled. Your cart items are still available if you would like to try again.',
        ]);
    }

    $buildReceiptResponse = static function (array $row, bool $emailSent): array {
        $decoded = json_decode((string)($row['items_json'] ?? ''), true);
        return [
            'success'                  => true,
            'paid'                     => true,
            'tracking_id'              => (string)$row['tracking_id'],
            'order_status'             => (string)$row['order_status'],
            'customer_name'            => (string)$row['customer_name'],
            'customer_email'           => (string)($row['customer_email'] ?? ''),
            'delivery_address'         => (string)($row['delivery_address'] ?? ''),
            'payment_method'           => (string)($row['payment_method'] ?? 'PayMongo'),
            'gcash_reference'          => (string)($row['gcash_reference'] ?? ''),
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

    foreach ($payments as $p) {
        $pStatus = strtolower((string)($p['attributes']['status'] ?? ''));
        if ($pStatus === 'paid') {
            $isPaid       = true;
            $paymentId    = (string)($p['id'] ?? '');
            $channelLabel = (string)($p['attributes']['source']['type'] ?? '');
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

    $mark = lt_paymongo_mark_order_paid($pdo, $trackingId, $paymentId, $channelLabel);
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

