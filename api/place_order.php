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

/* ---------- Server-side product catalogue (source of truth for prices) ---------- */
$CATALOGUE = [
    'lt-001' => ['name' => 'Katsa Upcycled Button-Down Shirt', 'price' => 890.0],
    'lt-002' => ['name' => 'Katsa Wide-Leg Statement Pants',   'price' => 1150.0],
];

$pdo = get_db();
try {
    ensure_portal_tables($pdo);
    $prodRows = $pdo->query('SELECT sku, name, price FROM products')->fetchAll();
    if (!empty($prodRows)) {
        $CATALOGUE = [];
        foreach ($prodRows as $row) {
            $CATALOGUE[(string)$row['sku']] = [
                'name'  => (string)$row['name'],
                'price' => (float)$row['price'],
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

$mobileDigits = preg_replace('/[\s-]/', '', $mobileNumber) ?? '';
if ($mobileDigits === '') {
    $errors['mobile_number'] = 'Mobile number is required.';
} elseif (!preg_match('/^(09\d{9}|\+639\d{9})$/', $mobileDigits)) {
    $errors['mobile_number'] = 'Enter a valid PH mobile number (e.g. 09171234567).';
}

if ($deliveryAddress === '' || mb_strlen($deliveryAddress) < 10) {
    $errors['delivery_address'] = 'Complete delivery address is required.';
}

if (!in_array($paymentMethod, ['COD', 'GCash'], true)) {
    $errors['payment_method'] = 'Payment method must be "COD" or "GCash".';
}

if ($paymentMethod === 'GCash') {
    if ($gcashReference === '') {
        $errors['gcash_reference'] = 'GCash reference number is required for GCash payments.';
    } elseif (!preg_match('/^\d{13}$/', $gcashReference)) {
        $errors['gcash_reference'] = 'GCash reference number must be 13 digits.';
    }
} else {
    $gcashReference = '';
}

if ($clientTotal === null || $clientTotal === '' || !is_numeric($clientTotal) || (float)$clientTotal <= 0) {
    $errors['total_amount'] = 'Total amount is required.';
}

/* ---------- Validate items & recompute total on the server ---------- */
$cleanItems = [];
$subtotal   = 0;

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

        $price      = $CATALOGUE[$id]['price'];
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
        'message' => 'Please correct the highlighted fields.',
        'errors'  => $errors,
    ]);
}

/* ---------- Insert order ---------- */
$pdo = get_db();

$itemsJson = json_encode([
    'items'    => $cleanItems,
    'subtotal' => $subtotal,
    'shipping' => $shipping,
], JSON_UNESCAPED_UNICODE);

$sql = 'INSERT INTO orders
          (tracking_id, customer_name, mobile_number, delivery_address, order_notes,
           items_json, total_amount, payment_method, gcash_reference)
        VALUES
          (:tracking_id, :customer_name, :mobile_number, :delivery_address, :order_notes,
           :items_json, :total_amount, :payment_method, :gcash_reference)';

$stmt = $pdo->prepare($sql);

$trackingId = '';
$maxAttempts = 10;

for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
    $trackingId = 'LT-' . random_int(10000, 99999);

    try {
        $stmt->execute([
            ':tracking_id'      => $trackingId,
            ':customer_name'    => $customerName,
            ':mobile_number'    => $mobileDigits,
            ':delivery_address' => $deliveryAddress,
            ':order_notes'      => $orderNotes !== '' ? $orderNotes : null,
            ':items_json'       => $itemsJson,
            ':total_amount'     => number_format($serverTotal, 2, '.', ''),
            ':payment_method'   => $paymentMethod,
            ':gcash_reference'  => $gcashReference !== '' ? $gcashReference : null,
        ]);
        break; // success
    } catch (PDOException $e) {
        // 23000 = integrity constraint violation (duplicate tracking_id) -> retry
        if ($e->getCode() === '23000' && $attempt < $maxAttempts) {
            continue;
        }
        error_log('[Leafs & Thread] Order insert failed: ' . $e->getMessage());
        respond(500, [
            'success' => false,
            'message' => 'We could not save your order right now. Please try again.',
        ]);
    }
}

respond(201, [
    'success'      => true,
    'tracking_id'  => $trackingId,
    'subtotal'     => $subtotal,
    'shipping'     => $shipping,
    'total_amount' => $serverTotal,
    'created_at'   => date('c'),
]);

