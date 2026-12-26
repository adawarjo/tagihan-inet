USE tagihan_internet;

ALTER TABLE customers
  ADD COLUMN deposit_balance BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER due_day;

CREATE TABLE wallet_transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  invoice_id INT UNSIGNED NULL,
  type ENUM('deposit','invoice_payment') NOT NULL,
  amount BIGINT UNSIGNED NOT NULL,
  description VARCHAR(180) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_wallet_customer_created (customer_id, created_at),
  CONSTRAINT fk_wallet_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_wallet_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT
);
