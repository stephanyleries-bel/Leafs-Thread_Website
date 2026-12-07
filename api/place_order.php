<?php
/**
 * Leafs & Thread — Place Order Endpoint
 * Accepts: POST application/json
 * Returns: { "success": true, "tracking_id": "LT-XXXXX", ... }
 *      or: { "success": false, "message": "...", "errors": { field: msg } }
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/mailer.php';
require_once dirname(__DIR__) . '/config/paymongo.php';

/* ---------- Helpers ---------- */
function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function clean_text($value, int $maxLength): string
{
    $value = is_string($value) ? trim($value) : '';
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    return mb_substr($value, 0, $maxLength);
}

/* ---------- Method check ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['success' => false, 'message' => 'Method not allowed. Use POST.']);
}

/* ---------- Parse JSON or multipart/form-data body ---------- */
$contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
$isMultipart = str_contains($contentType, 'multipart/form-data');

if ($isMultipart) {
    $data = $_POST;
} else {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && strlen($raw) > 65536) {
        respond(413, ['success' => false, 'message' => 'Request payload is too large.']);
    }
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        respond(400, ['success' => false, 'message' => 'Invalid JSON request body.']);
    }
}

/* ---------- Server-side product catalogue (source of truth for prices & stock) ---------- */
$CATALOGUE = [
    'lt-001' => [
        'name'     => 'Katsa Upcycled Button-Down Shirt',
        'price'    => 750.0,
        'variants' => [
            'S'  => ['price' => 750.0, 'stock' => 10],
            'M'  => ['price' => 750.0, 'stock' => 12],
            'L'  => ['price' => 750.0, 'stock' => 8],
            'XL' => ['price' => 750.0, 'stock' => 6],
        ],
    ],
    'lt-002' => [
        'name'     => 'Katsa Wide-Leg Statement Pants',
        'price'    => 850.0,
        'variants' => [
            'S'  => ['price' => 850.0, 'stock' => 10],
            'M'  => ['price' => 850.0, 'stock' => 12],
            'L'  => ['price' => 850.0, 'stock' => 8],
            'XL' => ['price' => 850.0, 'stock' => 6],
        ],
    ],
    'lt-003' => [
        'name'     => 'Katsa Signature Complete Set',
        'price'    => 1500.0,
        'variants' => [
            'S'  => ['price' => 1500.0, 'stock' => 8],
            'M'  => ['price' => 1500.0, 'stock' => 10],
            'L'  => ['price' => 1500.0, 'stock' => 6],
            'XL' => ['price' => 1500.0, 'stock' => 5],
        ],
    ],
];

$pdo = get_db();

$rl = check_rate_limit($pdo, 'place_order', 10, 900);
if (!$rl['allowed']) {
    header('Retry-After: ' . $rl['retry_after']);
    respond(429, [
        'success' => false,
        'message' => 'Too many order attempts from your connection. Please wait a few minutes and try again.',
    ]);
}

try {
    ensure_portal_tables($pdo);
    expire_stale_pending_orders($pdo);
    $prodRows = $pdo->query('SELECT sku, name, price, variants_json FROM products')->fetchAll();
    if (!empty($prodRows)) {
        $CATALOGUE = [];
        foreach ($prodRows as $row) {
            $basePrice = (float)$row['price'];
            $CATALOGUE[(string)$row['sku']] = [
                'name'     => (string)$row['name'],
                'price'    => $basePrice,
                'variants' => normalize_product_variants($row['variants_json'] ?? null, $basePrice),
            ];
        }
    }
} catch (Throwable $e) {
    lt_log_warning('Product catalogue fallback used: ' . $e->getMessage(), [], $e);
}
$VALID_SIZES       = ['S', 'M', 'L', 'XL'];
$shipSettings      = get_shipping_settings($pdo);
$SHIPPING_FEE_PH   = (float)$shipSettings['shipping_fee_ph'];
$SHIPPING_FEE_INTL = (float)$shipSettings['shipping_fee_intl'];
$FREE_SHIPPING_MIN = (float)$shipSettings['free_shipping_min'];

