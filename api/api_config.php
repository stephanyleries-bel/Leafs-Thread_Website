<?php
/**
 * Leafs & Thread — Public Storefront Payment Config Endpoint
 * Returns only public GCash display info from .env (never exposes secrets).
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/config/db.php';

$qrPath = dirname(__DIR__) . '/assets/gcash-qr.jpg';
$qrPng  = dirname(__DIR__) . '/assets/gcash-qr.png';
$qrUrl  = '';

if (is_file($qrPath)) {
    $qrUrl = 'assets/gcash-qr.jpg';
} elseif (is_file($qrPng)) {
    $qrUrl = 'assets/gcash-qr.png';
}

echo json_encode([
    'success'            => true,
    'gcash_account_name' => env('GCASH_ACCOUNT_NAME', 'Leafs & Thread Apparel'),
    'gcash_number'       => env('GCASH_NUMBER', '09XX-XXX-XXXX'),
    'gcash_qr_url'       => $qrUrl,
], JSON_UNESCAPED_UNICODE);

