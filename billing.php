<?php
declare(strict_types=1);

/** Create monthly invoices for active customers and settle them from available deposits. */
function generate_monthly_invoices(PDO $pdo, string $period): int
{
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
        throw new RuntimeException('Periode tagihan tidak valid.');
    }

    $customers = $pdo->query("SELECT id, monthly_fee, due_day FROM customers WHERE status='active'")->fetchAll();
    $created = 0;
    $lastDay = (int)date('t', strtotime($period . '-01'));
    $insertInvoice = $pdo->prepare("INSERT IGNORE INTO invoices (invoice_no,customer_id,period,amount,due_date) VALUES (?,?,?,?,?)");

    foreach ($customers as $customer) {
        $due = sprintf('%s-%02d', $period, min((int)$customer['due_day'], $lastDay));
        $invoiceNo = 'INV-' . str_replace('-', '', $period) . '-' . str_pad((string)$customer['id'], 5, '0', STR_PAD_LEFT);
        $pdo->beginTransaction();
        try {
            $insertInvoice->execute([$invoiceNo, $customer['id'], $period, $customer['monthly_fee'], $due]);
            if ($insertInvoice->rowCount() > 0) {
                $created++;
                $invoiceId = (int)$pdo->lastInsertId();
                $lock = $pdo->prepare('SELECT deposit_balance FROM customers WHERE id=? FOR UPDATE');
                $lock->execute([$customer['id']]);
                $balance = (int)$lock->fetchColumn();
                $amount = (int)$customer['monthly_fee'];
                if ($balance >= $amount && $amount > 0) {
                    $pdo->prepare('UPDATE customers SET deposit_balance=deposit_balance-? WHERE id=?')->execute([$amount, $customer['id']]);
                    $pdo->prepare("UPDATE invoices SET status='paid',paid_at=NOW() WHERE id=?")->execute([$invoiceId]);
                    $pdo->prepare("INSERT INTO wallet_transactions (customer_id,invoice_id,type,amount,description) VALUES (?,?,'invoice_payment',?,?)")
                        ->execute([$customer['id'], $invoiceId, $amount, 'Pembayaran tagihan ' . $period]);
                }
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
    }
    return $created;
}
