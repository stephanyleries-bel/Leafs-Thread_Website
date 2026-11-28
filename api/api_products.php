<?php
/**
 * Leafs & Thread — Public Products API
 * GET returns the active product catalog from MySQL as JSON.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/config/db.php';

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    $stmt = $pdo->query(
        'SELECT sku AS id, name, price, variants_json, tag, COALESCE(badge, "") AS badge, art,
                COALESCE(image_url, "") AS image_url,
                COALESCE(back_image_url, "") AS back_image_url,
                description AS `desc`
         FROM products
         ORDER BY id ASC'
    );
    $rows = $stmt->fetchAll();

    $products = array_map(static function (array $row): array {
        $basePrice = (float)$row['price'];
        $variants  = normalize_product_variants($row['variants_json'] ?? null, $basePrice);
        $minPrice  = min(array_column($variants, 'price'));

        return [
            'id'             => (string)$row['id'],
            'name'           => (string)$row['name'],
            'price'          => (float)$minPrice,
            'variants'       => $variants,
            'tag'            => (string)$row['tag'],
            'badge'          => (string)$row['badge'],
            'art'            => (string)$row['art'],
            'image_url'      => (string)$row['image_url'],
            'back_image_url' => (string)$row['back_image_url'],
            'desc'           => (string)$row['desc'],
        ];
    }, $rows);

    echo json_encode(['success' => true, 'products' => $products], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[Leafs & Thread] api_products failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not load products.']);
}
