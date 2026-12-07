<?php
/**
 * Leafs & Thread — PayMongo Checkout Sessions Helper
 * Handles PayMongo API requests, HMAC webhook signature verification,
 * and automatic order confirmation once payment is verified.
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mailer.php';

function lt_paymongo_secret_key(): string
{
    return trim(env('PAYMONGO_SECRET_KEY', ''));
}

function lt_paymongo_is_enabled(): bool
{
    $key = lt_paymongo_secret_key();
    return $key !== '' && (str_starts_with($key, 'sk_test_') || str_starts_with($key, 'sk_live_'));
}

function lt_paymongo_app_base_url(): string
{
    $configured = rtrim(trim(env('APP_URL', '')), '/');
    if ($configured !== '') {
        return $configured;
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        $scheme = 'https';
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080');
    return $scheme . '://' . $host;
}

/**
 * Performs an authenticated HTTP request to the PayMongo REST API v1.
 *
 * @return array{ok:bool, status:int, data:?array, error:string}
 */
function lt_paymongo_request(string $method, string $path, ?array $body = null): array
{
    $secretKey = lt_paymongo_secret_key();
    if ($secretKey === '') {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'PayMongo is not configured.'];
    }

    $url     = 'https://api.paymongo.com/v1/' . ltrim($path, '/');
    $auth    = 'Basic ' . base64_encode($secretKey . ':');
    $payload = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null;

    $httpCode     = 0;
    $responseBody = false;
    $transportErr = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $headers = [
            'Accept: application/json',
            'Authorization: ' . $auth,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
        ];
        if ($payload !== null) {
            $opts[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($ch, $opts);
        $responseBody = curl_exec($ch);
        $httpCode     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($responseBody === false) {
            $transportErr = curl_error($ch);
        }
        unset($ch);
    } else {
        $headerStr = "Accept: application/json\r\nAuthorization: {$auth}\r\n";
        if ($payload !== null) {
            $headerStr .= "Content-Type: application/json\r\n";
        }
        $ctx = stream_context_create([
            'http' => [
                'method'        => strtoupper($method),
                'header'        => $headerStr,
                'content'       => $payload ?? '',
                'timeout'       => 20,
                'ignore_errors' => true,
            ],
        ]);
        $responseBody = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/HTTP\/\S+\s+(\d{3})/', $http_response_header[0], $m)) {
            $httpCode = (int)$m[1];
        }
        if ($responseBody === false) {
            $transportErr = 'Unable to reach PayMongo API.';
        }
    }

    if ($responseBody === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $transportErr ?: 'Network error contacting PayMongo.'];
    }

    $decoded = json_decode((string)$responseBody, true);
    if ($httpCode >= 200 && $httpCode < 300 && is_array($decoded)) {
        return ['ok' => true, 'status' => $httpCode, 'data' => $decoded, 'error' => ''];
    }

    $errMsg = 'PayMongo request failed (HTTP ' . $httpCode . ').';
    if (is_array($decoded['errors'] ?? null) && !empty($decoded['errors'][0]['detail'])) {
        $errMsg = (string)$decoded['errors'][0]['detail'];
    }
    return ['ok' => false, 'status' => $httpCode, 'data' => is_array($decoded) ? $decoded : null, 'error' => $errMsg];
}

function lt_paymongo_return_sig(string $trackingId, string $action = 'verify', int $exp = 0): string
{
    $secret = lt_paymongo_secret_key();
    if ($secret === '') {
        return '';
    }
    $cleanTid = strtoupper(trim($trackingId));
    $cleanAct = strtolower(trim($action)) ?: 'verify';
    if ($exp > 0) {
        return hash_hmac('sha256', 'lt-pm-return-v2:' . $cleanTid . ':' . $cleanAct . ':' . $exp, $secret);
    }
    return hash_hmac('sha256', 'lt-pm-return:' . $cleanTid, $secret);
}

function lt_paymongo_verify_return_sig(string $trackingId, string $action, string $sig, int $exp): bool
{
    if ($sig === '' || $exp <= 0 || $exp < time()) {
        return false;
    }
    // Cap maximum lifetime to 24 hours to prevent forged far-future expiries
    if ($exp > time() + 86400) {
        return false;
    }
    $expected = lt_paymongo_return_sig($trackingId, $action, $exp);
    return $expected !== '' && hash_equals($expected, $sig);
}

