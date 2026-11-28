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
  order_status      VARCHAR(30)    NOT NULL DEFAULT 'pending_verification',
  status_note       VARCHAR(255)   NULL,
  created_at        TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tracking_id (tracking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  full_name         VARCHAR(150)   NOT NULL,
  email             VARCHAR(190)   NOT NULL,
  password_hash     VARCHAR(255)   NOT NULL,
  role              VARCHAR(50)    NOT NULL DEFAULT 'Manager',
  status            VARCHAR(20)    NOT NULL DEFAULT 'pending',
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
  ('lt-001', 'Katsa Upcycled Button-Down Shirt', 890.00, '{"S":{"price":890,"stock":10},"M":{"price":890,"stock":12},"L":{"price":940,"stock":8},"XL":{"price":990,"stock":6}}', 'Upcycled Katsa', 'Signature', 'shirt', 'assets/products/katsa-shirt-front.jpg', 'assets/products/katsa-shirt-back.jpg', 'Crisp white short-sleeve collared button-down crafted from reclaimed katsa cotton, featuring aqua flour-sack sleeve accents, dark buttons, and our embroidered Leafs & Thread leaf patch.'),
  ('lt-002', 'Katsa Wide-Leg Statement Pants', 1150.00, '{"S":{"price":1150,"stock":10},"M":{"price":1150,"stock":12},"L":{"price":1200,"stock":8},"XL":{"price":1250,"stock":6}}', 'Reclaimed Flour Sack', 'Bestseller', 'trousers', 'assets/products/katsa-pants-front.jpg', 'assets/products/katsa-pants-back.jpg', 'Relaxed wide-leg trousers with an easy elastic waistband and aqua pocket trim up front — turning around to reveal bold vintage Wellington Flour Mills katsa graphics across the back.');
