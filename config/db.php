<?php
/**
 * Leafs & Thread — Environment Loader & Database Connection (PDO)
 * Loads configuration from .env and returns a PDO instance via get_db().
 */

declare(strict_types=1);

/**
 * Load key=value pairs from .env into $_ENV (zero external dependencies).
 */
function load_env(string $filePath): void
{
    static $loaded = false;
    if ($loaded || !is_readable($filePath)) {
        return;
    }
    $loaded = true;

    $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            continue;
        }

        $key   = trim(substr($line, 0, $eqPos));
        $value = trim(substr($line, $eqPos + 1));

        // Strip surrounding single or double quotes
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last  = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }

        if ($key !== '' && !array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }
}

function env(string $key, string $default = ''): string
{
    if (array_key_exists($key, $_ENV)) {
        return (string)$_ENV[$key];
    }
    $val = getenv($key);
    return $val !== false ? (string)$val : $default;
}

load_env(dirname(__DIR__) . '/.env');

/**
 * Returns a PDO connection. When $jsonErrors is true (API endpoints),
 * responds with HTTP 500 JSON on failure; otherwise throws PDOException.
 */
function get_db(bool $jsonErrors = true): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host    = env('DB_HOST', 'localhost');
    $port    = env('DB_PORT', '3306');
    $name    = env('DB_NAME', 'leafs_and_thread_db');
    $user    = env('DB_USER', 'root');
    $pass    = env('DB_PASS', '');
    $charset = env('DB_CHARSET', 'utf8mb4');

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $name, $charset);

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $pdo = new PDO($dsn, $user, $pass, $options);
        return $pdo;
    } catch (PDOException $e) {
        error_log('[Leafs & Thread] DB connection failed: ' . $e->getMessage());

        if (!$jsonErrors) {
            throw $e;
        }

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success' => false,
            'message' => 'Database connection failed. Please make sure MySQL is running in XAMPP and the "' . $name . '" database exists.',
        ]);
        exit;
    }
}

/**
 * Ensures the admins and products tables exist and seeds default products once.
 */
