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

/* ---------- Parse JSON body ---------- */
$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);

if (!is_array($data)) {
    respond(400, ['success' => false, 'message' => 'Invalid JSON request body.']);
}

/* ---------- Server-side product catalogue (source of truth for prices & stock) ---------- */
$CATALOGUE = [
    'lt-001' => [
        'name'     => 'Katsa Upcycled Button-Down Shirt',
        'price'    => 890.0,
        'variants' => [
            'S'  => ['price' => 890.0, 'stock' => 10],
            'M'  => ['price' => 890.0, 'stock' => 12],
            'L'  => ['price' => 940.0, 'stock' => 8],
            'XL' => ['price' => 990.0, 'stock' => 6],
        ],
    ],
    'lt-002' => [
        'name'     => 'Katsa Wide-Leg Statement Pants',
        'price'    => 1150.0,
        'variants' => [
            'S'  => ['price' => 1150.0, 'stock' => 10],
            'M'  => ['price' => 1150.0, 'stock' => 12],
            'L'  => ['price' => 1200.0, 'stock' => 8],
            'XL' => ['price' => 1250.0, 'stock' => 6],
        ],
    ],
];

$pdo = get_db();
try {
    ensure_portal_tables($pdo);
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
    error_log('[Leafs & Thread] Product catalogue fallback used: ' . $e->getMessage());
}
$VALID_SIZES       = ['S', 'M', 'L', 'XL'];
$SHIPPING_FEE      = 120;
$FREE_SHIPPING_MIN = 2500;

/* ---------- Extract fields ---------- */
$customerName    = clean_text($data['customer_name'] ?? '', 150);
$customerEmail   = strtolower(clean_text($data['customer_email'] ?? '', 190));
$mobileNumber    = clean_text($data['mobile_number'] ?? '', 20);
$deliveryAddress = clean_text($data['delivery_address'] ?? '', 1000);
$orderNotes      = clean_text($data['order_notes'] ?? '', 1000);
$paymentMethod   = clean_text($data['payment_method'] ?? '', 20);
$gcashReference  = preg_replace('/\s+/', '', clean_text($data['gcash_reference'] ?? '', 30)) ?? '';
$items           = $data['items_json'] ?? null;
$clientTotal     = $data['total_amount'] ?? null;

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

$mobileDigits = preg_replace('/[\s-]/', '', $mobileNumber) ?? '';
if ($mobileDigits === '') {
    $errors['mobile_number'] = 'Mobile number is required.';
} elseif (!preg_match('/^(09\d{9}|\+639\d{9})$/', $mobileDigits)) {
    $errors['mobile_number'] = 'Enter a valid PH mobile number (e.g. 09171234567).';
}

if ($deliveryAddress === '' || mb_strlen($deliveryAddress) < 10) {
    $errors['delivery_address'] = 'Complete delivery address is required.';
}

if (!in_array($paymentMethod, ['COD', 'GCash', 'Online Payment'], true)) {
    $errors['payment_method'] = 'Payment method must be "COD" or "Online Payment".';
}

if ($paymentMethod === 'GCash' || $paymentMethod === 'Online Payment') {
    if ($gcashReference === '') {
        $errors['gcash_reference'] = 'Payment reference number is required for online payments.';
    } elseif (!preg_match('/^[A-Za-z0-9-]{6,30}$/', $gcashReference)) {
        $errors['gcash_reference'] = 'Payment reference number must be 6 to 30 letters or numbers.';
    }
} else {
    $gcashReference = '';
}

if ($clientTotal === null || $clientTotal === '' || !is_numeric($clientTotal) || (float)$clientTotal <= 0) {
    $errors['total_amount'] = 'Total amount is required.';
}

/* ---------- Validate items, stock & recompute total on the server ---------- */
$cleanItems     = [];
$subtotal       = 0;
$requestedByKey = [];

