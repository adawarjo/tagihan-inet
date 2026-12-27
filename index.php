<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/billing.php';

function next_customer_code(PDO $pdo): string {
    $codes=$pdo->query("SELECT code FROM customers WHERE code LIKE 'PLG-%'")->fetchAll(PDO::FETCH_COLUMN);
    $max=0;
    foreach($codes as $code){if(preg_match('/^PLG-(\d+)$/',(string)$code,$match))$max=max($max,(int)$match[1]);}
    do {$candidate='PLG-'.str_pad((string)++$max,3,'0',STR_PAD_LEFT);$check=$pdo->prepare('SELECT 1 FROM customers WHERE code=? LIMIT 1');$check->execute([$candidate]);} while($check->fetchColumn());
    return $candidate;
}

function whatsapp_invoice_link(array $invoice): string {
    $phone=preg_replace('/\D+/','',(string)($invoice['phone']??''));
    if(str_starts_with($phone,'0'))$phone='62'.substr($phone,1);
    elseif(str_starts_with($phone,'8'))$phone='62'.$phone;
    $status=$invoice['status']==='paid'?($invoice['paid_at']?'Lunas':'Bebas tagihan'):'Belum dibayar';
    $message="Halo ".(string)$invoice['name'].", berikut informasi invoice layanan internet Anda.\n\n".
        "No. invoice: ".(string)$invoice['invoice_no']."\n".
        "Periode: ".date('M Y',strtotime((string)$invoice['period'].'-01'))."\n".
        "Nominal: ".rupiah((int)$invoice['amount'])."\n".
        "Jatuh tempo: ".date('d M Y',strtotime((string)$invoice['due_date']))."\n".
        "Status: ".$status;
    return 'https://wa.me/'.($phone!==''?$phone:'').'?text='.rawurlencode($message);
}

function whatsapp_isp_payment_link(array $payment): string {
    $partial=$payment['bill_amount']!==null&&(int)$payment['bill_amount']>(int)$payment['amount'];
    $message="Halo, konfirmasi setoran ISP ".(string)$payment['provider'].".\n\n".
        "Tanggal: ".date('d M Y',strtotime((string)$payment['paid_at']))."\n".
        "Nominal disetor: ".rupiah((int)$payment['amount'])."\n".
        "Metode: ".($payment['method']==='transfer'?'Transfer':'Tunai')."\n".
        "Status: ".($partial?'Sebagian, sisa '.rupiah((int)$payment['bill_amount']-(int)$payment['amount']):'Lunas');
    if(!empty($payment['note']))$message.="\nKeterangan: ".(string)$payment['note'];
    return 'https://wa.me/?text='.rawurlencode($message);
}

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

