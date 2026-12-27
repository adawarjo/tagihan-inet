<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/billing.php';

$page = $_GET['page'] ?? 'dashboard';
$error = '';

try {
    $pdo = db();
} catch (Throwable $ex) {
    http_response_code(500);
    exit('<h2>Database belum siap</h2><p>Impor <code>schema.sql</code>, lalu sesuaikan koneksi database di <code>config.php</code>.</p>');
}

if ($page === 'logout') { session_destroy(); go('index.php?page=login'); }
if ($page === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([trim($_POST['username'] ?? '')]);
    $user = $stmt->fetch();
    if ($user && password_verify($_POST['password'] ?? '', $user['password'])) {
        session_regenerate_id(true); $_SESSION['user_id'] = $user['id']; $_SESSION['name'] = $user['name']; go('index.php');
    }
    $error = 'Username atau kata sandi salah.';
}
if ($page === 'setup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) { go('index.php?page=login'); }
    $name = trim($_POST['name'] ?? ''); $username = trim($_POST['username'] ?? ''); $password = $_POST['password'] ?? '';
    if ($name && $username && strlen($password) >= 8) {
        $s = $pdo->prepare('INSERT INTO users (name,username,password) VALUES (?,?,?)'); $s->execute([$name,$username,password_hash($password,PASSWORD_DEFAULT)]);
        go('index.php?page=login&created=1');
    }
    $error = 'Isi semua kolom. Kata sandi minimal 8 karakter.';
}

$hasUser = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
if (!$hasUser && $page !== 'setup') go('index.php?page=setup');
if (!$hasUser && $page === 'setup') { render_auth('Buat akun administrator', true, $error); exit; }
if (!logged_in() && $page !== 'login') go('index.php?page=login');
if ($page === 'login') { render_auth('Masuk ke NetTagih', false, $error); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $data = [trim($_POST['code']),trim($_POST['name']),trim($_POST['phone']),trim($_POST['address']),trim($_POST['package_name']),(int)$_POST['monthly_fee'],(int)$_POST['due_day'],$_POST['status'] === 'inactive' ? 'inactive' : 'active'];
            $portalPassword = trim($_POST['portal_password'] ?? '');
            if ($portalPassword !== '' && strlen($portalPassword) < 8) throw new RuntimeException('Kata sandi portal minimal 8 karakter.');
            $portalHash = $portalPassword !== '' ? password_hash($portalPassword, PASSWORD_DEFAULT) : null;
            if ($id) { $q=$pdo->prepare('UPDATE customers SET code=?,name=?,phone=?,address=?,package_name=?,monthly_fee=?,due_day=?,status=?,portal_password=COALESCE(?,portal_password) WHERE id=?'); $q->execute([...$data,$portalHash,$id]); }
            else { $q=$pdo->prepare('INSERT INTO customers (code,name,phone,address,package_name,monthly_fee,due_day,status,portal_password) VALUES (?,?,?,?,?,?,?,?,?)'); $q->execute([...$data,$portalHash]); }
            go('index.php?page=customers&saved=1');
        }
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'delete') {
            $q=$pdo->prepare('DELETE FROM customers WHERE id=?'); $q->execute([(int)$_POST['id']]); go('index.php?page=customers&deleted=1');
        }
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'deposit') {
            $customerId = (int)($_POST['id'] ?? 0);
            $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000000000]]);
            if (!$customerId || $amount === false) throw new RuntimeException('Nominal deposit harus lebih dari Rp 0.');
            $pdo->beginTransaction();
            $q = $pdo->prepare('UPDATE customers SET deposit_balance=deposit_balance+? WHERE id=?');
            $q->execute([$amount, $customerId]);
            if (!$q->rowCount()) throw new RuntimeException('Pelanggan tidak ditemukan.');
            $q = $pdo->prepare("INSERT INTO wallet_transactions (customer_id,type,amount,description) VALUES (?,'deposit',?,'Penambahan deposit oleh administrator')");
            $q->execute([$customerId, $amount]);
            $pdo->commit();
            go('index.php?page=customers&deposited=1');
        }
        if ($page === 'invoices' && ($_POST['action'] ?? '') === 'generate') {
            $period = $_POST['period'] ?? date('Y-m');
            $count = generate_monthly_invoices($pdo, $period);
            go('index.php?page=invoices&generated='.$count);
        }
        if ($page === 'invoices' && ($_POST['action'] ?? '') === 'pay') {
            $paidDate = $_POST['paid_date'] ?? '';
            $paidDateObject = DateTime::createFromFormat('!Y-m-d', $paidDate);
            if (!$paidDateObject || $paidDateObject->format('Y-m-d') !== $paidDate) throw new RuntimeException('Tanggal pembayaran tidak valid.');
            $paidAt = $paidDate . ' ' . date('H:i:s');
            $q=$pdo->prepare("UPDATE invoices SET status='paid',paid_at=? WHERE id=? AND status='unpaid'"); $q->execute([$paidAt,(int)$_POST['id']]); go('index.php?page=invoices&paid=1');
        }
        if ($page === 'invoices' && ($_POST['action'] ?? '') === 'cancel_payment') {
            $invoiceId = (int)($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT customer_id,amount FROM invoices WHERE id=? AND status='paid' FOR UPDATE");
            $q->execute([$invoiceId]);
            $invoice = $q->fetch();
            if (!$invoice) throw new RuntimeException('Invoice ini tidak sedang berstatus lunas.');
            $q = $pdo->prepare("SELECT id,amount FROM wallet_transactions WHERE invoice_id=? AND type='invoice_payment' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$invoiceId]);
            $walletPayment = $q->fetch();
            if ($walletPayment) {
                $pdo->prepare('UPDATE customers SET deposit_balance=deposit_balance+? WHERE id=?')->execute([$walletPayment['amount'], $invoice['customer_id']]);
                $pdo->prepare("INSERT INTO wallet_transactions (customer_id,type,amount,description) VALUES (?,'deposit',?,'Pengembalian deposit karena pembayaran invoice dibatalkan')")
                    ->execute([$invoice['customer_id'], $walletPayment['amount']]);
            }
            $pdo->prepare("UPDATE invoices SET status='unpaid',paid_at=NULL WHERE id=?")->execute([$invoiceId]);
            $pdo->commit();
            go('index.php?page=invoices&cancelled=1');
        }
    } catch (Throwable $ex) { if ($pdo->inTransaction()) $pdo->rollBack(); $error = $ex instanceof PDOException && $ex->getCode()==='23000' ? 'Kode pelanggan sudah digunakan atau pelanggan masih memiliki tagihan/riwayat transaksi.' : $ex->getMessage(); }
}

