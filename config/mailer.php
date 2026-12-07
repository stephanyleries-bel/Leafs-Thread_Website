<?php
/**
 * Leafs & Thread — Brevo Transactional Email Helper
 * Sends branded HTML + plain-text emails via Brevo's HTTP API (v3)
 * using zero external Composer dependencies.
 */

declare(strict_types=1);

// Block direct browser access to mailer configuration
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    require_once dirname(__DIR__) . '/errors/error-page.php';
    lt_render_error_page(403, null, 'Direct access to mailer configuration files is restricted.');
}

require_once __DIR__ . '/db.php';

/**
 * Returns true when the required Brevo credentials are configured in .env.
 */
function lt_mailer_is_configured(): bool
{
    $apiKey      = trim(env('BREVO_API_KEY', ''));
    $senderEmail = trim(env('BREVO_SENDER_EMAIL', ''));
    return $apiKey !== '' && filter_var($senderEmail, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Escape HTML safely for email templates.
 */
function lt_mail_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Formats a PHP Peso amount for email display.
 */
function lt_mail_peso(float $amount): string
{
    return '₱' . number_format($amount, 2);
}

/**
 * Low-level sender that calls Brevo's /v3/smtp/email endpoint.
 *
 * @param array{
 *   to_email: string,
 *   to_name?: string,
 *   subject: string,
 *   html: string,
 *   text?: string,
 *   reply_to_email?: string,
 *   reply_to_name?: string,
 *   tags?: array<int, string>
 * } $options
 * @return array{ok: bool, message_id: ?string, error: ?string, http_code: int}
 */
function lt_send_brevo_email(array $options): array
{
    $apiKey      = trim(env('BREVO_API_KEY', ''));
    $senderEmail = trim(env('BREVO_SENDER_EMAIL', ''));
    $senderName  = trim(env('BREVO_SENDER_NAME', env('APP_NAME', 'Leafs & Thread')));

    if ($apiKey === '' || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
        lt_log_warning('Brevo email skipped: BREVO_API_KEY or BREVO_SENDER_EMAIL is not configured.');
        return [
            'ok'         => false,
            'message_id' => null,
            'error'      => 'Email service is not configured yet.',
            'http_code'  => 0,
        ];
    }

    $toEmail = trim((string)($options['to_email'] ?? ''));
    $toName  = trim((string)($options['to_name'] ?? ''));
    $subject = trim((string)($options['subject'] ?? ''));
    $html    = (string)($options['html'] ?? '');
    $text    = trim((string)($options['text'] ?? ''));

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL) || $subject === '' || $html === '') {
        return [
            'ok'         => false,
            'message_id' => null,
            'error'      => 'Invalid recipient, subject, or body.',
            'http_code'  => 0,
        ];
    }

    $recipient = ['email' => $toEmail];
    if ($toName !== '') {
        $recipient['name'] = mb_substr($toName, 0, 120);
    }

    $payload = [
        'sender'      => [
            'name'  => $senderName !== '' ? $senderName : 'Leafs & Thread',
            'email' => $senderEmail,
        ],
        'to'          => [$recipient],
        'subject'     => $subject,
        'htmlContent' => $html,
    ];

    if ($text !== '') {
        $payload['textContent'] = $text;
    }

    $replyEmail = trim((string)($options['reply_to_email'] ?? env('BREVO_REPLY_TO_EMAIL', '')));
    $replyName  = trim((string)($options['reply_to_name'] ?? $senderName));
    if ($replyEmail !== '' && filter_var($replyEmail, FILTER_VALIDATE_EMAIL)) {
        $payload['replyTo'] = [
            'email' => $replyEmail,
            'name'  => $replyName !== '' ? $replyName : 'Leafs & Thread',
        ];
    }

    if (!empty($options['tags']) && is_array($options['tags'])) {
        $payload['tags'] = array_values(array_map('strval', $options['tags']));
    }

    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($jsonBody === false) {
        return [
            'ok'         => false,
            'message_id' => null,
            'error'      => 'Failed to encode email payload.',
            'http_code'  => 0,
        ];
    }

    $endpoint     = 'https://api.brevo.com/v3/smtp/email';
    $httpCode     = 0;
    $responseBody = false;
    $transportErr = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        $curlOpts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'Content-Type: application/json',
                'api-key: ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_TIMEOUT        => 15,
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
                'header'        => "Accept: application/json\r\nContent-Type: application/json\r\napi-key: {$apiKey}\r\n",
                'content'       => $jsonBody,
                'timeout'       => 15,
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
            $transportErr = 'Unable to reach Brevo API.';
        }
    }

    if ($responseBody === false) {
        lt_log_error('Brevo transport error: ' . $transportErr, [
            'service' => 'brevo',
            'to'      => $toEmail,
            'subject' => $subject,
        ]);
        return [
            'ok'         => false,
            'message_id' => null,
            'error'      => $transportErr !== '' ? $transportErr : 'Transport error.',
            'http_code'  => $httpCode,
        ];
    }

    $decoded = json_decode((string)$responseBody, true);
    if ($httpCode >= 200 && $httpCode < 300) {
        $msgId = is_array($decoded) && isset($decoded['messageId']) ? (string)$decoded['messageId'] : null;
        lt_log_info('Brevo email sent', [
            'service'    => 'brevo',
            'to'         => $toEmail,
            'subject'    => $subject,
            'message_id' => $msgId,
        ]);
        return [
            'ok'         => true,
            'message_id' => $msgId,
            'error'      => null,
            'http_code'  => $httpCode,
        ];
    }

    $apiErr = is_array($decoded)
        ? (string)($decoded['message'] ?? $decoded['code'] ?? 'Unknown Brevo API error')
        : 'Unexpected Brevo API response';

    lt_log_error('Brevo API error: ' . $apiErr, [
        'service'   => 'brevo',
        'http_code' => $httpCode,
        'to'        => $toEmail,
        'subject'   => $subject,
    ]);

    return [
        'ok'         => false,
        'message_id' => null,
        'error'      => $apiErr,
        'http_code'  => $httpCode,
    ];
}

