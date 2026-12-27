CREATE DATABASE IF NOT EXISTS tagihan_internet CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE tagihan_internet;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  username VARCHAR(60) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  address TEXT NOT NULL,
  package_name VARCHAR(80) NOT NULL,
  monthly_fee INT UNSIGNED NOT NULL,
  due_day TINYINT UNSIGNED NOT NULL DEFAULT 10,
  deposit_balance BIGINT UNSIGNED NOT NULL DEFAULT 0,
  portal_password VARCHAR(255) NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS packages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE,
  monthly_fee INT UNSIGNED NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS isp_payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(100) NOT NULL,
  amount BIGINT UNSIGNED NOT NULL,
  category VARCHAR(20) NOT NULL DEFAULT 'isp',
  bill_amount BIGINT UNSIGNED NULL,
  method ENUM('transfer','cash') NOT NULL,
  paid_at DATE NOT NULL,
  note VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_isp_payments_paid_at (paid_at)
);

CREATE TABLE IF NOT EXISTS invoices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_no VARCHAR(40) NOT NULL UNIQUE,
  customer_id INT UNSIGNED NOT NULL,
  period CHAR(7) NOT NULL,
  base_amount INT UNSIGNED NOT NULL,
  discount_percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
  discount_reason VARCHAR(180) NULL,
  amount INT UNSIGNED NOT NULL,
  due_date DATE NOT NULL,
  status ENUM('unpaid','paid') NOT NULL DEFAULT 'unpaid',
  paid_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY unique_customer_period (customer_id, period),
  CONSTRAINT fk_invoice_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS outage_discounts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  period CHAR(7) NOT NULL,
  discount_percent TINYINT UNSIGNED NOT NULL,
  reason VARCHAR(180) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY unique_customer_outage_period (customer_id, period),
  CONSTRAINT fk_outage_discount_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS wallet_transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  invoice_id INT UNSIGNED NULL,
  type ENUM('deposit','invoice_payment') NOT NULL,
  amount BIGINT UNSIGNED NOT NULL,
  description VARCHAR(180) NOT NULL,
  voided_at DATETIME NULL,
  voided_by INT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_wallet_customer_created (customer_id, created_at),
  CONSTRAINT fk_wallet_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_wallet_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT,
  CONSTRAINT fk_wallet_voided_by FOREIGN KEY (voided_by) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS deposit_adjustments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  wallet_transaction_id BIGINT UNSIGNED NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  adjustment_amount BIGINT NOT NULL,
  old_amount BIGINT UNSIGNED NOT NULL,
  new_amount BIGINT UNSIGNED NOT NULL,
  action ENUM('edit','delete') NOT NULL,
  reason VARCHAR(180) NOT NULL,
  admin_user_id INT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_deposit_adjustment_customer_created (customer_id, created_at),
  KEY idx_deposit_adjustment_transaction (wallet_transaction_id, created_at),
  CONSTRAINT fk_deposit_adjustment_wallet FOREIGN KEY (wallet_transaction_id) REFERENCES wallet_transactions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_deposit_adjustment_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_deposit_adjustment_user FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS invoice_payment_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT UNSIGNED NOT NULL,
  amount INT UNSIGNED NOT NULL,
  paid_at DATETIME NOT NULL,
  status ENUM('active','cancelled') NOT NULL DEFAULT 'active',
  cancelled_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_invoice_payment_status_date (status, paid_at),
  KEY idx_invoice_payment_invoice (invoice_id, id),
  CONSTRAINT fk_invoice_payment_event_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT
);

