<?php
/**
 * Leafs & Thread — Product Reviews & Ratings API
 *
 * GET  /api/api_reviews.php
 *      Returns rating summaries per product SKU (and optionally reviews for a product_sku or tracking_id).
 *
 * POST /api/api_reviews.php
 *      Submits a verified customer review (1-5 stars + optional comment) for a product in an order.
 *      Body (JSON): { tracking_id, product_sku, rating, comment }
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require_once dirname(__DIR__) . '/config/db.php';

function reviews_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Format customer name for public review display (e.g. "Juan Dela Cruz" -> "Juan D.")
 * to respect customer privacy under RA 10173 while keeping reviews authentic.
 */
function format_reviewer_name(string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '') {
        return 'Verified Customer';
    }
    $parts = explode(' ', $name);
    if (count($parts) === 1) {
        return mb_substr($parts[0], 0, 30);
    }
    $first = mb_substr($parts[0], 0, 24);
    $lastInitial = mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1));
    return $first . ' ' . $lastInitial . '.';
}

function get_product_summary(PDO $pdo, string $sku): array
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS review_count, COALESCE(ROUND(AVG(rating), 1), 0) AS avg_rating
         FROM product_reviews
         WHERE product_sku = :sku'
    );
    $stmt->execute([':sku' => $sku]);
    $row = $stmt->fetch();
    return [
        'review_count' => (int)($row['review_count'] ?? 0),
        'avg_rating'   => (float)($row['avg_rating'] ?? 0),
    ];
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    $pdo = get_db();
    ensure_portal_tables($pdo);

    if ($method === 'GET') {
        $sku = trim((string)($_GET['product_sku'] ?? ''));
        $rawTrack = trim((string)($_GET['tracking_id'] ?? ''));

        if ($rawTrack !== '') {
            $rlTrack = check_rate_limit($pdo, 'reviews_track_lookup', 30, 600);
            if (!$rlTrack['allowed']) {
                header('Retry-After: ' . $rlTrack['retry_after']);
                reviews_respond(429, ['success' => false, 'message' => 'Too many requests. Please wait a moment and try again.']);
            }
            $cleanTrack = strtoupper(ltrim($rawTrack, '# '));
            if (!preg_match('/^LT-[A-Z0-9]{4,12}$/', $cleanTrack)) {
                reviews_respond(422, ['success' => false, 'message' => 'Invalid Tracking ID.']);
            }
            $stmt = $pdo->prepare(
                'SELECT product_sku, rating, COALESCE(comment, "") AS comment, created_at
                 FROM product_reviews
                 WHERE tracking_id = :tid'
            );
            $stmt->execute([':tid' => $cleanTrack]);
            $bySku = [];
            foreach ($stmt->fetchAll() as $row) {
                $bySku[(string)$row['product_sku']] = [
                    'product_sku' => (string)$row['product_sku'],
                    'rating'      => (int)$row['rating'],
                    'comment'     => (string)$row['comment'],
                    'created_at'  => (string)$row['created_at'],
                ];
            }
            reviews_respond(200, ['success' => true, 'reviews' => $bySku]);
        }

        if ($sku !== '') {
            $summary    = get_product_summary($pdo, $sku);
            $totalRevs  = (int)$summary['review_count'];
            $perPage    = isset($_GET['per_page']) && is_numeric($_GET['per_page'])
                ? max(1, min(50, (int)$_GET['per_page']))
                : 10;
            $totalPages = max(1, (int)ceil($totalRevs / $perPage));
            $page       = isset($_GET['page']) && is_numeric($_GET['page'])
                ? max(1, min($totalPages, (int)$_GET['page']))
                : 1;
            $offset     = ($page - 1) * $perPage;

            $stmt = $pdo->prepare(
                'SELECT id, customer_name, rating, COALESCE(comment, "") AS comment, created_at
                 FROM product_reviews
                 WHERE product_sku = :sku
                 ORDER BY created_at DESC, id DESC
                 LIMIT :lim OFFSET :off'
            );
            $stmt->bindValue(':sku', $sku, PDO::PARAM_STR);
            $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $reviews = array_map(static function (array $row): array {
                return [
                    'id'            => (int)$row['id'],
                    'customer_name' => format_reviewer_name((string)$row['customer_name']),
                    'rating'        => (int)$row['rating'],
                    'comment'       => (string)$row['comment'],
                    'created_at'    => (string)$row['created_at'],
                ];
            }, $stmt->fetchAll());

            reviews_respond(200, [
                'success'    => true,
                'sku'        => $sku,
                'summary'    => $summary,
                'reviews'    => $reviews,
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => $totalRevs,
                    'total_pages' => $totalPages,
                ],
            ]);
        }

        // Default: return summaries for all products that have reviews
        $stmt = $pdo->query(
            'SELECT product_sku, COUNT(*) AS review_count, ROUND(AVG(rating), 1) AS avg_rating
             FROM product_reviews
             GROUP BY product_sku'
        );
        $summaries = [];
        foreach ($stmt->fetchAll() as $row) {
            $summaries[(string)$row['product_sku']] = [
                'review_count' => (int)$row['review_count'],
                'avg_rating'   => (float)$row['avg_rating'],
            ];
        }

        reviews_respond(200, [
            'success'   => true,
            'summaries' => $summaries,
        ]);
    }

    if ($method === 'POST') {
        $rl = check_rate_limit($pdo, 'submit_review', 20, 600);
        if (!$rl['allowed']) {
            header('Retry-After: ' . $rl['retry_after']);
            reviews_respond(429, [
                'success' => false,
                'message' => 'Too many review submissions. Please wait a few minutes and try again.',
            ]);
        }

        $rawBody = file_get_contents('php://input');
        $data = json_decode($rawBody ?: '{}', true);
        if (!is_array($data)) {
            reviews_respond(400, ['success' => false, 'message' => 'Invalid JSON payload.']);
        }

        $rawTrack = trim((string)($data['tracking_id'] ?? ''));
        $trackingId = strtoupper(ltrim($rawTrack, '# '));
        $productSku = trim((string)($data['product_sku'] ?? ''));
        $rating = isset($data['rating']) && is_numeric($data['rating']) ? (int)$data['rating'] : 0;
        $comment = trim((string)($data['comment'] ?? ''));
        $contactVerify = trim((string)($data['contact_verify'] ?? ''));

        if ($trackingId === '' || !preg_match('/^LT-[A-Z0-9]{4,12}$/', $trackingId)) {
            reviews_respond(422, ['success' => false, 'message' => 'Please provide a valid Order Tracking ID.']);
        }
        if ($productSku === '' || mb_strlen($productSku) > 32) {
            reviews_respond(422, ['success' => false, 'message' => 'Please select a valid product to review.']);
        }
        if ($rating < 1 || $rating > 5) {
            reviews_respond(422, ['success' => false, 'message' => 'Please select a star rating from 1 to 5.']);
        }
        if ($contactVerify === '' || mb_strlen($contactVerify) > 190) {
            reviews_respond(422, ['success' => false, 'message' => 'Please enter the full email address or full mobile number used on your order to verify ownership.']);
        }
        if (mb_strlen($comment) > 1000) {
            $comment = mb_substr($comment, 0, 1000);
        }

        $rlPerOrder = check_rate_limit($pdo, 'submit_review_order', 10, 600, $trackingId);
        if (!$rlPerOrder['allowed']) {
            header('Retry-After: ' . $rlPerOrder['retry_after']);
            reviews_respond(429, [
                'success' => false,
                'message' => 'Too many verification attempts for this order. Please wait a few minutes and try again.',
            ]);
        }

        // Verify order exists and is not rejected
        $orderStmt = $pdo->prepare(
            'SELECT tracking_id, customer_name, customer_email, mobile_number, items_json, order_status
             FROM orders
             WHERE tracking_id = :tid
             LIMIT 1'
        );
        $orderStmt->execute([':tid' => $trackingId]);
        $order = $orderStmt->fetch();

        if (!$order) {
            reviews_respond(404, [
                'success' => false,
                'message' => 'Order #' . $trackingId . ' was not found.',
            ]);
        }

        // Verify reviewer owns this order (matches full order email or full normalized mobile number)
        $orderEmail  = strtolower(trim((string)($order['customer_email'] ?? '')));
        $orderNorm   = normalize_phone_number((string)($order['mobile_number'] ?? ''), false);
        $inputLower  = strtolower($contactVerify);
        $inputDigits = preg_replace('/\D/', '', $contactVerify) ?? '';

        $emailMatches  = ($orderEmail !== '' && hash_equals($orderEmail, $inputLower));
        $mobileMatches = false;
        if ($orderNorm !== '' && strlen($inputDigits) >= 7) {
            $inputNorm = normalize_phone_number($contactVerify, false);
            $mobileMatches = ($inputNorm !== '' && hash_equals($orderNorm, $inputNorm));
        }

        if (!$emailMatches && !$mobileMatches) {
            reviews_respond(403, [
                'success' => false,
                'message' => 'Verification failed. Enter the full email address or full mobile number used on order #' . $trackingId . '.',
            ]);
        }

        $orderStatus = (string)($order['order_status'] ?? '');
        if ($orderStatus === 'rejected') {
            reviews_respond(422, [
                'success' => false,
                'message' => 'Reviews cannot be submitted for rejected orders.',
            ]);
        }

        if ($orderStatus !== 'delivered') {
            reviews_respond(422, [
                'success' => false,
                'message' => 'Product ratings are available once your order has been marked as delivered.',
            ]);
        }

        // Verify the product was actually part of this order
        $decoded = json_decode((string)$order['items_json'], true);
        $items = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];
        $itemFound = false;
        foreach ($items as $it) {
            if (is_array($it) && (string)($it['id'] ?? '') === $productSku) {
                $itemFound = true;
                break;
            }
        }

        if (!$itemFound) {
            reviews_respond(422, [
                'success' => false,
                'message' => 'This product was not found in order #' . $trackingId . '.',
            ]);
        }

        // Prevent duplicate review for the same order + product
        $dupStmt = $pdo->prepare(
            'SELECT id FROM product_reviews WHERE tracking_id = :tid AND product_sku = :sku LIMIT 1'
        );
        $dupStmt->execute([':tid' => $trackingId, ':sku' => $productSku]);
        if ($dupStmt->fetch()) {
            reviews_respond(409, [
                'success' => false,
                'message' => 'You have already reviewed this product for order #' . $trackingId . '.',
            ]);
        }

        $customerName = mb_substr(trim((string)($order['customer_name'] ?? 'Verified Customer')), 0, 150);
        if ($customerName === '') {
            $customerName = 'Verified Customer';
        }

        $ins = $pdo->prepare(
            'INSERT INTO product_reviews (tracking_id, product_sku, customer_name, rating, comment)
             VALUES (:tid, :sku, :name, :rating, :comment)'
        );
        try {
            $ins->execute([
                ':tid'     => $trackingId,
                ':sku'     => $productSku,
                ':name'    => $customerName,
                ':rating'  => $rating,
                ':comment' => $comment !== '' ? $comment : null,
            ]);
        } catch (PDOException $dupEx) {
            if ((string)$dupEx->getCode() === '23000') {
                reviews_respond(409, [
                    'success' => false,
                    'message' => 'You have already reviewed this product for order #' . $trackingId . '.',
                ]);
            }
            throw $dupEx;
        }

        $newId = (int)$pdo->lastInsertId();
        $summary = get_product_summary($pdo, $productSku);

        reviews_respond(201, [
            'success' => true,
            'message' => 'Thank you! Your review has been posted.',
            'review'  => [
                'id'            => $newId,
                'product_sku'   => $productSku,
                'customer_name' => format_reviewer_name($customerName),
                'rating'        => $rating,
                'comment'       => $comment,
                'created_at'    => date('Y-m-d H:i:s'),
            ],
            'summary' => $summary,
        ]);
    }

    reviews_respond(405, ['success' => false, 'message' => 'Method not allowed.']);
} catch (Throwable $e) {
    lt_log_exception($e, 'api_reviews failed');
    reviews_respond(500, ['success' => false, 'message' => 'Could not process reviews right now.']);
}