/**
 * Wraps email body content in the Leafs & Thread branded HTML layout.
 */
function lt_render_email_layout(
    string $preheader,
    string $eyebrow,
    string $heading,
    string $bodyHtml,
    ?string $ctaLabel = null,
    ?string $ctaUrl = null
): string {
    $appName = lt_mail_esc(env('APP_NAME', 'Leafs & Thread'));
    $year    = date('Y');

    $ctaBlock = '';
    if ($ctaLabel !== null && $ctaUrl !== null && $ctaLabel !== '' && $ctaUrl !== '') {
        $ctaBlock = sprintf(
            '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 8px 0;">
               <tr>
                 <td style="border-radius:6px;background-color:#4B5320;">
                   <a href="%s" target="_blank" style="display:inline-block;padding:12px 24px;font-family:\'Helvetica Neue\',Arial,sans-serif;font-size:14px;font-weight:600;color:#F4F1EA;text-decoration:none;border-radius:6px;">%s</a>
                 </td>
               </tr>
             </table>',
            lt_mail_esc($ctaUrl),
            lt_mail_esc($ctaLabel)
        );
    }

    return '<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1.0">
  <title>' . lt_mail_esc($heading) . '</title>
</head>
<body style="margin:0;padding:0;background-color:#F4F1EA;color:#1E1E1E;font-family:\'Helvetica Neue\',Arial,sans-serif;-webkit-font-smoothing:antialiased;">
  <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . lt_mail_esc($preheader) . '</div>
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#F4F1EA;padding:28px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;width:100%;background-color:#FFFFFF;border-radius:12px;overflow:hidden;border:1px solid #E2D6C1;">
          <!-- Header -->
          <tr>
            <td style="background-color:#4B5320;padding:24px 32px;text-align:left;">
              <div style="font-family:Georgia,\'Times New Roman\',serif;font-size:22px;font-weight:600;color:#F4F1EA;letter-spacing:0.3px;">' . $appName . '</div>
              <div style="font-size:11px;letter-spacing:1.6px;text-transform:uppercase;color:#EADEC9;margin-top:4px;">Woven by Nature, Made with Purpose</div>
            </td>
          </tr>
          <!-- Content -->
          <tr>
            <td style="padding:32px;">
              <div style="font-size:11px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:#B07D4F;margin-bottom:8px;">' . lt_mail_esc($eyebrow) . '</div>
              <h1 style="margin:0 0 18px 0;font-family:Georgia,\'Times New Roman\',serif;font-size:24px;line-height:1.3;color:#1E1E1E;font-weight:600;">' . lt_mail_esc($heading) . '</h1>
              <div style="font-size:14px;line-height:1.65;color:#2E2E2E;">' . $bodyHtml . '</div>
              ' . $ctaBlock . '
            </td>
          </tr>
          <!-- Footer -->
          <tr>
            <td style="background-color:#FAF7F1;padding:20px 32px;border-top:1px solid #EADEC9;font-size:12px;line-height:1.5;color:#666666;">
              <div><strong>' . $appName . '</strong> &middot; Sustainable Upcycled Apparel</div>
              <div style="margin-top:4px;">&copy; ' . $year . ' ' . $appName . '. This is an automated transactional message.</div>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>';
}

