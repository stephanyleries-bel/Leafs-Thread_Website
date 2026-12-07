<?php
/**
 * Leafs & Thread — Public Vouchers Endpoint
 * Returns active, non-expired, non-exhausted PUBLIC vouchers for the checkout dropdowns,
 * grouped into `item_vouchers` and `shipping_vouchers`.
 * Private (code-only) vouchers are never exposed here.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed. Use GET.']);
    exit;
}

require_once dirname(__DIR__) . '/config/db.php';

try {
    $pdo = get_db();
    ensure_portal_tables($pdo);

    $rows = $pdo->query(
        'SELECT code, description, voucher_scope, visibility, discount_type, discount_value,
                min_spend, max_discount, usage_limit, used_count, per_customer_once, expires_at
         FROM vouchers
         WHERE is_active = 1
           AND visibility = "public"
           AND (expires_at IS NULL OR expires_at > NOW())
           AND (usage_limit IS NULL OR used_count < usage_limit)
         ORDER BY id DESC'
    )->fetchAll();

    $itemVouchers     = [];
    $shippingVouchers = [];

    foreach ($rows as $row) {
        $type  = (string)($row['discount_type'] ?? 'percent');
        $scope = (string)($row['voucher_scope'] ?? '');
        if ($scope !== 'item' && $scope !== 'shipping') {
            $scope = ($type === 'free_shipping') ? 'shipping' : 'item';
        }

        $limit = $row['usage_limit'] !== null ? (int)$row['usage_limit'] : null;
        $used  = (int)($row['used_count'] ?? 0);

        $entry = [
            'code'              => (string)$row['code'],
            'description'       => (string)($row['description'] ?? ''),
            'scope'             => $scope,
            'discount_type'     => $type,
            'discount_value'    => (float)$row['discount_value'],
            'min_spend'         => (float)$row['min_spend'],
            'max_discount'      => $row['max_discount'] !== null ? (float)$row['max_discount'] : null,
            'label'             => format_voucher_label($row),
            'remaining_uses'    => $limit !== null ? max(0, $limit - $used) : null,
            'per_customer_once' => (int)($row['per_customer_once'] ?? 0) === 1,
            'expires_at'        => $row['expires_at'] ? (string)$row['expires_at'] : null,
        ];

        if ($scope === 'shipping') {
            $shippingVouchers[] = $entry;
        } else {
            $itemVouchers[] = $entry;
        }
    }

    echo json_encode([
        'success'           => true,
        'item_vouchers'     => $itemVouchers,
        'shipping_vouchers' => $shippingVouchers,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    lt_log_exception($e, 'Public vouchers error');
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Could not load available vouchers right now.',
    ], JSON_UNESCAPED_UNICODE);
}