function ensure_portal_tables(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admins (
            id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            full_name     VARCHAR(150)  NOT NULL,
            email         VARCHAR(190)  NOT NULL,
            password_hash VARCHAR(255)  NOT NULL,
            role          VARCHAR(50)   NOT NULL DEFAULT "Manager",
            status        VARCHAR(20)   NOT NULL DEFAULT "pending",
            created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_admin_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Upgrade existing admins table if created before the status column existed
    $hasStatus = $pdo->query("SHOW COLUMNS FROM admins LIKE 'status'")->fetch();
    if (!$hasStatus) {
        $pdo->exec('ALTER TABLE admins ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT "approved" AFTER role');
    }

    // Upgrade existing orders table if created before the customer_email column existed
    $hasOrdersTable = $pdo->query("SHOW TABLES LIKE 'orders'")->fetch();
    if ($hasOrdersTable) {
        $hasCustomerEmail = $pdo->query("SHOW COLUMNS FROM orders LIKE 'customer_email'")->fetch();
        if (!$hasCustomerEmail) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN customer_email VARCHAR(190) NULL AFTER customer_name');
        }
        $refCol = $pdo->query("SHOW COLUMNS FROM orders LIKE 'gcash_reference'")->fetch();
        if ($refCol && stripos((string)($refCol['Type'] ?? ''), 'varchar(20)') !== false) {
            $pdo->exec('ALTER TABLE orders MODIFY COLUMN gcash_reference VARCHAR(40) NULL');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'order_status'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN order_status VARCHAR(30) NOT NULL DEFAULT "pending_verification" AFTER gcash_reference');
            $pdo->exec('UPDATE orders SET order_status = "confirmed" WHERE payment_method = "COD"');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'status_note'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN status_note VARCHAR(255) NULL AFTER order_status');
        }
    }

    // Sync Main Manager account from .env so it is always approved and active
    $mainEmail = strtolower(trim(env('MAIN_ADMIN_EMAIL', '')));
    $mainPass  = env('MAIN_ADMIN_PASSWORD', '');
    $mainName  = trim(env('MAIN_ADMIN_NAME', 'Main Manager'));

    if ($mainEmail !== '' && $mainPass !== '') {
        $checkMain = $pdo->prepare('SELECT id, password_hash, role, status FROM admins WHERE email = :email LIMIT 1');
        $checkMain->execute([':email' => $mainEmail]);
        $existingMain = $checkMain->fetch();

        if (!$existingMain) {
            $insMain = $pdo->prepare(
                'INSERT INTO admins (full_name, email, password_hash, role, status)
                 VALUES (:full_name, :email, :password_hash, "Main Manager", "approved")'
            );
            $insMain->execute([
                ':full_name'     => mb_substr($mainName !== '' ? $mainName : 'Main Manager', 0, 150),
                ':email'         => mb_substr($mainEmail, 0, 190),
                ':password_hash' => password_hash($mainPass, PASSWORD_DEFAULT),
            ]);
        } else {
            $needsUpdate = ($existingMain['role'] !== 'Main Manager')
                || ($existingMain['status'] !== 'approved')
                || !password_verify($mainPass, (string)$existingMain['password_hash']);

            if ($needsUpdate) {
                $updMain = $pdo->prepare(
                    'UPDATE admins
                     SET full_name = :full_name,
                         password_hash = :password_hash,
                         role = "Main Manager",
                         status = "approved"
                     WHERE id = :id'
                );
                $updMain->execute([
                    ':full_name'     => mb_substr($mainName !== '' ? $mainName : 'Main Manager', 0, 150),
                    ':password_hash' => password_hash($mainPass, PASSWORD_DEFAULT),
                    ':id'            => (int)$existingMain['id'],
                ]);
            }
        }
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS products (
            id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            sku            VARCHAR(32)   NOT NULL,
            name           VARCHAR(180)  NOT NULL,
            price          DECIMAL(10,2) NOT NULL,
            variants_json  TEXT          NULL,
            tag            VARCHAR(80)   NOT NULL,
            badge          VARCHAR(40)   NULL,
            art            VARCHAR(40)   NOT NULL DEFAULT "shirt",
            image_url      VARCHAR(255)  NULL,
            back_image_url VARCHAR(255)  NULL,
            description    TEXT          NOT NULL,
            created_at     TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_product_sku (sku)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Upgrade existing products table if created before image or variants columns existed
    if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'variants_json'")->fetch()) {
        $pdo->exec('ALTER TABLE products ADD COLUMN variants_json TEXT NULL AFTER price');
    }
    if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'image_url'")->fetch()) {
        $pdo->exec('ALTER TABLE products ADD COLUMN image_url VARCHAR(255) NULL AFTER art');
    }
    if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'back_image_url'")->fetch()) {
        $pdo->exec('ALTER TABLE products ADD COLUMN back_image_url VARCHAR(255) NULL AFTER image_url');
    }

    // If only the old 6 SVG placeholder products exist (all with NULL image_url), migrate to the 2 real products
    $totalProducts   = (int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
    $withImagesCount = (int)$pdo->query('SELECT COUNT(*) FROM products WHERE image_url IS NOT NULL AND image_url <> ""')->fetchColumn();
    $legacyOnlyCount = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE sku IN ('lt-001','lt-002','lt-003','lt-004','lt-005','lt-006')")->fetchColumn();

    if ($totalProducts > 0 && $withImagesCount === 0 && $totalProducts === $legacyOnlyCount) {
        $pdo->exec("DELETE FROM products WHERE sku IN ('lt-001','lt-002','lt-003','lt-004','lt-005','lt-006')");
        $totalProducts = 0;
    }

    if ($totalProducts === 0) {
        $shirtVariants = json_encode([
            'S'  => ['price' => 890.0, 'stock' => 10],
            'M'  => ['price' => 890.0, 'stock' => 12],
            'L'  => ['price' => 940.0, 'stock' => 8],
            'XL' => ['price' => 990.0, 'stock' => 6],
        ]);
        $pantsVariants = json_encode([
            'S'  => ['price' => 1150.0, 'stock' => 10],
            'M'  => ['price' => 1150.0, 'stock' => 12],
            'L'  => ['price' => 1200.0, 'stock' => 8],
            'XL' => ['price' => 1250.0, 'stock' => 6],
        ]);
        $seed = [
            [
                'lt-001',
                'Katsa Upcycled Button-Down Shirt',
                890.00,
                $shirtVariants,
                'Upcycled Katsa',
                'Signature',
                'shirt',
                'assets/products/katsa-shirt-front.jpg',
                'assets/products/katsa-shirt-back.jpg',
                'Crisp white short-sleeve collared button-down crafted from reclaimed katsa cotton, featuring aqua flour-sack sleeve accents, dark buttons, and our embroidered Leafs & Thread leaf patch.',
            ],
            [
                'lt-002',
                'Katsa Wide-Leg Statement Pants',
                1150.00,
                $pantsVariants,
                'Reclaimed Flour Sack',
                'Bestseller',
                'trousers',
                'assets/products/katsa-pants-front.jpg',
                'assets/products/katsa-pants-back.jpg',
                'Relaxed wide-leg trousers with an easy elastic waistband and aqua pocket trim up front — turning around to reveal bold vintage Wellington Flour Mills katsa graphics across the back.',
            ],
        ];
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO products (sku, name, price, variants_json, tag, badge, art, image_url, back_image_url, description)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($seed as $row) {
            $stmt->execute($row);
        }
    }

    // Backfill variants_json for any existing products that don't have per-size pricing/stock yet
    $missingVariants = $pdo->query('SELECT id, sku, price FROM products WHERE variants_json IS NULL OR variants_json = ""')->fetchAll();
    if (!empty($missingVariants)) {
        $updVar = $pdo->prepare('UPDATE products SET variants_json = :variants WHERE id = :id');
        foreach ($missingVariants as $row) {
            $base = (float)$row['price'];
            $variants = [
                'S'  => ['price' => $base,       'stock' => 10],
                'M'  => ['price' => $base,       'stock' => 12],
                'L'  => ['price' => $base + 50,  'stock' => 8],
                'XL' => ['price' => $base + 100, 'stock' => 6],
            ];
            $updVar->execute([
                ':variants' => json_encode($variants),
                ':id'       => (int)$row['id'],
            ]);
        }
    }
}

/**
 * Returns a normalized S/M/L/XL variants map: [ 'S' => ['price' => float, 'stock' => int], ... ]
 */
function normalize_product_variants(?string $variantsJson, float $fallbackPrice): array
{
    $sizes = ['S', 'M', 'L', 'XL'];
    $decoded = is_string($variantsJson) && $variantsJson !== '' ? json_decode($variantsJson, true) : null;
    $out = [];

    foreach ($sizes as $s) {
        $entry = (is_array($decoded) && isset($decoded[$s]) && is_array($decoded[$s])) ? $decoded[$s] : [];
        $price = isset($entry['price']) && is_numeric($entry['price']) && (float)$entry['price'] > 0
            ? round((float)$entry['price'], 2)
            : round($fallbackPrice, 2);
        $stock = isset($entry['stock']) && is_numeric($entry['stock'])
            ? max(0, (int)$entry['stock'])
            : 10;
        $out[$s] = [
            'price' => $price,
            'stock' => $stock,
        ];
    }

    return $out;
}