if (!is_array($items) || count($items) === 0) {
    $errors['items_json'] = 'Your cart is empty.';
} else {
    foreach ($items as $item) {
        $id   = is_array($item) ? (string)($item['id'] ?? '') : '';
        $size = is_array($item) ? (string)($item['size'] ?? '') : '';
        $qty  = is_array($item) ? (int)($item['qty'] ?? 0) : 0;

        if (!isset($CATALOGUE[$id]) || !in_array($size, $VALID_SIZES, true) || $qty < 1 || $qty > 99) {
            $errors['items_json'] = 'One or more cart items are invalid.';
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

$shipping    = ($subtotal >= $FREE_SHIPPING_MIN) ? 0 : $SHIPPING_FEE;
$serverTotal = $subtotal + $shipping;

if (!isset($errors['total_amount']) && !isset($errors['items_json'])
    && abs((float)$clientTotal - $serverTotal) > 0.01) {
    $errors['total_amount'] = 'Order total does not match current prices. Please refresh and try again.';
}

if (!empty($errors)) {
    respond(422, [
        'success' => false,
        'message' => $errors['items_json'] ?? 'Please correct the highlighted fields.',
        'errors'  => $errors,
    ]);
}

/* ---------- Insert order & deduct per-size stock atomically ---------- */
$pdo = get_db();

$itemsJson = json_encode([
    'items'    => $cleanItems,
    'subtotal' => $subtotal,
    'shipping' => $shipping,
], JSON_UNESCAPED_UNICODE);

$initialStatus = ($paymentMethod === 'COD') ? 'confirmed' : 'pending_verification';

$sql = 'INSERT INTO orders
          (tracking_id, customer_name, customer_email, mobile_number, delivery_address, order_notes,
           items_json, total_amount, payment_method, gcash_reference, order_status)
        VALUES
          (:tracking_id, :customer_name, :customer_email, :mobile_number, :delivery_address, :order_notes,
           :items_json, :total_amount, :payment_method, :gcash_reference, :order_status)';

$stmt       = $pdo->prepare($sql);
$lockProd   = $pdo->prepare('SELECT id, name, price, variants_json FROM products WHERE sku = :sku FOR UPDATE');
$updateProd = $pdo->prepare('UPDATE products SET variants_json = :variants WHERE id = :id');

$trackingId  = '';
$maxAttempts = 10;

try {
    $pdo->beginTransaction();

    // Group deductions by SKU
    $deductBySku = [];
    foreach ($cleanItems as $ci) {
        $sku = $ci['id'];
        $sz  = $ci['size'];
        $deductBySku[$sku][$sz] = ($deductBySku[$sku][$sz] ?? 0) + (int)$ci['qty'];
    }

    foreach ($deductBySku as $sku => $sizeQtyMap) {
        $lockProd->execute([':sku' => $sku]);
        $prodRow = $lockProd->fetch();
        if (!$prodRow) {
            continue;
        }
        $variants = normalize_product_variants($prodRow['variants_json'] ?? null, (float)$prodRow['price']);
        foreach ($sizeQtyMap as $sz => $q) {
            if (($variants[$sz]['stock'] ?? 0) < $q) {
                $pdo->rollBack();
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

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $trackingId = 'LT-' . random_int(10000, 99999);

        try {
            $stmt->execute([
                ':tracking_id'      => $trackingId,
                ':customer_name'    => $customerName,
                ':customer_email'   => $customerEmail,
                ':mobile_number'    => $mobileDigits,
                ':delivery_address' => $deliveryAddress,
                ':order_notes'      => $orderNotes !== '' ? $orderNotes : null,
                ':items_json'       => $itemsJson,
                ':total_amount'     => number_format($serverTotal, 2, '.', ''),
                ':payment_method'   => $paymentMethod,
                ':gcash_reference'  => $gcashReference !== '' ? $gcashReference : null,
                ':order_status'     => $initialStatus,
            ]);
            break; // success
        } catch (PDOException $e) {
            if ($e->getCode() === '23000' && $attempt < $maxAttempts) {
                continue;
            }
            throw $e;
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[Leafs & Thread] Order insert/stock update failed: ' . $e->getMessage());
    respond(500, [
        'success' => false,
        'message' => 'We could not save your order right now. Please try again.',
    ]);
}

respond(201, [
    'success'      => true,
    'tracking_id'  => $trackingId,
    'order_status' => $initialStatus,
    'subtotal'     => $subtotal,
    'shipping'     => $shipping,
    'total_amount' => $serverTotal,
    'created_at'   => date('c'),
]);