/**
 * 1) Sends an Order Confirmation email to the customer right after checkout.
 *
 * @param array{
 *   tracking_id: string,
 *   customer_name: string,
 *   customer_email: string,
 *   delivery_address: string,
 *   payment_method: string,
 *   gcash_reference?: ?string,
 *   order_status: string,
 *   items: array<int, array<string, mixed>>,
 *   subtotal: float,
 *   shipping: float,
 *   voucher_code?: ?string,
 *   discount_amount?: float,
 *   shipping_voucher_code?: ?string,
 *   shipping_discount_amount?: float,
 *   total_amount: float
 * } $order
 */
function lt_send_order_confirmation_email(array $order): array
{
    $toEmail = trim((string)($order['customer_email'] ?? ''));
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message_id' => null, 'error' => 'No valid customer email.', 'http_code' => 0];
    }

    $trackingId      = (string)($order['tracking_id'] ?? '');
    $customerName    = (string)($order['customer_name'] ?? 'Valued Customer');
    $deliveryAddress = (string)($order['delivery_address'] ?? '');
    $paymentMethod   = (string)($order['payment_method'] ?? 'COD');
    $gcashRef        = trim((string)($order['gcash_reference'] ?? ''));
    $orderStatus     = (string)($order['order_status'] ?? 'confirmed');
    $items           = is_array($order['items'] ?? null) ? $order['items'] : [];
    $subtotal        = (float)($order['subtotal'] ?? 0);
    $shipping        = (float)($order['shipping'] ?? 0);
    $voucherCode     = trim((string)($order['voucher_code'] ?? ''));
    $discountAmount  = (float)($order['discount_amount'] ?? 0);
    $shipVouchCode   = trim((string)($order['shipping_voucher_code'] ?? ''));
    $shipDiscAmount  = (float)($order['shipping_discount_amount'] ?? 0);
    $totalAmount     = (float)($order['total_amount'] ?? 0);

    $statusBadgeText = $orderStatus === 'pending_verification'
        ? 'Pending Payment Verification'
        : 'Order Confirmed';
    $statusNoteHtml = $orderStatus === 'pending_verification'
        ? 'We received your online payment reference and receipt screenshot. Our team will verify it shortly, and you will receive another email once confirmed.'
        : ($paymentMethod === 'PayMongo'
            ? 'Your PayMongo online payment has been verified automatically! Your order is confirmed and being prepared for dispatch.'
            : 'Your Cash on Delivery order is confirmed and being prepared for dispatch.');

    $itemRowsHtml = '';
    $itemLinesTxt = [];
    foreach ($items as $it) {
        $name  = (string)($it['name'] ?? 'Item');
        $size  = (string)($it['size'] ?? '');
        $qty   = (int)($it['qty'] ?? 1);
        $price = (float)($it['price'] ?? 0);
        $line  = isset($it['line_total']) ? (float)$it['line_total'] : ($price * $qty);

        $itemRowsHtml .= sprintf(
            '<tr>
               <td style="padding:10px 8px;border-bottom:1px solid #EFE7D8;font-size:13px;color:#1E1E1E;">%s%s</td>
               <td style="padding:10px 8px;border-bottom:1px solid #EFE7D8;font-size:13px;color:#555555;text-align:center;">%d</td>
               <td style="padding:10px 8px;border-bottom:1px solid #EFE7D8;font-size:13px;color:#1E1E1E;text-align:right;white-space:nowrap;">%s</td>
             </tr>',
            lt_mail_esc($name),
            $size !== '' ? ' <span style="color:#666666;">(Size ' . lt_mail_esc($size) . ')</span>' : '',
            $qty,
            lt_mail_esc(lt_mail_peso($line))
        );
        $itemLinesTxt[] = sprintf('- %s%s x%d — %s', $name, $size !== '' ? " (Size {$size})" : '', $qty, lt_mail_peso($line));
    }

    $totalsHtml = '<tr><td colspan="2" style="padding:6px 8px;font-size:13px;color:#555555;text-align:right;">Subtotal</td><td style="padding:6px 8px;font-size:13px;text-align:right;white-space:nowrap;">' . lt_mail_esc(lt_mail_peso($subtotal)) . '</td></tr>';
    if ($discountAmount > 0) {
        $vLabel = $voucherCode !== '' ? 'Voucher (' . lt_mail_esc($voucherCode) . ')' : 'Discount';
        $totalsHtml .= '<tr><td colspan="2" style="padding:6px 8px;font-size:13px;color:#4B5320;text-align:right;">' . $vLabel . '</td><td style="padding:6px 8px;font-size:13px;color:#4B5320;text-align:right;white-space:nowrap;">-' . lt_mail_esc(lt_mail_peso($discountAmount)) . '</td></tr>';
    }
    $totalsHtml .= '<tr><td colspan="2" style="padding:6px 8px;font-size:13px;color:#555555;text-align:right;">Shipping</td><td style="padding:6px 8px;font-size:13px;text-align:right;white-space:nowrap;">' . ($shipping > 0 ? lt_mail_esc(lt_mail_peso($shipping)) : 'Free') . '</td></tr>';
    if ($shipDiscAmount > 0) {
        $svLabel = $shipVouchCode !== '' ? 'Shipping Voucher (' . lt_mail_esc($shipVouchCode) . ')' : 'Shipping Discount';
        $totalsHtml .= '<tr><td colspan="2" style="padding:6px 8px;font-size:13px;color:#4B5320;text-align:right;">' . $svLabel . '</td><td style="padding:6px 8px;font-size:13px;color:#4B5320;text-align:right;white-space:nowrap;">-' . lt_mail_esc(lt_mail_peso($shipDiscAmount)) . '</td></tr>';
    }
    $totalsHtml .= '<tr><td colspan="2" style="padding:10px 8px 4px;font-size:15px;font-weight:700;color:#1E1E1E;text-align:right;border-top:2px solid #EADEC9;">Total</td><td style="padding:10px 8px 4px;font-size:15px;font-weight:700;color:#4B5320;text-align:right;border-top:2px solid #EADEC9;white-space:nowrap;">' . lt_mail_esc(lt_mail_peso($totalAmount)) . '</td></tr>';

    $isOnlinePay = ($paymentMethod === 'GCash' || $paymentMethod === 'Online Payment' || $paymentMethod === 'PayMongo');
    if ($paymentMethod === 'PayMongo') {
        $paymentDisplay = 'PayMongo (Instant Online Payment)' . ($gcashRef !== '' ? ' (Ref: ' . $gcashRef . ')' : '');
    } elseif ($isOnlinePay) {
        $paymentDisplay = ($paymentMethod === 'GCash' ? 'GCash' : 'Online Payment (InstaPay / QR Ph)') . ($gcashRef !== '' ? ' (Ref: ' . $gcashRef . ')' : '');
    } else {
        $paymentDisplay = 'Cash on Delivery (COD)';
    }

    $bodyHtml = '<p style="margin:0 0 14px 0;">Hi ' . lt_mail_esc($customerName) . ',</p>'
        . '<p style="margin:0 0 18px 0;">Thank you for supporting sustainable fashion with Leafs &amp; Thread! ' . lt_mail_esc($statusNoteHtml) . '</p>'
        . '<div style="background-color:#FAF7F1;border:1px solid #EADEC9;border-radius:8px;padding:16px 18px;margin-bottom:20px;">'
        . '  <div style="font-size:11px;text-transform:uppercase;letter-spacing:1.2px;color:#7A6A53;margin-bottom:4px;">Tracking ID</div>'
        . '  <div style="font-family:\'Courier New\',monospace;font-size:20px;font-weight:700;color:#4B5320;letter-spacing:1px;">' . lt_mail_esc($trackingId) . '</div>'
        . '  <div style="margin-top:8px;font-size:12px;color:#555555;"><strong>Status:</strong> ' . lt_mail_esc($statusBadgeText) . '</div>'
        . '  <div style="margin-top:4px;font-size:12px;color:#555555;"><strong>Payment:</strong> ' . lt_mail_esc($paymentDisplay) . '</div>'
        . '  <div style="margin-top:4px;font-size:12px;color:#555555;"><strong>Deliver to:</strong> ' . lt_mail_esc($deliveryAddress) . '</div>'
        . '</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-collapse:collapse;margin-bottom:8px;">'
        . '  <thead>'
        . '    <tr style="background-color:#EADEC9;">'
        . '      <th style="padding:8px;text-align:left;font-size:12px;color:#1E1E1E;">Item</th>'
        . '      <th style="padding:8px;text-align:center;font-size:12px;color:#1E1E1E;">Qty</th>'
        . '      <th style="padding:8px;text-align:right;font-size:12px;color:#1E1E1E;">Amount</th>'
        . '    </tr>'
        . '  </thead>'
        . '  <tbody>' . $itemRowsHtml . $totalsHtml . '</tbody>'
        . '</table>';

    $appUrl   = rtrim(env('APP_URL', ''), '/');
    $trackUrl = $appUrl !== '' ? $appUrl . '/pages/shop.html?track=' . rawurlencode($trackingId) : null;

    $html = lt_render_email_layout(
        'Your Leafs & Thread order #' . $trackingId . ' has been received.',
        'Order Confirmation',
        'Thank you for your order!',
        $bodyHtml,
        $trackUrl !== null ? 'Track Your Order' : null,
        $trackUrl
    );

    $text = "Hi {$customerName},\n\n"
        . "Thank you for your order with Leafs & Thread!\n"
        . "Tracking ID: {$trackingId}\n"
        . "Status: {$statusBadgeText}\n"
        . "Payment: {$paymentDisplay}\n"
        . "Delivery Address: {$deliveryAddress}\n\n"
        . "Items:\n" . implode("\n", $itemLinesTxt) . "\n\n"
        . "Total: " . lt_mail_peso($totalAmount) . "\n"
        . ($trackUrl !== null ? "\nTrack your order at: {$trackUrl}\n" : '');

    return lt_send_brevo_email([
        'to_email' => $toEmail,
        'to_name'  => $customerName,
        'subject'  => 'Order Confirmation #' . $trackingId . ' — Leafs & Thread',
        'html'     => $html,
        'text'     => $text,
        'tags'     => ['order-confirmation'],
    ]);
}