/* ---------- Extract fields ---------- */
$customerName        = clean_text($data['customer_name'] ?? '', 150);
$customerEmail       = strtolower(clean_text($data['customer_email'] ?? '', 190));
$mobileNumber        = clean_text($data['mobile_number'] ?? '', 20);
$deliveryCountry     = clean_text($data['delivery_country'] ?? '', 80);
$deliveryAddress     = clean_text($data['delivery_address'] ?? '', 1000);
$orderNotes      = clean_text($data['order_notes'] ?? '', 1000);
$paymentMethod       = clean_text($data['payment_method'] ?? '', 20);
$gcashReference      = strtoupper(preg_replace('/\s+/', '', clean_text($data['gcash_reference'] ?? '', 30)) ?? '');
$voucherCode         = strtoupper(clean_text($data['voucher_code'] ?? '', 40));
$shippingVoucherCode = strtoupper(clean_text($data['shipping_voucher_code'] ?? '', 40));
$idempotencyKeyRaw   = clean_text($data['idempotency_key'] ?? '', 64);
$idempotencyKey      = ($idempotencyKeyRaw !== '' && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $idempotencyKeyRaw))
    ? $idempotencyKeyRaw
    : null;
$items               = $data['items_json'] ?? null;
$clientTotal         = $data['total_amount'] ?? null;

// Idempotency check: if this checkout attempt already succeeded, return the existing order
if ($idempotencyKey !== null) {
    try {
        $idemStmt = $pdo->prepare(
            'SELECT tracking_id, payment_method, paymongo_session_id, order_status, items_json, total_amount,
                    voucher_code, discount_amount, shipping_voucher_code, shipping_discount_amount, created_at
             FROM orders
             WHERE idempotency_key = :ikey
             LIMIT 1'
        );
        $idemStmt->execute([':ikey' => $idempotencyKey]);
        $existingOrder = $idemStmt->fetch();
        if ($existingOrder) {
            if (($existingOrder['payment_method'] ?? '') === 'PayMongo' && ($existingOrder['order_status'] ?? '') === 'pending_payment') {
                $existingSid = trim((string)($existingOrder['paymongo_session_id'] ?? ''));
                $replayCheckoutUrl = '';
                if ($existingSid !== '' && lt_paymongo_is_enabled()) {
                    $pmLookup = lt_paymongo_request('GET', 'checkout_sessions/' . rawurlencode($existingSid));
                    if ($pmLookup['ok'] && is_array($pmLookup['data'])) {
                        $replayCheckoutUrl = (string)($pmLookup['data']['data']['attributes']['checkout_url'] ?? '');
                    }
                }
                if ($replayCheckoutUrl !== '') {
                    respond(200, [
                        'success'               => true,
                        'idempotent_replay'     => true,
                        'tracking_id'           => (string)$existingOrder['tracking_id'],
                        'order_status'          => 'pending_payment',
                        'payment_method'        => 'PayMongo',
                        'paymongo_checkout_url' => $replayCheckoutUrl,
                    ]);
                }
                respond(409, [
                    'success' => false,
                    'message' => 'Your PayMongo checkout is already being prepared. Please wait a moment or refresh and try again.',
                ]);
            }
            $exDecoded = json_decode((string)($existingOrder['items_json'] ?? ''), true);
            respond(200, [
                'success'                  => true,
                'idempotent_replay'        => true,
                'tracking_id'              => (string)$existingOrder['tracking_id'],
                'order_status'             => (string)$existingOrder['order_status'],
                'subtotal'                 => (float)($exDecoded['subtotal'] ?? $existingOrder['total_amount']),
                'shipping'                 => (float)($exDecoded['shipping'] ?? 0),
                'voucher_code'             => $existingOrder['voucher_code'] ?: null,
                'voucher_label'            => $exDecoded['voucher_label'] ?? null,
                'discount_amount'          => (float)($existingOrder['discount_amount'] ?? 0),
                'shipping_voucher_code'    => $existingOrder['shipping_voucher_code'] ?: null,
                'shipping_voucher_label'   => $exDecoded['shipping_voucher_label'] ?? null,
                'shipping_discount_amount' => (float)($existingOrder['shipping_discount_amount'] ?? 0),
                'total_amount'             => (float)$existingOrder['total_amount'],
                'email_sent'               => false,
                'created_at'               => date('c', strtotime((string)$existingOrder['created_at']) ?: time()),
            ]);
        }
    } catch (Throwable $e) {
        lt_log_warning('Idempotency lookup skipped: ' . $e->getMessage());
    }
}

// items_json may arrive as an array or as a JSON string
if (is_string($items)) {
    $items = json_decode($items, true);
}

/* ---------- Validate ---------- */
$errors = [];

if ($customerName === '' || mb_strlen($customerName) < 2) {
    $errors['customer_name'] = 'Full name is required.';
}

if ($customerEmail === '') {
    $errors['customer_email'] = 'Email address is required.';
} elseif (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
    $errors['customer_email'] = 'Please enter a valid email address.';
}

