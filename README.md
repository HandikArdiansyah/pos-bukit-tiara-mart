# POS Bukit Tiara Mart (PHP OOP + MySQL)

## Kebutuhan
PHP 8.1+ (ekstensi: pdo_mysql, mbstring, iconv, fileinfo), MySQL 8 / MariaDB 10.5+, Apache/Nginx.

## Instalasi
1. Impor `database/pos_bukit_tiara_mart.sql` (membuat database `pos` + data contoh).
2. Edit `config/config.php` (kredensial DB, `base_url`, timezone).
3. Pastikan folder `uploads/produk`, `storage/struk`, `storage/laporan` dapat ditulis oleh web server.
4. Jalankan migration QRIS: `php database/migrate.php` (aman untuk data lama), lalu salin `.env.example` → `.env` dan isi kunci Midtrans.
5. Buka `http://localhost/pos/` .

QRIS kini dinamis (Midtrans Core API) — lihat **docs/QRIS_MIDTRANS.md** (konfigurasi, webhook, pengujian Sandbox, Production). Gambar `assets/qris.png` tidak dipakai lagi.

Akun contoh (password semua `password123`, disimpan dengan `password_hash` PHP): `budi_kepala`, `sari_kasir1`, `dedi_kasir2`, `rina_manager`.

## Struktur
```
pos/
├── config/config.php            konfigurasi DB, base_url, timezone
├── database/pos_bukit_tiara_mart.sql
├── src/
│   ├── bootstrap.php            autoload, sesi, helper global (e, rupiah, csrf, flash)
│   ├── Core/                    Config, Database(PDO), Auth($_SESSION), Period, Numbering, Pdf, View
│   ├── Model/                   User, Category, Product, StockBatch, StockOpname, Transaction, ShiftClosure
│   ├── Repository/              User, Category, Product, Stock, Transaction, Shift (query baca)
│   └── Service/                 Auth, User, Product, Stock, Sales, Shift, Receipt, Report (aturan bisnis)
├── login.php  logout.php  index.php
├── kepala/   dashboard.php produk.php stok.php transaksi.php karyawan.php
├── kasir/    kasir.php pembayaran.php pay.php struk.php riwayat.php shift.php menunggu.php
├── manager/  index.php export.php
├── api/chart.php                data grafik dashboard kepala toko
├── assets/app.js                modal, filter instan, grafik canvas
├── uploads/produk/              foto produk
└── storage/struk, storage/laporan   PDF struk & laporan (tidak bisa diakses langsung)
```

## Tampilan (CSS hi-fi hijau)
- Semua gaya ada di `assets/style.css` (warna, font Inter, radius, ukuran sesuai desain hi-fi). Kerangka halaman (sidebar, judul, kartu) dibuat di `src/Core/View.php`.
- `View::header($judul, $nav, $aktif, $layout)` punya tiga layout: `app` (sidebar + konten), `plain` (tanpa sidebar, dipakai manager), `auth` (kartu di tengah, dipakai login dan halaman menunggu).
- Font Inter dimuat dari Google Fonts (butuh internet); bila offline, otomatis memakai font sistem.
- Helper format tampilan di `src/bootstrap.php`: `rupiah()`, `tanggal()` (28 Nov 2026), dan `jam()` (14:05).
- Warna grafik dan kalender rentang tanggal diatur di `assets/app.js` dan `assets/style.css`.

## Keamanan password
- Password disimpan dengan `password_hash()` (salt otomatis). Hash SHA-256 lama tetap bisa dipakai login dan otomatis diganti ke hash baru saat user berhasil login, jadi akun lama tidak perlu di-reset.


## Keamanan
Ringkasan kontrol, batasan (termasuk DDoS), dan checklist pengerasan: **docs/KEAMANAN.md**. Setelah memperbarui kode, jalankan ulang `php database/migrate.php`. Password kasir/manager diatur kepala toko lewat menu **Karyawan** (halaman itu menandai akun yang masih memakai password contoh); kepala toko mengganti password sendiri lewat menu **Ganti Password**.

## Membersihkan data transaksi uji coba
Jangan menghapus transaksi langsung di phpMyAdmin (stok tidak kembali, struk PDF tertinggal). Gunakan alat resmi:
```
php bin/hapus_transaksi.php --batal    # hapus transaksi QRIS batal/gagal (aman, tidak memengaruhi stok & laporan)
php bin/hapus_transaksi.php --id=123   # hapus satu transaksi penjualan (stok dikembalikan)
php bin/hapus_transaksi.php --semua    # hapus SEMUA transaksi penjualan, rekap tutup shift, log webhook; stok dikembalikan
```
Alat ini membuat backup otomatis dulu, meminta Anda mengetik kalimat konfirmasi, menolak bila masih ada QRIS yang menunggu pembayaran, dan tidak menyentuh transaksi opname stok. Untuk data operasional sungguhan, pembatalan setelah pembayaran sebaiknya lewat fitur retur/void (agar laporan dan jejak audit tetap benar).
