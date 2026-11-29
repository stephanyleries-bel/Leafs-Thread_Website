<?php
/**
 * Leafs & Thread — Guest Order Tracking Endpoint
 * Accepts: GET ?tracking_id=LT-12345
 * Returns: Public order status, progress, and masked customer details (no login required).
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/config/db.php';

function track_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function mask_mobile(string $mobile): string
{
    $digits = preg_replace('/\D/', '', $mobile) ?? '';
    if (strlen($digits) < 7) {
        return '••••';
    }
    return substr($digits, 0, 4) . ' •••• ' . substr($digits, -3);
}

function mask_email(string $email): string
{
    if ($email === '' || !str_contains($email, '@')) {
        return '';
    }
    [$local, $domain] = explode('@', $email, 2);
    $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));
    return $prefix . '•••@' . $domain;
}

$rawId = trim((string)($_GET['tracking_id'] ?? ''));
$cleanId = strtoupper(ltrim($rawId, '# '));

if ($cleanId === '' || !preg_match('/^LT-\d{4,10}$/', $cleanId)) {
    track_respond(422, [
        'success' => false,
        'message' => 'Please enter a valid Tracking ID (e.g. LT-12345).',
    ]);
}

try {
    $pdo = get_db();
    ensure_portal_tables($pdo);

    $stmt = $pdo->prepare(
        'SELECT tracking_id, customer_name, customer_email, mobile_number, delivery_address,
                items_json, total_amount, payment_method, gcash_reference,
                order_status, status_note, voucher_code, discount_amount,
                shipping_voucher_code, shipping_discount_amount, created_at
         FROM orders
         WHERE tracking_id = :tracking_id
         LIMIT 1'
    );
    $stmt->execute([':tracking_id' => $cleanId]);
    $order = $stmt->fetch();

    if (!$order) {
        track_respond(404, [
            'success' => false,
            'message' => 'No order found with Tracking ID #' . $cleanId . '. Please check your ID and try again.',
        ]);
    }

    $decoded  = json_decode((string)$order['items_json'], true);
    $items    = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];
    $subtotal = isset($decoded['subtotal']) ? (float)$decoded['subtotal'] : (float)$order['total_amount'];
    $shipping = isset($decoded['shipping']) ? (float)$decoded['shipping'] : 0.0;
    $voucherCode = (string)($order['voucher_code'] ?? ($decoded['voucher_code'] ?? ''));
    $voucherLabel = (string)($decoded['voucher_label'] ?? '');
    $discountAmount = isset($order['discount_amount']) && (float)$order['discount_amount'] > 0
        ? (float)$order['discount_amount']
        : (isset($decoded['discount_amount']) ? (float)$decoded['discount_amount'] : 0.0);
    $shippingVoucherCode = (string)($order['shipping_voucher_code'] ?? ($decoded['shipping_voucher_code'] ?? ''));
    $shippingVoucherLabel = (string)($decoded['shipping_voucher_label'] ?? '');
    $shippingDiscountAmount = isset($order['shipping_discount_amount']) && (float)$order['shipping_discount_amount'] > 0
        ? (float)$order['shipping_discount_amount']
        : (isset($decoded['shipping_discount_amount']) ? (float)$decoded['shipping_discount_amount'] : 0.0);

    $status = (string)($order['order_status'] ?? '');
    if ($status === '') {
        $status = (($order['payment_method'] ?? '') === 'COD') ? 'confirmed' : 'pending_verification';
    }

    track_respond(200, [
        'success' => true,
        'order'   => [
            'tracking_id'              => (string)$order['tracking_id'],
            'order_status'             => $status,
            'status_note'              => (string)($order['status_note'] ?? ''),
            'customer_name'            => (string)$order['customer_name'],
            'customer_email'           => mask_email((string)($order['customer_email'] ?? '')),
            'mobile_number'            => mask_mobile((string)$order['mobile_number']),
            'delivery_address'         => (string)$order['delivery_address'],
            'payment_method'           => (string)$order['payment_method'],
            'payment_ref'              => (string)($order['gcash_reference'] ?? ''),
            'items'                    => $items,
            'subtotal'                 => $subtotal,
            'shipping'                 => $shipping,
            'voucher_code'             => $voucherCode !== '' ? $voucherCode : null,
            'voucher_label'            => $voucherLabel !== '' ? $voucherLabel : null,
            'discount_amount'          => $discountAmount,
            'shipping_voucher_code'    => $shippingVoucherCode !== '' ? $shippingVoucherCode : null,
            'shipping_voucher_label'   => $shippingVoucherLabel !== '' ? $shippingVoucherLabel : null,
            'shipping_discount_amount' => $shippingDiscountAmount,
            'total_amount'             => (float)$order['total_amount'],
            'created_at'               => (string)$order['created_at'],
        ],
    ]);
} catch (Throwable $e) {
    error_log('[Leafs & Thread] Track order error: ' . $e->getMessage());
    track_respond(500, [
        'success' => false,
        'message' => 'Unable to look up your order right now. Please try again.',
    ]);
}