$isPhilippines = ($deliveryCountry !== '')
    ? (strcasecmp($deliveryCountry, 'Philippines') === 0)
    : (preg_match('/,\s*Philippines\s*$/i', $deliveryAddress) === 1 || stripos($deliveryAddress, 'Philippines') !== false);

$mobileDigits = preg_replace('/[\s\-()]/', '', $mobileNumber) ?? '';
if ($mobileDigits === '') {
    $errors['mobile_number'] = 'Mobile number is required.';
} elseif ($isPhilippines) {
    if (!preg_match('/^(09\d{9}|\+639\d{9})$/', $mobileDigits)) {
        $errors['mobile_number'] = 'Enter a valid PH mobile number (e.g. 09171234567).';
    }
} elseif (!preg_match('/^\+?\d{7,15}$/', $mobileDigits)) {
    $errors['mobile_number'] = 'Enter a valid international phone number (7–15 digits, e.g. +1 555 234 5678).';
}

$normalizedMobile = normalize_phone_number($mobileDigits, $isPhilippines);

if ($deliveryAddress === '' || mb_strlen($deliveryAddress) < 10) {
    $errors['delivery_address'] = 'Complete delivery address is required.';
}

if (!in_array($paymentMethod, ['COD', 'GCash', 'Online Payment', 'PayMongo'], true)) {
    $errors['payment_method'] = 'Payment method must be "COD", "Online Payment", or "PayMongo".';
}

