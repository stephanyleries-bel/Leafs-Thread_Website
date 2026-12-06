<?php
/**
 * Leafs & Thread — Gemini AI Chatbot Proxy Endpoint
 * Keeps GEMINI_API_KEY strictly server-side (.env) and injects the
 * Leafs & Thread Knowledge Base + live product catalog as system_instruction.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed. Use POST.',
    ]);
    exit;
}

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/assistant_knowledge.php';

// Per-session + IP-backed rate limiting (25 messages per 5 minutes)
// Using DB-backed IP throttling prevents cookie-less bots from draining GEMINI_API_KEY quota.
start_secure_session();
$now        = time();
$windowSecs = 300;
$maxReqs    = 25;
$timestamps = isset($_SESSION['lt_chat_rate']) && is_array($_SESSION['lt_chat_rate'])
    ? array_values(array_filter($_SESSION['lt_chat_rate'], static fn($t): bool => is_int($t) && ($now - $t) < $windowSecs))
    : [];

if (count($timestamps) >= $maxReqs) {
    http_response_code(429);
    echo json_encode([
        'success' => false,
        'message' => 'You are sending messages too quickly. Please wait a moment and try again.',
    ]);
    exit;
}

// Connect to DB early (non-fatal if offline) for IP rate limiting & live catalog
$pdo = null;
try {
    $pdo = get_db(false);
} catch (Throwable $e) {
    $pdo = null;
}

if ($pdo instanceof PDO) {
    $ipRl = check_rate_limit($pdo, 'assistant_ip', $maxReqs, $windowSecs);
    if (!$ipRl['allowed']) {
        header('Retry-After: ' . $ipRl['retry_after']);
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'message' => 'Too many chat requests from your connection. Please wait a moment and try again.',
        ]);
        exit;
    }
}

// Parse JSON body
$rawBody = file_get_contents('php://input');
if (is_string($rawBody) && strlen($rawBody) > 32768) {
    http_response_code(413);
    echo json_encode([
        'success' => false,
        'message' => 'Chat request payload is too large.',
    ]);
    exit;
}
$payload = is_string($rawBody) ? json_decode($rawBody, true) : null;
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid JSON request payload.',
    ]);
    exit;
}

$message = trim((string)($payload['message'] ?? ''));
if ($message === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Please enter a message before sending.',
    ]);
    exit;
}

$msgLen = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
if ($msgLen > 600) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Message is too long. Please keep your question under 600 characters.',
    ]);
    exit;
}

// Check API key configuration
$apiKey = trim(env('GEMINI_API_KEY', ''));
if ($apiKey === '' || str_contains(strtolower($apiKey), 'your_api_key')) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'message' => 'The Leafs & Thread AI Assistant is not configured yet. Please add GEMINI_API_KEY to your .env file.',
    ]);
    exit;
}

$model = trim(env('GEMINI_MODEL', 'gemini-2.5-flash'));
if ($model === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $model)) {
    $model = 'gemini-2.5-flash';
}

// Build live knowledge base (uses the DB connection opened above, gracefully falls back if offline)
$systemInstruction = lt_build_chatbot_system_instruction($pdo);

// Sanitize conversation history (keep last 10 messages)
$contents   = [];
$rawHistory = isset($payload['history']) && is_array($payload['history']) ? $payload['history'] : [];
if (count($rawHistory) > 10) {
    $rawHistory = array_slice($rawHistory, -10);
}

foreach ($rawHistory as $turn) {
    if (!is_array($turn)) {
        continue;
    }
    $role = ($turn['role'] ?? '') === 'model' ? 'model' : 'user';
    $text = trim((string)($turn['text'] ?? ''));
    if ($text === '') {
        continue;
    }
    if (function_exists('mb_substr')) {
        $text = mb_substr($text, 0, 1000, 'UTF-8');
    } else {
        $text = substr($text, 0, 1000);
    }
    $contents[] = [
        'role'  => $role,
        'parts' => [['text' => $text]],
    ];
}

// Append current user message
$contents[] = [
    'role'  => 'user',
    'parts' => [['text' => $message]],
];

$requestBody = [
    'system_instruction' => [
        'parts' => [['text' => $systemInstruction]],
    ],
    'contents' => $contents,
    'generationConfig' => [
        'temperature'     => 0.25,
        'topP'            => 0.85,
        'maxOutputTokens' => 512,
    ],
];

$jsonBody = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
if ($jsonBody === false) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Could not encode chat request.',
    ]);
    exit;
}

// Record rate-limit timestamp
$timestamps[]            = $now;
$_SESSION['lt_chat_rate'] = $timestamps;

$endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';

$httpCode     = 0;
$responseBody = false;
$transportErr = '';

if (function_exists('curl_init')) {
    $ch = curl_init($endpoint);
    $curlOpts = [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS     => $jsonBody,
        CURLOPT_TIMEOUT        => 18,
        CURLOPT_CONNECTTIMEOUT => 6,
    ];
    if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
        $curlOpts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
    }
    curl_setopt_array($ch, $curlOpts);
    $responseBody = curl_exec($ch);
    $httpCode     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($responseBody === false) {
        $transportErr = curl_error($ch);
    }
    unset($ch);
} else {
    $context = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\nx-goog-api-key: {$apiKey}\r\n",
            'content'       => $jsonBody,
            'timeout'       => 18,
            'ignore_errors' => true,
        ],
    ]);
    $responseBody = @file_get_contents($endpoint, false, $context);
    if (isset($http_response_header) && is_array($http_response_header) && isset($http_response_header[0])) {
        if (preg_match('/HTTP\/\S+\s+(\d{3})/', $http_response_header[0], $m)) {
            $httpCode = (int)$m[1];
        }
    }
    if ($responseBody === false) {
        $transportErr = 'Unable to reach Gemini API.';
    }
}

$isDebug = in_array(strtolower(trim(env('APP_DEBUG', 'false'))), ['1', 'true', 'yes', 'on'], true);

if ($responseBody === false) {
    lt_log_error('Chatbot transport error: ' . $transportErr, ['service' => 'gemini']);
    http_response_code(502);
    $out = [
        'success' => false,
        'message' => 'Could not connect to the AI assistant right now. Please try again in a moment.',
    ];
    if ($isDebug && $transportErr !== '') {
        $out['debug'] = $transportErr;
    }
    echo json_encode($out);
    exit;
}

$decoded = json_decode((string)$responseBody, true);
if (!is_array($decoded)) {
    lt_log_error('Chatbot invalid API response', ['service' => 'gemini', 'http_code' => $httpCode]);
    http_response_code(502);
    $out = [
        'success' => false,
        'message' => 'Received an unexpected response from the AI assistant. Please try again.',
    ];
    if ($isDebug) {
        $out['debug'] = 'HTTP ' . $httpCode;
    }
    echo json_encode($out);
    exit;
}

if ($httpCode < 200 || $httpCode >= 300) {
    $apiErrMsg = (string)($decoded['error']['message'] ?? 'Unknown Gemini API error');
    lt_log_error('Gemini API error: ' . $apiErrMsg, ['service' => 'gemini', 'http_code' => $httpCode]);

    if ($httpCode === 401 || $httpCode === 403) {
        $userMsg = 'The AI assistant API key appears invalid or unauthorized. Please check GEMINI_API_KEY in .env.';
    } elseif ($httpCode === 429) {
        $userMsg = 'The AI assistant is currently busy (rate limit reached). Please wait a moment and try again.';
    } else {
        $userMsg = 'The AI assistant encountered a temporary issue. Please try again shortly.';
    }

    http_response_code($httpCode >= 400 && $httpCode < 600 ? $httpCode : 502);
    echo json_encode([
        'success' => false,
        'message' => $userMsg,
    ]);
    exit;
}

// Extract assistant reply text
$replyParts = [];
if (isset($decoded['candidates'][0]['content']['parts']) && is_array($decoded['candidates'][0]['content']['parts'])) {
    foreach ($decoded['candidates'][0]['content']['parts'] as $part) {
        if (isset($part['text']) && is_string($part['text'])) {
            $replyParts[] = $part['text'];
        }
    }
}

$reply = trim(implode("\n", $replyParts));
if ($reply === '') {
    $reply = 'Sorry, I can only assist you with Leafs & Thread information — such as our sustainable katsa apparel, products, sizing, garment care, orders, shipping, and brand story. How can I help you with Leafs & Thread today?';
}

echo json_encode([
    'success' => true,
    'reply'   => $reply,
], JSON_UNESCAPED_UNICODE);