/**
 * 2) Sends an Order Status Update email to the customer when updated in Admin Dashboard.
 *
 * @param array{
 *   tracking_id: string,
 *   customer_name?: string,
 *   customer_email?: ?string,
 *   total_amount?: float|string,
 *   payment_method?: string
 * } $order
 */
function lt_send_order_status_email(array $order, string $newStatus, string $note = ''): array
{
    $toEmail = trim((string)($order['customer_email'] ?? ''));
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message_id' => null, 'error' => 'No valid customer email.', 'http_code' => 0];
    }

    $trackingId    = (string)($order['tracking_id'] ?? '');
    $customerName  = trim((string)($order['customer_name'] ?? '')) ?: 'Valued Customer';
    $totalAmount   = (float)($order['total_amount'] ?? 0);
    $paymentMethod = (string)($order['payment_method'] ?? '');

    $statusMap = [
        'confirmed' => [
            'label'   => 'Confirmed',
            'badgeBg' => '#E8F2E4',
            'badgeFg' => '#2F5E24',
            'heading' => 'Your order has been confirmed!',
            'message' => 'Great news! Your payment has been verified and your order is now confirmed and being prepared for shipping.',
            'subject' => 'Order #' . $trackingId . ' Confirmed — Leafs & Thread',
        ],
        'shipped' => [
            'label'   => 'Shipped',
            'badgeBg' => '#E6F0FA',
            'badgeFg' => '#1E4E79',
            'heading' => 'Your order is on the way!',
            'message' => 'Your Leafs & Thread pieces have been packed with care and handed over for delivery.',
            'subject' => 'Order #' . $trackingId . ' Has Shipped — Leafs & Thread',
        ],
        'delivered' => [
            'label'   => 'Delivered',
            'badgeBg' => '#E8F2E4',
            'badgeFg' => '#2F5E24',
            'heading' => 'Your order has been delivered!',
            'message' => 'Your order has been marked as delivered. We hope you love wearing your sustainable katsa apparel!',
            'subject' => 'Order #' . $trackingId . ' Delivered — Leafs & Thread',
        ],
        'rejected' => [
            'label'   => 'Cancelled / Declined',
            'badgeBg' => '#FBE9E7',
            'badgeFg' => '#9E2A2B',
            'heading' => 'Update regarding your order',
            'message' => 'Unfortunately, we could not proceed with your order at this time. Please see the note below for details.',
            'subject' => 'Order #' . $trackingId . ' Update — Leafs & Thread',
        ],
    ];

    $meta = $statusMap[$newStatus] ?? [
        'label'   => ucfirst($newStatus),
        'badgeBg' => '#EADEC9',
        'badgeFg' => '#4B5320',
        'heading' => 'Your order status has been updated',
        'message' => 'There is a new update on your Leafs & Thread order.',
        'subject' => 'Order #' . $trackingId . ' Status Update — Leafs & Thread',
    ];

    $noteBlock = '';
    if (trim($note) !== '') {
        $noteBlock = '<div style="margin-top:14px;padding:12px 14px;background-color:#FFFFFF;border-left:3px solid #D4A373;font-size:13px;color:#333333;">'
            . '<strong>Note from Leafs &amp; Thread:</strong><br>' . nl2br(lt_mail_esc(trim($note)))
            . '</div>';
    }

    $supportBlockHtml = '';
    $supportBlockTxt  = '';
    if ($newStatus === 'rejected') {
        $rawSupportEmail = trim(env('SUPPORT_EMAIL', env('BREVO_REPLY_TO_EMAIL', 'leaf.and.thread2026@gmail.com')));
        $supportEmail    = filter_var($rawSupportEmail, FILTER_VALIDATE_EMAIL) ? $rawSupportEmail : 'leaf.and.thread2026@gmail.com';
        $supportEmailEsc = lt_mail_esc($supportEmail);

        $supportBlockHtml = '<div style="margin-top:18px;padding:16px 18px;background-color:#FFFFFF;border:1px solid #EADEC9;border-radius:8px;font-size:13px;line-height:1.6;color:#333333;">'
            . '  <div style="font-weight:700;color:#4B5320;margin-bottom:6px;">Need help with your payment or order?</div>'
            . '  <p style="margin:0 0 10px 0;">If you believe this was a mistake or would like to re-verify your GCash payment, please message our team with your Tracking ID (<strong>' . lt_mail_esc($trackingId) . '</strong>) and payment screenshot:</p>'
            . '  <div style="margin:4px 0;"><strong>Email:</strong> <a href="mailto:' . $supportEmailEsc . '" style="color:#4B5320;text-decoration:underline;">' . $supportEmailEsc . '</a></div>'
            . '  <div style="margin:4px 0;"><strong>Facebook:</strong> <a href="https://www.facebook.com/profile.php?id=61590697335048" target="_blank" style="color:#4B5320;text-decoration:underline;">Leafs &amp; Thread Official</a></div>'
            . '  <div style="margin:4px 0;"><strong>Instagram:</strong> <a href="https://www.instagram.com/leaf.and.thread/" target="_blank" style="color:#4B5320;text-decoration:underline;">@leaf.and.thread</a></div>'
            . '</div>';

        $supportBlockTxt = "\nNeed help with your payment or order?\n"
            . "Reach out with your Tracking ID ({$trackingId}) and payment screenshot:\n"
            . "- Email: {$supportEmail}\n"
            . "- Facebook: https://www.facebook.com/profile.php?id=61590697335048\n"
            . "- Instagram: https://www.instagram.com/leaf.and.thread/\n";
    }

    $reviewBlockHtml = '';
    $reviewBlockTxt  = '';
    if ($newStatus === 'delivered') {
        $reviewBlockHtml = '<div style="margin-top:18px;padding:16px 18px;background-color:#FFFFFF;border:1px solid #EADEC9;border-left:3px solid #4B5320;border-radius:8px;font-size:13px;line-height:1.6;color:#333333;">'
            . '  <div style="font-size:16px;letter-spacing:2px;color:#D4A373;margin-bottom:6px;">&#9733;&#9733;&#9733;&#9733;&#9733;</div>'
            . '  <div style="font-weight:700;color:#4B5320;margin-bottom:4px;">How did we do? Rate your items</div>'
            . '  <p style="margin:0;">Now that your order has arrived, we would love to hear your thoughts on the fit, fabric, and quality. Tap the button below to open your order and leave a quick review.</p>'
            . '</div>';

        $reviewBlockTxt = "\nHow did we do? Rate your items:\n"
            . "Now that your order has arrived, we would love to hear your thoughts on the fit, fabric, and quality.\n";
    }

    $bodyHtml = '<p style="margin:0 0 14px 0;">Hi ' . lt_mail_esc($customerName) . ',</p>'
        . '<p style="margin:0 0 18px 0;">' . lt_mail_esc($meta['message']) . '</p>'
        . '<div style="background-color:#FAF7F1;border:1px solid #EADEC9;border-radius:8px;padding:16px 18px;">'
        . '  <div style="font-size:12px;color:#666666;margin-bottom:6px;">Tracking ID: <strong style="font-family:\'Courier New\',monospace;color:#1E1E1E;">' . lt_mail_esc($trackingId) . '</strong></div>'
        . '  <div style="margin:8px 0;">'
        . '    <span style="display:inline-block;padding:5px 12px;border-radius:999px;background-color:' . $meta['badgeBg'] . ';color:' . $meta['badgeFg'] . ';font-size:12px;font-weight:700;letter-spacing:0.4px;">' . lt_mail_esc($meta['label']) . '</span>'
        . '  </div>'
        . ($totalAmount > 0 ? '<div style="font-size:12px;color:#666666;margin-top:6px;">Order Total: <strong>' . lt_mail_esc(lt_mail_peso($totalAmount)) . '</strong>' . ($paymentMethod !== '' ? ' &middot; ' . lt_mail_esc($paymentMethod) : '') . '</div>' : '')
        . $noteBlock
        . '</div>'
        . $reviewBlockHtml
        . $supportBlockHtml;

    $appUrl = rtrim(env('APP_URL', ''), '/');
    $ctaUrl = null;
    $ctaLabel = null;
    if ($appUrl !== '') {
        if ($newStatus === 'rejected') {
            $ctaUrl   = $appUrl . '/pages/shop.html#contact';
            $ctaLabel = 'Visit Leafs & Thread';
        } elseif ($newStatus === 'delivered') {
            $ctaUrl   = $appUrl . '/pages/shop.html?track=' . rawurlencode($trackingId) . '&rate=1';
            $ctaLabel = 'Rate Your Products';
        } else {
            $ctaUrl   = $appUrl . '/pages/shop.html?track=' . rawurlencode($trackingId);
            $ctaLabel = 'View Order Tracker';
        }
    }

    $html = lt_render_email_layout(
        'Order #' . $trackingId . ' is now ' . $meta['label'] . '.',
        'Order Status Update',
        $meta['heading'],
        $bodyHtml,
        $ctaLabel,
        $ctaUrl
    );

    $ctaTextPrefix = $newStatus === 'rejected'
        ? 'Visit Leafs & Thread: '
        : ($newStatus === 'delivered' ? 'Rate your products at: ' : 'Track your order at: ');

    $text = "Hi {$customerName},\n\n"
        . $meta['message'] . "\n\n"
        . "Tracking ID: {$trackingId}\n"
        . "New Status: {$meta['label']}\n"
        . (trim($note) !== '' ? "Note: " . trim($note) . "\n" : '')
        . $reviewBlockTxt
        . $supportBlockTxt
        . ($ctaUrl !== null ? "\n" . $ctaTextPrefix . "{$ctaUrl}\n" : '');

    return lt_send_brevo_email([
        'to_email' => $toEmail,
        'to_name'  => $customerName,
        'subject'  => $meta['subject'],
        'html'     => $html,
        'text'     => $text,
        'tags'     => ['order-status', 'status-' . $newStatus],
    ]);
}

