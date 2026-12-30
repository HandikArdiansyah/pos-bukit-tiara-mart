# QRIS Dinamis (Midtrans Core API) — Panduan

## 1. Cara kerja singkat
1. Kasir pilih **QRIS** → backend membuat transaksi **draft** + **reservasi stok** + charge ke Midtrans → QR unik tampil.
2. Pelanggan scan & bayar. Midtrans mengirim **webhook** ke `/webhook/midtrans.php`.
3. Backend memverifikasi **signature**, mencocokkan order/nominal, lalu **menanyakan status resmi ke Midtrans (Status API)**. Hanya status resmi itu yang dipakai.
4. Bila `settlement`: stok dikurangi, transaksi `selesai`, nomor struk dibuat, masuk laporan & rekap shift.
5. Browser hanya polling `kasir/qris_status.php` (tiap 3 dtk). Bila webhook gagal/terlambat, polling ini sendiri memeriksa Midtrans (mekanisme cadangan).

Status: transaksi `draft → selesai | batal`; pembayaran (`payment_attempts.status`) `pending → paid | expired | failed | cancelled | needs_review`.
Pembayaran tunai **tidak berubah alurnya**.

## 2. Upgrade dari versi lama (WAJIB, urut)
1. **Backup database** (phpMyAdmin → Export, atau `mysqldump`).
2. Salin file proyek baru ke `htdocs/pos` (timpa; `config/config.php` baru tetap kompatibel — nilai bawaan sama).
3. Jalankan migration (aman, idempoten, tanpa DROP):
   ```
   C:\xampp\php\php.exe database\migrate.php
   ```
   Jangan mengimpor ulang `pos_bukit_tiara_mart.sql` pada database yang sudah berisi data (file itu memuat `DROP TABLE`, hanya untuk instalasi baru).
4. Buat `.env` dari `.env.example` (lihat bagian 3).
5. Tes alur tunai dulu, lalu QRIS.

> Bila migration belum dijalankan, halaman kasir menampilkan pesan peringatan.

## 3. Konfigurasi `.env`
Salin `.env.example` → `.env` (jangan di-commit, sudah ada di `.gitignore`, dan diblokir `.htaccess`). Isi:
- `MIDTRANS_IS_PRODUCTION=false` (Sandbox) / `true` (Production)
- `MIDTRANS_SERVER_KEY` — dari Midtrans Dashboard → Settings → Access Keys. Beri izin **Core API (Write)** dan **Cancel transaction (Write)**. Server Key hanya ditampilkan sekali saat dibuat.
- `MIDTRANS_SIGNATURE_SECRET_KEY` — sejak 28 Okt 2026 kunci verifikasi notifikasi terpisah dari Server Key. Kosongkan hanya jika nilainya masih sama dengan Server Key (akun lama). Bila notifikasi selalu ditolak `invalid_signature`, isi variabel ini.
- Saat rotasi kunci, isi kunci lama di `MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS` sementara waktu.
- `MIDTRANS_CLIENT_KEY`, `MIDTRANS_MERCHANT_ID` (opsional; bila `MERCHANT_ID` diisi, dicocokkan dengan notifikasi).
- `APP_URL=http://localhost/pos`

Sandbox dan Production dibedakan oleh `MIDTRANS_IS_PRODUCTION` (URL API otomatis berbeda). Gunakan kunci Sandbox hanya untuk Sandbox.

Error `curl error 60` (SSL) di XAMPP Windows: unduh `cacert.pem` dan isi `MIDTRANS_CA_BUNDLE=C:/xampp/php/extras/ssl/cacert.pem`. Verifikasi SSL jangan dimatikan.

## 4. Webhook (butuh URL publik)
Midtrans tidak bisa menjangkau `localhost`. Saat uji, buat tunnel:
```
ngrok http 80          # atau: cloudflared tunnel --url http://localhost:80
```
URL notifikasi: `https://<domain-tunnel>/pos/webhook/midtrans.php`
Daftarkan di Midtrans Dashboard → Settings → Payment → **Payment Notification URL** (Sandbox & Production terpisah).
Alternatif tanpa mengubah dashboard: isi `MIDTRANS_NOTIFICATION_URL` di `.env` (dikirim sebagai header `X-Override-Notification`).
Tanpa webhook pun pembayaran tetap terdeteksi lewat polling kasir selama halaman pembayaran terbuka.