/**
 * Queries PayMongo for a Checkout Session and extracts normalized payment status, amount, and currency.
 *
 * @return array{ok:bool, is_paid:bool, payment_id:string, channel_label:string, paid_centavos:?int, currency:?string, error:string}
 */
function lt_paymongo_inspect_checkout_session(string $sessionId): array
{
    $sessionId = trim($sessionId);
    if ($sessionId === '' || !lt_paymongo_is_enabled()) {
        return [
            'ok'            => false,
            'is_paid'       => false,
            'payment_id'    => '',
            'channel_label' => '',
            'paid_centavos' => null,
            'currency'      => null,
            'error'         => 'Invalid session or PayMongo disabled.',
        ];
    }

    $pmRes = lt_paymongo_request('GET', 'checkout_sessions/' . rawurlencode($sessionId));
    if (!$pmRes['ok'] || !is_array($pmRes['data'])) {
        return [
            'ok'            => false,
            'is_paid'       => false,
            'payment_id'    => '',
            'channel_label' => '',
            'paid_centavos' => null,
            'currency'      => null,
            'error'         => (string)($pmRes['error'] ?? 'Could not query PayMongo checkout session.'),
        ];
    }

    $attrs    = $pmRes['data']['data']['attributes'] ?? [];
    $payments = is_array($attrs['payments'] ?? null) ? $attrs['payments'] : [];
    $piStatus = strtolower((string)($attrs['payment_intent']['attributes']['status'] ?? ''));

    $isPaid       = ($piStatus === 'succeeded');
    $paymentId    = '';
    $channelLabel = '';
    $paidCentavos = isset($attrs['payment_intent']['attributes']['amount']) && is_numeric($attrs['payment_intent']['attributes']['amount'])
        ? (int)$attrs['payment_intent']['attributes']['amount']
        : null;
    $paidCurrency = !empty($attrs['payment_intent']['attributes']['currency'])
        ? (string)$attrs['payment_intent']['attributes']['currency']
        : null;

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

    return [
        'ok'            => true,
        'is_paid'       => $isPaid,
        'payment_id'    => $paymentId,
        'channel_label' => $channelLabel,
        'paid_centavos' => $paidCentavos,
        'currency'      => $paidCurrency,
        'error'         => '',
    ];
}

/**
 * Expires an active PayMongo Checkout Session so it can no longer be paid after cancellation.
 *
 * @return array{ok:bool, status:int, data:?array, error:string}
 */
function lt_paymongo_expire_checkout_session(string $sessionId): array
{
    $sessionId = trim($sessionId);
    if ($sessionId === '' || !lt_paymongo_is_enabled()) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Invalid session or PayMongo disabled.'];
    }
    return lt_paymongo_request('POST', 'checkout_sessions/' . rawurlencode($sessionId) . '/expire');
}

/**
 * Creates a PayMongo Checkout Session for an order and returns the hosted checkout_url + session id.
 *
 * @param array{
 *   tracking_id: string,
 *   customer_name: string,
 *   customer_email: string,
 *   mobile_number: string,
 *   total_amount: float,
 *   items: array<int, array<string, mixed>>
 * } $order
 * @return array{ok:bool, session_id:string, checkout_url:string, error:string}
 */