$pdo->exec("CREATE TABLE IF NOT EXISTS packages (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(80) NOT NULL UNIQUE,monthly_fee INT UNSIGNED NOT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("INSERT IGNORE INTO packages (name,monthly_fee) SELECT package_name,MIN(monthly_fee) FROM customers WHERE package_name<>'' GROUP BY package_name");
$pdo->exec("CREATE TABLE IF NOT EXISTS isp_payments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,provider VARCHAR(100) NOT NULL,amount BIGINT UNSIGNED NOT NULL,category VARCHAR(20) NOT NULL DEFAULT 'isp',bill_amount BIGINT UNSIGNED NULL,method ENUM('transfer','cash') NOT NULL,paid_at DATE NOT NULL,note VARCHAR(255) NULL,created_by INT UNSIGNED NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX idx_isp_payments_paid_at (paid_at))");
if(!$pdo->query("SHOW COLUMNS FROM isp_payments LIKE 'category'")->fetch())$pdo->exec("ALTER TABLE isp_payments ADD category VARCHAR(20) NOT NULL DEFAULT 'isp'");
if(!$pdo->query("SHOW COLUMNS FROM isp_payments LIKE 'bill_amount'")->fetch())$pdo->exec('ALTER TABLE isp_payments ADD bill_amount BIGINT UNSIGNED NULL');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if ($page === 'isp' && ($_POST['action'] ?? '') === 'isp_payment') {
            $provider=trim((string)($_POST['provider']??''));
            $amount=filter_var($_POST['amount']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2000000000]]);
            $method=(string)($_POST['method']??'');
            $category=(string)($_POST['category']??'isp');
            $paidAt=(string)($_POST['paid_at']??'');
            $paidDate=DateTime::createFromFormat('!Y-m-d',$paidAt);
            $note=trim((string)($_POST['note']??''));
            $billAmount=null;
            if(!in_array($category,['isp','repair','equipment','other'],true))throw new RuntimeException('Pilih jenis pengeluaran yang tersedia.');
            if($category==='isp'&&($_POST['partial']??'')==='1'){$billAmount=filter_var($_POST['bill_amount']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2000000000]]);if($billAmount===false||$amount===false||$billAmount<$amount)throw new RuntimeException('Total tagihan harus sama atau lebih besar dari nominal yang disetor.');}
            if($provider===''||strlen($provider)>100||$amount===false||!in_array($method,['transfer','cash'],true)||!$paidDate||$paidDate->format('Y-m-d')!==$paidAt||strlen($note)>255)throw new RuntimeException('Lengkapi nama, nominal, tanggal, dan metode pembayaran dengan benar.');
            $q=$pdo->prepare('INSERT INTO isp_payments (provider,amount,category,bill_amount,method,paid_at,note,created_by) VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([$provider,$amount,$category,$billAmount,$method,$paidAt,$note!==''?$note:null,$_SESSION['user_id']??null]);
            go('index.php?page=isp&saved=1');
        }
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'package_add') {
            $packageName=trim((string)($_POST['package_name']??''));
            $packageFee=filter_var($_POST['package_fee']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2000000000]]);
            if($packageName===''||strlen($packageName)>80||$packageFee===false)throw new RuntimeException('Nama paket dan biaya bulanan wajib diisi dengan benar.');
            $q=$pdo->prepare('INSERT INTO packages (name,monthly_fee) VALUES (?,?)');$q->execute([$packageName,$packageFee]);
            go('index.php?page=customers&package_added=1');
        }
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'package_update') {
            $packageId=(int)($_POST['package_id']??0);
            $packageName=trim((string)($_POST['package_name']??''));
            $packageFee=filter_var($_POST['package_fee']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2000000000]]);
            if(!$packageId||$packageName===''||strlen($packageName)>80||$packageFee===false)throw new RuntimeException('Nama paket dan biaya bulanan wajib diisi dengan benar.');
            $pdo->beginTransaction();
            $old=$pdo->prepare('SELECT name FROM packages WHERE id=? FOR UPDATE');$old->execute([$packageId]);$oldName=$old->fetchColumn();
            if($oldName===false)throw new RuntimeException('Referensi paket tidak ditemukan.');
            $pdo->prepare('UPDATE packages SET name=?,monthly_fee=? WHERE id=?')->execute([$packageName,$packageFee,$packageId]);
            $pdo->prepare('UPDATE customers SET package_name=?,monthly_fee=? WHERE package_name=?')->execute([$packageName,$packageFee,$oldName]);
            $pdo->commit();
            go('index.php?page=customers&package_updated=1');
        }
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $data = [$id ? trim($_POST['code']) : next_customer_code($pdo),trim($_POST['name']),trim($_POST['phone']),trim($_POST['address']),trim($_POST['package_name']),(int)$_POST['monthly_fee'],(int)$_POST['due_day'],$_POST['status'] === 'inactive' ? 'inactive' : 'active'];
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
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'edit_deposit') {
            $transactionId = (int)($_POST['id'] ?? 0);
            $newAmount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000000000]]);
            if (!$transactionId || $newAmount === false) throw new RuntimeException('Nominal deposit harus antara Rp 1 dan Rp 2.000.000.000.');
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT w.customer_id,w.amount,w.voided_at,c.deposit_balance,COALESCE((SELECT SUM(a.adjustment_amount) FROM deposit_adjustments a WHERE a.wallet_transaction_id=w.id),0) AS adjustment_total FROM wallet_transactions w JOIN customers c ON c.id=w.customer_id WHERE w.id=? AND w.type='deposit' AND w.description='Penambahan deposit oleh administrator' FOR UPDATE");
            $q->execute([$transactionId]);
            $deposit = $q->fetch();
            if (!$deposit) throw new RuntimeException('Riwayat deposit tidak ditemukan atau tidak dapat diedit.');
            if ($deposit['voided_at']) throw new RuntimeException('Setoran ini sudah dihapus.');
            $effectiveAmount = (int)$deposit['amount'] + (int)$deposit['adjustment_total'];
            $delta = (int)$newAmount - $effectiveAmount;
            $adjustedBalance = (int)$deposit['deposit_balance'] + $delta;
            if ($adjustedBalance < 0) throw new RuntimeException('Saldo deposit sudah terpakai. Nominal koreksi ini akan membuat saldo pelanggan negatif.');
            $pdo->prepare('UPDATE customers SET deposit_balance=? WHERE id=?')->execute([$adjustedBalance,$deposit['customer_id']]);
            $audit = $pdo->prepare("INSERT INTO deposit_adjustments (wallet_transaction_id,customer_id,adjustment_amount,old_amount,new_amount,action,reason,admin_user_id) VALUES (?,?,?,?,?,'edit',?,?)");
            $audit->execute([$transactionId,$deposit['customer_id'],$delta,$effectiveAmount,$newAmount,'Koreksi setoran deposit oleh administrator',(int)$_SESSION['user_id']]);
            $pdo->commit();
            go('index.php?page=customers&deposit_updated=1');
        }
        if ($page === 'customers' && ($_POST['action'] ?? '') === 'delete_deposit') {
            $transactionId = (int)($_POST['id'] ?? 0);
            if (!$transactionId) throw new RuntimeException('Riwayat deposit tidak valid.');
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT w.customer_id,w.amount,w.voided_at,c.deposit_balance,COALESCE((SELECT SUM(a.adjustment_amount) FROM deposit_adjustments a WHERE a.wallet_transaction_id=w.id),0) AS adjustment_total FROM wallet_transactions w JOIN customers c ON c.id=w.customer_id WHERE w.id=? AND w.type='deposit' AND w.description='Penambahan deposit oleh administrator' FOR UPDATE");
            $q->execute([$transactionId]);
            $deposit = $q->fetch();
            if (!$deposit) throw new RuntimeException('Riwayat deposit tidak ditemukan atau tidak dapat dihapus.');
            if ($deposit['voided_at']) throw new RuntimeException('Setoran ini sudah dihapus.');
            $effectiveAmount = (int)$deposit['amount'] + (int)$deposit['adjustment_total'];
            $adjustedBalance = (int)$deposit['deposit_balance'] - $effectiveAmount;
            if ($adjustedBalance < 0) throw new RuntimeException('Saldo deposit sudah terpakai. Riwayat ini tidak dapat dihapus karena saldo akan menjadi negatif.');
            $pdo->prepare('UPDATE customers SET deposit_balance=? WHERE id=?')->execute([$adjustedBalance,$deposit['customer_id']]);
            $pdo->prepare('UPDATE wallet_transactions SET voided_at=NOW(),voided_by=? WHERE id=?')->execute([(int)$_SESSION['user_id'],$transactionId]);
            $audit = $pdo->prepare("INSERT INTO deposit_adjustments (wallet_transaction_id,customer_id,adjustment_amount,old_amount,new_amount,action,reason,admin_user_id) VALUES (?,?,?, ?,0,'delete',?,?)");
            $audit->execute([$transactionId,$deposit['customer_id'],-$effectiveAmount,$effectiveAmount,'Setoran deposit dihapus oleh administrator',(int)$_SESSION['user_id']]);
            $pdo->commit();
            go('index.php?page=customers&deposit_deleted=1');
        }
        if ($page === 'invoices' && ($_POST['action'] ?? '') === 'generate') {
            $period = $_POST['period'] ?? date('Y-m');
            $count = generate_monthly_invoices($pdo, $period);
            go('index.php?page=invoices&generated='.$count);
        }
        if ($page === 'invoices' && ($_POST['action'] ?? '') === 'outage_discount') {
            $customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $period = is_string($_POST['period'] ?? null) ? $_POST['period'] : '';
            $discountPercent = filter_var($_POST['discount_percent'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
            $reason = trim(is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '');
            if ($customerId === false || !preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $period)) throw new RuntimeException('Pelanggan atau periode diskon tidak valid.');
            if ($discountPercent === false) throw new RuntimeException('Diskon harus antara 0% dan 100%.');
            if ($discountPercent > 0 && $reason === '') throw new RuntimeException('Keterangan gangguan wajib diisi untuk diskon di atas 0%.');
            if (strlen($reason) > 180) throw new RuntimeException('Keterangan maksimal 180 karakter.');
            $pdo->beginTransaction();
            $customerQuery = $pdo->prepare('SELECT id FROM customers WHERE id=? FOR UPDATE');
            $customerQuery->execute([$customerId]);
            if (!$customerQuery->fetchColumn()) throw new RuntimeException('Pelanggan tidak ditemukan.');
            $invoiceQuery = $pdo->prepare('SELECT id,base_amount,paid_at FROM invoices WHERE customer_id=? AND period=? FOR UPDATE');
            $invoiceQuery->execute([$customerId, $period]);
            $invoice = $invoiceQuery->fetch();
            if ($invoice && $invoice['paid_at'] !== null) throw new RuntimeException('Diskon hanya bisa diterapkan sebelum invoice dibayar.');
            $reasonValue = $discountPercent > 0 ? $reason : 'Diskon gangguan dihapus';
            $discountSave = $pdo->prepare('INSERT INTO outage_discounts (customer_id,period,discount_percent,reason) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE discount_percent=VALUES(discount_percent),reason=VALUES(reason)');
            $discountSave->execute([$customerId, $period, $discountPercent, $reasonValue]);
            if ($invoice) {
                $baseAmount = (int)$invoice['base_amount'];
                $amount = max(0, $baseAmount - (int)round($baseAmount * $discountPercent / 100));
                $status = $amount === 0 ? 'paid' : 'unpaid';
                $invoiceUpdate = $pdo->prepare('UPDATE invoices SET discount_percent=?,discount_reason=?,amount=?,status=?,paid_at=NULL WHERE id=?');
                $invoiceUpdate->execute([$discountPercent, $discountPercent > 0 ? $reason : null, $amount, $status, $invoice['id']]);
            }
            $pdo->commit();
            go('index.php?page=invoices&discount_saved=1&period='.urlencode($period));
        }
        if ($page === 'invoices' && ($_POST['action'] ?? '') === 'pay') {
            $paidDate = $_POST['paid_date'] ?? '';
            $paidDateObject = DateTime::createFromFormat('!Y-m-d', $paidDate);
            if (!$paidDateObject || $paidDateObject->format('Y-m-d') !== $paidDate) throw new RuntimeException('Tanggal pembayaran tidak valid.');
            $paidAt = $paidDate . ' ' . date('H:i:s');
            $invoiceId = (int)($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT id,amount FROM invoices WHERE id=? AND status='unpaid' FOR UPDATE");
            $q->execute([$invoiceId]);
            $invoice = $q->fetch();
            if (!$invoice) throw new RuntimeException('Invoice tidak ditemukan atau sudah dibayar.');
            $pdo->prepare("UPDATE invoices SET status='paid',paid_at=? WHERE id=?")->execute([$paidAt,$invoiceId]);
            $pdo->prepare("INSERT INTO invoice_payment_events (invoice_id,amount,paid_at,status) VALUES (?,?,?,'active')")->execute([$invoiceId,$invoice['amount'],$paidAt]);
            $pdo->commit();
            go('index.php?page=invoices&paid=1');
        }
        if ($page === 'invoices' && ($_POST['action'] ?? '') === 'cancel_payment') {
            $invoiceId = (int)($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT customer_id,amount,paid_at FROM invoices WHERE id=? AND status='paid' AND paid_at IS NOT NULL FOR UPDATE");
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
            } else {
                $paymentEvent = $pdo->prepare("SELECT id FROM invoice_payment_events WHERE invoice_id=? AND status='active' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $paymentEvent->execute([$invoiceId]);
                $eventId = $paymentEvent->fetchColumn();
                if ($eventId) {
                    $pdo->prepare("UPDATE invoice_payment_events SET status='cancelled',cancelled_at=NOW() WHERE id=?")->execute([$eventId]);
                } else {
                    $pdo->prepare("INSERT INTO invoice_payment_events (invoice_id,amount,paid_at,status,cancelled_at) VALUES (?,?,?,'cancelled',NOW())")
                        ->execute([$invoiceId,$invoice['amount'],$invoice['paid_at']]);
                }
            }
            $pdo->prepare("UPDATE invoices SET status='unpaid',paid_at=NULL WHERE id=?")->execute([$invoiceId]);
            $pdo->commit();
            go('index.php?page=invoices&cancelled=1');
        }
    } catch (Throwable $ex) { if ($pdo->inTransaction()) $pdo->rollBack(); $error = $ex instanceof PDOException && $ex->getCode()==='23000' ? 'Kode pelanggan sudah digunakan atau pelanggan masih memiliki tagihan/riwayat transaksi.' : $ex->getMessage(); }
}

function render_auth(string $title, bool $setup, string $error): void { ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#2667e8"><link rel="manifest" href="manifest.json"><link rel="icon" href="assets/icon.svg" type="image/svg+xml"><link rel="apple-touch-icon" href="assets/icon.svg"><script src="assets/pwa.js" defer></script><title><?= e($title) ?> · NetTagih</title><link rel="stylesheet" href="assets/style.css"></head><body class="auth-body"><main class="auth-card"><div class="brand-mark">N</div><p class="eyebrow">NETTAGIH · INTERNET BILLING</p><h1><?= e($title) ?></h1><p class="muted"><?= $setup ? 'Mulai dengan membuat akun administrator.' : 'Kelola pelanggan dan pembayaran internet Anda.' ?></p><?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><?php if($setup): ?><label>Nama administrator<input name="name" required></label><?php endif; ?><label>Username<input name="username" required autocomplete="section-nettagih-admin username"></label><label>Kata sandi<input name="password" type="password" minlength="8" required autocomplete="section-nettagih-admin <?= $setup?'new-password':'current-password' ?>"></label><button class="btn primary full"><?= $setup?'Buat akun':'Masuk' ?></button></form><?php if(!$setup): ?><p class="muted" style="margin-top:18px"><a href="customer-login.php">Login pelanggan</a></p><?php endif; ?></main><footer class="app-footer"><span>&copy; <?= date("Y") ?> NetTagih</span><span>Versi <?= e(APP_VERSION) ?></span></footer></body></html><?php }

$stats = ['customers'=>0,'unpaid'=>0,'due'=>0,'paid'=>0];
$recent = [];
if ($page === 'dashboard') {
    $stats = [
        'customers'=>(int)$pdo->query("SELECT COUNT(*) FROM customers WHERE status='active'")->fetchColumn(),
        'unpaid'=>(int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status='unpaid'")->fetchColumn(),
        'due'=>(int)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status='unpaid'")->fetchColumn(),
        'paid'=>(int)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status='paid' AND DATE_FORMAT(paid_at,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')")->fetchColumn(),
    ];
    $recent = $pdo->query('SELECT i.*,c.name,c.code FROM invoices i JOIN customers c ON c.id=i.customer_id ORDER BY i.created_at DESC LIMIT 6')->fetchAll();
}

$customerSearch = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$customerStatusValue = $_GET['status'] ?? '';
$customerStatus = is_string($customerStatusValue) && in_array($customerStatusValue,['active','inactive'],true) ? $customerStatusValue : '';
$customers = [];
$customerTotal = 0;
$customerPage = max(1,(int)(is_scalar($_GET['customer_page'] ?? null) ? $_GET['customer_page'] : 1));
$customerPageSize = 25;
$customerPages = 1;
$editCustomer = null;
$depositHistory = [];
$depositAdjustments = [];
    $packageOptions = $pdo->query('SELECT id,name,monthly_fee FROM packages ORDER BY name')->fetchAll();
$ispPayments=[];
$ispMonthStart=date('Y-m-01');
$ispMonthEnd=(new DateTimeImmutable($ispMonthStart))->modify('first day of next month')->format('Y-m-d');
$ispInvoiceIncome=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM invoice_payment_events WHERE status='active' AND paid_at>=? AND paid_at<?");
$ispInvoiceIncome->execute([$ispMonthStart,$ispMonthEnd]);
$ispWalletIncome=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM wallet_transactions WHERE type='deposit' AND voided_at IS NULL AND description NOT LIKE 'Pengembalian deposit%' AND created_at>=? AND created_at<?");
$ispWalletIncome->execute([$ispMonthStart,$ispMonthEnd]);
$ispIncome=(int)$ispInvoiceIncome->fetchColumn()+(int)$ispWalletIncome->fetchColumn();
$ispExpenseQuery=$pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM isp_payments WHERE paid_at>=? AND paid_at<?');
$ispExpenseQuery->execute([$ispMonthStart,$ispMonthEnd]);
$ispExpense=(int)$ispExpenseQuery->fetchColumn();
$ispOutstandingQuery=$pdo->prepare("SELECT COALESCE(SUM(bill_amount-amount),0) FROM isp_payments WHERE category='isp' AND bill_amount>amount AND paid_at>=? AND paid_at<?");
$ispOutstandingQuery->execute([$ispMonthStart,$ispMonthEnd]);
$ispOutstanding=(int)$ispOutstandingQuery->fetchColumn();
$ispNet=$ispIncome-$ispExpense;
$ispPaymentQuery=$pdo->query('SELECT * FROM isp_payments ORDER BY paid_at DESC,id DESC LIMIT 100');
$ispPayments=$ispPaymentQuery->fetchAll();
if ($page === 'customers') {
    $customerWhere = ' WHERE 1=1';
    $customerParams = [];
    if ($customerSearch !== '') { $customerWhere .= ' AND (name LIKE ? OR code LIKE ? OR phone LIKE ?)'; $pattern = '%' . $customerSearch . '%'; array_push($customerParams,$pattern,$pattern,$pattern); }
    if ($customerStatus !== '') { $customerWhere .= ' AND status=?'; $customerParams[] = $customerStatus; }
    $countQuery = $pdo->prepare('SELECT COUNT(*) FROM customers' . $customerWhere);
    $countQuery->execute($customerParams);
    $customerTotal = (int)$countQuery->fetchColumn();
    $customerPages = max(1,(int)ceil($customerTotal/$customerPageSize));
    $customerPage = min($customerPage,$customerPages);
    $customerQuery = $pdo->prepare('SELECT * FROM customers' . $customerWhere . ' ORDER BY created_at DESC LIMIT ' . $customerPageSize . ' OFFSET ' . (($customerPage-1)*$customerPageSize));
    $customerQuery->execute($customerParams);
    $customers = $customerQuery->fetchAll();
    if (isset($_GET['edit']) && is_scalar($_GET['edit'])) { $q=$pdo->prepare('SELECT * FROM customers WHERE id=?'); $q->execute([(int)$_GET['edit']]); $editCustomer=$q->fetch(); }
    $depositHistory = $pdo->query("SELECT w.*,c.name,c.code,COALESCE(a.adjustment_total,0) AS adjustment_total,CASE WHEN w.voided_at IS NULL THEN w.amount+COALESCE(a.adjustment_total,0) ELSE 0 END AS effective_amount FROM wallet_transactions w JOIN customers c ON c.id=w.customer_id LEFT JOIN (SELECT wallet_transaction_id,SUM(adjustment_amount) AS adjustment_total FROM deposit_adjustments GROUP BY wallet_transaction_id) a ON a.wallet_transaction_id=w.id WHERE w.type='deposit' ORDER BY w.created_at DESC,w.id DESC LIMIT 100")->fetchAll();
    $depositAdjustments = $pdo->query('SELECT a.*,c.name,c.code,u.name AS admin_name FROM deposit_adjustments a JOIN customers c ON c.id=a.customer_id LEFT JOIN users u ON u.id=a.admin_user_id ORDER BY a.created_at DESC,a.id DESC LIMIT 100')->fetchAll();
}

$invoices = [];
$invoiceTotal = 0;
$invoicePage = max(1,(int)(is_scalar($_GET['invoice_page'] ?? null) ? $_GET['invoice_page'] : 1));
$invoicePageSize = 50;
$invoicePages = 1;
$invoiceDiscountPeriod = is_string($_GET['period'] ?? null) ? $_GET['period'] : date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $invoiceDiscountPeriod)) $invoiceDiscountPeriod = date('Y-m');
$discountCustomers = [];
if ($page === 'invoices') {
    $discountCustomers = $pdo->query('SELECT id,code,name FROM customers ORDER BY name')->fetchAll();
    $invoiceTotal = (int)$pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn();
    $invoicePages = max(1,(int)ceil($invoiceTotal/$invoicePageSize));
    $invoicePage = min($invoicePage,$invoicePages);
    $invoices = $pdo->query('SELECT i.*,c.code,c.name,c.phone FROM invoices i JOIN customers c ON c.id=i.customer_id ORDER BY i.period DESC,i.due_date DESC LIMIT ' . $invoicePageSize . ' OFFSET ' . (($invoicePage-1)*$invoicePageSize))->fetchAll();
}

$reportPeriod = is_string($_GET['period'] ?? null) ? $_GET['period'] : date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$reportPeriod)) $reportPeriod = date('Y-m');
$reportInvoices=[];
$reportSummary=['total'=>0,'billed'=>0,'collected'=>0,'outstanding'=>0,'paid_count'=>0,'unpaid_count'=>0];
$customerReport=[];
$cumulativeSummary=['customers'=>0,'invoices'=>0,'billed'=>0,'collected'=>0,'outstanding'=>0,'balance'=>0];
if ($page === 'reports') {
    $reportQuery=$pdo->prepare("SELECT i.*,c.code,c.name,c.phone FROM invoices i JOIN customers c ON c.id=i.customer_id WHERE i.period=? ORDER BY i.due_date,c.name");
    $reportQuery->execute([$reportPeriod]);
    $reportInvoices=$reportQuery->fetchAll();
    $reportSummaryQuery=$pdo->prepare("SELECT COUNT(*) AS total,COALESCE(SUM(amount),0) AS billed,COALESCE(SUM(CASE WHEN status='paid' THEN amount ELSE 0 END),0) AS collected,COALESCE(SUM(CASE WHEN status='unpaid' THEN amount ELSE 0 END),0) AS outstanding,COALESCE(SUM(status='paid'),0) AS paid_count,COALESCE(SUM(status='unpaid'),0) AS unpaid_count FROM invoices WHERE period=?");
    $reportSummaryQuery->execute([$reportPeriod]);
    $reportSummary=$reportSummaryQuery->fetch();
    $reportCutoff=(new DateTimeImmutable($reportPeriod.'-01'))->modify('first day of next month')->format('Y-m-d');
    $customerReportQuery=$pdo->prepare("SELECT c.code,c.name,(c.deposit_balance-COALESCE((SELECT SUM(CASE WHEN w.type='deposit' THEN w.amount ELSE -w.amount END) FROM wallet_transactions w WHERE w.customer_id=c.id AND w.created_at>=?),0)-COALESCE((SELECT SUM(a.adjustment_amount) FROM deposit_adjustments a WHERE a.customer_id=c.id AND a.created_at>=?),0)) AS deposit_balance,COUNT(i.id) AS invoice_count,COALESCE(SUM(i.amount),0) AS billed,COALESCE(SUM(CASE WHEN i.status='paid' THEN i.amount ELSE 0 END),0) AS collected,COALESCE(SUM(CASE WHEN i.status='unpaid' THEN i.amount ELSE 0 END),0) AS outstanding FROM customers c LEFT JOIN invoices i ON i.customer_id=c.id AND i.period<=? GROUP BY c.id,c.code,c.name,c.deposit_balance ORDER BY c.name");
    $customerReportQuery->execute([$reportCutoff,$reportCutoff,$reportPeriod]);
    $customerReport=$customerReportQuery->fetchAll();
    $cumulativeSummary['customers']=count($customerReport);
    foreach($customerReport as $customerTotal){
        $cumulativeSummary['invoices']+=(int)$customerTotal['invoice_count'];
        $cumulativeSummary['billed']+=(int)$customerTotal['billed'];
        $cumulativeSummary['collected']+=(int)$customerTotal['collected'];
        $cumulativeSummary['outstanding']+=(int)$customerTotal['outstanding'];
        $cumulativeSummary['balance']+=(int)$customerTotal['deposit_balance'];
    }
}

