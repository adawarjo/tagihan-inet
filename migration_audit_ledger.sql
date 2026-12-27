USE tagihan_internet;

ALTER TABLE wallet_transactions
  ADD COLUMN voided_at DATETIME NULL AFTER description,
  ADD COLUMN voided_by INT UNSIGNED NULL AFTER voided_at,
  ADD CONSTRAINT fk_wallet_voided_by FOREIGN KEY (voided_by) REFERENCES users(id) ON DELETE RESTRICT;

CREATE TABLE deposit_adjustments (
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

CREATE TABLE invoice_payment_events (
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

INSERT INTO invoice_payment_events (invoice_id,amount,paid_at,status)
SELECT i.id,i.amount,i.paid_at,'active'
FROM invoices i
WHERE i.status='paid'
  AND i.paid_at IS NOT NULL
  AND NOT EXISTS (
    SELECT 1 FROM wallet_transactions w
    WHERE w.invoice_id=i.id AND w.type='invoice_payment'
  );
