USE tagihan_internet;

ALTER TABLE customers
  ADD COLUMN portal_password VARCHAR(255) NULL AFTER deposit_balance;