function render_auth(string $title, bool $setup, string $error): void { ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($title) ?> · NetTagih</title><link rel="stylesheet" href="assets/style.css"></head><body class="auth-body"><main class="auth-card"><div class="brand-mark">N</div><p class="eyebrow">NETTAGIH · INTERNET BILLING</p><h1><?= e($title) ?></h1><p class="muted"><?= $setup ? 'Mulai dengan membuat akun administrator.' : 'Kelola pelanggan dan pembayaran internet Anda.' ?></p><?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><?php if($setup): ?><label>Nama administrator<input name="name" required></label><?php endif; ?><label>Username<input name="username" required autocomplete="username"></label><label>Kata sandi<input name="password" type="password" minlength="8" required autocomplete="<?= $setup?'new-password':'current-password' ?>"></label><button class="btn primary full"><?= $setup?'Buat akun':'Masuk' ?></button></form><?php if(!$setup): ?><p class="muted" style="margin-top:18px"><a href="customer-login.php">Login pelanggan</a></p><?php endif; ?></main></body></html><?php }

$stats = [
 'customers'=>(int)$pdo->query("SELECT COUNT(*) FROM customers WHERE status='active'")->fetchColumn(),
 'unpaid'=>(int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status='unpaid'")->fetchColumn(),
 'due'=>(int)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status='unpaid'")->fetchColumn(),
 'paid'=>(int)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status='paid' AND DATE_FORMAT(paid_at,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')")->fetchColumn(),
];
$customerSearch = trim($_GET['q'] ?? '');
$customerStatus = in_array($_GET['status'] ?? '', ['active','inactive'], true) ? $_GET['status'] : '';
$customerSql = 'SELECT * FROM customers WHERE 1=1';
$customerParams = [];
if ($customerSearch !== '') { $customerSql .= ' AND (name LIKE ? OR code LIKE ? OR phone LIKE ?)'; $pattern = '%' . $customerSearch . '%'; array_push($customerParams, $pattern, $pattern, $pattern); }
if ($customerStatus !== '') { $customerSql .= ' AND status=?'; $customerParams[] = $customerStatus; }
$customerSql .= ' ORDER BY created_at DESC';
$customerQuery = $pdo->prepare($customerSql);
$customerQuery->execute($customerParams);
$customers = $customerQuery->fetchAll();
$customerTotal = (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
$editCustomer = null;
if ($page==='customers' && isset($_GET['edit'])) { $q=$pdo->prepare('SELECT * FROM customers WHERE id=?'); $q->execute([(int)$_GET['edit']]); $editCustomer=$q->fetch(); }
$invoices = $pdo->query('SELECT i.*,c.code,c.name,c.phone FROM invoices i JOIN customers c ON c.id=i.customer_id ORDER BY i.period DESC,i.due_date DESC')->fetchAll();
$reportPeriod = $_GET['period'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $reportPeriod)) $reportPeriod = date('Y-m');
$reportQuery = $pdo->prepare("SELECT i.*,c.code,c.name,c.phone FROM invoices i JOIN customers c ON c.id=i.customer_id WHERE i.period=? ORDER BY i.due_date,c.name");
$reportQuery->execute([$reportPeriod]);
$reportInvoices = $reportQuery->fetchAll();
$reportSummaryQuery = $pdo->prepare("SELECT COUNT(*) AS total,COALESCE(SUM(amount),0) AS billed,COALESCE(SUM(CASE WHEN status='paid' THEN amount ELSE 0 END),0) AS collected,COALESCE(SUM(CASE WHEN status='unpaid' THEN amount ELSE 0 END),0) AS outstanding,SUM(status='paid') AS paid_count,SUM(status='unpaid') AS unpaid_count FROM invoices WHERE period=?");
$reportSummaryQuery->execute([$reportPeriod]);
$reportSummary = $reportSummaryQuery->fetch();
$customerReportQuery = $pdo->prepare("SELECT c.code,c.name,c.deposit_balance,COUNT(i.id) AS invoice_count,COALESCE(SUM(i.amount),0) AS billed,COALESCE(SUM(CASE WHEN i.status='paid' THEN i.amount ELSE 0 END),0) AS collected,COALESCE(SUM(CASE WHEN i.status='unpaid' THEN i.amount ELSE 0 END),0) AS outstanding FROM customers c LEFT JOIN invoices i ON i.customer_id=c.id AND i.period<=? GROUP BY c.id,c.code,c.name,c.deposit_balance ORDER BY c.name");
$customerReportQuery->execute([$reportPeriod]);
$customerReport = $customerReportQuery->fetchAll();
$cumulativeSummary = ['customers'=>count($customerReport),'invoices'=>0,'billed'=>0,'collected'=>0,'outstanding'=>0,'balance'=>0];
foreach ($customerReport as $customerTotal) {
    $cumulativeSummary['invoices'] += (int)$customerTotal['invoice_count'];
    $cumulativeSummary['billed'] += (int)$customerTotal['billed'];
    $cumulativeSummary['collected'] += (int)$customerTotal['collected'];
    $cumulativeSummary['outstanding'] += (int)$customerTotal['outstanding'];
    $cumulativeSummary['balance'] += (int)$customerTotal['deposit_balance'];
}
$depositHistory = $pdo->query("SELECT w.*,c.name,c.code FROM wallet_transactions w JOIN customers c ON c.id=w.customer_id WHERE w.type='deposit' ORDER BY w.created_at DESC,w.id DESC LIMIT 100")->fetchAll();
$cashFilter = ($_GET['filter'] ?? 'month') === 'range' ? 'range' : 'month';
$cashMonth = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $cashMonth)) $cashMonth = date('Y-m');
if ($cashFilter === 'month') {
    $cashStart = $cashMonth . '-01';
    $cashEnd = (new DateTimeImmutable($cashStart))->modify('first day of next month')->format('Y-m-d');
    $cashStartInput = $cashStart;
    $cashEndInput = (new DateTimeImmutable($cashEnd))->modify('-1 day')->format('Y-m-d');
} else {
    $cashStartInput = $_GET['start'] ?? date('Y-m-01');
    $cashEndInput = $_GET['end'] ?? date('Y-m-d');
    $cashStartObject = DateTime::createFromFormat('!Y-m-d', $cashStartInput);
    $cashEndObject = DateTime::createFromFormat('!Y-m-d', $cashEndInput);
    if (!$cashStartObject || $cashStartObject->format('Y-m-d') !== $cashStartInput) $cashStartInput = date('Y-m-01');
    if (!$cashEndObject || $cashEndObject->format('Y-m-d') !== $cashEndInput) $cashEndInput = date('Y-m-d');
    if ($cashStartInput > $cashEndInput) [$cashStartInput, $cashEndInput] = [$cashEndInput, $cashStartInput];
    $cashStart = $cashStartInput;
    $cashEnd = (new DateTimeImmutable($cashEndInput))->modify('+1 day')->format('Y-m-d');
}
$cashPeriodLabel = $cashFilter === 'month'
    ? date('F Y', strtotime($cashMonth . '-01'))
    : date('d M Y', strtotime($cashStartInput)) . ' – ' . date('d M Y', strtotime($cashEndInput));
