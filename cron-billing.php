<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Akses ditolak. Jalankan skrip ini melalui CLI.\n");
}

require __DIR__ . '/config.php';
require __DIR__ . '/billing.php';

$period = date('Y-m');
$created = generate_monthly_invoices(db(), $period);
fwrite(STDOUT, sprintf("Periode %s: %d tagihan baru dibuat.\n", $period, $created));
