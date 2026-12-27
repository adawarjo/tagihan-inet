# NetTagih

Aplikasi sederhana untuk mengelola pelanggan layanan internet, membuat tagihan bulanan, dan mencatat pembayaran. Dibuat dengan PHP 8+, MySQL, PDO, dan HTML/CSS.

## Instalasi

1. Buat database dan tabel dengan mengimpor `schema.sql` ke MySQL:

   ```sh
   mysql -u root -p < schema.sql
   ```

2. Salin `config.example.php` menjadi `config.php`, lalu sesuaikan `DB_HOST`, `DB_NAME`, `DB_USER`, dan `DB_PASS`.
3. Arahkan document root web server ke folder proyek ini, dengan PHP 8+ dan ekstensi `pdo_mysql` aktif.
4. Buka `index.php`. Saat pertama kali dijalankan, aplikasi meminta pembuatan akun administrator. Kata sandi minimal 8 karakter.

## Fitur

- Ringkasan pelanggan aktif, tagihan belum dibayar, piutang, dan penerimaan bulan ini.
- Tambah dan edit data pelanggan serta paket dan biaya bulanan.
- Cari pelanggan berdasarkan nama, kode, atau telepon; filter status aktif/nonaktif; dan hapus pelanggan yang belum memiliki invoice atau transaksi terkait.
- Buat invoice untuk seluruh pelanggan aktif berdasarkan periode yang dipilih. Invoice duplikat untuk pelanggan dan periode yang sama dilewati.
- Catat pembayaran invoice.
- Lihat rekap tagihan per periode, termasuk total invoice, penerimaan, dan sisa tagihan; rekap dapat dicetak.
- Buka dan cetak invoice atau bukti pembayaran per invoice.
- Login pelanggan dengan kode pelanggan dan kata sandi untuk melihat tagihan serta invoice miliknya.
- Batalkan pembayaran invoice yang sudah tercatat. Jika pembayaran memakai deposit otomatis, saldo dikembalikan dan dicatat di riwayat.
- Catat saldo deposit pelanggan, lihat riwayat transaksi deposit beserta tanggal dan waktunya, dan gunakan saldo untuk melunasi invoice otomatis jika mencukupi.
- Buat tagihan bulanan otomatis pada tanggal 1 melalui cron server.
- Login administrator, hash kata sandi, prepared statement PDO, dan token CSRF pada formulir.

## Catatan

Gunakan HTTPS saat dipasang di server publik. Untuk pemakaian multi-admin atau pengiriman pengingat tagihan, aplikasi ini perlu dikembangkan lebih lanjut.

## Deposit dan tagihan otomatis

Jika database sudah berisi tabel lama, jalankan `migration_deposit.sql`, `migration_customer_login.sql`, lalu `migration_audit_ledger.sql` satu kali. Instalasi baru cukup mengimpor `schema.sql`. Migrasi audit menambahkan catatan pembayaran dan koreksi deposit; jangan dijalankan berulang.

Deposit ditambahkan dari kolom Deposit pada menu Pelanggan. Setiap penambahan dan pemakaian saldo tersimpan di `wallet_transactions`. Koreksi dan penghapusan deposit menyimpan transaksi asal beserta jejak perubahan pada `deposit_adjustments`. Riwayat pembayaran tunai yang dibatalkan tetap terlihat sebagai transaksi berstatus dibatalkan. Saat invoice dibuat, saldo pelanggan dipotong dan invoice ditandai lunas jika saldonya cukup.

Administrator mengaktifkan portal dari form tambah/edit pelanggan dengan mengisi kata sandi minimal 8 karakter. Pelanggan masuk melalui `customer-login.php` memakai kode pelanggan sebagai username. Kata sandi bisa diganti dari form edit pelanggan; kosongkan kolomnya untuk mempertahankan kata sandi saat ini.

Jadwalkan cron pada server agar menjalankan skrip pada tanggal 1 setiap bulan. Contoh (sesuaikan path dan zona waktu server):

```cron
5 0 1 * * /usr/bin/php /var/www/tagihan/cron-billing.php >> /var/log/nettagih-billing.log 2>&1
```

Skrip aman dijalankan ulang untuk periode yang sama; invoice duplikat dilewati. Pastikan waktu cron sesuai zona waktu operasional yang diinginkan.
