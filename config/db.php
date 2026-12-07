<?php
/**
 * Leafs & Thread — Environment Loader & Database Connection (PDO)
 * Loads configuration from .env and returns a PDO instance via get_db().
 */

declare(strict_types=1);

// Block direct browser access to database configuration
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    require_once dirname(__DIR__) . '/errors/error-page.php';
    lt_render_error_page(403, null, 'Direct access to database configuration files is restricted.');
}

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

// Suppress PHP error display in production to avoid leaking paths or credentials
$appDebug = in_array(strtolower(trim(env('APP_DEBUG', 'false'))), ['1', 'true', 'yes', 'on'], true);
@ini_set('display_errors', $appDebug ? '1' : '0');
@ini_set('display_startup_errors', $appDebug ? '1' : '0');
@ini_set('log_errors', '1');

// Keep PHP and MySQL timestamps aligned (defaults to Philippine Time)
$appTimezone = env('APP_TIMEZONE', 'Asia/Manila');
if ($appTimezone !== '' && @date_default_timezone_set($appTimezone) === false) {
    date_default_timezone_set('Asia/Manila');
}

// Bootstrap Laravel-style system logger & PHP error/exception handlers
require_once __DIR__ . '/logger.php';
lt_register_error_handlers();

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
        $tzOffset = (new DateTimeImmutable('now'))->format('P');
        $pdo->exec('SET time_zone = ' . $pdo->quote($tzOffset));
        return $pdo;
    } catch (PDOException $e) {
        // Omit raw stacktrace here so PDO::__construct() arguments (DB_PASS) can never leak on PHP < 8.2
        lt_log('critical', 'DB connection failed: ' . $e->getMessage(), [
            'host'     => $host,
            'database' => $name,
            'code'     => $e->getCode(),
        ]);

        if (!$jsonErrors) {
            throw $e;
        }

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success' => false,
            'message' => 'Service is temporarily unavailable. Please try again shortly.',
        ]);
        exit;
    }
}

/**
 * Bump this constant whenever a new table or column is added to ensure_portal_tables().
 * When AUTO_MIGRATE=true, migrations run automatically ONCE per version bump, then skip
 * on every subsequent request via a single fast primary-key lookup in store_settings.
 */
