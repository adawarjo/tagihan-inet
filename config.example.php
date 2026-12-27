<?php
declare(strict_types=1);

session_name('NETTAGIH_APP_SESSION');
session_start();

const APP_NAME = 'NetTagih';
const APP_VERSION = '1.0.0';
const DB_HOST = '127.0.0.1';
const DB_NAME = 'tagihan_internet';
const DB_USER = 'root';
const DB_PASS = '';

function db(): PDO
{
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function e(?string $value): string { return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8'); }
function rupiah(int|float $amount): string { return 'Rp ' . number_format((float)$amount, 0, ',', '.'); }
function logged_in(): bool { return isset($_SESSION['user_id']); }
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function verify_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419); exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
    }
}
function go(string $url): never { header('Location: ' . $url); exit; }
