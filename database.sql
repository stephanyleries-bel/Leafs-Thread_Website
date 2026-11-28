-- =========================================================
-- Leafs & Thread — Database Schema
-- Import via phpMyAdmin (Import tab) or MySQL CLI:
--   mysql -u root < database.sql
-- =========================================================

CREATE DATABASE IF NOT EXISTS leafs_and_thread_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE leafs_and_thread_db;

CREATE TABLE IF NOT EXISTS orders (
  id                INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  tracking_id       VARCHAR(20)    NOT NULL,
  customer_name     VARCHAR(150)   NOT NULL,
  mobile_number     VARCHAR(20)    NOT NULL,
  delivery_address  TEXT           NOT NULL,
  order_notes       TEXT           NULL,
  items_json        JSON           NOT NULL,
  total_amount      DECIMAL(10,2)  NOT NULL,
  payment_method    VARCHAR(20)    NOT NULL,
  gcash_reference   VARCHAR(20)    NULL,
  created_at        TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tracking_id (tracking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