function lt_paymongo_create_checkout_session(array $order): array
{
    $trackingId  = (string)$order['tracking_id'];
    $totalCentavos = (int)round(((float)$order['total_amount']) * 100);

    // PayMongo requires a minimum charge of PHP 20.00 (2000 centavos) for checkout sessions
    if ($totalCentavos < 2000) {
        return [
            'ok'           => false,
            'session_id'   => '',
            'checkout_url' => '',
            'error'        => 'PayMongo requires a minimum total of ₱20.00. Please use Cash on Delivery or manual Online Payment for smaller totals.',
        ];
    }

    $baseUrl    = lt_paymongo_app_base_url();
    $exp        = time() + 7200; // 2-hour signed return window
    $verifySig  = lt_paymongo_return_sig($trackingId, 'verify', $exp);
    $cancelSig  = lt_paymongo_return_sig($trackingId, 'cancel', $exp);
    $successUrl = $baseUrl . '/pages/shop.html?paymongo_status=success&tracking_id=' . rawurlencode($trackingId) . '&exp=' . $exp . '&sig=' . rawurlencode($verifySig);
    $cancelUrl  = $baseUrl . '/pages/shop.html?paymongo_status=cancelled&tracking_id=' . rawurlencode($trackingId) . '&exp=' . $exp . '&sig=' . rawurlencode($cancelSig);

    $itemSummary = [];
    foreach (($order['items'] ?? []) as $it) {
        $itemSummary[] = sprintf(
            '%s (%s) x%d',
            (string)($it['name'] ?? 'Item'),
            (string)($it['size'] ?? ''),
            (int)($it['qty'] ?? 1)
        );
    }
    $descText = 'Leafs & Thread Order #' . $trackingId;
    if (!empty($itemSummary)) {
        $descText .= ' — ' . mb_substr(implode(', ', $itemSummary), 0, 180);
    }

    $payload = [
        'data' => [
            'attributes' => [
                'billing' => [
                    'name'  => (string)($order['customer_name'] ?? ''),
                    'email' => (string)($order['customer_email'] ?? ''),
                    'phone' => (string)($order['mobile_number'] ?? ''),
                ],
                'send_email_receipt'    => true,
                'show_description'      => true,
                'show_line_items'       => true,
                'description'           => $descText,
                'reference_number'      => $trackingId,
                'line_items'            => [
                    [
                        'currency'    => 'PHP',
                        'amount'      => $totalCentavos,
                        'name'        => 'Leafs & Thread Order #' . $trackingId,
                        'quantity'    => 1,
                        'description' => mb_substr(implode(', ', $itemSummary), 0, 200) ?: 'Sustainable Katsa Apparel',
                    ],
                ],
                'payment_method_types'  => ['gcash', 'paymaya', 'qrph', 'grab_pay', 'card'],
                'success_url'           => $successUrl,
                'cancel_url'            => $cancelUrl,
                'metadata'              => [
                    'tracking_id' => $trackingId,
                ],
            ],
        ],
    ];

    $res = lt_paymongo_request('POST', 'checkout_sessions', $payload);
    if (!$res['ok']) {
        // Fallback if qrph is not enabled on the merchant account: retry with core e-wallets + card
        if (stripos($res['error'], 'payment_method') !== false || stripos($res['error'], 'qrph') !== false) {
            $payload['data']['attributes']['payment_method_types'] = ['gcash', 'paymaya', 'card'];
            $res = lt_paymongo_request('POST', 'checkout_sessions', $payload);
        }
    }

    if (!$res['ok']) {
        return [
            'ok'           => false,
            'session_id'   => '',
            'checkout_url' => '',
            'error'        => $res['error'],
        ];
    }

    $sessionId   = (string)($res['data']['data']['id'] ?? '');
    $checkoutUrl = (string)($res['data']['data']['attributes']['checkout_url'] ?? '');

    if ($sessionId === '' || $checkoutUrl === '') {
        return [
            'ok'           => false,
            'session_id'   => '',
            'checkout_url' => '',
            'error'        => 'PayMongo did not return a checkout URL.',
        ];
    }

    return [
        'ok'           => true,
        'session_id'   => $sessionId,
        'checkout_url' => $checkoutUrl,
        'error'        => '',
    ];
}

/**
 * Verifies a PayMongo webhook signature header (`Paymongo-Signature: t=...,te=...,li=...`).
 */
