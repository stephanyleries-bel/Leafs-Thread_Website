-- =========================================================
-- Leafs & Thread — Database Schema
-- Import via phpMyAdmin (Import tab) or MySQL CLI:
--   mysql -u root < database/database.sql
-- =========================================================

CREATE DATABASE IF NOT EXISTS leafs_and_thread_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE leafs_and_thread_db;

CREATE TABLE IF NOT EXISTS orders (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  tracking_id       VARCHAR(20)    NOT NULL,
  customer_name     VARCHAR(150)   NOT NULL,
  customer_email    VARCHAR(190)   NULL,
  mobile_number     VARCHAR(20)    NOT NULL,
  delivery_address  TEXT           NOT NULL,
  order_notes       TEXT           NULL,
  items_json        JSON           NOT NULL,
  total_amount      DECIMAL(10,2)  NOT NULL,
  payment_method    VARCHAR(20)    NOT NULL,
  gcash_reference   VARCHAR(40)    NULL,
  payment_receipt   VARCHAR(255)   NULL,
  paymongo_session_id VARCHAR(80)  NULL,
  paymongo_payment_id VARCHAR(80)  NULL,
  order_status      VARCHAR(30)    NOT NULL DEFAULT 'pending_verification',
  status_note       VARCHAR(255)   NULL,
  voucher_code             VARCHAR(40)    NULL,
  discount_amount          DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  shipping_voucher_code    VARCHAR(40)    NULL,
  shipping_discount_amount DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  created_at               TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  archived_at              DATETIME       NULL DEFAULT NULL,
  idempotency_key          VARCHAR(64)    NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tracking_id (tracking_id),
  UNIQUE KEY uq_orders_idempotency (idempotency_key),
  KEY idx_orders_archived (archived_at),
  KEY idx_orders_arch_created (archived_at, created_at, id),
  KEY idx_orders_status_created (order_status, created_at),
  KEY idx_orders_gcash_ref (gcash_reference),
  KEY idx_orders_paymongo_sess (paymongo_session_id),
  KEY idx_orders_voucher_code (voucher_code),
  KEY idx_orders_ship_voucher (shipping_voucher_code),
  KEY idx_orders_email (customer_email),
  KEY idx_orders_mobile (mobile_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vouchers (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  code              VARCHAR(40)    NOT NULL,
  description       VARCHAR(180)   NULL,
  voucher_scope     VARCHAR(20)    NOT NULL DEFAULT 'item',
  visibility        VARCHAR(20)    NOT NULL DEFAULT 'public',
  discount_type     VARCHAR(20)    NOT NULL DEFAULT 'percent',
  discount_value    DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  min_spend         DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  max_discount      DECIMAL(10,2)  NULL,
  usage_limit       INT UNSIGNED   NULL,
  used_count        INT UNSIGNED   NOT NULL DEFAULT 0,
  per_customer_once TINYINT(1)     NOT NULL DEFAULT 0,
  expires_at        DATETIME       NULL,
  is_active         TINYINT(1)     NOT NULL DEFAULT 1,
  created_by        VARCHAR(150)   NULL,
  created_at        TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_voucher_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS store_settings (
  setting_key   VARCHAR(64)  NOT NULL,
  setting_value VARCHAR(255) NOT NULL,
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO store_settings (setting_key, setting_value) VALUES
  ('shipping_fee_ph', '40.00'),
  ('shipping_fee_intl', '120.00'),
  ('free_shipping_min', '2500.00');

CREATE TABLE IF NOT EXISTS admins (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  full_name         VARCHAR(150)   NOT NULL,
  email             VARCHAR(190)   NOT NULL,
  password_hash     VARCHAR(255)   NOT NULL,
  role              VARCHAR(50)    NOT NULL DEFAULT 'Manager',
  status            VARCHAR(20)    NOT NULL DEFAULT 'pending',
  session_version   INT UNSIGNED   NOT NULL DEFAULT 1,
  created_at        TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admin_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  sku               VARCHAR(32)    NOT NULL,
  name              VARCHAR(180)   NOT NULL,
  price             DECIMAL(10,2)  NOT NULL,
  variants_json     TEXT           NULL,
  tag               VARCHAR(80)    NOT NULL,
  badge             VARCHAR(40)    NULL,
  art               VARCHAR(40)    NOT NULL DEFAULT 'shirt',
  image_url         VARCHAR(255)   NULL,
  back_image_url    VARCHAR(255)   NULL,
  description       TEXT           NOT NULL,
  created_at        TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_sku (sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO products (sku, name, price, variants_json, tag, badge, art, image_url, back_image_url, description) VALUES
  ('lt-001', 'Katsa Upcycled Button-Down Shirt', 750.00, '{"S":{"price":750,"stock":10},"M":{"price":750,"stock":12},"L":{"price":750,"stock":8},"XL":{"price":750,"stock":6}}', 'Upcycled Katsa · Top', 'Signature', 'shirt', 'assets/products/katsa-shirt-front.jpg', 'assets/products/katsa-shirt-back.jpg', 'Crisp white short-sleeve collared button-down crafted from reclaimed katsa cotton, featuring aqua flour-sack sleeve accents, dark buttons, and our embroidered Leafs & Thread leaf patch.'),
  ('lt-002', 'Katsa Wide-Leg Statement Pants', 850.00, '{"S":{"price":850,"stock":10},"M":{"price":850,"stock":12},"L":{"price":850,"stock":8},"XL":{"price":850,"stock":6}}', 'Reclaimed Flour Sack · Bottom', 'Bestseller', 'trousers', 'assets/products/katsa-pants-front.jpg', 'assets/products/katsa-pants-back.jpg', 'Relaxed wide-leg trousers with an easy elastic waistband and aqua pocket trim up front — turning around to reveal bold vintage Wellington Flour Mills katsa graphics across the back.'),
  ('lt-003', 'Katsa Signature Complete Set', 1500.00, '{"S":{"price":1500,"stock":8},"M":{"price":1500,"stock":10},"L":{"price":1500,"stock":6},"XL":{"price":1500,"stock":5}}', 'Top + Bottom Bundle · Save ₱100', 'Value Set', 'set', 'assets/media/collage.jpg', '', 'The complete Leafs & Thread look — includes both the Katsa Upcycled Button-Down Shirt (₱750) and Katsa Wide-Leg Statement Pants (₱850) together for a fixed bundle price of ₱1,500.');

CREATE TABLE IF NOT EXISTS audit_logs (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  actor_id          INT UNSIGNED   NULL,
  actor_name        VARCHAR(150)   NOT NULL,
  actor_email       VARCHAR(190)   NULL,
  actor_role        VARCHAR(50)    NOT NULL DEFAULT 'System',
  category          VARCHAR(40)    NOT NULL,
  action            VARCHAR(80)    NOT NULL,
  target_type       VARCHAR(40)    NULL,
  target_id         VARCHAR(64)    NULL,
  details           TEXT           NULL,
  ip_address        VARCHAR(45)    NULL,
  user_agent        VARCHAR(255)   NULL,
  created_at        TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_created (created_at),
  KEY idx_audit_category (category),
  KEY idx_audit_actor (actor_id),
  KEY idx_audit_actor_name (actor_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket_key        VARCHAR(128)   NOT NULL,
  hits              INT UNSIGNED   NOT NULL DEFAULT 1,
  expires_at        INT UNSIGNED   NOT NULL,
  PRIMARY KEY (bucket_key),
  KEY idx_rate_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_password_resets (
  id                INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  admin_id          INT UNSIGNED     NOT NULL,
  email             VARCHAR(190)     NOT NULL,
  otp_hash          VARCHAR(255)     NOT NULL,
  attempts          TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at        DATETIME         NOT NULL,
  used_at           DATETIME         NULL,
  created_at        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_reset_email (email),
  KEY idx_reset_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_signup_verifications (
  id                INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  full_name         VARCHAR(150)     NOT NULL,
  email             VARCHAR(190)     NOT NULL,
  password_hash     VARCHAR(255)     NOT NULL,
  otp_hash          VARCHAR(255)     NOT NULL,
  attempts          TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at        DATETIME         NOT NULL,
  used_at           DATETIME         NULL,
  created_at        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_signup_ver_email (email),
  KEY idx_signup_ver_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_reviews (
  id                INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  tracking_id       VARCHAR(20)      NOT NULL,
  product_sku       VARCHAR(32)      NOT NULL,
  customer_name     VARCHAR(150)     NOT NULL,
  rating            TINYINT UNSIGNED NOT NULL,
  comment           TEXT             NULL,
  created_at        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_review_order_product (tracking_id, product_sku),
  KEY idx_reviews_sku (product_sku),
  KEY idx_reviews_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
