<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

if (isset($_SESSION['customer_id'])) go('customer-portal.php');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $code = trim($_POST['code'] ?? '');
    $password = $_POST['password'] ?? '';
    $query = db()->prepare("SELECT id,name,portal_password FROM customers WHERE code=? AND status='active' LIMIT 1");
    $query->execute([$code]);
    $customer = $query->fetch();
    if ($customer && $customer['portal_password'] && password_verify($password, $customer['portal_password'])) {
        session_regenerate_id(true);
        $_SESSION['customer_id'] = (int)$customer['id'];
        $_SESSION['customer_name'] = $customer['name'];
        go('customer-portal.php');
    }
    $error = 'Kode pelanggan atau kata sandi salah, atau akses portal belum diaktifkan.';
}
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#2667e8"><link rel="manifest" href="manifest.json"><link rel="icon" href="assets/icon.svg" type="image/svg+xml"><link rel="apple-touch-icon" href="assets/icon.svg"><script src="assets/pwa.js" defer></script><title>Login pelanggan · NetTagih</title><link rel="stylesheet" href="assets/style.css"></head><body class="auth-body"><main class="auth-card"><div class="brand-mark">N</div><p class="eyebrow">NETTAGIH · PORTAL PELANGGAN</p><h1>Masuk pelanggan</h1><p class="muted">Gunakan kode pelanggan dan kata sandi dari administrator.</p><?php if($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><label>Kode pelanggan<input name="code" required autocomplete="section-nettagih-customer username"></label><label>Kata sandi<input name="password" type="password" required autocomplete="section-nettagih-customer current-password"></label><button class="btn primary full">Masuk</button></form><p class="muted" style="margin-top:18px"><a href="index.php?page=login">Login administrator</a></p></main><footer class="app-footer"><span>&copy; <?= date("Y") ?> NetTagih</span><span>Versi <?= e(APP_VERSION) ?></span></footer></body></html>
