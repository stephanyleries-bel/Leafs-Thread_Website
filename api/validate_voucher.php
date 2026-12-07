<?php
/**
 * Leafs & Thread — Validate Voucher / Discount Code Endpoint
 * Accepts: POST application/json
 *   { "code": "LEAF10", "subtotal": 1780, "shipping": 120, "customer_email": "", "mobile_number": "" }
 * Returns:
 *   { "success": true, "voucher": { ... }, "discount_amount": 178, "total_amount": 1722 }
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/config/db.php';

function voucher_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    voucher_respond(405, ['success' => false, 'message' => 'Method not allowed. Use POST.']);
}

$raw  = file_get_contents('php://input');
if (is_string($raw) && strlen($raw) > 16384) {
    voucher_respond(413, ['success' => false, 'message' => 'Request payload is too large.']);
}
$data = json_decode($raw ?: '', true);

if (!is_array($data)) {
    voucher_respond(400, ['success' => false, 'message' => 'Invalid JSON request body.']);
}

$code           = strtoupper(trim((string)($data['code'] ?? '')));
$scopeRaw       = strtolower(trim((string)($data['scope'] ?? '')));
$expectedScope  = in_array($scopeRaw, ['item', 'shipping'], true) ? $scopeRaw : null;
$subtotal       = isset($data['subtotal']) && is_numeric($data['subtotal']) ? max(0.0, round((float)$data['subtotal'], 2)) : 0.0;
$shipping       = isset($data['shipping']) && is_numeric($data['shipping']) ? max(0.0, round((float)$data['shipping'], 2)) : 0.0;
$customerEmail  = strtolower(trim((string)($data['customer_email'] ?? '')));
$customerMobile = trim((string)($data['mobile_number'] ?? ''));

if ($subtotal <= 0) {
    voucher_respond(422, ['success' => false, 'message' => 'Add items to your cart before applying a voucher.']);
}

try {
    $pdo = get_db();
    ensure_portal_tables($pdo);

    $rl = check_rate_limit($pdo, 'validate_voucher', 30, 600);
    if (!$rl['allowed']) {
        header('Retry-After: ' . $rl['retry_after']);
        voucher_respond(429, [
            'success' => false,
            'message' => 'Too many voucher attempts. Please wait a few minutes and try again.',
        ]);
    }

    // Omit customer email/mobile during unauthenticated pre-validation so callers cannot probe
    // prior order history; per_customer_once is enforced atomically in place_order.php.
    $eval = evaluate_voucher($pdo, $code, $subtotal, $shipping, '', '', null, $expectedScope);

    if (!$eval['valid']) {
        voucher_respond(422, [
            'success' => false,
            'message' => (string)$eval['message'],
        ]);
    }

    $v              = $eval['voucher'];
    $discountAmount = (float)$eval['discount_amount'];
    $finalTotal     = max(0.0, round($subtotal + $shipping - $discountAmount, 2));

    voucher_respond(200, [
        'success'         => true,
        'voucher'         => [
            'code'              => (string)$v['code'],
            'description'       => (string)($v['description'] ?? ''),
            'scope'             => (string)$eval['scope'],
            'discount_type'     => (string)$v['discount_type'],
            'discount_value'    => (float)$v['discount_value'],
            'min_spend'         => (float)$v['min_spend'],
            'max_discount'      => $v['max_discount'] !== null ? (float)$v['max_discount'] : null,
            'label'             => (string)$eval['label'],
            'remaining_uses'    => $eval['remaining_uses'],
            'per_customer_once' => (int)($v['per_customer_once'] ?? 0) === 1,
        ],
        'subtotal'        => $subtotal,
        'shipping'        => $shipping,
        'discount_amount' => $discountAmount,
        'total_amount'    => $finalTotal,
    ]);
} catch (Throwable $e) {
    lt_log_exception($e, 'Validate voucher error');
    voucher_respond(500, [
        'success' => false,
        'message' => 'Unable to verify voucher code right now. Please try again.',
    ]);
}