$cashQuery = $pdo->prepare("SELECT cash_entries.created_at,cash_entries.code,cash_entries.name,cash_entries.description,cash_entries.amount FROM (SELECT w.created_at,c.code,c.name,w.description,w.amount FROM wallet_transactions w JOIN customers c ON c.id=w.customer_id WHERE w.type='deposit' AND w.description NOT LIKE 'Pengembalian deposit%' AND w.created_at>=? AND w.created_at<? UNION ALL SELECT i.paid_at AS created_at,c.code,c.name,CONCAT('Pembayaran invoice ',i.invoice_no) AS description,i.amount FROM invoices i JOIN customers c ON c.id=i.customer_id WHERE i.status='paid' AND i.paid_at>=? AND i.paid_at<? AND NOT EXISTS (SELECT 1 FROM wallet_transactions w WHERE w.invoice_id=i.id AND w.type='invoice_payment')) cash_entries ORDER BY cash_entries.created_at DESC");
$cashQuery->execute([$cashStart,$cashEnd,$cashStart,$cashEnd]);
$cashEntries = $cashQuery->fetchAll();
$cashTotal = array_sum(array_map(static fn(array $entry): int => (int)$entry['amount'], $cashEntries));
$recent = $pdo->query('SELECT i.*,c.name,c.code FROM invoices i JOIN customers c ON c.id=i.customer_id ORDER BY i.created_at DESC LIMIT 6')->fetchAll();
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e(ucfirst($page)) ?> · NetTagih</title><link rel="stylesheet" href="assets/style.css"></head><body class="<?= $page==='reports'?'reports-page':'' ?>">
<aside class="sidebar"><a class="logo" href="index.php"><span class="brand-mark">N</span><span>Net<span class="logo-light">Tagih</span><small>INTERNET BILLING</small></span></a><div class="nav-label">MENU UTAMA</div><nav><a class="<?= $page==='dashboard'?'active':'' ?>" href="index.php"><span>▦</span> Ringkasan</a><a class="<?= $page==='customers'?'active':'' ?>" href="index.php?page=customers"><span>♙</span> Pelanggan</a><a class="<?= $page==='invoices'?'active':'' ?>" href="index.php?page=invoices"><span>▤</span> Tagihan</a><a class="<?= $page==='reports'?'active':'' ?>" href="index.php?page=reports"><span>▧</span> Rekap tagihan</a><a class="<?= $page==='cash'?'active':'' ?>" href="index.php?page=cash"><span>↕</span> Riwayat kas</a></nav><div class="sidebar-bottom"><div class="profile"><div class="avatar"><?= e(strtoupper(substr($_SESSION['name']??'A',0,1))) ?></div><div><strong><?= e($_SESSION['name']??'Admin') ?></strong><small>Administrator</small></div><a class="logout" title="Keluar" href="index.php?page=logout">↗</a></div></div></aside>
<main class="main"><header class="topbar"><div><span class="eyebrow">PANEL ADMINISTRATOR</span><h1><?= $page==='dashboard'?'Ringkasan':($page==='customers'?'Pelanggan':($page==='reports'?'Rekap tagihan':($page==='cash'?'Riwayat kas':'Tagihan'))) ?></h1></div><div class="today">◷ &nbsp;<?= e(date('d M Y')) ?></div></header><section class="content">
<?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
<?php if(isset($_GET['saved'])): ?><div class="alert success">Data pelanggan berhasil disimpan.</div><?php endif; ?><?php if(isset($_GET['deleted'])): ?><div class="alert success">Pelanggan berhasil dihapus.</div><?php endif; ?><?php if(isset($_GET['deposited'])): ?><div class="alert success">Deposit berhasil ditambahkan.</div><?php endif; ?><?php if(isset($_GET['generated'])): ?><div class="alert success"><?= (int)$_GET['generated'] ?> tagihan baru berhasil dibuat.</div><?php endif; ?><?php if(isset($_GET['paid'])): ?><div class="alert success">Pembayaran berhasil dicatat.</div><?php endif; ?><?php if(isset($_GET['cancelled'])): ?><div class="alert success">Pembayaran dibatalkan dan tagihan dikembalikan menjadi belum dibayar.</div><?php endif; ?>
<?php if($page==='dashboard'): ?>
<div class="welcome"><div><p class="eyebrow">DASHBOARD</p><h2>Halo, <?= e($_SESSION['name']??'Admin') ?> 👋</h2><p>Berikut ringkasan operasional layanan internet Anda.</p></div><a class="btn white" href="index.php?page=invoices">Lihat tagihan <span>→</span></a></div>
<div class="stats"><article class="stat"><div class="stat-icon blue">♙</div><span>Pelanggan aktif</span><strong><?= $stats['customers'] ?></strong><small>pelanggan terdaftar aktif</small></article><article class="stat"><div class="stat-icon orange">▤</div><span>Tagihan belum dibayar</span><strong><?= $stats['unpaid'] ?></strong><small>invoice menunggu pembayaran</small></article><article class="stat"><div class="stat-icon red">◉</div><span>Total piutang</span><strong class="stat-money"><?= rupiah($stats['due']) ?></strong><small>dari tagihan belum lunas</small></article><article class="stat"><div class="stat-icon green">✓</div><span>Penerimaan bulan ini</span><strong class="stat-money"><?= rupiah($stats['paid']) ?></strong><small>pembayaran berhasil diterima</small></article></div>
<section class="panel"><div class="panel-head"><div><h2>Tagihan terbaru</h2><p>Aktivitas tagihan yang baru dibuat</p></div><a class="text-link" href="index.php?page=invoices">Semua tagihan →</a></div><?php if(!$recent): ?><div class="empty"><div>▤</div><strong>Belum ada tagihan</strong><p>Buat tagihan bulanan dari menu Tagihan.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>NO. INVOICE</th><th>PELANGGAN</th><th>PERIODE</th><th>JATUH TEMPO</th><th>JUMLAH</th><th>STATUS</th></tr></thead><tbody><?php foreach($recent as $i): ?><tr><td class="mono"><?= e($i['invoice_no']) ?></td><td><strong><?= e($i['name']) ?></strong><small class="subcell"><?= e($i['code']) ?></small></td><td><?= e(date('M Y',strtotime($i['period'].'-01'))) ?></td><td><?= e(date('d M Y',strtotime($i['due_date']))) ?></td><td class="amount"><?= rupiah($i['amount']) ?></td><td><span class="badge <?= $i['status'] ?>"><?= $i['status']==='paid'?'Lunas':'Belum dibayar' ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif($page==='customers'): ?>
<div class="split"><section class="panel form-panel"><div class="panel-head"><div><h2><?= $editCustomer?'Edit pelanggan':'Tambah pelanggan' ?></h2><p>Informasi layanan dan kontak pelanggan</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($editCustomer['id']??0) ?>"><label>Kode pelanggan<input name="code" placeholder="PLG-001" value="<?= e($editCustomer['code']??'') ?>" required></label><label>Nama pelanggan<input name="name" value="<?= e($editCustomer['name']??'') ?>" required></label><label>Nomor telepon<input name="phone" value="<?= e($editCustomer['phone']??'') ?>" required></label><label>Paket internet<input name="package_name" placeholder="Home 30 Mbps" value="<?= e($editCustomer['package_name']??'') ?>" required></label><label>Biaya per bulan (Rp)<input name="monthly_fee" type="number" min="0" value="<?= e((string)($editCustomer['monthly_fee']??0)) ?>" required></label><label>Tanggal jatuh tempo<input name="due_day" type="number" min="1" max="28" value="<?= e((string)($editCustomer['due_day']??10)) ?>" required></label><label class="wide">Alamat<textarea name="address" rows="3" required><?= e($editCustomer['address']??'') ?></textarea></label><label>Status<select name="status"><option value="active" <?= ($editCustomer['status']??'active')==='active'?'selected':'' ?>>Aktif</option><option value="inactive" <?= ($editCustomer['status']??'')==='inactive'?'selected':'' ?>>Nonaktif</option></select></label><label>Kata sandi portal pelanggan<input name="portal_password" type="password" minlength="8" autocomplete="new-password" placeholder="<?= $editCustomer?'Kosongkan agar tetap sama':'Minimal 8 karakter' ?>"></label><p class="wide muted">Username portal adalah kode pelanggan. Isi kata sandi untuk mengaktifkan atau mengganti akses login.</p><div class="wide form-actions"><button class="btn primary">Simpan pelanggan</button><?php if($editCustomer): ?><a class="btn soft" href="index.php?page=customers">Batal</a><?php endif; ?></div></form></section>
<section class="panel customer-list"><div class="panel-head"><div><h2>Daftar pelanggan</h2><p>Menampilkan <?= count($customers) ?> dari <?= $customerTotal ?> pelanggan</p></div></div><form method="get" class="customer-filter"><input type="hidden" name="page" value="customers"><input name="q" value="<?= e($customerSearch) ?>" placeholder="Cari nama, kode, atau telepon"><select name="status"><option value="">Semua status</option><option value="active" <?= $customerStatus==='active'?'selected':'' ?>>Aktif</option><option value="inactive" <?= $customerStatus==='inactive'?'selected':'' ?>>Nonaktif</option></select><button class="btn soft">Cari</button><?php if($customerSearch!=='' || $customerStatus!==''): ?><a class="action-link" href="index.php?page=customers">Reset</a><?php endif; ?></form><?php if(!$customers): ?><div class="empty"><div>♙</div><strong>Belum ada pelanggan</strong><p>Tambahkan pelanggan pertama Anda.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>PELANGGAN</th><th>PAKET</th><th>BIAYA / BLN</th><th>DEPOSIT</th><th>STATUS</th><th>AKSI</th></tr></thead><tbody><?php foreach($customers as $c): ?><tr><td><strong><?= e($c['name']) ?></strong><small class="subcell"><?= e($c['code']) ?> · <?= e($c['phone']) ?></small></td><td><?= e($c['package_name']) ?></td><td class="amount"><?= rupiah($c['monthly_fee']) ?></td><td><strong><?= rupiah($c['deposit_balance']) ?></strong><form method="post" class="deposit-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="deposit"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input name="amount" type="number" min="1" max="2000000000" placeholder="Nominal Rp" required><button class="action-link button-link">＋ Deposit</button></form></td><td><span class="badge <?= $c['status']==='active'?'paid':'inactive' ?>"><?= $c['status']==='active'?'Aktif':'Nonaktif' ?></span></td><td><a class="action-link" href="index.php?page=customers&edit=<?= (int)$c['id'] ?>">Edit</a><form method="post" class="inline-form confirm-action-form" data-confirm-title="Hapus pelanggan?" data-confirm-text="Tindakan ini tidak dapat dibatalkan."><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="action-link button-link danger-link">Hapus</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section></div>
<section class="panel"><div class="panel-head"><div><h2>Riwayat deposit</h2><p>Penambahan dan pengembalian deposit terbaru, maksimal 100 transaksi</p></div></div><?php if(!$depositHistory): ?><div class="empty"><strong>Belum ada riwayat deposit</strong><p>Transaksi deposit akan muncul di sini.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>TANGGAL & WAKTU</th><th>PELANGGAN</th><th>KETERANGAN</th><th>NOMINAL</th></tr></thead><tbody><?php foreach($depositHistory as $d): ?><tr><td><?= e(date('d M Y H:i',strtotime($d['created_at']))) ?></td><td><strong><?= e($d['name']) ?></strong><small class="subcell"><?= e($d['code']) ?></small></td><td><?= e($d['description']) ?></td><td class="amount"><?= rupiah($d['amount']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif($page==='invoices'): ?>
<section class="panel invoice-tools"><div><h2>Tagihan bulanan</h2><p>Generate manual untuk semua pelanggan aktif jika cron belum berjalan. Invoice duplikat dilewati.</p></div><form method="post" class="generate-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="generate"><label>Periode<input type="month" name="period" value="<?= e($_GET['period']??date('Y-m')) ?>" required></label><button class="btn primary">＋ Generate manual</button></form></section>
<section class="panel"><div class="panel-head"><div><h2>Semua tagihan</h2><p><?= count($invoices) ?> invoice tercatat</p></div></div><?php if(!$invoices): ?><div class="empty"><div>▤</div><strong>Belum ada tagihan</strong><p>Pilih periode lalu klik “Buat tagihan”.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>NO. INVOICE</th><th>PELANGGAN</th><th>PERIODE</th><th>JATUH TEMPO</th><th>JUMLAH</th><th>STATUS</th><th>AKSI</th></tr></thead><tbody><?php foreach($invoices as $i): ?><tr><td class="mono"><?= e($i['invoice_no']) ?></td><td><strong><?= e($i['name']) ?></strong><small class="subcell"><?= e($i['code']) ?> · <?= e($i['phone']) ?></small></td><td><?= e(date('M Y',strtotime($i['period'].'-01'))) ?></td><td><?= e(date('d M Y',strtotime($i['due_date']))) ?></td><td class="amount"><?= rupiah($i['amount']) ?></td><td><span class="badge <?= $i['status'] ?>"><?= $i['status']==='paid'?'Lunas':'Belum dibayar' ?></span></td><td><a class="action-link" href="invoice.php?id=<?= (int)$i['id'] ?>">Bukti invoice</a><br><?php if($i['status']==='unpaid'): ?><form method="post" class="payment-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="pay"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><input type="hidden" name="paid_date" value="<?= e(date('Y-m-d')) ?>"><button type="submit" class="action-link button-link">Catat bayar</button></form><?php else: ?><form method="post" class="confirm-action-form" data-confirm-title="Batalkan pembayaran?" data-confirm-text="Status invoice akan dikembalikan menjadi belum dibayar."><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="cancel_payment"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><button class="action-link button-link">Batal bayar</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif($page==='reports'): ?>
<section class="panel invoice-tools"><div><h2>Rekap tagihan bulanan</h2><p>Ringkasan invoice berdasarkan periode tagihan.</p></div><form method="get" class="generate-form"><input type="hidden" name="page" value="reports"><label>Periode<input type="month" name="period" value="<?= e($reportPeriod) ?>" required></label><button class="btn primary">Tampilkan rekap</button></form></section>
<div class="stats"><article class="stat"><span>Total invoice</span><strong><?= (int)$reportSummary['total'] ?></strong><small><?= e(date('F Y',strtotime($reportPeriod.'-01'))) ?></small></article><article class="stat"><span>Total tagihan</span><strong class="stat-money"><?= rupiah((int)$reportSummary['billed']) ?></strong><small><?= (int)$reportSummary['paid_count'] ?> lunas · <?= (int)$reportSummary['unpaid_count'] ?> belum dibayar</small></article><article class="stat"><span>Sudah dibayar</span><strong class="stat-money"><?= rupiah((int)$reportSummary['collected']) ?></strong><small>total invoice lunas</small></article><article class="stat"><span>Sisa tagihan</span><strong class="stat-money"><?= rupiah((int)$reportSummary['outstanding']) ?></strong><small>total invoice belum lunas</small></article></div>
<section class="panel"><div class="panel-head"><div><h2>Rincian invoice</h2><p><?= count($reportInvoices) ?> invoice pada periode ini</p></div><button class="btn soft" type="button" onclick="printReport('monthly')">Cetak rekap</button></div><?php if(!$reportInvoices): ?><div class="empty"><strong>Tidak ada tagihan pada periode ini</strong><p>Pilih periode lain atau buat tagihan terlebih dahulu.</p></div><?php else: ?><div class="table-wrap report-print-table"><table><thead><tr><th>NO. INVOICE</th><th>PELANGGAN</th><th>JATUH TEMPO</th><th>JUMLAH</th><th>STATUS</th><th>TANGGAL BAYAR</th><th>BUKTI</th></tr></thead><tbody><?php foreach($reportInvoices as $i): ?><tr><td class="mono"><?= e($i['invoice_no']) ?></td><td><strong><?= e($i['name']) ?></strong><small class="subcell"><?= e($i['code']) ?></small></td><td><?= e(date('d M Y',strtotime($i['due_date']))) ?></td><td class="amount"><?= rupiah($i['amount']) ?></td><td><span class="badge <?= $i['status'] ?>"><?= $i['status']==='paid'?'Lunas':'Belum dibayar' ?></span></td><td><?= $i['paid_at']?e(date('d M Y H:i',strtotime($i['paid_at']))):'—' ?></td><td><a class="action-link" href="invoice.php?id=<?= (int)$i['id'] ?>">Lihat / cetak</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="panel"><div class="panel-head"><div><h2>Rekap keseluruhan per pelanggan</h2><p>Akumulasi tagihan sampai <?= e(date('F Y',strtotime($reportPeriod.'-01'))) ?></p></div><button class="btn soft" type="button" onclick="printReport('customer')">Cetak rekap pelanggan</button></div><div class="stats cumulative-stats"><article class="stat"><span>Total pelanggan</span><strong><?= $cumulativeSummary['customers'] ?></strong></article><article class="stat"><span>Total invoice</span><strong><?= $cumulativeSummary['invoices'] ?></strong></article><article class="stat"><span>Total tagihan</span><strong class="stat-money"><?= rupiah($cumulativeSummary['billed']) ?></strong></article><article class="stat"><span>Sudah dibayar</span><strong class="stat-money"><?= rupiah($cumulativeSummary['collected']) ?></strong></article><article class="stat"><span>Sisa tagihan</span><strong class="stat-money"><?= rupiah($cumulativeSummary['outstanding']) ?></strong></article></div><div class="table-wrap customer-report-print-table"><table><thead><tr><th>KODE</th><th>PELANGGAN</th><th>JUMLAH INVOICE</th><th>TOTAL TAGIHAN</th><th>SUDAH DIBAYAR</th><th>SISA TAGIHAN</th><th>SISA SALDO</th></tr></thead><tbody><?php foreach($customerReport as $customerTotal): ?><tr><td class="mono"><?= e($customerTotal['code']) ?></td><td><strong><?= e($customerTotal['name']) ?></strong></td><td><?= (int)$customerTotal['invoice_count'] ?></td><td class="amount"><?= rupiah((int)$customerTotal['billed']) ?></td><td class="amount"><?= rupiah((int)$customerTotal['collected']) ?></td><td class="amount"><?= rupiah((int)$customerTotal['outstanding']) ?></td><td class="amount"><?= rupiah((int)$customerTotal['deposit_balance']) ?></td></tr><?php endforeach; ?><tr class="report-grand-total"><td colspan="2"><strong>TOTAL KESELURUHAN</strong></td><td><strong><?= $cumulativeSummary['invoices'] ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['billed']) ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['collected']) ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['outstanding']) ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['balance']) ?></strong></td></tr></tbody></table></div></section>
<script>function printReport(type){document.body.dataset.printReport=type;window.print()}window.addEventListener('afterprint',()=>{delete document.body.dataset.printReport})</script>
<?php elseif($page==='cash'): ?>
<section class="panel invoice-tools"><div><h2>Riwayat kas harian</h2><p>Kas masuk dari penambahan deposit dan pembayaran invoice langsung.</p></div><form method="get" class="generate-form cash-filter-form"><input type="hidden" name="page" value="cash"><label>Jenis filter<select name="filter" id="cash-filter-type" onchange="toggleCashFilter()"><option value="month" <?= $cashFilter==='month'?'selected':'' ?>>Bulanan</option><option value="range" <?= $cashFilter==='range'?'selected':'' ?>>Rentang tanggal</option></select></label><label class="cash-month-field" <?= $cashFilter==='range'?'hidden':'' ?>>Bulan<input type="month" name="month" value="<?= e($cashMonth) ?>"></label><label class="cash-range-field" <?= $cashFilter!=='range'?'hidden':'' ?>>Dari<input type="date" name="start" value="<?= e($cashStartInput) ?>"></label><label class="cash-range-field" <?= $cashFilter!=='range'?'hidden':'' ?>>Sampai<input type="date" name="end" value="<?= e($cashEndInput) ?>"></label><button class="btn primary">Tampilkan</button></form></section>
<div class="stats"><article class="stat"><span>Total kas masuk</span><strong class="stat-money"><?= rupiah($cashTotal) ?></strong><small><?= e($cashPeriodLabel) ?></small></article><article class="stat"><span>Jumlah transaksi</span><strong><?= count($cashEntries) ?></strong><small>transaksi kas masuk</small></article></div>
<section class="panel"><div class="panel-head"><div><h2>Transaksi kas masuk</h2><p><?= count($cashEntries) ?> transaksi pada <?= e($cashPeriodLabel) ?></p></div></div><?php if(!$cashEntries): ?><div class="empty"><strong>Belum ada transaksi kas</strong><p>Pilih bulan atau rentang tanggal lain untuk melihat riwayat kas.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>TANGGAL & WAKTU</th><th>PELANGGAN</th><th>KETERANGAN</th><th>KAS MASUK</th></tr></thead><tbody><?php foreach($cashEntries as $entry): ?><tr><td><?= e(date('d M Y H:i',strtotime($entry['created_at']))) ?></td><td><strong><?= e($entry['name']) ?></strong><small class="subcell"><?= e($entry['code']) ?></small></td><td><?= e($entry['description']) ?></td><td class="amount"><?= rupiah((int)$entry['amount']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<script>function toggleCashFilter(){const range=document.getElementById('cash-filter-type').value==='range';document.querySelectorAll('.cash-month-field').forEach(el=>el.hidden=range);document.querySelectorAll('.cash-range-field').forEach(el=>el.hidden=!range)}</script>
<?php else: ?><div class="empty"><strong>Halaman tidak ditemukan</strong></div><?php endif; ?></section></main>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script><script>document.querySelectorAll('.confirm-action-form').forEach(form=>form.addEventListener('submit',async event=>{event.preventDefault();if(!window.Swal){form.submit();return}const result=await Swal.fire({icon:'warning',title:form.dataset.confirmTitle,text:form.dataset.confirmText,showCancelButton:true,confirmButtonText:'Ya, lanjutkan',cancelButtonText:'Batal',confirmButtonColor:'#dc3545'});if(result.isConfirmed)form.submit()}));document.querySelectorAll('.payment-form').forEach(form=>form.addEventListener('submit',async event=>{event.preventDefault();if(!window.Swal){form.submit();return}const dateInput=form.querySelector('[name="paid_date"]');const result=await Swal.fire({title:'Catat pembayaran?',text:'Pilih tanggal pembayaran invoice.',input:'date',inputValue:dateInput.value,showCancelButton:true,confirmButtonText:'Catat pembayaran',cancelButtonText:'Batal',inputValidator:value=>value?undefined:'Tanggal pembayaran wajib diisi.'});if(result.isConfirmed){dateInput.value=result.value;form.submit()}}))</script></body></html>