## 5. Uji di Sandbox
1. Isi `.env` dengan kunci Sandbox, `MIDTRANS_IS_PRODUCTION=false`.
2. Login kasir → tambah produk → Bayar → QRIS → QR tampil.
3. Simulasikan pembayaran dengan **Midtrans QRIS/GoPay simulator** (docs.midtrans.com → *Testing Payment on Sandbox*; tempel QR/`qr_string`/URL QR di simulator).
4. Pastikan: status berubah "Pembayaran berhasil", struk bisa dicetak, laporan & shift bertambah, stok berkurang **sekali**.
5. Uji juga: biarkan kedaluwarsa (default 15 menit, `MIDTRANS_QRIS_EXPIRY_MINUTES`), tombol Batalkan, dan webhook ulang dari dashboard (*Transactions → Resend notification*).

Pengujian otomatis (tanpa Midtrans, memakai gateway tiruan, database `*_test`):
```
APP_ENV=testing DB_NAME=pos_bukit_tiara_mart_test DB_HOST=127.0.0.1 PAYMENT_GATEWAY=mock \
MIDTRANS_SERVER_KEY=test-key-bukan-asli MOCK_GATEWAY_FILE=/tmp/mock_gateway.json php tests/run.php
```
Ini menguji logika bisnis, **bukan** koneksi nyata ke Midtrans.

## 6. Menuju Production
- Aktifkan QRIS di akun Midtrans Production (verifikasi merchant & rekening settlement bank bisnis).
- Ganti ke kunci Production, `MIDTRANS_IS_PRODUCTION=true`, daftarkan Notification URL Production.
- Server dengan domain HTTPS publik (bukan localhost/tunnel), sertifikat valid, `APP_ENV=production`, `APP_DEBUG=false`.
- Pasang Server Key dengan izin minimal; simpan di `.env`/environment server; batasi akses file `.env`.
- Uji 1 transaksi nominal kecil sungguhan, cek di dashboard Midtrans & laporan POS.
- Jadwalkan (opsional) `php bin/sweep.php` tiap 5 menit.
- Pantau menu **Rekonsiliasi QRIS** (kepala toko) dan `storage/logs/app.log`.

## 7. Pembayaran terlambat / rekonsiliasi
Bila uang masuk tetapi transaksi tidak bisa diselesaikan otomatis (dibayar setelah kedaluwarsa/dibatalkan, stok habis, nominal/jenis tidak cocok), status = `needs_review`. Transaksi **tidak** masuk laporan & stok **tidak** berkurang. Kepala toko di **Rekonsiliasi QRIS** dapat: *Selesaikan transaksi* (hanya untuk terlambat/stok; dikonfirmasi ulang ke Midtrans; ditolak bila shift kasir hari itu sudah ditutup), *Cek status*, atau *Sudah ditangani* (mis. setelah refund manual di dashboard Midtrans).

## 8. Aturan penting
- Satu kasir hanya boleh punya **satu** QRIS pending; tutup shift diblok selama ada QRIS pending.
- Reservasi stok berlaku sampai waktu kedaluwarsa QR + 2 menit; setelah itu otomatis tidak menahan stok.
- Total QRIS harus bilangan bulat rupiah.
- Log: `storage/logs/app.log` (kunci rahasia disamarkan), tabel `payment_webhook_logs` (payload disanitasi, tanpa signature).
- Struktur baru: `payment_attempts`, `stock_reservations`, `payment_webhook_logs`, `schema_migrations`; kolom baru `payments.provider/payment_status/external_transaction_id/created_at/updated_at`. Baris `payments` hanya dibuat saat lunas (data lama otomatis `paid`).
