ALTER TABLE invoices
  ADD COLUMN base_amount INT UNSIGNED NOT NULL DEFAULT 0 AFTER period,
  ADD COLUMN discount_percent TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER base_amount,
  ADD COLUMN discount_reason VARCHAR(180) NULL AFTER discount_percent;

UPDATE invoices SET base_amount=amount WHERE base_amount=0;

CREATE TABLE outage_discounts (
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