/**
 * 3) Sends a 6-digit OTP verification email for Manager Password Reset.
 */
function lt_send_manager_reset_otp_email(string $toEmail, string $managerName, string $otpCode, int $ttlMinutes = 15): array
{
    $name = trim($managerName) !== '' ? trim($managerName) : 'Manager';

    $bodyHtml = '<p style="margin:0 0 14px 0;">Hi ' . lt_mail_esc($name) . ',</p>'
        . '<p style="margin:0 0 18px 0;">We received a request to reset the password for your Leafs &amp; Thread Manager Portal account. Enter the one-time verification code below to set a new password:</p>'
        . '<div style="background-color:#FAF7F1;border:1px solid #EADEC9;border-radius:10px;padding:20px;text-align:center;margin:18px 0;">'
        . '  <div style="font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#7A6A53;margin-bottom:8px;">Verification Code (OTP)</div>'
        . '  <div style="font-family:\'Courier New\',monospace;font-size:32px;font-weight:700;letter-spacing:8px;color:#4B5320;">' . lt_mail_esc($otpCode) . '</div>'
        . '  <div style="font-size:12px;color:#666666;margin-top:10px;">This code expires in <strong>' . $ttlMinutes . ' minutes</strong>.</div>'
        . '</div>'
        . '<p style="margin:14px 0 0 0;font-size:13px;color:#666666;">If you did not request a password reset, you can safely ignore this email — your password will remain unchanged.</p>';

    $html = lt_render_email_layout(
        'Your Leafs & Thread password reset code is ' . $otpCode . '.',
        'Manager Portal Security',
        'Password Reset Verification Code',
        $bodyHtml
    );

    $text = "Hi {$name},\n\n"
        . "Your Leafs & Thread Manager Portal password reset code is: {$otpCode}\n"
        . "This code expires in {$ttlMinutes} minutes.\n\n"
        . "If you did not request this reset, you can safely ignore this email.\n";

    return lt_send_brevo_email([
        'to_email' => $toEmail,
        'to_name'  => $name,
        'subject'  => 'Manager Password Reset Code — Leafs & Thread',
        'html'     => $html,
        'text'     => $text,
        'tags'     => ['manager-password-reset'],
    ]);
}

