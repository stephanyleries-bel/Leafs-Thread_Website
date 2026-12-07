<?php
/**
 * Leafs & Thread — Public Storefront Payment Config Endpoint
 * Returns only public GCash display info from .env (never exposes secrets).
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

$qrPath = dirname(__DIR__) . '/assets/gcash-qr.jpg';
$qrPng  = dirname(__DIR__) . '/assets/gcash-qr.png';
$qrUrl  = '';

if (is_file($qrPath)) {
    $qrUrl = 'assets/gcash-qr.jpg';
} elseif (is_file($qrPng)) {
    $qrUrl = 'assets/gcash-qr.png';
}

$shippingSettings = [
    'shipping_fee_ph'   => 40.0,
    'shipping_fee_intl' => 120.0,
    'free_shipping_min' => 2500.0,
];
try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);
    $shippingSettings = get_shipping_settings($pdo);
} catch (Throwable $e) {
    /* keep default shipping fees if DB is temporarily offline */
}

$paymongoSecret  = trim(env('PAYMONGO_SECRET_KEY', ''));
$paymongoEnabled = ($paymongoSecret !== '' && (str_starts_with($paymongoSecret, 'sk_test_') || str_starts_with($paymongoSecret, 'sk_live_')));
$paymongoMode    = str_starts_with($paymongoSecret, 'sk_live_') ? 'live' : 'test';

echo json_encode([
    'success'            => true,
    'gcash_account_name' => env('GCASH_ACCOUNT_NAME', 'Leafs & Thread Apparel'),
    'gcash_number'       => env('GCASH_NUMBER', '09XX-XXX-XXXX'),
    'gcash_qr_url'       => $qrUrl,
    'shipping_fee_ph'    => $shippingSettings['shipping_fee_ph'],
    'shipping_fee_intl'  => $shippingSettings['shipping_fee_intl'],
    'free_shipping_min'  => $shippingSettings['free_shipping_min'],
    'paymongo_enabled'   => $paymongoEnabled,
    'paymongo_mode'      => $paymongoMode,
], JSON_UNESCAPED_UNICODE);