if (!defined('LT_SCHEMA_VERSION')) {
    define('LT_SCHEMA_VERSION', '2026-12-07-security-hardening-v2');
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

    // Allow disabling per-request schema checks in production (AUTO_MIGRATE=false)
    $autoMigrate = in_array(strtolower(trim(env('AUTO_MIGRATE', 'true'))), ['1', 'true', 'yes', 'on'], true);
    if (!$autoMigrate) {
        return;
    }

    // Fast path: if this schema version was already applied, skip all DDL / SHOW checks
    try {
        $verStmt = $pdo->query("SELECT setting_value FROM store_settings WHERE setting_key = 'schema_version' LIMIT 1");
        if ($verStmt && (string)$verStmt->fetchColumn() === LT_SCHEMA_VERSION) {
            return;
        }
    } catch (Throwable $e) {
        // store_settings table does not exist yet on a fresh database — proceed with migration
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admins (
            id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            full_name       VARCHAR(150)  NOT NULL,
            email           VARCHAR(190)  NOT NULL,
            password_hash   VARCHAR(255)  NOT NULL,
            role            VARCHAR(50)   NOT NULL DEFAULT "Manager",
            status          VARCHAR(20)   NOT NULL DEFAULT "pending",
            session_version INT UNSIGNED  NOT NULL DEFAULT 1,
            created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_admin_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Upgrade existing admins table if created before the status/session_version columns existed
    $hasStatus = $pdo->query("SHOW COLUMNS FROM admins LIKE 'status'")->fetch();
    if (!$hasStatus) {
        $pdo->exec('ALTER TABLE admins ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT "approved" AFTER role');
    }
    if (!$pdo->query("SHOW COLUMNS FROM admins LIKE 'session_version'")->fetch()) {
        $pdo->exec('ALTER TABLE admins ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER status');
    }

    // Ensure orders table exists on fresh databases before running incremental ALTER upgrades
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS orders (
            id                       INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            tracking_id              VARCHAR(20)   NOT NULL,
            customer_name            VARCHAR(150)  NOT NULL,
            customer_email           VARCHAR(190)  NULL,
            mobile_number            VARCHAR(20)   NOT NULL,
            delivery_address         TEXT          NOT NULL,
            order_notes              TEXT          NULL,
            items_json               JSON          NOT NULL,
            total_amount             DECIMAL(10,2) NOT NULL,
            payment_method           VARCHAR(20)   NOT NULL,
            gcash_reference          VARCHAR(40)   NULL,
            payment_receipt          VARCHAR(255)  NULL,
            paymongo_session_id      VARCHAR(80)   NULL,
            paymongo_payment_id      VARCHAR(80)   NULL,
            order_status             VARCHAR(30)   NOT NULL DEFAULT "pending_verification",
            status_note              VARCHAR(255)  NULL,
            voucher_code             VARCHAR(40)   NULL,
            discount_amount          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            shipping_voucher_code    VARCHAR(40)   NULL,
            shipping_discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            created_at               TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            archived_at              DATETIME      NULL DEFAULT NULL,
            idempotency_key          VARCHAR(64)   NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_tracking_id (tracking_id),
            UNIQUE KEY uq_orders_idempotency (idempotency_key),
            KEY idx_orders_archived (archived_at),
            KEY idx_orders_arch_created (archived_at, created_at, id),
            KEY idx_orders_status_created (order_status, created_at),
            KEY idx_orders_gcash_ref (gcash_reference),
            KEY idx_orders_paymongo_sess (paymongo_session_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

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
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'voucher_code'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN voucher_code VARCHAR(40) NULL AFTER status_note');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'discount_amount'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER voucher_code');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'shipping_voucher_code'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN shipping_voucher_code VARCHAR(40) NULL AFTER discount_amount');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'shipping_discount_amount'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN shipping_discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER shipping_voucher_code');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'archived_at'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN archived_at DATETIME NULL DEFAULT NULL AFTER created_at, ADD KEY idx_orders_archived (archived_at)');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'idempotency_key'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN idempotency_key VARCHAR(64) NULL DEFAULT NULL AFTER archived_at, ADD UNIQUE KEY uq_orders_idempotency (idempotency_key)');
        }
        if (!$pdo->query("SHOW INDEX FROM orders WHERE Key_name = 'idx_orders_gcash_ref'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD KEY idx_orders_gcash_ref (gcash_reference)');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_receipt'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN payment_receipt VARCHAR(255) NULL AFTER gcash_reference');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'paymongo_session_id'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN paymongo_session_id VARCHAR(80) NULL AFTER payment_receipt, ADD KEY idx_orders_paymongo_sess (paymongo_session_id)');
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'paymongo_payment_id'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN paymongo_payment_id VARCHAR(80) NULL AFTER paymongo_session_id');
        }
        if (!$pdo->query("SHOW INDEX FROM orders WHERE Key_name = 'idx_orders_arch_created'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD KEY idx_orders_arch_created (archived_at, created_at, id)');
        }
        if (!$pdo->query("SHOW INDEX FROM orders WHERE Key_name = 'idx_orders_status_created'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD KEY idx_orders_status_created (order_status, created_at)');
        }
    }

    // Vouchers / Discount Codes table
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS vouchers (
            id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            code              VARCHAR(40)   NOT NULL,
            description       VARCHAR(180)  NULL,
            voucher_scope     VARCHAR(20)   NOT NULL DEFAULT "item",
            visibility        VARCHAR(20)   NOT NULL DEFAULT "public",
            discount_type     VARCHAR(20)   NOT NULL DEFAULT "percent",
            discount_value    DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            min_spend         DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            max_discount      DECIMAL(10,2) NULL,
            usage_limit       INT UNSIGNED  NULL,
            used_count        INT UNSIGNED  NOT NULL DEFAULT 0,
            per_customer_once TINYINT(1)    NOT NULL DEFAULT 0,
            expires_at        DATETIME      NULL,
            is_active         TINYINT(1)    NOT NULL DEFAULT 1,
            created_by        VARCHAR(150)  NULL,
            created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_voucher_code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Upgrade existing vouchers table if created before scope/visibility columns existed
    if (!$pdo->query("SHOW COLUMNS FROM vouchers LIKE 'voucher_scope'")->fetch()) {
        $pdo->exec('ALTER TABLE vouchers ADD COLUMN voucher_scope VARCHAR(20) NOT NULL DEFAULT "item" AFTER description');
        $pdo->exec('UPDATE vouchers SET voucher_scope = "shipping" WHERE discount_type = "free_shipping"');
    }
    if (!$pdo->query("SHOW COLUMNS FROM vouchers LIKE 'visibility'")->fetch()) {
        $pdo->exec('ALTER TABLE vouchers ADD COLUMN visibility VARCHAR(20) NOT NULL DEFAULT "public" AFTER voucher_scope');
    }

    // Store settings table (shipping fees & thresholds editable from Manager Portal)
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS store_settings (
            setting_key   VARCHAR(64)  NOT NULL,
            setting_value VARCHAR(255) NOT NULL,
            updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (setting_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $defaultSettings = [
        'shipping_fee_ph'   => '40.00',
        'shipping_fee_intl' => '120.00',
        'free_shipping_min' => '2500.00',
    ];
    $insSet = $pdo->prepare('INSERT IGNORE INTO store_settings (setting_key, setting_value) VALUES (:k, :v)');
    foreach ($defaultSettings as $k => $v) {
        $insSet->execute([':k' => $k, ':v' => $v]);
    }

    // Audit Logs table (tracks manager actions, auth events, and order activity)
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS audit_logs (
            id          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            actor_id    INT UNSIGNED  NULL,
            actor_name  VARCHAR(150)  NOT NULL,
            actor_email VARCHAR(190)  NULL,
            actor_role  VARCHAR(50)   NOT NULL DEFAULT "System",
            category    VARCHAR(40)   NOT NULL,
            action      VARCHAR(80)   NOT NULL,
            target_type VARCHAR(40)   NULL,
            target_id   VARCHAR(64)   NULL,
            details     TEXT          NULL,
            ip_address  VARCHAR(45)   NULL,
            user_agent  VARCHAR(255)  NULL,
            created_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_audit_created (created_at),
            KEY idx_audit_category (category),
            KEY idx_audit_actor (actor_id),
            KEY idx_audit_actor_name (actor_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    if (!$pdo->query("SHOW INDEX FROM audit_logs WHERE Key_name = 'idx_audit_actor_name'")->fetch()) {
        $pdo->exec('ALTER TABLE audit_logs ADD KEY idx_audit_actor_name (actor_name)');
    }

    // Rate Limits table (protects auth & public APIs from brute-force and spam)
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS rate_limits (
            bucket_key VARCHAR(128) NOT NULL,
            hits       INT UNSIGNED NOT NULL DEFAULT 1,
            expires_at INT UNSIGNED NOT NULL,
            PRIMARY KEY (bucket_key),
            KEY idx_rate_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Manager Password Reset OTP table
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admin_password_resets (
            id          INT UNSIGNED     NOT NULL AUTO_INCREMENT,
            admin_id    INT UNSIGNED     NOT NULL,
            email       VARCHAR(190)     NOT NULL,
            otp_hash    VARCHAR(255)     NOT NULL,
            attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at  DATETIME         NOT NULL,
            used_at     DATETIME         NULL,
            created_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_reset_email (email),
            KEY idx_reset_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Manager Sign-Up Email Verification OTP table (holds unverified applications until OTP is confirmed)
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admin_signup_verifications (
            id            INT UNSIGNED     NOT NULL AUTO_INCREMENT,
            full_name     VARCHAR(150)     NOT NULL,
            email         VARCHAR(190)     NOT NULL,
            password_hash VARCHAR(255)     NOT NULL,
            otp_hash      VARCHAR(255)     NOT NULL,
            attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at    DATETIME         NOT NULL,
            used_at       DATETIME         NULL,
            created_at    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_signup_ver_email (email),
            KEY idx_signup_ver_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Customer Product Reviews & Ratings table
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS product_reviews (
            id            INT UNSIGNED     NOT NULL AUTO_INCREMENT,
            tracking_id   VARCHAR(20)      NOT NULL,
            product_sku   VARCHAR(32)      NOT NULL,
            customer_name VARCHAR(150)     NOT NULL,
            rating        TINYINT UNSIGNED NOT NULL,
            comment       TEXT             NULL,
            created_at    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_review_order_product (tracking_id, product_sku),
            KEY idx_reviews_sku (product_sku),
            KEY idx_reviews_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Sync Main Manager account(s) from .env so they are always approved and active
    // Supports comma-separated lists in MAIN_ADMIN_EMAIL and MAIN_ADMIN_NAME.
    // Prefers MAIN_ADMIN_PASSWORD_HASH (bcrypt/argon2) over plaintext MAIN_ADMIN_PASSWORD.
    $rawMainEmails = env('MAIN_ADMIN_EMAIL', '');
    $mainPassHash  = trim(env('MAIN_ADMIN_PASSWORD_HASH', ''));
    $mainPass      = env('MAIN_ADMIN_PASSWORD', '');
    $rawMainNames  = env('MAIN_ADMIN_NAME', 'Main Manager');

    // Validate hash format if MAIN_ADMIN_PASSWORD_HASH is provided
    $useEnvHash = ($mainPassHash !== '' && (password_get_info($mainPassHash)['algo'] ?? null) !== null);

    $mainEmails = array_values(array_filter(
        array_map(static fn(string $e): string => strtolower(trim($e)), explode(',', $rawMainEmails)),
        static fn(string $e): bool => $e !== ''
    ));
    $mainNames = array_values(array_map(static fn(string $n): string => trim($n), explode(',', $rawMainNames)));

    if (!empty($mainEmails) && ($useEnvHash || $mainPass !== '')) {
        // Track .env credential signature so OTP password resets aren't overwritten
        // unless the credential in .env is actually changed.
        $credSource  = $useEnvHash ? ('hash:' . $mainPassHash) : ('plain:' . $mainPass);
        $envPassSig  = hash_hmac('sha256', $credSource, 'lt-main-admin-sig-v2:' . env('DB_NAME', 'leafs_and_thread_db'));
        $legacySig   = !$useEnvHash ? hash('sha256', $mainPass) : '';
        $sigRow      = $pdo->query("SELECT setting_value FROM store_settings WHERE setting_key = 'main_admin_pass_sig' LIMIT 1")->fetch();
        $storedSig   = $sigRow ? (string)($sigRow['setting_value'] ?? '') : '';

        $matchedLegacy  = ($legacySig !== '' && $storedSig !== '' && hash_equals($legacySig, $storedSig));
        $envPassChanged = ($storedSig === '' || (!hash_equals($envPassSig, $storedSig) && !$matchedLegacy));

        $checkMain = $pdo->prepare('SELECT id, full_name, password_hash, role, status FROM admins WHERE email = :email LIMIT 1');
        $insMain = $pdo->prepare(
            'INSERT INTO admins (full_name, email, password_hash, role, status)
             VALUES (:full_name, :email, :password_hash, "Main Manager", "approved")'
        );
        $updMainWithPass = $pdo->prepare(
            'UPDATE admins
             SET full_name = :full_name,
                 password_hash = :password_hash,
                 role = "Main Manager",
                 status = "approved"
             WHERE id = :id'
        );
        $updMainMetaOnly = $pdo->prepare(
            'UPDATE admins
             SET full_name = :full_name,
                 role = "Main Manager",
                 status = "approved"
             WHERE id = :id'
        );

        foreach ($mainEmails as $idx => $mainEmail) {
            $mainName = ($mainNames[$idx] ?? '') !== ''
                ? $mainNames[$idx]
                : (($mainNames[0] ?? '') !== '' ? $mainNames[0] : 'Main Manager');
            $safeName  = mb_substr($mainName, 0, 150);
            $safeEmail = mb_substr($mainEmail, 0, 190);

            $checkMain->execute([':email' => $safeEmail]);
            $existingMain = $checkMain->fetch();

            if (!$existingMain) {
                $insMain->execute([
                    ':full_name'     => $safeName,
                    ':email'         => $safeEmail,
                    ':password_hash' => $useEnvHash ? $mainPassHash : password_hash($mainPass, PASSWORD_DEFAULT),
                ]);
            } else {
                $metaNeedsUpdate = ($existingMain['role'] !== 'Main Manager')
                    || ($existingMain['status'] !== 'approved')
                    || ((string)($existingMain['full_name'] ?? '') !== $safeName);

                $passDiffers = $useEnvHash
                    ? !hash_equals((string)$existingMain['password_hash'], $mainPassHash)
                    : !password_verify($mainPass, (string)$existingMain['password_hash']);

                if ($envPassChanged && $passDiffers) {
                    $updMainWithPass->execute([
                        ':full_name'     => $safeName,
                        ':password_hash' => $useEnvHash ? $mainPassHash : password_hash($mainPass, PASSWORD_DEFAULT),
                        ':id'            => (int)$existingMain['id'],
                    ]);
                } elseif ($metaNeedsUpdate) {
                    $updMainMetaOnly->execute([
                        ':full_name' => $safeName,
                        ':id'        => (int)$existingMain['id'],
                    ]);
                }
            }
        }

        if ($envPassChanged || $matchedLegacy) {
            $saveSig = $pdo->prepare(
                'INSERT INTO store_settings (setting_key, setting_value)
                 VALUES ("main_admin_pass_sig", :sig)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            $saveSig->execute([':sig' => $envPassSig]);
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
            'S'  => ['price' => 750.0, 'stock' => 10],
            'M'  => ['price' => 750.0, 'stock' => 12],
            'L'  => ['price' => 750.0, 'stock' => 8],
            'XL' => ['price' => 750.0, 'stock' => 6],
        ]);
        $pantsVariants = json_encode([
            'S'  => ['price' => 850.0, 'stock' => 10],
            'M'  => ['price' => 850.0, 'stock' => 12],
            'L'  => ['price' => 850.0, 'stock' => 8],
            'XL' => ['price' => 850.0, 'stock' => 6],
        ]);
        $setVariants = json_encode([
            'S'  => ['price' => 1500.0, 'stock' => 8],
            'M'  => ['price' => 1500.0, 'stock' => 10],
            'L'  => ['price' => 1500.0, 'stock' => 6],
            'XL' => ['price' => 1500.0, 'stock' => 5],
        ]);
        $seed = [
            [
                'lt-001',
                'Katsa Upcycled Button-Down Shirt',
                750.00,
                $shirtVariants,
                'Upcycled Katsa · Top',
                'Signature',
                'shirt',
                'assets/products/katsa-shirt-front.jpg',
                'assets/products/katsa-shirt-back.jpg',
                'Crisp white short-sleeve collared button-down crafted from reclaimed katsa cotton, featuring aqua flour-sack sleeve accents, dark buttons, and our embroidered Leafs & Thread leaf patch.',
            ],
            [
                'lt-002',
                'Katsa Wide-Leg Statement Pants',
                850.00,
                $pantsVariants,
                'Reclaimed Flour Sack · Bottom',
                'Bestseller',
                'trousers',
                'assets/products/katsa-pants-front.jpg',
                'assets/products/katsa-pants-back.jpg',
                'Relaxed wide-leg trousers with an easy elastic waistband and aqua pocket trim up front — turning around to reveal bold vintage Wellington Flour Mills katsa graphics across the back.',
            ],
            [
                'lt-003',
                'Katsa Signature Complete Set',
                1500.00,
                $setVariants,
                'Top + Bottom Bundle · Save ₱100',
                'Value Set',
                'set',
                'assets/media/collage.jpg',
                '',
                'The complete Leafs & Thread look — includes both the Katsa Upcycled Button-Down Shirt (₱750) and Katsa Wide-Leg Statement Pants (₱850) together for a fixed bundle price of ₱1,500.',
            ],
        ];
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO products (sku, name, price, variants_json, tag, badge, art, image_url, back_image_url, description)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($seed as $row) {
            $stmt->execute($row);
        }
        $pdo->prepare('INSERT IGNORE INTO store_settings (setting_key, setting_value) VALUES ("catalog_set_pricing_v1", "1")')->execute();
    } else {
        // One-time migration for existing databases: update fixed top/bottom prices and add the complete set
        $migrated = $pdo->query("SELECT setting_value FROM store_settings WHERE setting_key = 'catalog_set_pricing_v1' LIMIT 1")->fetchColumn();
        if ($migrated !== '1') {
            $fixedUpdates = [
                'lt-001' => 750.0,
                'lt-002' => 850.0,
            ];
            $selProd = $pdo->prepare('SELECT id, price, variants_json FROM products WHERE sku = :sku LIMIT 1');
            $updProd = $pdo->prepare('UPDATE products SET price = :price, variants_json = :variants WHERE id = :id');
            foreach ($fixedUpdates as $sku => $fixedPrice) {
                $selProd->execute([':sku' => $sku]);
                $existing = $selProd->fetch();
                if ($existing) {
                    $vars = normalize_product_variants($existing['variants_json'] ?? null, $fixedPrice);
                    foreach ($vars as $sz => $v) {
                        $vars[$sz]['price'] = $fixedPrice;
                    }
                    $updProd->execute([
                        ':price'    => $fixedPrice,
                        ':variants' => json_encode($vars),
                        ':id'       => (int)$existing['id'],
                    ]);
                }
            }

            $setVariants = json_encode([
                'S'  => ['price' => 1500.0, 'stock' => 8],
                'M'  => ['price' => 1500.0, 'stock' => 10],
                'L'  => ['price' => 1500.0, 'stock' => 6],
                'XL' => ['price' => 1500.0, 'stock' => 5],
            ]);
            $insSet = $pdo->prepare(
                'INSERT IGNORE INTO products (sku, name, price, variants_json, tag, badge, art, image_url, back_image_url, description)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insSet->execute([
                'lt-003',
                'Katsa Signature Complete Set',
                1500.00,
                $setVariants,
                'Top + Bottom Bundle · Save ₱100',
                'Value Set',
                'set',
                'assets/media/collage.jpg',
                '',
                'The complete Leafs & Thread look — includes both the Katsa Upcycled Button-Down Shirt (₱750) and Katsa Wide-Leg Statement Pants (₱850) together for a fixed bundle price of ₱1,500.',
            ]);

            $pdo->prepare('INSERT INTO store_settings (setting_key, setting_value) VALUES ("catalog_set_pricing_v1", "1") ON DUPLICATE KEY UPDATE setting_value = "1"')->execute();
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

    // Record applied schema version so subsequent requests skip DDL checks until bumped
    $saveVer = $pdo->prepare(
        'INSERT INTO store_settings (setting_key, setting_value)
         VALUES ("schema_version", :ver)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $saveVer->execute([':ver' => LT_SCHEMA_VERSION]);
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

/**
 * Formats a short, human-readable offer label for a voucher row.
 */
function format_voucher_label(array $voucher): string
{
    $scope = (string)($voucher['voucher_scope'] ?? '');
    $type  = (string)($voucher['discount_type'] ?? 'percent');
    $val   = (float)($voucher['discount_value'] ?? 0);

    if ($scope === '') {
        $scope = ($type === 'free_shipping') ? 'shipping' : 'item';
    }

    if ($type === 'free_shipping') {
        return 'Free Shipping';
    }

    $suffix = ($scope === 'shipping') ? ' OFF Shipping' : ' OFF';

    if ($type === 'fixed') {
        $formatted = (fmod($val, 1.0) === 0.0) ? number_format($val, 0) : number_format($val, 2);
        return '₱' . $formatted . $suffix;
    }

    $pct = (fmod($val, 1.0) === 0.0) ? number_format($val, 0) : rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
    $label = $pct . '%' . $suffix;
    if (isset($voucher['max_discount']) && $voucher['max_discount'] !== null && (float)$voucher['max_discount'] > 0) {
        $cap = (float)$voucher['max_discount'];
        $capStr = (fmod($cap, 1.0) === 0.0) ? number_format($cap, 0) : number_format($cap, 2);
        $label .= ' (max ₱' . $capStr . ')';
    }
    return $label;
}

/**
 * Validates a voucher code and computes the exact discount amount.
 * Pass $lockedVoucher when already fetched with SELECT ... FOR UPDATE inside a transaction.
 * Pass $expectedScope ('item' or 'shipping') to enforce the voucher slot.
 *
 * Returns:
 *   ['valid' => true,  'voucher' => array, 'scope' => string, 'discount_amount' => float, 'label' => string, 'remaining_uses' => ?int]
 *   ['valid' => false, 'message' => string]
 */
function evaluate_voucher(
    PDO $pdo,
    string $rawCode,
    float $subtotal,
    float $shipping,
    string $customerEmail = '',
    string $customerMobile = '',
    ?array $lockedVoucher = null,
    ?string $expectedScope = null
): array {
    $code = strtoupper(trim($rawCode));
    if ($code === '' || !preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
        return ['valid' => false, 'message' => 'Please enter a valid voucher code (letters, numbers, - or _).'];
    }

    $voucher = $lockedVoucher;
    if ($voucher === null) {
        $stmt = $pdo->prepare('SELECT * FROM vouchers WHERE code = :code LIMIT 1');
        $stmt->execute([':code' => $code]);
        $fetched = $stmt->fetch();
        $voucher = is_array($fetched) ? $fetched : null;
    }

    if (!$voucher) {
        return ['valid' => false, 'message' => 'Voucher code "' . $code . '" was not found.'];
    }

    $type  = (string)($voucher['discount_type'] ?? 'percent');
    $scope = (string)($voucher['voucher_scope'] ?? '');
    if ($scope !== 'item' && $scope !== 'shipping') {
        $scope = ($type === 'free_shipping') ? 'shipping' : 'item';
    }

    if ($expectedScope !== null && $scope !== $expectedScope) {
        if ($scope === 'shipping') {
            return ['valid' => false, 'message' => '"' . $code . '" is a Shipping Voucher — please apply it in the Shipping Voucher section.'];
        }
        return ['valid' => false, 'message' => '"' . $code . '" is an Item Discount Voucher — please apply it in the Item Voucher section.'];
    }

    if ((int)($voucher['is_active'] ?? 0) !== 1) {
        return ['valid' => false, 'message' => 'This voucher code is currently inactive.'];
    }

    $expiresAt = $voucher['expires_at'] ?? null;
    if (is_string($expiresAt) && $expiresAt !== '') {
        $expTs = strtotime($expiresAt);
        if ($expTs !== false && $expTs < time()) {
            return ['valid' => false, 'message' => 'This voucher code has expired.'];
        }
    }

    $usageLimit = ($voucher['usage_limit'] !== null && $voucher['usage_limit'] !== '')
        ? (int)$voucher['usage_limit']
        : null;
    $usedCount = (int)($voucher['used_count'] ?? 0);

    if ($usageLimit !== null && $usedCount >= $usageLimit) {
        return ['valid' => false, 'message' => 'This voucher code has already reached its redemption limit.'];
    }

    $minSpend = (float)($voucher['min_spend'] ?? 0);
    if ($minSpend > 0 && $subtotal < $minSpend) {
        return [
            'valid'   => false,
            'message' => 'Minimum order of ₱' . number_format($minSpend, 2) . ' is required to use "' . $code . '".',
        ];
    }

    $perCustomerOnce = (int)($voucher['per_customer_once'] ?? 0) === 1;
    if ($perCustomerOnce) {
        $cleanEmail     = strtolower(trim($customerEmail));
        $mobileVariants = phone_lookup_variants($customerMobile);

        if ($cleanEmail !== '' || !empty($mobileVariants)) {
            $conds  = [];
            $params = [':code1' => $code, ':code2' => $code];
            if ($cleanEmail !== '') {
                $conds[] = 'customer_email = :email';
                $params[':email'] = $cleanEmail;
            }
            if (!empty($mobileVariants)) {
                $mPlaceholders = [];
                foreach ($mobileVariants as $idx => $mv) {
                    $ph = ':mob' . $idx;
                    $mPlaceholders[] = $ph;
                    $params[$ph] = $mv;
                }
                $conds[] = 'mobile_number IN (' . implode(', ', $mPlaceholders) . ')';
            }
            $chk = $pdo->prepare(
                'SELECT id FROM orders
                 WHERE (voucher_code = :code1 OR shipping_voucher_code = :code2)
                   AND COALESCE(order_status, "") <> "rejected"
                   AND (' . implode(' OR ', $conds) . ')
                 LIMIT 1'
            );
            $chk->execute($params);
            if ($chk->fetch()) {
                return [
                    'valid'   => false,
                    'message' => 'You have already redeemed voucher "' . $code . '" on a previous order.',
                ];
            }
        }
    }

    $val   = max(0.0, (float)($voucher['discount_value'] ?? 0));
    $maxDc = ($voucher['max_discount'] !== null && $voucher['max_discount'] !== '')
        ? max(0.0, (float)$voucher['max_discount'])
        : null;

    $discountAmount = 0.0;
    if ($scope === 'shipping') {
        if ($shipping <= 0) {
            return [
                'valid'   => false,
                'message' => 'Your order already qualifies for free shipping!',
            ];
        }
        if ($type === 'free_shipping') {
            $discountAmount = round($shipping, 2);
        } elseif ($type === 'fixed') {
            $discountAmount = round(min($shipping, $val), 2);
        } else {
            $pct = min(100.0, $val);
            $discountAmount = round($shipping * ($pct / 100.0), 2);
            if ($maxDc !== null && $maxDc > 0) {
                $discountAmount = min($discountAmount, $maxDc);
            }
            $discountAmount = round(min($shipping, $discountAmount), 2);
        }
    } else {
        if ($type === 'fixed') {
            $discountAmount = round(min($subtotal, $val), 2);
        } else {
            $pct = min(100.0, $val);
            $discountAmount = round($subtotal * ($pct / 100.0), 2);
            if ($maxDc !== null && $maxDc > 0) {
                $discountAmount = min($discountAmount, $maxDc);
            }
            $discountAmount = round(min($subtotal, $discountAmount), 2);
        }
    }

    $remainingUses = ($usageLimit !== null) ? max(0, $usageLimit - $usedCount) : null;

    return [
        'valid'           => true,
        'voucher'         => $voucher,
        'scope'           => $scope,
        'discount_amount' => $discountAmount,
        'label'           => format_voucher_label($voucher),
        'remaining_uses'  => $remainingUses,
    ];
}

/**
 * Returns live shipping fee configuration from store_settings with safe defaults.
 */
function get_shipping_settings(PDO $pdo): array
{
    $defaults = [
        'shipping_fee_ph'   => 40.0,
        'shipping_fee_intl' => 120.0,
        'free_shipping_min' => 2500.0,
    ];

    try {
        $rows = $pdo->query(
            "SELECT setting_key, setting_value FROM store_settings
             WHERE setting_key IN ('shipping_fee_ph', 'shipping_fee_intl', 'free_shipping_min')"
        )->fetchAll();
        foreach ($rows as $row) {
            $k = (string)($row['setting_key'] ?? '');
            if (array_key_exists($k, $defaults) && is_numeric($row['setting_value'] ?? null)) {
                $defaults[$k] = max(0.0, round((float)$row['setting_value'], 2));
            }
        }
    } catch (Throwable $e) {
        lt_log_warning('Shipping settings fallback used: ' . $e->getMessage(), [], $e);
    }

    return $defaults;
}

/**
 * Detects whether the current request arrived over HTTPS (including behind a reverse proxy).
 */
function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    $proto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    if ($proto === 'https') {
        return true;
    }
    $cfVisitor = (string)($_SERVER['HTTP_CF_VISITOR'] ?? '');
    if ($cfVisitor !== '' && stripos($cfVisitor, '"https"') !== false) {
        return true;
    }
    return false;
}

/**
 * Starts a hardened PHP session with Secure/HttpOnly/SameSite cookies and idle timeout.
 * Returns true if an existing admin session was expired due to inactivity.
 */
function start_secure_session(int $idleTimeoutSeconds = 7200, bool $touchActivity = true): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.use_strict_mode', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => is_https_request(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    if (!empty($_SESSION['admin_id'])) {
        $now = time();
        $lastActivity = (int)($_SESSION['last_activity'] ?? 0);
        if ($lastActivity > 0 && ($now - $lastActivity) > $idleTimeoutSeconds) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    $now - 42000,
                    $params['path'],
                    $params['domain'],
                    $params['secure'],
                    $params['httponly']
                );
            }
            session_destroy();
            return true;
        }
        if ($touchActivity) {
            $_SESSION['last_activity'] = $now;
        }
    }

    return false;
}

/**
 * Best-effort client IP address for audit trails and rate limiting.
 * Only trusts proxy headers when TRUST_PROXY=true in .env to prevent IP spoofing.
 * Only trusts CF-Connecting-IP when TRUST_CLOUDFLARE=true in .env.
 */
function get_client_ip(): string
{
    $trustProxy      = in_array(strtolower(trim(env('TRUST_PROXY', 'false'))), ['1', 'true', 'yes', 'on'], true);
    $trustCloudflare = in_array(strtolower(trim(env('TRUST_CLOUDFLARE', 'false'))), ['1', 'true', 'yes', 'on'], true);

    if ($trustProxy && $trustCloudflare) {
        $cfIp = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP)) {
            return mb_substr($cfIp, 0, 45);
        }
    }

    if ($trustProxy) {
        $xff = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($xff !== '') {
            // Take the rightmost valid IP added by the trusted reverse proxy (leftmost is client-spoofable).
            $parts = array_reverse(array_map('trim', explode(',', $xff)));
            foreach ($parts as $ip) {
                if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                    return mb_substr($ip, 0, 45);
                }
            }
        }
    }

    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
        return mb_substr($remote, 0, 45);
    }
    return '';
}

/**
 * Fixed-window MySQL rate limiter (works reliably on shared/free PHP hosts).
 * Returns ['allowed' => bool, 'retry_after' => int].
 */
function check_rate_limit(PDO $pdo, string $bucket, int $maxAttempts, int $windowSeconds, ?string $identifier = null): array
{
    try {
        ensure_portal_tables($pdo);

        $idPart = $identifier !== null && $identifier !== '' ? $identifier : (get_client_ip() ?: 'unknown');
        $key    = $bucket . ':' . hash('sha256', strtolower($idPart));
        $now    = time();

        // Periodically prune expired rate-limit entries (~2% of requests)
        if (random_int(1, 50) === 1) {
            $del = $pdo->prepare('DELETE FROM rate_limits WHERE expires_at < :now');
            $del->execute([':now' => $now]);
        }

        // Atomic fixed-window increment (eliminates TOCTOU burst bypass)
        $newExp = $now + $windowSeconds;
        $up = $pdo->prepare(
            'INSERT INTO rate_limits (bucket_key, hits, expires_at)
             VALUES (:k, 1, :exp1)
             ON DUPLICATE KEY UPDATE
               hits = IF(expires_at <= :now1, 1, hits + 1),
               expires_at = IF(expires_at <= :now2, :exp2, expires_at)'
        );
        $up->execute([
            ':k'    => $key,
            ':exp1' => $newExp,
            ':now1' => $now,
            ':now2' => $now,
            ':exp2' => $newExp,
        ]);

        $stmt = $pdo->prepare('SELECT hits, expires_at FROM rate_limits WHERE bucket_key = :k LIMIT 1');
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch();

        if (!$row) {
            return ['allowed' => true, 'retry_after' => 0];
        }

        $hits = (int)$row['hits'];
        $exp  = (int)$row['expires_at'];

        if ($hits > $maxAttempts) {
            return ['allowed' => false, 'retry_after' => max(1, $exp - $now)];
        }

        return ['allowed' => true, 'retry_after' => 0];
    } catch (Throwable $e) {
        lt_log_warning('Rate limit check failed: ' . $e->getMessage(), ['bucket' => $bucket], $e);
        return ['allowed' => true, 'retry_after' => 0];
    }
}

/**
 * Records an audit log entry without ever interrupting the primary request.
 *
 * Supported keys in $event:
 *   actor_id    (?int)
 *   actor_name  (string)
 *   actor_email (?string)
 *   actor_role  (string)  e.g. 'Main Manager', 'Manager', 'Customer', 'Guest', 'System'
 *   category    (string)  e.g. 'auth', 'products', 'orders', 'vouchers', 'settings', 'managers'
 *   action      (string)  short human-readable action label
 *   target_type (?string) e.g. 'product', 'order', 'voucher', 'manager', 'settings'
 *   target_id   (?string) e.g. SKU, tracking ID, voucher code, manager email
 *   details     (?string) descriptive summary of what changed
 */
function log_audit_event(PDO $pdo, array $event): void
{
    try {
        ensure_portal_tables($pdo);

        $actorId    = isset($event['actor_id']) && $event['actor_id'] !== null ? (int)$event['actor_id'] : null;
        $actorName  = mb_substr(trim((string)($event['actor_name'] ?? 'System')) ?: 'System', 0, 150);
        $actorEmail = trim((string)($event['actor_email'] ?? ''));
        $actorRole  = mb_substr(trim((string)($event['actor_role'] ?? 'System')) ?: 'System', 0, 50);
        $category   = mb_substr(strtolower(trim((string)($event['category'] ?? 'system'))) ?: 'system', 0, 40);
        $action     = mb_substr(trim((string)($event['action'] ?? 'System Action')) ?: 'System Action', 0, 80);
        $targetType = trim((string)($event['target_type'] ?? ''));
        $targetId   = trim((string)($event['target_id'] ?? ''));
        $details    = trim((string)($event['details'] ?? ''));
        $ip         = get_client_ip();
        $ua         = mb_substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255);

        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs
               (actor_id, actor_name, actor_email, actor_role, category, action, target_type, target_id, details, ip_address, user_agent)
             VALUES
               (:actor_id, :actor_name, :actor_email, :actor_role, :category, :action, :target_type, :target_id, :details, :ip_address, :user_agent)'
        );
        $stmt->execute([
            ':actor_id'    => $actorId,
            ':actor_name'  => $actorName,
            ':actor_email' => $actorEmail !== '' ? mb_substr($actorEmail, 0, 190) : null,
            ':actor_role'  => $actorRole,
            ':category'    => $category,
            ':action'      => $action,
            ':target_type' => $targetType !== '' ? mb_substr($targetType, 0, 40) : null,
            ':target_id'   => $targetId !== '' ? mb_substr($targetId, 0, 64) : null,
            ':details'     => $details !== '' ? mb_substr($details, 0, 2000) : null,
            ':ip_address'  => $ip !== '' ? $ip : null,
            ':user_agent'  => $ua !== '' ? $ua : null,
        ]);
    } catch (Throwable $e) {
        lt_log_exception($e, 'Audit log write failed', ['category' => $event['category'] ?? 'system', 'action' => $event['action'] ?? '']);
    }
}

/**
 * Normalizes a phone number so PH numbers (09..., 639..., +639...) map to a
 * single canonical format (+639XXXXXXXXX), preventing duplicate voucher abuse.
 */
function normalize_phone_number(string $raw, bool $isPhilippines = false): string
{
    $digits = preg_replace('/[\s\-()]/', '', trim($raw)) ?? '';
    if ($digits === '') {
        return '';
    }
    if (preg_match('/^09(\d{9})$/', $digits, $m)) {
        return '+639' . $m[1];
    }
    if (preg_match('/^639(\d{9})$/', $digits, $m)) {
        return '+639' . $m[1];
    }
    if (preg_match('/^\+639(\d{9})$/', $digits)) {
        return $digits;
    }
    if ($isPhilippines && preg_match('/^9(\d{9})$/', $digits, $m)) {
        return '+639' . $m[1];
    }
    return $digits;
}

/**
 * Returns equivalent phone string variants for DB lookups (catches both legacy 09... and +639... rows).
 *
 * @return array<int, string>
 */
function phone_lookup_variants(string $raw): array
{
    $cleaned = preg_replace('/[\s\-()]/', '', trim($raw)) ?? '';
    if ($cleaned === '') {
        return [];
    }
    $canonical = normalize_phone_number($cleaned, false);
    $variants  = [$canonical];
    if ($cleaned !== $canonical) {
        $variants[] = $cleaned;
    }
    if (preg_match('/^\+639(\d{9})$/', $canonical, $m)) {
        $variants[] = '09' . $m[1];
        $variants[] = '639' . $m[1];
    }
    return array_values(array_unique($variants));
}

/**
 * Lazily auto-cancels unpaid `pending_verification` orders older than $expiryHours
 * (default 24h, configurable via PENDING_ORDER_EXPIRY_HOURS in .env) and restores
 * their per-size stock and voucher usage slots so inventory cannot be hoarded.
 * Throttled via store_settings to run at most once every 15 minutes.
 */
function expire_stale_pending_orders(PDO $pdo, ?int $expiryHours = null): int
{
    static $ranThisRequest = false;
    if ($ranThisRequest) {
        return 0;
    }
    $ranThisRequest = true;

    $hours = $expiryHours !== null
        ? $expiryHours
        : (int)env('PENDING_ORDER_EXPIRY_HOURS', '24');
    if ($hours <= 0) {
        return 0;
    }

    try {
        ensure_portal_tables($pdo);

        $now     = time();
        $lastRun = (int)$pdo->query(
            "SELECT setting_value FROM store_settings WHERE setting_key = 'last_pending_expiry_run' LIMIT 1"
        )->fetchColumn();

        if ($lastRun > 0 && ($now - $lastRun) < 900) {
            return 0;
        }

        $pdo->prepare(
            'INSERT INTO store_settings (setting_key, setting_value)
             VALUES ("last_pending_expiry_run", :ts)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        )->execute([':ts' => (string)$now]);

        $pmHours = max(1, (int)env('PAYMONGO_PENDING_EXPIRY_HOURS', '2'));
        $selStale = $pdo->prepare(
            'SELECT id, tracking_id, order_status, payment_method, paymongo_session_id
             FROM orders
             WHERE (order_status = "pending_verification" AND created_at < DATE_SUB(NOW(), INTERVAL :hrs HOUR))
                OR (order_status = "pending_payment" AND created_at < DATE_SUB(NOW(), INTERVAL :pmHrs HOUR))
             ORDER BY id ASC
             LIMIT 25'
        );
        $selStale->bindValue(':hrs', $hours, PDO::PARAM_INT);
        $selStale->bindValue(':pmHrs', $pmHours, PDO::PARAM_INT);
        $selStale->execute();
        $staleRows = $selStale->fetchAll();

        if (empty($staleRows)) {
            return 0;
        }

        $lockOrd = $pdo->prepare(
            'SELECT id, tracking_id, order_status, items_json, voucher_code, shipping_voucher_code
             FROM orders WHERE id = :id FOR UPDATE'
        );
        $lockProd = $pdo->prepare('SELECT id, price, variants_json FROM products WHERE sku = :sku FOR UPDATE');
        $updProd  = $pdo->prepare('UPDATE products SET variants_json = :variants WHERE id = :id');
        $restV    = $pdo->prepare('UPDATE vouchers SET used_count = GREATEST(0, used_count - 1) WHERE code = :code');
        $updOrd   = $pdo->prepare('UPDATE orders SET order_status = "rejected", status_note = :note WHERE id = :id');

        $cancelled = 0;

        foreach ($staleRows as $staleRow) {
            $oid = (int)($staleRow['id'] ?? 0);
            if ($oid <= 0) {
                continue;
            }
            try {
                // For pending_payment PayMongo orders, verify live status with PayMongo before expiring
                // so a customer who already paid (e.g. delayed webhook) is confirmed instead of rejected.
                if (
                    (string)($staleRow['order_status'] ?? '') === 'pending_payment'
                    && (string)($staleRow['payment_method'] ?? '') === 'PayMongo'
                ) {
                    $pmSessionId = trim((string)($staleRow['paymongo_session_id'] ?? ''));
                    if ($pmSessionId !== '') {
                        require_once __DIR__ . '/paymongo.php';
                        if (lt_paymongo_is_enabled()) {
                            $inspect = lt_paymongo_inspect_checkout_session($pmSessionId);
                            if (!$inspect['ok']) {
                                // PayMongo unreachable — skip expiring this order on this run
                                lt_log_warning('Skipped auto-expiring PayMongo order #' . (string)($staleRow['tracking_id'] ?? $oid) . ': ' . $inspect['error']);
                                continue;
                            }
                            if ($inspect['is_paid']) {
                                lt_paymongo_mark_order_paid(
                                    $pdo,
                                    (string)$staleRow['tracking_id'],
                                    $inspect['payment_id'],
                                    $inspect['channel_label'],
                                    $pmSessionId,
                                    $inspect['paid_centavos'],
                                    $inspect['currency']
                                );
                                continue;
                            }
                            // Still unpaid — invalidate the hosted checkout link before rolling back inventory
                            lt_paymongo_expire_checkout_session($pmSessionId);
                        }
                    }
                }

                $pdo->beginTransaction();
                $lockOrd->execute([':id' => $oid]);
                $ordRow = $lockOrd->fetch();
                $lockedStatus = (string)($ordRow['order_status'] ?? '');
                if (!$ordRow || !in_array($lockedStatus, ['pending_verification', 'pending_payment'], true)) {
                    $pdo->rollBack();
                    continue;
                }

                $expiryHours = ($lockedStatus === 'pending_payment') ? $pmHours : $hours;
                $note = ($lockedStatus === 'pending_payment')
                    ? 'Automatically cancelled — online payment was not completed within ' . $expiryHours . ' hours.'
                    : 'Automatically cancelled — payment was not verified within ' . $expiryHours . ' hours.';

                $decoded      = json_decode((string)($ordRow['items_json'] ?? ''), true);
                $ordItems     = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];
                $restoreBySku = [];
                foreach ($ordItems as $ci) {
                    $sku = (string)($ci['id'] ?? '');
                    $sz  = (string)($ci['size'] ?? '');
                    $qty = (int)($ci['qty'] ?? 0);
                    if ($sku !== '' && in_array($sz, ['S', 'M', 'L', 'XL'], true) && $qty > 0) {
                        $restoreBySku[$sku][$sz] = ($restoreBySku[$sku][$sz] ?? 0) + $qty;
                    }
                }
                ksort($restoreBySku);

                foreach ($restoreBySku as $sku => $szMap) {
                    $lockProd->execute([':sku' => $sku]);
                    $pRow = $lockProd->fetch();
                    if (!$pRow) {
                        continue;
                    }
                    $vars = normalize_product_variants($pRow['variants_json'] ?? null, (float)$pRow['price']);
                    foreach ($szMap as $sz => $q) {
                        $vars[$sz]['stock'] = (int)($vars[$sz]['stock'] ?? 0) + $q;
                    }
                    $updProd->execute([
                        ':variants' => json_encode($vars),
                        ':id'       => (int)$pRow['id'],
                    ]);
                }

                foreach (['voucher_code', 'shipping_voucher_code'] as $vCol) {
                    $usedCode = trim((string)($ordRow[$vCol] ?? ''));
                    if ($usedCode !== '') {
                        $restV->execute([':code' => $usedCode]);
                    }
                }

                $updOrd->execute([':note' => $note, ':id' => $oid]);
                $pdo->commit();
                $cancelled++;

                log_audit_event($pdo, [
                    'actor_id'    => null,
                    'actor_name'  => 'System',
                    'actor_email' => null,
                    'actor_role'  => 'System',
                    'category'    => 'orders',
                    'action'      => 'Auto-Cancelled Unpaid Order',
                    'target_type' => 'order',
                    'target_id'   => (string)$ordRow['tracking_id'],
                    'details'     => sprintf(
                        'Order #%s was automatically cancelled after %d hours without payment%s; stock and vouchers restored.',
                        (string)$ordRow['tracking_id'],
                        $expiryHours,
                        $lockedStatus === 'pending_payment' ? ' completion' : ' verification'
                    ),
                ]);
            } catch (Throwable $inner) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                lt_log_warning('Failed to auto-expire pending order #' . $oid . ': ' . $inner->getMessage());
            }
        }

        return $cancelled;
    } catch (Throwable $e) {
        lt_log_warning('Pending order auto-expiry skipped: ' . $e->getMessage());
        return 0;
    }
}
