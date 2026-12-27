<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

if (!isset($_SESSION['customer_id'])) go('customer-login.php');
$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'logout') {
    verify_csrf();
    unset($_SESSION['customer_id'], $_SESSION['customer_name']);
    session_regenerate_id(true);
    go('customer-login.php');
}
$query = $pdo->prepare('SELECT id,code,name,phone,package_name,deposit_balance FROM customers WHERE id=? AND status=\'active\'');
$query->execute([(int)$_SESSION['customer_id']]);
$customer = $query->fetch();
if (!$customer) {
    unset($_SESSION['customer_id'], $_SESSION['customer_name']);
    go('customer-login.php');
}
$query = $pdo->prepare('SELECT id,invoice_no,period,amount,due_date,status,paid_at FROM invoices WHERE customer_id=? ORDER BY period DESC,due_date DESC');
$query->execute([$customer['id']]);
$invoices = $query->fetchAll();
$unpaidCount = 0;
$outstanding = 0;
foreach ($invoices as $invoice) if ($invoice['status'] === 'unpaid') { $unpaidCount++; $outstanding += (int)$invoice['amount']; }
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#2667e8"><link rel="manifest" href="manifest.json"><link rel="icon" href="assets/icon.svg" type="image/svg+xml"><link rel="apple-touch-icon" href="assets/icon.svg"><script src="assets/pwa.js" defer></script><title>Portal pelanggan · NetTagih</title><link rel="stylesheet" href="assets/style.css"></head><body>
<main class="main" style="margin-left:0"><header class="topbar"><div><span class="eyebrow">PORTAL PELANGGAN</span><h1>Halo, <?= e($customer['name']) ?></h1></div><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="logout"><button class="btn soft">Keluar</button></form></header><section class="content">
<div class="stats"><article class="stat"><div class="stat-icon blue">♙</div><span>Kode pelanggan</span><strong><?= e($customer['code']) ?></strong><small><?= e($customer['phone']) ?></small></article><article class="stat"><div class="stat-icon green">✓</div><span>Paket layanan</span><strong><?= e($customer['package_name']) ?></strong><small>Saldo deposit <?= rupiah((int)$customer['deposit_balance']) ?></small></article><article class="stat"><div class="stat-icon orange">▤</div><span>Tagihan belum dibayar</span><strong><?= $unpaidCount ?></strong><small>invoice menunggu pembayaran</small></article><article class="stat"><div class="stat-icon red">◉</div><span>Total tagihan tertunda</span><strong class="stat-money"><?= rupiah($outstanding) ?></strong><small>hubungi administrator untuk pembayaran</small></article></div>
<section class="panel"><div class="panel-head"><div><h2>Tagihan saya</h2><p>Invoice dan bukti pembayaran untuk akun Anda</p></div></div><?php if(!$invoices): ?><div class="empty"><strong>Belum ada invoice</strong><p>Invoice akan tampil setelah tagihan diterbitkan.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>NO. INVOICE</th><th>PERIODE</th><th>JATUH TEMPO</th><th>JUMLAH</th><th>STATUS</th><th>DIBAYAR</th><th>INVOICE</th></tr></thead><tbody><?php foreach($invoices as $invoice): ?><tr><td class="mono"><?= e($invoice['invoice_no']) ?></td><td><?= e(date('M Y',strtotime($invoice['period'].'-01'))) ?></td><td><?= e(date('d M Y',strtotime($invoice['due_date']))) ?></td><td class="amount"><?= rupiah((int)$invoice['amount']) ?></td><td><span class="badge <?= e($invoice['status']) ?>"><?= $invoice['status']==='paid' ? ($invoice['paid_at'] ? 'Lunas' : 'Bebas tagihan') : 'Belum dibayar' ?></span></td><td><?= $invoice['paid_at']?e(date('d M Y H:i',strtotime($invoice['paid_at']))):'—' ?></td><td><a class="action-link" href="invoice.php?id=<?= (int)$invoice['id'] ?>">Lihat / cetak</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
</section><footer class="app-footer"><span>&copy; <?= date("Y") ?> NetTagih</span><span>Versi <?= e(APP_VERSION) ?></span></footer></main></body></html>