function lt_paymongo_verify_webhook_signature(string $rawBody, string $sigHeader, string $webhookSecret): bool
{
    if ($sigHeader === '' || $webhookSecret === '') {
        return false;
    }
    $parts = [];
    foreach (explode(',', $sigHeader) as $segment) {
        $kv = explode('=', trim($segment), 2);
        if (count($kv) === 2) {
            $parts[trim($kv[0])] = trim($kv[1]);
        }
    }
    $timestamp = $parts['t'] ?? '';
    $isLive    = str_starts_with(lt_paymongo_secret_key(), 'sk_live_');
    $expected  = $isLive ? ($parts['li'] ?? '') : ($parts['te'] ?? ($parts['li'] ?? ''));

    if ($timestamp === '' || !ctype_digit($timestamp) || $expected === '') {
        return false;
    }

    // Reject replays older than 10 minutes
    if (abs(time() - (int)$timestamp) > 600) {
        return false;
    }

    $computed = hash_hmac('sha256', $timestamp . '.' . $rawBody, $webhookSecret);
    return hash_equals($computed, $expected);
}

/**
 * Marks a PayMongo order as confirmed (idempotent) and sends confirmation email once.
 * Validates payment method, session binding, currency, and paid amount when provided.
 *
 * @return array{confirmed:bool, already_confirmed:bool, was_rejected:bool, mismatch_reason:string, email_sent:bool, order:?array}
 */
