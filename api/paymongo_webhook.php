<?php
/**
 * Leafs & Thread — PayMongo HMAC-Signed Webhook Endpoint
 * POST /api/paymongo_webhook.php
 *
 * Receives `checkout_session.payment.paid` events from PayMongo so orders
 * are confirmed reliably even if the customer closes their browser tab
 * before being redirected back to shop.html.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/paymongo.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || $rawBody === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Empty webhook body.']);
    exit;
}

$webhookSecret = trim(env('PAYMONGO_WEBHOOK_SECRET', ''));
$sigHeader     = (string)($_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '');

if ($webhookSecret === '' || !lt_paymongo_verify_webhook_signature($rawBody, $sigHeader, $webhookSecret)) {
    lt_log_warning('PayMongo webhook signature verification failed.');
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid webhook signature.']);
    exit;
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON payload.']);
    exit;
}

$eventType = (string)($payload['data']['attributes']['type'] ?? '');
if ($eventType !== 'checkout_session.payment.paid') {
    http_response_code(200);
    echo json_encode(['success' => true, 'ignored' => $eventType]);
    exit;
}

$sessionData = $payload['data']['attributes']['data'] ?? [];
$sessionId   = (string)($sessionData['id'] ?? '');
$sessionAttr = $sessionData['attributes'] ?? [];
$trackingId  = strtoupper(trim((string)($sessionAttr['metadata']['tracking_id'] ?? $sessionAttr['reference_number'] ?? '')));

$paymentId    = '';
$channelLabel = '';
$payments     = is_array($sessionAttr['payments'] ?? null) ? $sessionAttr['payments'] : [];
foreach ($payments as $p) {
    if (strtolower((string)($p['attributes']['status'] ?? '')) === 'paid') {
        $paymentId    = (string)($p['id'] ?? '');
        $channelLabel = (string)($p['attributes']['source']['type'] ?? '');
        break;
    }
}

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    if ($trackingId === '' && $sessionId !== '') {
        $find = $pdo->prepare('SELECT tracking_id FROM orders WHERE paymongo_session_id = :sid LIMIT 1');
        $find->execute([':sid' => $sessionId]);
        $trackingId = strtoupper(trim((string)$find->fetchColumn()));
    }

    if ($trackingId === '') {
        http_response_code(200);
        echo json_encode(['success' => true, 'message' => 'No matching order found.']);
        exit;
    }

    lt_paymongo_mark_order_paid($pdo, $trackingId, $paymentId, $channelLabel);
    http_response_code(200);
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    lt_log_exception($e, 'PayMongo webhook processing error');
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Webhook processing error.']);
}

