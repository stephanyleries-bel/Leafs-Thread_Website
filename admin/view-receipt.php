<?php
/**
 * Leafs & Thread — Manager-Only Payment Receipt Viewer
 * Streams a customer's uploaded payment receipt screenshot from private
 * storage (`storage/receipts/`) strictly to authenticated, approved managers.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';

start_secure_session(7200, false);

if (empty($_SESSION['admin_id'])) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Authentication required.';
    exit;
}

$orderId = (int)($_GET['order_id'] ?? 0);
if ($orderId <= 0) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid order ID.';
    exit;
}

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    $me = $pdo->prepare('SELECT id, status, session_version FROM admins WHERE id = :id LIMIT 1');
    $me->execute([':id' => (int)$_SESSION['admin_id']]);
    $admin = $me->fetch();
    $sessVer = (int)($_SESSION['admin_session_version'] ?? 0);
    $dbVer   = (int)($admin['session_version'] ?? 1);
    if (!$admin || ($admin['status'] ?? '') !== 'approved' || ($sessVer > 0 && $sessVer !== $dbVer)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Access denied.';
        exit;
    }

    $stmt = $pdo->prepare('SELECT payment_receipt FROM orders WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $orderId]);
    $filename = trim((string)$stmt->fetchColumn());

    // Strict basename allow-list prevents any path traversal
    if ($filename === '' || !preg_match('/^rcpt_[A-Za-z0-9_]+\.(jpg|png|webp)$/', $filename)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'No receipt image attached to this order.';
        exit;
    }

    $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'receipts' . DIRECTORY_SEPARATOR . $filename;
    if (!is_file($fullPath)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Receipt file not found.';
        exit;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string)$finfo->file($fullPath);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(415);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Unsupported receipt media type.';
        exit;
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($fullPath));
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    readfile($fullPath);
    exit;
} catch (Throwable $e) {
    lt_log_exception($e, 'Admin view-receipt error');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to load receipt image.';
    exit;
}