/**
 * 4) Sends a 6-digit OTP verification email to confirm an applicant's email
 *    before their Manager Application is submitted for Main Manager approval.
 */
function lt_send_manager_signup_otp_email(string $toEmail, string $applicantName, string $otpCode, int $ttlMinutes = 15): array
{
    $name = trim($applicantName) !== '' ? trim($applicantName) : 'Applicant';

    $bodyHtml = '<p style="margin:0 0 14px 0;">Hi ' . lt_mail_esc($name) . ',</p>'
        . '<p style="margin:0 0 18px 0;">Thank you for applying for a Leafs &amp; Thread Manager account. Before your application is sent to the Main Manager for approval, please verify that this email address belongs to you by entering the 6-digit code below:</p>'
        . '<div style="background-color:#FAF7F1;border:1px solid #EADEC9;border-radius:10px;padding:20px;text-align:center;margin:18px 0;">'
        . '  <div style="font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#7A6A53;margin-bottom:8px;">Email Verification Code (OTP)</div>'
        . '  <div style="font-family:\'Courier New\',monospace;font-size:32px;font-weight:700;letter-spacing:8px;color:#4B5320;">' . lt_mail_esc($otpCode) . '</div>'
        . '  <div style="font-size:12px;color:#666666;margin-top:10px;">This code expires in <strong>' . $ttlMinutes . ' minutes</strong>.</div>'
        . '</div>'
        . '<p style="margin:14px 0 0 0;font-size:13px;color:#666666;">If you did not submit a manager application on Leafs &amp; Thread, you can safely ignore this email — no account will be created.</p>';

    $html = lt_render_email_layout(
        'Your Leafs & Thread email verification code is ' . $otpCode . '.',
        'Manager Application Verification',
        'Verify Your Email Address',
        $bodyHtml
    );

    $text = "Hi {$name},\n\n"
        . "Thank you for applying for a Leafs & Thread Manager account.\n"
        . "Your 6-digit email verification code is: {$otpCode}\n"
        . "This code expires in {$ttlMinutes} minutes.\n\n"
        . "Once verified, your application will be submitted for Main Manager approval.\n"
        . "If you did not apply, you can safely ignore this email.\n";

    return lt_send_brevo_email([
        'to_email' => $toEmail,
        'to_name'  => $name,
        'subject'  => 'Verify Your Manager Application Email — Leafs & Thread',
        'html'     => $html,
        'text'     => $text,
        'tags'     => ['manager-signup-verify'],
    ]);
}