$cashEntries=[];
$cashTotal=0;
$cashEntryCount=0;
$cashPage=max(1,(int)(is_scalar($_GET['cash_page'] ?? null) ? $_GET['cash_page'] : 1));
$cashPageSize=50;
$cashPages=1;
if ($page === 'cash') {
    $cashFilter=(is_string($_GET['filter'] ?? null) && $_GET['filter']==='range')?'range':'month';
    $cashMonth=is_string($_GET['month'] ?? null)?$_GET['month']:date('Y-m');
    if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$cashMonth))$cashMonth=date('Y-m');
    if($cashFilter==='month'){
        $cashStart=$cashMonth.'-01';
        $cashEnd=(new DateTimeImmutable($cashStart))->modify('first day of next month')->format('Y-m-d');
        $cashStartInput=$cashStart;
        $cashEndInput=(new DateTimeImmutable($cashEnd))->modify('-1 day')->format('Y-m-d');
    }else{
        $cashStartInput=is_string($_GET['start'] ?? null)?$_GET['start']:date('Y-m-01');
        $cashEndInput=is_string($_GET['end'] ?? null)?$_GET['end']:date('Y-m-d');
        $cashStartObject=DateTime::createFromFormat('!Y-m-d',$cashStartInput);
        $cashEndObject=DateTime::createFromFormat('!Y-m-d',$cashEndInput);
        if(!$cashStartObject||$cashStartObject->format('Y-m-d')!==$cashStartInput)$cashStartInput=date('Y-m-01');
        if(!$cashEndObject||$cashEndObject->format('Y-m-d')!==$cashEndInput)$cashEndInput=date('Y-m-d');
        if($cashStartInput>$cashEndInput)[$cashStartInput,$cashEndInput]=[$cashEndInput,$cashStartInput];
        $cashStart=$cashStartInput;
        $cashEnd=(new DateTimeImmutable($cashEndInput))->modify('+1 day')->format('Y-m-d');
    }
    $cashPeriodLabel=$cashFilter==='month'?date('F Y',strtotime($cashMonth.'-01')):date('d M Y',strtotime($cashStartInput)).' – '.date('d M Y',strtotime($cashEndInput));
    $cashEntriesSql="SELECT cash_entries.created_at,cash_entries.code,cash_entries.name,cash_entries.description,cash_entries.amount,cash_entries.status FROM (SELECT w.created_at,c.code,c.name,w.description,w.amount AS amount,'active' AS status FROM wallet_transactions w JOIN customers c ON c.id=w.customer_id WHERE w.type='deposit' AND w.voided_at IS NULL AND w.description NOT LIKE 'Pengembalian deposit%' AND w.created_at>=? AND w.created_at<? UNION ALL SELECT p.paid_at AS created_at,c.code,c.name,CONCAT('Pembayaran invoice ',i.invoice_no) AS description,p.amount,p.status FROM invoice_payment_events p JOIN invoices i ON i.id=p.invoice_id JOIN customers c ON c.id=i.customer_id WHERE p.paid_at>=? AND p.paid_at<?) cash_entries";
    $cashParams=[$cashStart,$cashEnd,$cashStart,$cashEnd];
    $cashSummaryQuery=$pdo->prepare("SELECT COUNT(*) AS total,COALESCE(SUM(CASE WHEN status='active' THEN amount ELSE 0 END),0) AS amount FROM (".$cashEntriesSql.") cash_entries");
    $cashSummaryQuery->execute($cashParams);
    $cashSummary=$cashSummaryQuery->fetch();
    $cashEntryCount=(int)$cashSummary['total'];
    $cashTotal=(int)$cashSummary['amount'];
    $cashPages=max(1,(int)ceil($cashEntryCount/$cashPageSize));
    $cashPage=min($cashPage,$cashPages);
    $cashQuery=$pdo->prepare($cashEntriesSql.' ORDER BY cash_entries.created_at DESC LIMIT '.$cashPageSize.' OFFSET '.(($cashPage-1)*$cashPageSize));
    $cashQuery->execute($cashParams);
    $cashEntries=$cashQuery->fetchAll();
}
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#2667e8"><link rel="manifest" href="manifest.json"><link rel="icon" href="assets/icon.svg" type="image/svg+xml"><link rel="apple-touch-icon" href="assets/icon.svg"><script src="assets/pwa.js" defer></script><title>NetTagih</title><link rel="stylesheet" href="assets/style.css?v=2"></head><body>
<aside class="sidebar"><a class="logo" href="index.php"><span class="brand-mark">N</span><span>Net<span class="logo-light">Tagih</span><small>INTERNET BILLING</small></span></a><p class="nav-label">MENU UTAMA</p><nav>
<a class="<?= $page==='dashboard'?'active':'' ?>" href="index.php"><span>⌂</span>Dashboard</a>
<a class="<?= $page==='customers'?'active':'' ?>" href="index.php?page=customers"><span>♙</span>Pelanggan</a>
<a class="<?= $page==='invoices'?'active':'' ?>" href="index.php?page=invoices"><span>▤</span>Tagihan</a>
<a class="<?= $page==='reports'?'active':'' ?>" href="index.php?page=reports"><span>▥</span>Laporan</a>
<a class="<?= $page==='cash'?'active':'' ?>" href="index.php?page=cash"><span>◉</span>Kas masuk</a>
<a class="<?= $page==='isp'?'active':'' ?>" href="index.php?page=isp"><span>↗</span>Setor ISP</a>
</nav><div class="sidebar-bottom"><div class="profile"><div class="avatar"><?= e(strtoupper(substr((string)($_SESSION['name']??'A'),0,1))) ?></div><div><strong><?= e($_SESSION['name']??'Admin') ?></strong><small>Administrator</small></div><a class="logout" href="index.php?logout=1" title="Keluar">↗</a></div></div></aside>
<main class="main"><header class="topbar"><h1><?= e(['dashboard'=>'Dashboard','customers'=>'Pelanggan','invoices'=>'Tagihan','reports'=>'Laporan','cash'=>'Kas masuk','isp'=>'Setor ISP'][$page]??'NetTagih') ?></h1>
<button type="button" class="menu-toggle" aria-expanded="true">☰ Menu</button><div class="today">◷ &nbsp;<?= e(date('d M Y')) ?></div></header><section class="content">
<?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
<?php if(isset($_GET['discount_saved'])): ?><div class="alert success">Diskon gangguan tersimpan untuk periode <?= e($invoiceDiscountPeriod) ?>. Invoice belum dibayar ikut diperbarui.</div><?php endif; ?>
<?php if(isset($_GET['package_added'])): ?><div class="alert success">Referensi paket berhasil ditambahkan.</div><?php endif; ?><?php if(isset($_GET['package_updated'])): ?><div class="alert success">Referensi paket berhasil diperbarui.</div><?php endif; ?><?php if(isset($_GET['saved'])): ?><div class="alert success">Data pelanggan berhasil disimpan.</div><?php endif; ?><?php if(isset($_GET['deleted'])): ?><div class="alert success">Pelanggan berhasil dihapus.</div><?php endif; ?><?php if(isset($_GET['deposited'])): ?><div class="alert success">Deposit berhasil ditambahkan.</div><?php endif; ?><?php if(isset($_GET['deposit_updated'])): ?><div class="alert success">Nominal deposit berhasil dikoreksi dan saldo pelanggan sudah disesuaikan.</div><?php endif; ?><?php if(isset($_GET['deposit_deleted'])): ?><div class="alert success">Riwayat deposit dihapus dan saldo pelanggan sudah dikurangi.</div><?php endif; ?><?php if(isset($_GET['generated'])): ?><div class="alert success"><?= (int)$_GET['generated'] ?> tagihan baru berhasil dibuat.</div><?php endif; ?><?php if(isset($_GET['paid'])): ?><div class="alert success">Pembayaran berhasil dicatat.</div><?php endif; ?><?php if(isset($_GET['cancelled'])): ?><div class="alert success">Pembayaran dibatalkan dan tagihan dikembalikan menjadi belum dibayar.</div><?php endif; ?>
<?php if($page==='dashboard'): ?>
<div class="welcome"><div><p class="eyebrow">DASHBOARD</p><h2>Halo, <?= e($_SESSION['name']??'Admin') ?> 👋</h2><p>Berikut ringkasan operasional layanan internet Anda.</p></div><a class="btn white" href="index.php?page=invoices">Lihat tagihan <span>→</span></a></div>
<div class="stats"><article class="stat"><div class="stat-icon blue">♙</div><span>Pelanggan aktif</span><strong><?= $stats['customers'] ?></strong><small>pelanggan terdaftar aktif</small></article><article class="stat"><div class="stat-icon orange">▤</div><span>Tagihan belum dibayar</span><strong><?= $stats['unpaid'] ?></strong><small>invoice menunggu pembayaran</small></article><article class="stat"><div class="stat-icon red">◉</div><span>Total piutang</span><strong class="stat-money"><?= rupiah($stats['due']) ?></strong><small>dari tagihan belum lunas</small></article><article class="stat"><div class="stat-icon green">✓</div><span>Penerimaan bulan ini</span><strong class="stat-money"><?= rupiah($stats['paid']) ?></strong><small>pembayaran berhasil diterima</small></article></div>
<section class="panel"><div class="panel-head"><div><h2>Tagihan terbaru</h2><p>Aktivitas tagihan yang baru dibuat</p></div><a class="text-link" href="index.php?page=invoices">Semua tagihan →</a></div><?php if(!$recent): ?><div class="empty"><div>▤</div><strong>Belum ada tagihan</strong><p>Buat tagihan bulanan dari menu Tagihan.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>NO. INVOICE</th><th>PELANGGAN</th><th>PERIODE</th><th>JATUH TEMPO</th><th>JUMLAH</th><th>STATUS</th></tr></thead><tbody><?php foreach($recent as $i): ?><tr><td class="mono"><?= e($i['invoice_no']) ?></td><td><strong><?= e($i['name']) ?></strong><small class="subcell"><?= e($i['code']) ?></small></td><td><?= e(date('M Y',strtotime($i['period'].'-01'))) ?></td><td><?= e(date('d M Y',strtotime($i['due_date']))) ?></td><td class="amount"><?= rupiah($i['amount']) ?><?php if((int)($i['discount_percent']??0)>0): ?><small class="subcell">Diskon <?= (int)$i['discount_percent'] ?>% · <?= e($i['discount_reason']??'') ?></small><?php endif; ?></td><td><span class="badge <?= $i['status'] ?>"><?= $i['status']==='paid' ? ($i['paid_at'] ? 'Lunas' : 'Bebas tagihan') : 'Belum dibayar' ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif($page==='customers'): ?>
<div class="split"><section class="panel form-panel"><div class="panel-head"><div><h2><?= $editCustomer?'Edit pelanggan':'Tambah pelanggan' ?></h2><p>Informasi layanan dan kontak pelanggan</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($editCustomer['id']??0) ?>"><label>Kode pelanggan<input name="code" value="<?= e($editCustomer['code']??next_customer_code($pdo)) ?>" <?= $editCustomer?'':'readonly' ?> required></label><label>Nama pelanggan<input name="name" value="<?= e($editCustomer['name']??'') ?>" required></label><label>Nomor telepon<input name="phone" value="<?= e($editCustomer['phone']??'') ?>" required></label><label class="wide">Paket internet<span style="display:flex;gap:6px"><select id="package-select" name="package_name" required><option value="">Pilih paket</option><?php foreach($packageOptions as $packageOption): ?><option value="<?= e($packageOption['name']) ?>" data-fee="<?= (int)$packageOption['monthly_fee'] ?>" data-id="<?= (int)$packageOption['id'] ?>" <?= ($editCustomer['package_name']??'')===$packageOption['name']?'selected':'' ?>><?= e($packageOption['name']) ?> · <?= rupiah((int)$packageOption['monthly_fee']) ?></option><?php endforeach; ?></select><button type="button" id="add-package" class="btn soft" aria-label="Tambah referensi paket">＋</button><button type="button" id="edit-package" class="btn soft" aria-label="Edit referensi paket">Edit</button></span></label><label>Biaya per bulan (Rp)<input name="monthly_fee" type="number" min="0" value="<?= e((string)($editCustomer['monthly_fee']??0)) ?>" required></label><label>Tanggal jatuh tempo<input name="due_day" type="number" min="1" max="28" value="<?= e((string)($editCustomer['due_day']??10)) ?>" required></label><label class="wide">Alamat<textarea name="address" rows="3" required><?= e($editCustomer['address']??'') ?></textarea></label><label>Status<select name="status"><option value="active" <?= ($editCustomer['status']??'active')==='active'?'selected':'' ?>>Aktif</option><option value="inactive" <?= ($editCustomer['status']??'')==='inactive'?'selected':'' ?>>Nonaktif</option></select></label><label>Kata sandi portal pelanggan<input name="portal_password" type="password" minlength="8" autocomplete="new-password" placeholder="<?= $editCustomer?'Kosongkan agar tetap sama':'Minimal 8 karakter' ?>"></label><p class="wide muted">Username portal adalah kode pelanggan. Isi kata sandi untuk mengaktifkan atau mengganti akses login.</p><div class="wide form-actions"><button class="btn primary">Simpan pelanggan</button><?php if($editCustomer): ?><a class="btn soft" href="index.php?page=customers">Batal</a><?php endif; ?></div></form></section>
<section class="panel customer-list"><div class="panel-head"><div><h2>Daftar pelanggan</h2><p>Menampilkan <?= count($customers) ?> dari <?= $customerTotal ?> pelanggan</p></div></div><form method="get" class="customer-filter"><input type="hidden" name="page" value="customers"><input name="q" value="<?= e($customerSearch) ?>" placeholder="Cari nama, kode, atau telepon"><select name="status"><option value="">Semua status</option><option value="active" <?= $customerStatus==='active'?'selected':'' ?>>Aktif</option><option value="inactive" <?= $customerStatus==='inactive'?'selected':'' ?>>Nonaktif</option></select><button class="btn soft">Cari</button><?php if($customerSearch!=='' || $customerStatus!==''): ?><a class="action-link" href="index.php?page=customers">Reset</a><?php endif; ?></form><?php if(!$customers): ?><div class="empty"><div>♙</div><strong>Belum ada pelanggan</strong><p>Tambahkan pelanggan pertama Anda.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>PELANGGAN</th><th>PAKET</th><th>BIAYA / BLN</th><th>DEPOSIT</th><th>STATUS</th><th>AKSI</th></tr></thead><tbody><?php foreach($customers as $c): ?><tr><td><strong><?= e($c['name']) ?></strong><small class="subcell"><?= e($c['code']) ?> · <?= e($c['phone']) ?></small></td><td><?= e($c['package_name']) ?></td><td class="amount"><?= rupiah($c['monthly_fee']) ?></td><td><strong><?= rupiah($c['deposit_balance']) ?></strong><form method="post" class="deposit-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="deposit"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input name="amount" type="number" min="1" max="2000000000" placeholder="Nominal Rp" required><button class="action-link button-link">＋ Deposit</button></form></td><td><span class="badge <?= $c['status']==='active'?'paid':'inactive' ?>"><?= $c['status']==='active'?'Aktif':'Nonaktif' ?></span></td><td><a class="action-link icon-action" href="index.php?page=customers&edit=<?= (int)$c['id'] ?>" title="Edit pelanggan"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 5 5 5M4 20l4-.8L19 8a2.1 2.1 0 0 0-3-3L5 16z"/></svg><span>Edit</span></a><form method="post" class="inline-form confirm-action-form" data-confirm-title="Hapus pelanggan?" data-confirm-text="Tindakan ini tidak dapat dibatalkan."><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="action-link button-link danger-link icon-action" title="Hapus pelanggan"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 14h10l1-14M9 7V4h6v3"/></svg><span>Hapus</span></button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?><div class="pagination"><a href="index.php?page=customers&customer_page=<?= max(1,$customerPage-1) ?>&q=<?= urlencode($customerSearch) ?>&status=<?= urlencode($customerStatus) ?>">‹ Sebelumnya</a><span>Hal <?= $customerPage ?> dari <?= $customerPages ?></span><a href="index.php?page=customers&customer_page=<?= min($customerPages,$customerPage+1) ?>&q=<?= urlencode($customerSearch) ?>&status=<?= urlencode($customerStatus) ?>">Berikutnya ›</a></div></section></div>
<section class="panel"><div class="panel-head"><div><h2>Riwayat deposit</h2><p>Penambahan dan pengembalian deposit terbaru, maksimal 100 transaksi</p></div></div><?php if(!$depositHistory): ?><div class="empty"><strong>Belum ada riwayat deposit</strong><p>Transaksi deposit akan muncul di sini.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>TANGGAL & WAKTU</th><th>PELANGGAN</th><th>KETERANGAN</th><th>NOMINAL</th><th>AKSI</th></tr></thead><tbody><?php foreach($depositHistory as $d): ?><tr><td><?= e(date('d M Y H:i',strtotime($d['created_at']))) ?></td><td><strong><?= e($d['name']) ?></strong><small class="subcell"><?= e($d['code']) ?></small></td><td><?= e($d['description']) ?></td><td class="amount"><?= rupiah((int)$d['effective_amount']) ?></td><td><?php if($d['description']==='Penambahan deposit oleh administrator' && !$d['voided_at']): ?><form method="post" class="deposit-correction-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="edit_deposit"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input name="amount" type="number" min="1" max="2000000000" value="<?= (int)$d['effective_amount'] ?>" required aria-label="Nominal deposit baru"><button class="action-link button-link icon-action" title="Simpan koreksi"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg><span>Simpan</span></button></form><form method="post" class="confirm-action-form deposit-delete-form" data-confirm-title="Hapus setoran deposit?" data-confirm-text="Nominal setoran akan dikurangi dari saldo pelanggan. Catatan lama tetap tersimpan di audit koreksi."><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="delete_deposit"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><button class="action-link button-link danger-link icon-action" title="Hapus pelanggan"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 14h10l1-14M9 7V4h6v3"/></svg><span>Hapus</span></button></form><?php elseif($d['description']==='Penambahan deposit oleh administrator' && $d['voided_at']): ?><span class="badge inactive">Dihapus</span><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="panel"><div class="panel-head"><div><h2>Riwayat koreksi deposit</h2><p>Audit 100 koreksi atau penghapusan terakhir</p></div></div><?php if(!$depositAdjustments): ?><div class="empty"><strong>Belum ada koreksi deposit</strong><p>Setiap perubahan nominal akan dicatat di sini.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>TANGGAL</th><th>PELANGGAN</th><th>AKSI</th><th>NOMINAL LAMA</th><th>NOMINAL BARU</th><th>ADMIN</th><th>KETERANGAN</th></tr></thead><tbody><?php foreach($depositAdjustments as $a): ?><tr><td><?= e(date('d M Y H:i',strtotime($a['created_at']))) ?></td><td><strong><?= e($a['name']) ?></strong><small class="subcell"><?= e($a['code']) ?></small></td><td><?= $a['action']==='edit'?'Koreksi':'Dihapus' ?></td><td><?= rupiah((int)$a['old_amount']) ?></td><td><?= rupiah((int)$a['new_amount']) ?></td><td><?= e($a['admin_name']??'—') ?></td><td><?= e($a['reason']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif($page==='invoices'): ?>
<section class="panel invoice-tools"><div><h2>Tagihan bulanan</h2><p>Generate manual untuk semua pelanggan aktif jika cron belum berjalan. Invoice duplikat dilewati.</p></div><form method="post" class="generate-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="generate"><label>Periode<input type="month" name="period" value="<?= e($_GET['period']??date('Y-m')) ?>" required></label><button class="btn primary">＋ Generate manual</button></form></section>
<section class="panel outage-panel"><div class="panel-head"><div><h2>Diskon gangguan internet</h2><p>Atur potongan untuk pelanggan dan periode tertentu, termasuk pembebasan 100%. Atur sebelum invoice dibayar.</p></div></div><form method="post" class="outage-discount-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="outage_discount"><label>Pelanggan<select name="customer_id" required><option value="">Pilih pelanggan</option><?php foreach($discountCustomers as $discountCustomer): ?><option value="<?= (int)$discountCustomer['id'] ?>"><?= e($discountCustomer['code'].' · '.$discountCustomer['name']) ?></option><?php endforeach; ?></select></label><label>Periode<input type="month" name="period" value="<?= e($invoiceDiscountPeriod) ?>" required></label><label>Diskon %<input type="number" name="discount_percent" min="0" max="100" value="0" required></label><label>Keterangan<input name="reason" maxlength="180" placeholder="Contoh: layanan mati 12 hari"></label><button class="btn primary">Simpan diskon</button></form></section>
<section class="panel"><div class="panel-head"><div><h2>Semua tagihan</h2><p><?= $invoiceTotal ?> invoice tercatat</p></div></div><?php if(!$invoices): ?><div class="empty"><div>▤</div><strong>Belum ada tagihan</strong><p>Pilih periode lalu klik “Buat tagihan”.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>NO. INVOICE</th><th>PELANGGAN</th><th>PERIODE</th><th>JATUH TEMPO</th><th>JUMLAH</th><th>STATUS</th><th>AKSI</th></tr></thead><tbody><?php foreach($invoices as $i): ?><tr><td class="mono"><?= e($i['invoice_no']) ?></td><td><strong><?= e($i['name']) ?></strong><small class="subcell"><?= e($i['code']) ?> · <?= e($i['phone']) ?></small></td><td><?= e(date('M Y',strtotime($i['period'].'-01'))) ?></td><td><?= e(date('d M Y',strtotime($i['due_date']))) ?></td><td class="amount"><?= rupiah($i['amount']) ?><?php if((int)($i['discount_percent']??0)>0): ?><small class="subcell">Diskon <?= (int)$i['discount_percent'] ?>% · <?= e($i['discount_reason']??'') ?></small><?php endif; ?></td><td><span class="badge <?= $i['status'] ?>"><?= $i['status']==='paid' ? ($i['paid_at'] ? 'Lunas' : 'Bebas tagihan') : 'Belum dibayar' ?></span></td><td><a class="action-link icon-action" href="invoice.php?id=<?= (int)$i['id'] ?>" title="Buka invoice"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3h7l5 5v13H7zM14 3v6h5M10 14h6M10 17h6"/></svg><span>Bukti invoice</span></a><br><a class="action-link whatsapp-link icon-action" href="<?= e(whatsapp_invoice_link($i)) ?>" target="_blank" rel="noopener" title="Kirim invoice melalui WhatsApp"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11.5a8.5 8.5 0 0 1-12.6 7.4L3 20l1.2-4.2A8.5 8.5 0 1 1 20 11.5Z"/><path d="M9 8.5c.5 2.5 2 4 4.5 5l1-1 2 1c-.5 1.5-1.5 2-3 1.5-3-1-5-3-6-6-.5-1.5 0-2.5 1.5-3l1 2z"/></svg><span>Kirim via WA</span></a><br><?php if($i['status']==='unpaid'): ?><form method="post" class="payment-form"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="pay"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><input type="hidden" name="paid_date" value="<?= e(date('Y-m-d')) ?>"><button type="submit" class="action-link button-link icon-action"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg><span>Catat bayar</span></button></form><?php elseif($i['paid_at']): ?><form method="post" class="confirm-action-form" data-confirm-title="Batalkan pembayaran?" data-confirm-text="Status invoice akan dikembalikan menjadi belum dibayar."><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="cancel_payment"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><button class="action-link button-link icon-action"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg><span>Batal bayar</span></button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?><div class="pagination"><a href="index.php?page=invoices&invoice_page=<?= max(1,$invoicePage-1) ?>">‹ Sebelumnya</a><span>Hal <?= $invoicePage ?> dari <?= $invoicePages ?></span><a href="index.php?page=invoices&invoice_page=<?= min($invoicePages,$invoicePage+1) ?>">Berikutnya ›</a></div></section>
<?php elseif($page==='isp'): ?>
<?php if(isset($_GET['saved'])): ?><div class="alert success">Pengeluaran berhasil dicatat.</div><?php endif; ?>
<div class="stats"><article class="stat"><span>Pendapatan bulan ini</span><strong class="stat-money"><?= rupiah($ispIncome) ?></strong><small>Pembayaran invoice dan deposit aktif</small></article><article class="stat"><span>Pengeluaran bulan ini</span><strong class="stat-money"><?= rupiah($ispExpense) ?></strong><small>Setor ISP, perbaikan, dan perangkat</small></article><article class="stat"><span>Selisih bersih</span><strong class="stat-money"><?= rupiah($ispNet) ?></strong><small>Pendapatan dikurangi pengeluaran</small></article><article class="stat"><span>Sisa tagihan ISP</span><strong class="stat-money"><?= rupiah($ispOutstanding) ?></strong><small>Tagihan ISP yang belum disetor penuh bulan ini</small></article></div>
<section class="panel form-panel"><div class="panel-head"><div><h2>Catat pengeluaran</h2><p>Setoran ISP, perbaikan kerusakan, atau pembelian perangkat.</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="isp_payment"><label>Jenis pengeluaran<select name="category" id="expense-category" required><option value="isp">Setor ISP</option><option value="repair">Perbaikan kerusakan</option><option value="equipment">Pembelian perangkat</option><option value="other">Lainnya</option></select></label><label>Penerima / toko / ISP<input name="provider" maxlength="100" value="DAYA-NET" placeholder="Nama ISP, toko, atau teknisi" required></label><label>Nominal dibayar (Rp)<input name="amount" type="number" min="1" max="2000000000" required></label><label>Tanggal pengeluaran<input name="paid_at" type="date" value="<?= e(date('Y-m-d')) ?>" required></label><label>Metode pembayaran<select name="method" required><option value="transfer">Transfer</option><option value="cash">Tunai</option></select></label><label class="wide" id="partial-toggle-wrap"><span><input type="checkbox" id="partial-toggle" name="partial" value="1"> Setor sebagian, belum lunas</span></label><label class="wide" id="bill-amount-wrap" hidden>Total tagihan ISP (Rp)<input name="bill_amount" id="bill-amount" type="number" min="1" max="2000000000" disabled></label><label class="wide">Keterangan (opsional)<input name="note" maxlength="255" placeholder="Periode ISP, rincian perbaikan, atau perangkat"></label><div class="wide form-actions"><button class="btn primary">Simpan pengeluaran</button></div></form></section>
<section class="panel"><div class="panel-head"><div><h2>Riwayat pengeluaran</h2><p>Maksimal 100 transaksi terakhir</p></div></div><?php if(!$ispPayments): ?><div class="empty"><strong>Belum ada pengeluaran</strong><p>Catat setor ISP atau pengeluaran operasional pertama Anda.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>TANGGAL</th><th>JENIS</th><th>PENERIMA</th><th>KETERANGAN</th><th>METODE</th><th>DIBAYAR</th><th>STATUS TAGIHAN</th><th>AKSI</th></tr></thead><tbody><?php foreach($ispPayments as $ispPayment): ?><tr><td><?= e(date('d M Y',strtotime($ispPayment['paid_at']))) ?></td><td><?= $ispPayment['category']==='isp'?'Setor ISP':($ispPayment['category']==='repair'?'Perbaikan':($ispPayment['category']==='equipment'?'Pembelian perangkat':'Lainnya')) ?></td><td><strong><?= e($ispPayment['provider']) ?></strong></td><td><?= e($ispPayment['note']??'—') ?></td><td><?= $ispPayment['method']==='transfer'?'Transfer':'Tunai' ?></td><td class="amount"><?= rupiah((int)$ispPayment['amount']) ?></td><td><?php if($ispPayment['category']==='isp'&&$ispPayment['bill_amount']!==null&&(int)$ispPayment['bill_amount']>(int)$ispPayment['amount']): ?><span class="badge unpaid">Sebagian · sisa <?= rupiah((int)$ispPayment['bill_amount']-(int)$ispPayment['amount']) ?></span><?php else: ?><span class="badge paid">Lunas</span><?php endif; ?></td><td><?php if($ispPayment['category']==='isp'): ?><a class="action-link icon-action whatsapp-link" href="<?= e(whatsapp_isp_payment_link($ispPayment)) ?>" target="_blank" rel="noopener" title="Kirim konfirmasi setoran melalui WhatsApp"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11.5a8.5 8.5 0 0 1-12.6 7.4L3 20l1.2-4.2A8.5 8.5 0 1 1 20 11.5Z"/><path d="M9 8.5c.5 2.5 2 4 4.5 5l1-1 2 1c-.5 1.5-1.5 2-3 1.5-3-1-5-3-6-6-.5-1.5 0-2.5 1.5-3l1 2z"/></svg><span>Kirim via WA</span></a><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<script>const expenseCategory=document.getElementById("expense-category"),partialToggle=document.getElementById("partial-toggle"),providerInput=document.querySelector("input[name=provider]"),partialWrap=document.getElementById("partial-toggle-wrap"),billWrap=document.getElementById("bill-amount-wrap"),billInput=document.getElementById("bill-amount");function updatePartialFields(){const isp=expenseCategory?.value==="isp";if(isp&&!providerInput.value)providerInput.value="DAYA-NET";if(!isp&&providerInput.value==="DAYA-NET")providerInput.value="";partialWrap.hidden=!isp;if(!isp)partialToggle.checked=false;billWrap.hidden=!isp||!partialToggle.checked;billInput.disabled=billWrap.hidden;billInput.required=!billWrap.hidden}expenseCategory?.addEventListener("change",updatePartialFields);partialToggle?.addEventListener("change",updatePartialFields);updatePartialFields()</script>
<?php elseif($page==='reports'): ?>
<section class="panel invoice-tools"><div><h2>Rekap tagihan bulanan</h2><p>Ringkasan invoice berdasarkan periode tagihan.</p></div><form method="get" class="generate-form"><input type="hidden" name="page" value="reports"><label>Periode<input type="month" name="period" value="<?= e($reportPeriod) ?>" required></label><button class="btn primary">Tampilkan rekap</button></form></section>
<div class="stats"><article class="stat"><span>Total invoice</span><strong><?= (int)$reportSummary['total'] ?></strong><small><?= e(date('F Y',strtotime($reportPeriod.'-01'))) ?></small></article><article class="stat"><span>Total tagihan</span><strong class="stat-money"><?= rupiah((int)$reportSummary['billed']) ?></strong><small><?= (int)$reportSummary['paid_count'] ?> lunas · <?= (int)$reportSummary['unpaid_count'] ?> belum dibayar</small></article><article class="stat"><span>Sudah dibayar</span><strong class="stat-money"><?= rupiah((int)$reportSummary['collected']) ?></strong><small>total invoice lunas</small></article><article class="stat"><span>Sisa tagihan</span><strong class="stat-money"><?= rupiah((int)$reportSummary['outstanding']) ?></strong><small>total invoice belum lunas</small></article></div>
<section class="panel"><div class="panel-head"><div><h2>Rincian invoice</h2><p><?= count($reportInvoices) ?> invoice pada periode ini</p></div><button class="btn soft" type="button" onclick="printReport('monthly')">Cetak rekap</button></div><?php if(!$reportInvoices): ?><div class="empty"><strong>Tidak ada tagihan pada periode ini</strong><p>Pilih periode lain atau buat tagihan terlebih dahulu.</p></div><?php else: ?><div class="table-wrap report-print-table"><table><thead><tr><th>NO. INVOICE</th><th>PELANGGAN</th><th>JATUH TEMPO</th><th>JUMLAH</th><th>STATUS</th><th>TANGGAL BAYAR</th><th>BUKTI</th></tr></thead><tbody><?php foreach($reportInvoices as $i): ?><tr><td class="mono"><?= e($i['invoice_no']) ?></td><td><strong><?= e($i['name']) ?></strong><small class="subcell"><?= e($i['code']) ?></small></td><td><?= e(date('d M Y',strtotime($i['due_date']))) ?></td><td class="amount"><?= rupiah($i['amount']) ?><?php if((int)($i['discount_percent']??0)>0): ?><small class="subcell">Diskon <?= (int)$i['discount_percent'] ?>% · <?= e($i['discount_reason']??'') ?></small><?php endif; ?></td><td><span class="badge <?= $i['status'] ?>"><?= $i['status']==='paid' ? ($i['paid_at'] ? 'Lunas' : 'Bebas tagihan') : 'Belum dibayar' ?></span></td><td><?= $i['paid_at']?e(date('d M Y H:i',strtotime($i['paid_at']))):'—' ?></td><td><a class="action-link icon-action" href="invoice.php?id=<?= (int)$i['id'] ?>" title="Buka invoice"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3h7l5 5v13H7zM14 3v6h5M10 14h6M10 17h6"/></svg><span>Lihat / cetak</span></a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="panel"><div class="panel-head"><div><h2>Rekap keseluruhan per pelanggan</h2><p>Akumulasi tagihan sampai <?= e(date('F Y',strtotime($reportPeriod.'-01'))) ?></p></div><button class="btn soft" type="button" onclick="printReport('customer')">Cetak rekap pelanggan</button></div><div class="stats cumulative-stats"><article class="stat"><span>Total pelanggan</span><strong><?= $cumulativeSummary['customers'] ?></strong></article><article class="stat"><span>Total invoice</span><strong><?= $cumulativeSummary['invoices'] ?></strong></article><article class="stat"><span>Total tagihan</span><strong class="stat-money"><?= rupiah($cumulativeSummary['billed']) ?></strong></article><article class="stat"><span>Sudah dibayar</span><strong class="stat-money"><?= rupiah($cumulativeSummary['collected']) ?></strong></article><article class="stat"><span>Sisa tagihan</span><strong class="stat-money"><?= rupiah($cumulativeSummary['outstanding']) ?></strong></article></div><div class="table-wrap customer-report-print-table"><table><thead><tr><th>KODE</th><th>PELANGGAN</th><th>JUMLAH INVOICE</th><th>TOTAL TAGIHAN</th><th>SUDAH DIBAYAR</th><th>SISA TAGIHAN</th><th>SISA SALDO</th></tr></thead><tbody><?php foreach($customerReport as $customerTotal): ?><tr><td class="mono"><?= e($customerTotal['code']) ?></td><td><strong><?= e($customerTotal['name']) ?></strong></td><td><?= (int)$customerTotal['invoice_count'] ?></td><td class="amount"><?= rupiah((int)$customerTotal['billed']) ?></td><td class="amount"><?= rupiah((int)$customerTotal['collected']) ?></td><td class="amount"><?= rupiah((int)$customerTotal['outstanding']) ?></td><td class="amount"><?= rupiah((int)$customerTotal['deposit_balance']) ?></td></tr><?php endforeach; ?><tr class="report-grand-total"><td colspan="2"><strong>TOTAL KESELURUHAN</strong></td><td><strong><?= $cumulativeSummary['invoices'] ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['billed']) ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['collected']) ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['outstanding']) ?></strong></td><td class="amount"><strong><?= rupiah($cumulativeSummary['balance']) ?></strong></td></tr></tbody></table></div></section>
<script>function printReport(type){document.body.dataset.printReport=type;window.print()}window.addEventListener('afterprint',()=>{delete document.body.dataset.printReport})</script>
<?php elseif($page==='cash'): ?>
<section class="panel invoice-tools"><div><h2>Riwayat kas harian</h2><p>Kas masuk dari penambahan deposit dan pembayaran invoice langsung.</p></div><form method="get" class="generate-form cash-filter-form"><input type="hidden" name="page" value="cash"><label>Jenis filter<select name="filter" id="cash-filter-type" onchange="toggleCashFilter()"><option value="month" <?= $cashFilter==='month'?'selected':'' ?>>Bulanan</option><option value="range" <?= $cashFilter==='range'?'selected':'' ?>>Rentang tanggal</option></select></label><label class="cash-month-field" <?= $cashFilter==='range'?'hidden':'' ?>>Bulan<input type="month" name="month" value="<?= e($cashMonth) ?>"></label><label class="cash-range-field" <?= $cashFilter!=='range'?'hidden':'' ?>>Dari<input type="date" name="start" value="<?= e($cashStartInput) ?>"></label><label class="cash-range-field" <?= $cashFilter!=='range'?'hidden':'' ?>>Sampai<input type="date" name="end" value="<?= e($cashEndInput) ?>"></label><button class="btn primary">Tampilkan</button></form></section>
<div class="stats"><article class="stat"><span>Total kas masuk</span><strong class="stat-money"><?= rupiah($cashTotal) ?></strong><small><?= e($cashPeriodLabel) ?></small></article><article class="stat"><span>Jumlah transaksi</span><strong><?= $cashEntryCount ?></strong><small>transaksi kas masuk</small></article></div>
<section class="panel"><div class="panel-head"><div><h2>Transaksi kas masuk</h2><p><?= $cashEntryCount ?> transaksi pada <?= e($cashPeriodLabel) ?></p></div></div><?php if(!$cashEntries): ?><div class="empty"><strong>Belum ada transaksi kas</strong><p>Pilih bulan atau rentang tanggal lain untuk melihat riwayat kas.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>TANGGAL & WAKTU</th><th>PELANGGAN</th><th>KETERANGAN</th><th>KAS MASUK</th><th>STATUS</th></tr></thead><tbody><?php foreach($cashEntries as $entry): ?><tr><td><?= e(date('d M Y H:i',strtotime($entry['created_at']))) ?></td><td><strong><?= e($entry['name']) ?></strong><small class="subcell"><?= e($entry['code']) ?></small></td><td><?= e($entry['description']) ?></td><td class="amount"><?= rupiah((int)$entry['amount']) ?></td><td><span class="badge <?= $entry['status']==='active'?'paid':'inactive' ?>"><?= $entry['status']==='active'?'Aktif':'Dibatalkan' ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?><div class="pagination"><a href="index.php?page=cash&filter=<?= urlencode($cashFilter) ?>&month=<?= urlencode($cashMonth) ?>&start=<?= urlencode($cashStartInput) ?>&end=<?= urlencode($cashEndInput) ?>&cash_page=<?= max(1,$cashPage-1) ?>">‹ Sebelumnya</a><span>Hal <?= $cashPage ?> dari <?= $cashPages ?></span><a href="index.php?page=cash&filter=<?= urlencode($cashFilter) ?>&month=<?= urlencode($cashMonth) ?>&start=<?= urlencode($cashStartInput) ?>&end=<?= urlencode($cashEndInput) ?>&cash_page=<?= min($cashPages,$cashPage+1) ?>">Berikutnya ›</a></div></section>
<script>function toggleCashFilter(){const range=document.getElementById('cash-filter-type').value==='range';document.querySelectorAll('.cash-month-field').forEach(el=>el.hidden=range);document.querySelectorAll('.cash-range-field').forEach(el=>el.hidden=!range)}</script>
<?php else: ?><div class="empty"><strong>Halaman tidak ditemukan</strong></div><?php endif; ?></section><footer class="app-footer"><span>&copy; <?= date("Y") ?> NetTagih</span><span>Versi <?= e(APP_VERSION) ?></span></footer></main>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script><script>document.querySelectorAll(".alert.success").forEach(message=>{const text=message.textContent.trim();message.remove();if(window.Swal){Swal.fire({toast:true,position:"top-end",icon:"success",title:text,showConfirmButton:false,timer:3200,timerProgressBar:true})}else{const notice=document.createElement("div");notice.className="alert success";notice.textContent=text;document.querySelector(".content")?.prepend(notice);setTimeout(()=>notice.remove(),3200)}})</script><script>document.querySelectorAll('.confirm-action-form').forEach(form=>form.addEventListener('submit',async event=>{event.preventDefault();if(!window.Swal){form.submit();return}const result=await Swal.fire({icon:'warning',title:form.dataset.confirmTitle,text:form.dataset.confirmText,showCancelButton:true,confirmButtonText:'Ya, lanjutkan',cancelButtonText:'Batal',confirmButtonColor:'#dc3545'});if(result.isConfirmed)form.submit()}));document.querySelectorAll('.payment-form').forEach(form=>form.addEventListener('submit',async event=>{event.preventDefault();if(!window.Swal){form.submit();return}const dateInput=form.querySelector('[name="paid_date"]');const result=await Swal.fire({title:'Catat pembayaran?',text:'Pilih tanggal pembayaran invoice.',input:'date',inputValue:dateInput.value,showCancelButton:true,confirmButtonText:'Catat pembayaran',cancelButtonText:'Batal',inputValidator:value=>value?undefined:'Tanggal pembayaran wajib diisi.'});if(result.isConfirmed){dateInput.value=result.value;form.submit()}}))</script><script>async function openPackageModal(mode){const select=document.getElementById("package-select"),option=select?.selectedOptions[0];if(mode==="edit"&&!option?.dataset.id){await Swal.fire({icon:"info",text:"Pilih paket yang ingin diedit."});return}const result=await Swal.fire({title:mode==="edit"?"Edit referensi paket":"Tambah referensi paket",html:"<label style=\"display:block;text-align:left;font-size:13px;font-weight:600;margin:12px 0 4px\">Nama paket<input id=\"swal-package-name\" class=\"swal2-input\" placeholder=\"Contoh: Home 30 Mbps\" maxlength=\"80\" style=\"margin:6px 0 0;width:100%\"></label><label style=\"display:block;text-align:left;font-size:13px;font-weight:600;margin:12px 0 4px\">Biaya/bln<input id=\"swal-package-fee\" class=\"swal2-input\" type=\"number\" min=\"0\" max=\"2000000000\" placeholder=\"Contoh: 250000\" style=\"margin:6px 0 0;width:100%\"></label>",showCancelButton:true,confirmButtonText:"Simpan paket",cancelButtonText:"Batal",focusConfirm:false,didOpen:()=>{if(mode==="edit"){document.getElementById("swal-package-name").value=option.value;document.getElementById("swal-package-fee").value=option.dataset.fee}},preConfirm:()=>{const name=document.getElementById("swal-package-name").value.trim(),fee=document.getElementById("swal-package-fee").value;if(!name||fee===""||Number(fee)<0||Number(fee)>2000000000){Swal.showValidationMessage("Isi nama paket dan biaya bulanan dengan benar.");return false}return{name,fee}}});if(!result.isConfirmed)return;const post=document.createElement("form");post.method="post";post.action="index.php?page=customers";const values={csrf:document.querySelector("input[name=csrf]")?.value||"",action:mode==="edit"?"package_update":"package_add",package_id:mode==="edit"?option.dataset.id:"",package_name:result.value.name,package_fee:result.value.fee};for(const [name,value] of Object.entries(values)){const input=document.createElement("input");input.type="hidden";input.name=name;input.value=value;post.appendChild(input)}document.body.appendChild(post);post.submit()}document.getElementById("add-package")?.addEventListener("click",()=>openPackageModal("add"));document.getElementById("edit-package")?.addEventListener("click",()=>openPackageModal("edit"));document.getElementById("package-select")?.addEventListener("change",event=>{const fee=event.target.selectedOptions[0]?.dataset.fee;if(fee!==undefined){const input=document.querySelector("input[name=monthly_fee]");if(input)input.value=fee}})</script></body></html>