function lt_paymongo_mark_order_paid(
    PDO $pdo,
    string $trackingId,
    string $paymentId = '',
    string $channelLabel = '',
    ?string $sessionId = null,
    ?int $paidCentavos = null,
    ?string $currency = null
): array {
    $pdo->beginTransaction();
    $sel = $pdo->prepare(
        'SELECT id, tracking_id, customer_name, customer_email, mobile_number, delivery_address, order_notes,
                items_json, total_amount, payment_method, gcash_reference, order_status,
                voucher_code, discount_amount, shipping_voucher_code, shipping_discount_amount,
                paymongo_session_id, paymongo_payment_id, created_at
         FROM orders
         WHERE tracking_id = :tid
         LIMIT 1
         FOR UPDATE'
    );
    $sel->execute([':tid' => $trackingId]);
    $ord = $sel->fetch();

    if (!$ord) {
        $pdo->rollBack();
        return ['confirmed' => false, 'already_confirmed' => false, 'was_rejected' => false, 'mismatch_reason' => 'not_found', 'email_sent' => false, 'order' => null];
    }

    if ((string)($ord['payment_method'] ?? '') !== 'PayMongo') {
        $pdo->rollBack();
        lt_log_warning('PayMongo confirmation rejected: order payment_method is not PayMongo.', ['tracking_id' => $trackingId]);
        return ['confirmed' => false, 'already_confirmed' => false, 'was_rejected' => false, 'mismatch_reason' => 'wrong_method', 'email_sent' => false, 'order' => $ord];
    }

    $storedSid = trim((string)($ord['paymongo_session_id'] ?? ''));
    if ($sessionId !== null && $sessionId !== '' && $storedSid !== '' && !hash_equals($storedSid, $sessionId)) {
        $pdo->rollBack();
        lt_log_warning('PayMongo confirmation rejected: session ID mismatch.', ['tracking_id' => $trackingId]);
        return ['confirmed' => false, 'already_confirmed' => false, 'was_rejected' => false, 'mismatch_reason' => 'session_mismatch', 'email_sent' => false, 'order' => $ord];
    }

    $normCurrency = $currency !== null ? strtoupper(trim($currency)) : '';
    if ($normCurrency !== 'PHP') {
        $pdo->rollBack();
        lt_log_warning('PayMongo confirmation rejected: missing or unexpected currency.', ['tracking_id' => $trackingId, 'currency' => $currency]);
        return ['confirmed' => false, 'already_confirmed' => false, 'was_rejected' => false, 'mismatch_reason' => 'currency_mismatch', 'email_sent' => false, 'order' => $ord];
    }

    $expectedCentavos = (int)round(((float)$ord['total_amount']) * 100);
    if ($paidCentavos === null || $paidCentavos < $expectedCentavos) {
        $pdo->rollBack();
        lt_log_warning('PayMongo confirmation rejected: missing or insufficient paid amount.', [
            'tracking_id' => $trackingId,
            'paid'        => $paidCentavos,
            'expected'    => $expectedCentavos,
        ]);
        return ['confirmed' => false, 'already_confirmed' => false, 'was_rejected' => false, 'mismatch_reason' => 'amount_mismatch', 'email_sent' => false, 'order' => $ord];
    }

    $curStatus = (string)($ord['order_status'] ?? '');
    if ($curStatus === 'confirmed' || $curStatus === 'shipped' || $curStatus === 'delivered') {
        $pdo->commit();
        return ['confirmed' => true, 'already_confirmed' => true, 'was_rejected' => false, 'mismatch_reason' => '', 'email_sent' => false, 'order' => $ord];
    }

    if ($curStatus === 'rejected') {
        $pdo->rollBack();
        return ['confirmed' => false, 'already_confirmed' => false, 'was_rejected' => true, 'mismatch_reason' => 'order_rejected', 'email_sent' => false, 'order' => $ord];
    }

    $note = 'Payment verified automatically via PayMongo' . ($channelLabel !== '' ? ' (' . strtoupper($channelLabel) . ')' : '') . '.';
    $refToSave = $paymentId !== '' ? mb_substr($paymentId, 0, 40) : (string)($ord['gcash_reference'] ?? '');

    $upd = $pdo->prepare(
        'UPDATE orders
         SET order_status = "confirmed",
             status_note = :note,
             paymongo_payment_id = COALESCE(NULLIF(:pid, ""), paymongo_payment_id),
             gcash_reference = COALESCE(NULLIF(:ref, ""), gcash_reference)
         WHERE id = :id'
    );
    $upd->execute([
        ':note' => $note,
        ':pid'  => $paymentId,
        ':ref'  => $refToSave,
        ':id'   => (int)$ord['id'],
    ]);
    $pdo->commit();

    $ord['order_status']        = 'confirmed';
    $ord['paymongo_payment_id'] = $paymentId ?: $ord['paymongo_payment_id'];
    $ord['gcash_reference']     = $refToSave ?: $ord['gcash_reference'];

    log_audit_event($pdo, [
        'actor_id'    => null,
        'actor_name'  => 'PayMongo Gateway',
        'actor_email' => (string)($ord['customer_email'] ?? ''),
        'actor_role'  => 'System',
        'category'    => 'orders',
        'action'      => 'PayMongo Payment Confirmed',
        'target_type' => 'order',
        'target_id'   => $trackingId,
        'details'     => sprintf(
            'Order #%s automatically confirmed via PayMongo%s (Payment ID: %s).',
            $trackingId,
            $channelLabel !== '' ? ' (' . strtoupper($channelLabel) . ')' : '',
            $paymentId !== '' ? $paymentId : 'N/A'
        ),
    ]);

    $emailSent = false;
    $custEmail = trim((string)($ord['customer_email'] ?? ''));
    if ($custEmail !== '' && lt_mailer_is_configured()) {
        try {
            $decoded = json_decode((string)($ord['items_json'] ?? ''), true);
            $mailRes = lt_send_order_confirmation_email([
                'tracking_id'              => $trackingId,
                'customer_name'            => (string)($ord['customer_name'] ?? ''),
                'customer_email'           => $custEmail,
                'delivery_address'         => (string)($ord['delivery_address'] ?? ''),
                'payment_method'           => (string)($ord['payment_method'] ?? 'PayMongo'),
                'gcash_reference'          => $refToSave !== '' ? $refToSave : null,
                'order_status'             => 'confirmed',
                'items'                    => is_array($decoded['items'] ?? null) ? $decoded['items'] : [],
                'subtotal'                 => (float)($decoded['subtotal'] ?? $ord['total_amount']),
                'shipping'                 => (float)($decoded['shipping'] ?? 0),
                'voucher_code'             => $ord['voucher_code'] ?: null,
                'discount_amount'          => (float)($ord['discount_amount'] ?? 0),
                'shipping_voucher_code'    => $ord['shipping_voucher_code'] ?: null,
                'shipping_discount_amount' => (float)($ord['shipping_discount_amount'] ?? 0),
                'total_amount'             => (float)$ord['total_amount'],
            ]);
            $emailSent = !empty($mailRes['ok']);
        } catch (Throwable $mailEx) {
            lt_log_exception($mailEx, 'PayMongo order confirmation email failed');
        }
    }

    return ['confirmed' => true, 'already_confirmed' => false, 'was_rejected' => false, 'mismatch_reason' => '', 'email_sent' => $emailSent, 'order' => $ord];
}

