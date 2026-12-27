<?php
declare(strict_types=1);

/** Create monthly invoices for active customers and settle them from available deposits. */
function generate_monthly_invoices(PDO $pdo, string $period): int
{
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
        throw new RuntimeException('Periode tagihan tidak valid.');
    }

    $customers = $pdo->prepare("SELECT c.id,c.monthly_fee,c.due_day,COALESCE(d.discount_percent,0) AS discount_percent,d.reason AS discount_reason FROM customers c LEFT JOIN outage_discounts d ON d.customer_id=c.id AND d.period=? WHERE c.status='active'");
    $customers->execute([$period]);
    $customers = $customers->fetchAll();
    $created = 0;
    $lastDay = (int)date('t', strtotime($period . '-01'));
    $insertInvoice = $pdo->prepare("INSERT IGNORE INTO invoices (invoice_no,customer_id,period,base_amount,discount_percent,discount_reason,amount,due_date,status) VALUES (?,?,?,?,?,?,?,?,?)");

    foreach ($customers as $customer) {
        $due = sprintf('%s-%02d', $period, min((int)$customer['due_day'], $lastDay));
        $invoiceNo = 'INV-' . str_replace('-', '', $period) . '-' . str_pad((string)$customer['id'], 5, '0', STR_PAD_LEFT);
        $baseAmount = (int)$customer['monthly_fee'];
        $discountPercent = (int)$customer['discount_percent'];
        $amount = max(0, $baseAmount - (int)round($baseAmount * $discountPercent / 100));
        $initialStatus = $amount === 0 ? 'paid' : 'unpaid';
        $pdo->beginTransaction();
        try {
            $insertInvoice->execute([$invoiceNo, $customer['id'], $period, $baseAmount, $discountPercent, $customer['discount_reason'], $amount, $due, $initialStatus]);
            if ($insertInvoice->rowCount() > 0) {
                $created++;
                $invoiceId = (int)$pdo->lastInsertId();
                $lock = $pdo->prepare('SELECT deposit_balance FROM customers WHERE id=? FOR UPDATE');
                $lock->execute([$customer['id']]);
                $balance = (int)$lock->fetchColumn();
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