$receiptUpload = null;
if ($paymentMethod === 'PayMongo') {
    if (!lt_paymongo_is_enabled()) {
        $errors['payment_method'] = 'PayMongo instant checkout is currently unavailable. Please choose Online Payment (QR) or Cash on Delivery.';
    }
    $gcashReference = '';
} elseif ($paymentMethod === 'GCash' || $paymentMethod === 'Online Payment') {
    if ($gcashReference === '') {
        $errors['gcash_reference'] = 'Payment reference number is required for online payments.';
    } elseif (!preg_match('/^[A-Za-z0-9-]{6,30}$/', $gcashReference)) {
        $errors['gcash_reference'] = 'Payment reference number must be 6 to 30 letters or numbers.';
    }

    // Require payment receipt screenshot alongside reference number
    $fileInfo = $_FILES['payment_receipt'] ?? null;
    if (!is_array($fileInfo) || (int)($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        $errors['payment_receipt'] = 'Please upload your payment receipt screenshot along with the reference number.';
    } elseif ((int)($fileInfo['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        $errors['payment_receipt'] = 'Could not upload receipt screenshot. Please try a JPG, PNG, or WebP image under 5 MB.';
    } elseif ((int)($fileInfo['size'] ?? 0) > 5 * 1024 * 1024) {
        $errors['payment_receipt'] = 'Receipt screenshot must be 5 MB or smaller.';
    } else {
        $tmpPath = (string)($fileInfo['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            $errors['payment_receipt'] = 'Invalid receipt upload. Please select the screenshot again.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime  = (string)$finfo->file($tmpPath);
            $allowedMimes = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
            ];
            $imgDims = @getimagesize($tmpPath);
            if (!isset($allowedMimes[$mime]) || !is_array($imgDims)) {
                $errors['payment_receipt'] = 'Receipt must be a valid JPG, PNG, or WebP image.';
            } else {
                $receiptUpload = [
                    'tmp_name' => $tmpPath,
                    'ext'      => $allowedMimes[$mime],
                ];
            }
        }
    }
} else {
    $gcashReference = '';
}

if ($clientTotal === null || $clientTotal === '' || !is_numeric($clientTotal) || (float)$clientTotal < 0) {
    $errors['total_amount'] = 'Total amount is required.';
}

/* ---------- Validate items, stock & recompute total on the server ---------- */
$cleanItems     = [];
$subtotal       = 0;
$requestedByKey = [];
$totalQtyCount  = 0;
$MAX_QTY_PER_LINE = 10;
$MAX_QTY_PER_ORDER = 25;

if (!is_array($items) || count($items) === 0) {
    $errors['items_json'] = 'Your cart is empty.';
} else {
    foreach ($items as $item) {
        $id   = is_array($item) ? (string)($item['id'] ?? '') : '';
        $size = is_array($item) ? (string)($item['size'] ?? '') : '';
        $qty  = is_array($item) ? (int)($item['qty'] ?? 0) : 0;

        if (!isset($CATALOGUE[$id]) || !in_array($size, $VALID_SIZES, true) || $qty < 1) {
            $errors['items_json'] = 'One or more cart items are invalid.';
            break;
        }
        if ($qty > $MAX_QTY_PER_LINE) {
            $errors['items_json'] = 'Maximum of ' . $MAX_QTY_PER_LINE . ' units per item/size is allowed per order. Contact us for bulk orders.';
            break;
        }
        $totalQtyCount += $qty;
        if ($totalQtyCount > $MAX_QTY_PER_ORDER) {
            $errors['items_json'] = 'Maximum of ' . $MAX_QTY_PER_ORDER . ' total items per order is allowed. Contact us for wholesale orders.';
            break;
        }

        $variant    = $CATALOGUE[$id]['variants'][$size] ?? ['price' => $CATALOGUE[$id]['price'], 'stock' => 0];
        $availStock = (int)$variant['stock'];
        $key        = $id . '|' . $size;
        $requestedByKey[$key] = ($requestedByKey[$key] ?? 0) + $qty;

        if ($requestedByKey[$key] > $availStock) {
            $errors['items_json'] = $availStock <= 0
                ? $CATALOGUE[$id]['name'] . ' (Size ' . $size . ') is currently out of stock.'
                : 'Only ' . $availStock . ' left in stock for ' . $CATALOGUE[$id]['name'] . ' (Size ' . $size . ').';
            break;
        }

        $price      = (float)$variant['price'];
        $lineTotal  = $price * $qty;
        $subtotal  += $lineTotal;

        $cleanItems[] = [
            'id'         => $id,
            'name'       => $CATALOGUE[$id]['name'],
            'size'       => $size,
            'qty'        => $qty,
            'unit_price' => $price,
            'line_total' => $lineTotal,
        ];
    }
}

$baseShipping  = $isPhilippines ? $SHIPPING_FEE_PH : $SHIPPING_FEE_INTL;
$shipping      = ($FREE_SHIPPING_MIN > 0 && $subtotal >= $FREE_SHIPPING_MIN) ? 0.0 : $baseShipping;
$discountAmount         = 0.0;
$appliedVoucher         = null;
$voucherLabel           = '';
$shippingDiscountAmount = 0.0;
$appliedShippingVoucher = null;
$shippingVoucherLabel   = '';

if ($voucherCode !== '' && !isset($errors['items_json'])) {
    $voucherEval = evaluate_voucher($pdo, $voucherCode, (float)$subtotal, (float)$shipping, $customerEmail, $normalizedMobile, null, 'item');
    if (!$voucherEval['valid']) {
        $errors['voucher_code'] = (string)$voucherEval['message'];
    } else {
        $appliedVoucher = $voucherEval['voucher'];
        $discountAmount = (float)$voucherEval['discount_amount'];
        $voucherLabel   = (string)$voucherEval['label'];
        $voucherCode    = (string)$appliedVoucher['code'];
    }
}

if ($shippingVoucherCode !== '' && !isset($errors['items_json'])) {
    $shipEval = evaluate_voucher($pdo, $shippingVoucherCode, (float)$subtotal, (float)$shipping, $customerEmail, $normalizedMobile, null, 'shipping');
    if (!$shipEval['valid']) {
        $errors['shipping_voucher_code'] = (string)$shipEval['message'];
    } else {
        $appliedShippingVoucher = $shipEval['voucher'];
        $shippingDiscountAmount = (float)$shipEval['discount_amount'];
        $shippingVoucherLabel   = (string)$shipEval['label'];
        $shippingVoucherCode    = (string)$appliedShippingVoucher['code'];
    }
}

$serverTotal = max(0.0, round($subtotal + $shipping - $discountAmount - $shippingDiscountAmount, 2));

if ($paymentMethod === 'PayMongo' && !isset($errors['payment_method']) && !isset($errors['items_json'])
    && (int)round($serverTotal * 100) < 2000) {
    $errors['payment_method'] = 'PayMongo requires a minimum total of ₱20.00. Please use Cash on Delivery or manual Online Payment for smaller totals.';
}

if (!isset($errors['total_amount']) && !isset($errors['items_json']) && !isset($errors['voucher_code']) && !isset($errors['shipping_voucher_code'])
    && abs((float)$clientTotal - $serverTotal) > 0.01) {
    $errors['total_amount'] = 'Order total does not match current prices. Please refresh and try again.';
}

if (!empty($errors)) {
    respond(422, [
        'success' => false,
        'message' => $errors['voucher_code']
            ?? $errors['shipping_voucher_code']
            ?? $errors['items_json']
            ?? $errors['payment_receipt']
            ?? $errors['gcash_reference']
            ?? $errors['payment_method']
            ?? 'Please correct the highlighted fields.',
        'errors'  => $errors,
    ]);
}

/* ---------- Insert order, redeem vouchers & deduct per-size stock atomically ---------- */
$itemsJson = json_encode([
    'items'                    => $cleanItems,
    'subtotal'                 => $subtotal,
    'shipping'                 => $shipping,
    'voucher_code'             => $appliedVoucher ? $voucherCode : null,
    'voucher_label'            => $appliedVoucher ? $voucherLabel : null,
    'discount_amount'          => $discountAmount,
    'shipping_voucher_code'    => $appliedShippingVoucher ? $shippingVoucherCode : null,
    'shipping_voucher_label'   => $appliedShippingVoucher ? $shippingVoucherLabel : null,
    'shipping_discount_amount' => $shippingDiscountAmount,
], JSON_UNESCAPED_UNICODE);

$initialStatus = match ($paymentMethod) {
    'COD'      => 'confirmed',
    'PayMongo' => 'pending_payment',
    default    => 'pending_verification',
};

// Save receipt screenshot securely outside public web paths (storage/receipts/)
$savedReceiptFile = null;
$savedReceiptPath = null;
if ($receiptUpload !== null) {
    $receiptDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'receipts';
    if (!is_dir($receiptDir) && !@mkdir($receiptDir, 0750, true) && !is_dir($receiptDir)) {
        respond(500, [
            'success' => false,
            'message' => 'Unable to prepare receipt storage right now. Please try again.',
        ]);
    }
    $savedReceiptFile = 'rcpt_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $receiptUpload['ext'];
    $savedReceiptPath = $receiptDir . DIRECTORY_SEPARATOR . $savedReceiptFile;
    if (!@move_uploaded_file($receiptUpload['tmp_name'], $savedReceiptPath)) {
        respond(500, [
            'success' => false,
            'message' => 'Could not save your receipt screenshot. Please try again.',
        ]);
    }
}

$cleanupReceipt = static function () use (&$savedReceiptPath): void {
    if ($savedReceiptPath !== null && is_file($savedReceiptPath)) {
        @unlink($savedReceiptPath);
    }
};

$sql = 'INSERT INTO orders
          (tracking_id, customer_name, customer_email, mobile_number, delivery_address, order_notes,
           items_json, total_amount, payment_method, gcash_reference, payment_receipt, order_status,
           voucher_code, discount_amount, shipping_voucher_code, shipping_discount_amount, idempotency_key)
        VALUES
          (:tracking_id, :customer_name, :customer_email, :mobile_number, :delivery_address, :order_notes,
           :items_json, :total_amount, :payment_method, :gcash_reference, :payment_receipt, :order_status,
           :voucher_code, :discount_amount, :shipping_voucher_code, :shipping_discount_amount, :idempotency_key)';

$stmt       = $pdo->prepare($sql);
$lockProd   = $pdo->prepare('SELECT id, name, price, variants_json FROM products WHERE sku = :sku FOR UPDATE');
$updateProd = $pdo->prepare('UPDATE products SET variants_json = :variants WHERE id = :id');
$lockVouch  = $pdo->prepare('SELECT * FROM vouchers WHERE code = :code FOR UPDATE');
$incVouch   = $pdo->prepare('UPDATE vouchers SET used_count = used_count + 1 WHERE id = :id');
$dupRefStmt = $pdo->prepare(
    'SELECT tracking_id FROM orders
     WHERE gcash_reference = :ref
       AND COALESCE(order_status, "") <> "rejected"
     LIMIT 1
     FOR UPDATE'
);

$trackingId  = '';
$maxAttempts = 10;

try {
    $pdo->beginTransaction();

    // Prevent reusing the same GCash / InstaPay payment reference across active/completed orders
    if ($gcashReference !== '') {
        $dupRefStmt->execute([':ref' => $gcashReference]);
        if ($dupRefStmt->fetch()) {
            $pdo->rollBack();
            $cleanupReceipt();
            respond(422, [
                'success' => false,
                'message' => 'This payment reference number has already been used on another order.',
                'errors'  => [
                    'gcash_reference' => 'This payment reference number has already been used. Please check your receipt or enter a unique reference number.',
                ],
            ]);
        }
    }

    // Lock and re-verify both vouchers atomically so one-time / limited vouchers cannot be double-redeemed
    $vouchersToRedeem = [];
    if ($appliedVoucher !== null) {
        $vouchersToRedeem[] = ['code' => $voucherCode, 'scope' => 'item', 'field' => 'voucher_code'];
    }
    if ($appliedShippingVoucher !== null) {
        $vouchersToRedeem[] = ['code' => $shippingVoucherCode, 'scope' => 'shipping', 'field' => 'shipping_voucher_code'];
    }
    usort($vouchersToRedeem, static fn($a, $b) => strcmp($a['code'], $b['code']));

    foreach ($vouchersToRedeem as $vr) {
        $lockVouch->execute([':code' => $vr['code']]);
        $lockedVoucher = $lockVouch->fetch();
        $reEval = evaluate_voucher(
            $pdo,
            $vr['code'],
            (float)$subtotal,
            (float)$shipping,
            $customerEmail,
            $normalizedMobile,
            is_array($lockedVoucher) ? $lockedVoucher : null,
            $vr['scope']
        );
        if (!$reEval['valid']) {
            $pdo->rollBack();
            $cleanupReceipt();
            respond(422, [
                'success' => false,
                'message' => (string)$reEval['message'],
                'errors'  => [$vr['field'] => (string)$reEval['message']],
            ]);
        }
        $incVouch->execute([':id' => (int)$lockedVoucher['id']]);
    }

    // Group deductions by SKU and sort keys to prevent InnoDB lock-order deadlocks
    $deductBySku = [];
    foreach ($cleanItems as $ci) {
        $sku = $ci['id'];
        $sz  = $ci['size'];
        $deductBySku[$sku][$sz] = ($deductBySku[$sku][$sz] ?? 0) + (int)$ci['qty'];
    }
    ksort($deductBySku);

    foreach ($deductBySku as $sku => $sizeQtyMap) {
        $lockProd->execute([':sku' => $sku]);
        $prodRow = $lockProd->fetch();
        if (!$prodRow) {
            $pdo->rollBack();
            $cleanupReceipt();
            respond(422, [
                'success' => false,
                'message' => 'One of the items in your cart is no longer available. Please refresh and try again.',
                'errors'  => ['items_json' => 'Item no longer available.'],
            ]);
        }
        $variants = normalize_product_variants($prodRow['variants_json'] ?? null, (float)$prodRow['price']);
        foreach ($sizeQtyMap as $sz => $q) {
            if (($variants[$sz]['stock'] ?? 0) < $q) {
                $pdo->rollBack();
                $cleanupReceipt();
                $left = (int)($variants[$sz]['stock'] ?? 0);
                respond(422, [
                    'success' => false,
                    'message' => $left <= 0
                        ? $prodRow['name'] . ' (Size ' . $sz . ') just went out of stock.'
                        : 'Only ' . $left . ' left in stock for ' . $prodRow['name'] . ' (Size ' . $sz . ').',
                    'errors'  => ['items_json' => 'Insufficient stock.'],
                ]);
            }
            $variants[$sz]['stock'] -= $q;
        }
        $updateProd->execute([
            ':variants' => json_encode($variants),
            ':id'       => (int)$prodRow['id'],
        ]);
    }

    $trackingAlphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $trackingAlphaMax = strlen($trackingAlphabet) - 1;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $randCode = '';
        for ($i = 0; $i < 8; $i++) {
            $randCode .= $trackingAlphabet[random_int(0, $trackingAlphaMax)];
        }
        $trackingId = 'LT-' . $randCode;

        try {
            $stmt->execute([
                ':tracking_id'              => $trackingId,
                ':customer_name'            => $customerName,
                ':customer_email'           => $customerEmail,
                ':mobile_number'            => $normalizedMobile,
                ':delivery_address'         => $deliveryAddress,
                ':order_notes'              => $orderNotes !== '' ? $orderNotes : null,
                ':items_json'               => $itemsJson,
                ':total_amount'             => number_format($serverTotal, 2, '.', ''),
                ':payment_method'           => $paymentMethod,
                ':gcash_reference'          => $gcashReference !== '' ? $gcashReference : null,
                ':payment_receipt'          => $savedReceiptFile,
                ':order_status'             => $initialStatus,
                ':voucher_code'             => $appliedVoucher ? $voucherCode : null,
                ':discount_amount'          => number_format($discountAmount, 2, '.', ''),
                ':shipping_voucher_code'    => $appliedShippingVoucher ? $shippingVoucherCode : null,
                ':shipping_discount_amount' => number_format($shippingDiscountAmount, 2, '.', ''),
                ':idempotency_key'          => $idempotencyKey,
            ]);
            break; // success
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                // If duplicate idempotency_key (concurrent double-submit), roll back and return the existing order
                if ($idempotencyKey !== null && stripos($e->getMessage(), 'uq_orders_idempotency') !== false) {
                    $pdo->rollBack();
                    $cleanupReceipt();
                    $replay = $pdo->prepare(
                        'SELECT tracking_id, order_status, payment_method, paymongo_session_id,
                                items_json, total_amount, voucher_code, discount_amount,
                                shipping_voucher_code, shipping_discount_amount, created_at
                         FROM orders WHERE idempotency_key = :ikey LIMIT 1'
                    );
                    $replay->execute([':ikey' => $idempotencyKey]);
                    $ex = $replay->fetch();
                    if ($ex) {
                        if (($ex['payment_method'] ?? '') === 'PayMongo' && ($ex['order_status'] ?? '') === 'pending_payment') {
                            $exSid = trim((string)($ex['paymongo_session_id'] ?? ''));
                            $replayCheckoutUrl = '';
                            if ($exSid !== '' && lt_paymongo_is_enabled()) {
                                $pmLookup = lt_paymongo_request('GET', 'checkout_sessions/' . rawurlencode($exSid));
                                if ($pmLookup['ok'] && is_array($pmLookup['data'])) {
                                    $replayCheckoutUrl = (string)($pmLookup['data']['data']['attributes']['checkout_url'] ?? '');
                                }
                            }
                            if ($replayCheckoutUrl !== '') {
                                respond(200, [
                                    'success'               => true,
                                    'idempotent_replay'     => true,
                                    'tracking_id'           => (string)$ex['tracking_id'],
                                    'order_status'          => 'pending_payment',
                                    'payment_method'        => 'PayMongo',
                                    'paymongo_checkout_url' => $replayCheckoutUrl,
                                ]);
                            }
                            respond(409, [
                                'success' => false,
                                'message' => 'Your PayMongo checkout is already being prepared. Please wait a moment or refresh and try again.',
                            ]);
                        }
                        $exDec = json_decode((string)($ex['items_json'] ?? ''), true);
                        respond(200, [
                            'success'                  => true,
                            'idempotent_replay'        => true,
                            'tracking_id'              => (string)$ex['tracking_id'],
                            'order_status'             => (string)$ex['order_status'],
                            'subtotal'                 => (float)($exDec['subtotal'] ?? $ex['total_amount']),
                            'shipping'                 => (float)($exDec['shipping'] ?? 0),
                            'voucher_code'             => $ex['voucher_code'] ?: null,
                            'voucher_label'            => $exDec['voucher_label'] ?? null,
                            'discount_amount'          => (float)($ex['discount_amount'] ?? 0),
                            'shipping_voucher_code'    => $ex['shipping_voucher_code'] ?: null,
                            'shipping_voucher_label'   => $exDec['shipping_voucher_label'] ?? null,
                            'shipping_discount_amount' => (float)($ex['shipping_discount_amount'] ?? 0),
                            'total_amount'             => (float)$ex['total_amount'],
                            'email_sent'               => false,
                            'created_at'               => date('c', strtotime((string)$ex['created_at']) ?: time()),
                        ]);
                    }
                }
                if ($attempt < $maxAttempts) {
                    continue;
                }
            }
            throw $e;
        }
    }

    $pdo->commit();

    log_audit_event($pdo, [
        'actor_id'    => null,
        'actor_name'  => $customerName,
        'actor_email' => $customerEmail,
        'actor_role'  => 'Customer',
        'category'    => 'orders',
        'action'      => 'Customer Placed Order',
        'target_type' => 'order',
        'target_id'   => $trackingId,
        'details'     => sprintf(
            'Order #%s placed via %s for ₱%s (%d item%s).',
            $trackingId,
            $paymentMethod,
            number_format($serverTotal, 2),
            count($cleanItems),
            count($cleanItems) === 1 ? '' : 's'
        ),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $cleanupReceipt();
    lt_log_exception($e, 'Order insert/stock update failed');
    respond(500, [
        'success' => false,
        'message' => 'We could not save your order right now. Please try again.',
    ]);
}

// If PayMongo was selected, create a hosted Checkout Session and return its redirect URL
if ($paymentMethod === 'PayMongo') {
    $pmRes = lt_paymongo_create_checkout_session([
        'tracking_id'    => $trackingId,
        'customer_name'  => $customerName,
        'customer_email' => $customerEmail,
        'mobile_number'  => $normalizedMobile,
        'total_amount'   => $serverTotal,
        'items'          => $cleanItems,
    ]);

    if (!$pmRes['ok']) {
        // Restore stock & voucher usage and remove the failed pending order so no inventory is held
        try {
            $pdo->beginTransaction();
            $lockOrd = $pdo->prepare('SELECT id, order_status FROM orders WHERE tracking_id = :tid FOR UPDATE');
            $lockOrd->execute([':tid' => $trackingId]);
            $lockedOrd = $lockOrd->fetch();

            if ($lockedOrd && (string)($lockedOrd['order_status'] ?? '') === 'pending_payment') {
                foreach ($deductBySku as $sku => $sizeQtyMap) {
                    $lockProd->execute([':sku' => $sku]);
                    $pRow = $lockProd->fetch();
                    if ($pRow) {
                        $vars = normalize_product_variants($pRow['variants_json'] ?? null, (float)$pRow['price']);
                        foreach ($sizeQtyMap as $sz => $q) {
                            $vars[$sz]['stock'] = (int)($vars[$sz]['stock'] ?? 0) + $q;
                        }
                        $updateProd->execute([':variants' => json_encode($vars), ':id' => (int)$pRow['id']]);
                    }
                }
                $restV = $pdo->prepare('UPDATE vouchers SET used_count = GREATEST(0, used_count - 1) WHERE code = :code');
                if ($appliedVoucher !== null) {
                    $restV->execute([':code' => $voucherCode]);
                }
                if ($appliedShippingVoucher !== null) {
                    $restV->execute([':code' => $shippingVoucherCode]);
                }
                $pdo->prepare('DELETE FROM orders WHERE id = :id AND order_status = "pending_payment"')
                    ->execute([':id' => (int)$lockedOrd['id']]);
            }
            $pdo->commit();
        } catch (Throwable $rbEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            lt_log_exception($rbEx, 'Failed to roll back PayMongo order after session error');
        }

        respond(502, [
            'success' => false,
            'message' => 'Could not start PayMongo checkout: ' . $pmRes['error'],
        ]);
    }

    $pdo->prepare('UPDATE orders SET paymongo_session_id = :sid WHERE tracking_id = :tid')
        ->execute([':sid' => $pmRes['session_id'], ':tid' => $trackingId]);

    respond(201, [
        'success'                  => true,
        'tracking_id'              => $trackingId,
        'order_status'             => 'pending_payment',
        'payment_method'           => 'PayMongo',
        'paymongo_checkout_url'    => $pmRes['checkout_url'],
        'subtotal'                 => $subtotal,
        'shipping'                 => $shipping,
        'voucher_code'             => $appliedVoucher ? $voucherCode : null,
        'voucher_label'            => $appliedVoucher ? $voucherLabel : null,
        'discount_amount'          => $discountAmount,
        'shipping_voucher_code'    => $appliedShippingVoucher ? $shippingVoucherCode : null,
        'shipping_voucher_label'   => $appliedShippingVoucher ? $shippingVoucherLabel : null,
        'shipping_discount_amount' => $shippingDiscountAmount,
        'total_amount'             => $serverTotal,
        'email_sent'               => false,
        'created_at'               => date('c'),
    ]);
}

$emailSent = false;
if ($customerEmail !== '' && lt_mailer_is_configured()) {
    try {
        $mailRes = lt_send_order_confirmation_email([
            'tracking_id'              => $trackingId,
            'customer_name'            => $customerName,
            'customer_email'           => $customerEmail,
            'delivery_address'         => $deliveryAddress,
            'payment_method'           => $paymentMethod,
            'gcash_reference'          => $gcashReference !== '' ? $gcashReference : null,
            'order_status'             => $initialStatus,
            'items'                    => $cleanItems,
            'subtotal'                 => $subtotal,
            'shipping'                 => $shipping,
            'voucher_code'             => $appliedVoucher ? $voucherCode : null,
            'discount_amount'          => $discountAmount,
            'shipping_voucher_code'    => $appliedShippingVoucher ? $shippingVoucherCode : null,
            'shipping_discount_amount' => $shippingDiscountAmount,
            'total_amount'             => $serverTotal,
        ]);
        $emailSent = !empty($mailRes['ok']);
    } catch (Throwable $mailEx) {
        lt_log_exception($mailEx, 'Order confirmation email failed');
    }
}

respond(201, [
    'success'                  => true,
    'tracking_id'              => $trackingId,
    'order_status'             => $initialStatus,
    'subtotal'                 => $subtotal,
    'shipping'                 => $shipping,
    'voucher_code'             => $appliedVoucher ? $voucherCode : null,
    'voucher_label'            => $appliedVoucher ? $voucherLabel : null,
    'discount_amount'          => $discountAmount,
    'shipping_voucher_code'    => $appliedShippingVoucher ? $shippingVoucherCode : null,
    'shipping_voucher_label'   => $appliedShippingVoucher ? $shippingVoucherLabel : null,
    'shipping_discount_amount' => $shippingDiscountAmount,
    'total_amount'             => $serverTotal,
    'email_sent'               => $emailSent,
    'created_at'               => date('c'),
]);

