<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

if (!logged_in() && !isset($_SESSION['customer_id'])) go('customer-login.php');

$invoiceId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$query = db()->prepare('SELECT i.*,c.code,c.name,c.phone,c.address,c.package_name FROM invoices i JOIN customers c ON c.id=i.customer_id WHERE i.id=?');
$query->execute([$invoiceId ?: 0]);
$invoice = $query->fetch();
if (!$invoice) {
    http_response_code(404);
    exit('Invoice tidak ditemukan.');
}
if (!logged_in() && (int)$_SESSION['customer_id'] !== (int)$invoice['customer_id']) {
    http_response_code(404);
    exit('Invoice tidak ditemukan.');
}
$periodLabel = date('F Y', strtotime($invoice['period'] . '-01'));
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#2667e8"><link rel="manifest" href="manifest.json"><link rel="icon" href="assets/icon.svg" type="image/svg+xml"><link rel="apple-touch-icon" href="assets/icon.svg"><script src="assets/pwa.js" defer></script>
  <title>Invoice <?= e($invoice['invoice_no']) ?> · NetTagih</title>
  <style>
    *{box-sizing:border-box}body{margin:0;background:#f3f5f8;color:#202b3a;font:14px Arial,sans-serif}.toolbar{max-width:760px;margin:24px auto 12px;display:flex;justify-content:space-between}.toolbar a,.toolbar button{border:0;border-radius:6px;padding:10px 14px;background:#2667e8;color:#fff;text-decoration:none;font-size:13px;cursor:pointer}.sheet{max-width:760px;margin:0 auto 40px;padding:48px;background:#fff;box-shadow:0 4px 24px #1d2a3a12}.brand{font-size:20px;font-weight:700;color:#205ecb}.header{display:flex;justify-content:space-between;gap:24px;border-bottom:2px solid #e8edf3;padding-bottom:22px}.header h1{margin:0 0 8px;font-size:27px}.muted{color:#758397;font-size:12px;line-height:1.6}.number{text-align:right}.number strong{display:block;font-size:14px;margin-top:8px}.section{margin-top:28px}.section h2{margin:0 0 12px;font-size:13px;text-transform:uppercase;letter-spacing:.6px;color:#718097}.info{display:grid;grid-template-columns:1fr 1fr;gap:18px}.info strong{display:block;margin-bottom:5px}.details{width:100%;border-collapse:collapse;margin-top:24px}.details th,.details td{padding:13px 10px;border-bottom:1px solid #e8edf3;text-align:left}.details th{font-size:11px;color:#758397}.details td:last-child,.details th:last-child{text-align:right}.total{display:flex;justify-content:flex-end;gap:30px;margin-top:20px;font-size:17px;font-weight:700}.status{display:inline-block;border-radius:20px;padding:6px 11px;font-size:12px;background:#fff4dc;color:#a67313}.status.paid{background:#e9f8f1;color:#27815e}.note{margin-top:30px;padding:14px;background:#f7f9fc;border-radius:6px;font-size:12px;color:#718097}@media print{body{background:white}.toolbar{display:none}.sheet{margin:0 auto;padding:24px;box-shadow:none}}
  </style>
  <link rel="stylesheet" href="assets/invoice-responsive.css">
</head>
<body>
  <div class="toolbar"><a href="index.php?page=invoices">← Kembali ke tagihan</a><button onclick="window.print()">Cetak / Simpan PDF</button></div>
  <main class="sheet">
    <header class="header"><div><div class="brand">NetTagih</div><p class="muted">Invoice layanan internet</p></div><div class="number"><h1><?= $invoice['status']==='paid' && $invoice['paid_at'] ? 'Bukti pembayaran' : 'Invoice tagihan' ?></h1><span class="muted">No. Invoice</span><strong><?= e($invoice['invoice_no']) ?></strong></div></header>
    <section class="section info"><div><h2>Ditagihkan kepada</h2><strong><?= e($invoice['name']) ?></strong><div class="muted">Kode: <?= e($invoice['code']) ?><br>Telepon: <?= e($invoice['phone']) ?><br><?= nl2br(e($invoice['address'])) ?></div></div><div><h2>Informasi invoice</h2><div class="muted">Periode: <?= e($periodLabel) ?><br>Jatuh tempo: <?= e(date('d M Y',strtotime($invoice['due_date']))) ?><br><?php if($invoice['paid_at']): ?>Dibayar: <?= e(date('d M Y H:i',strtotime($invoice['paid_at']))) ?><?php endif; ?></div><p><span class="status <?= e($invoice['status']) ?>"><?= $invoice['status']==='paid' ? ($invoice['paid_at'] ? 'LUNAS' : 'BEBAS TAGIHAN') : 'BELUM DIBAYAR' ?></span></p></div></section>
    <section class="section"><table class="details"><thead><tr><th>DESKRIPSI</th><th>PAKET</th><th>PERIODE</th><th>JUMLAH</th></tr></thead><tbody><tr><td>Layanan internet bulanan</td><td><?= e($invoice['package_name']) ?></td><td><?= e($periodLabel) ?></td><td><?= rupiah((int)$invoice['base_amount']) ?></td></tr><?php if((int)$invoice['discount_percent']>0): ?><tr><td colspan="3">Diskon gangguan <?= (int)$invoice['discount_percent'] ?>% — <?= e($invoice['discount_reason']??'') ?></td><td>−<?= rupiah((int)$invoice['base_amount']-(int)$invoice['amount']) ?></td></tr><?php endif; ?></tbody></table><div class="total"><span>Total</span><span><?= rupiah((int)$invoice['amount']) ?></span></div></section>
    <p class="note">Dokumen ini diterbitkan oleh NetTagih. Status lunas menunjukkan pembayaran telah dicatat pada sistem. Bebas tagihan berarti tagihan mendapat diskon 100% karena gangguan layanan.</p>
  </main>
  <footer class="app-footer"><span>&copy; <?= date("Y") ?> NetTagih</span><span>Versi <?= e(APP_VERSION) ?></span></footer>
</body>
</html>
