# POS Bukit Tiara Mart

Aplikasi **Point of Sale (POS)** berbasis web untuk toko ritel, dibangun dengan **PHP OOP native dan MySQL/MariaDB** tanpa framework dan tanpa Composer. Mencakup penjualan tunai, **QRIS dinamis (Midtrans Core API)**, stok per batch dengan tanggal kedaluwarsa, flash sale, stok opname, tutup shift, laporan PDF, dan audit log.

Repositori: <https://github.com/HandikArdiansyah/pos-bukit-tiara-mart>

## Daftar isi

1. [Fitur per peran](#1-fitur-per-peran)
2. [Teknologi](#2-teknologi)
3. [Instalasi](#3-instalasi)
4. [Akun contoh](#4-akun-contoh)
5. [Konfigurasi](#5-konfigurasi)
6. [Arsitektur](#6-arsitektur)
7. [Aturan bisnis](#7-aturan-bisnis)
8. [QRIS dinamis](#8-qris-dinamis-midtrans)
9. [Endpoint](#9-endpoint)
10. [Basis data](#10-basis-data)
11. [Keamanan](#11-keamanan)
12. [Alat CLI](#12-alat-cli-dan-pemeliharaan)
13. [Pengujian](#13-pengujian)
14. [Deployment](#14-checklist-deployment)
15. [Pemecahan masalah](#15-pemecahan-masalah)
16. [Keterbatasan](#16-keterbatasan-yang-diketahui)

---

## 1. Fitur per peran

Sistem memiliki tiga peran: **kepala toko** (`kepala_toko`), **kasir** (`kasir`), dan **manager** (`manager`).

### Kepala toko

| Menu | Fungsi |
|---|---|
| **Dashboard** | Tanggal dan jam, jumlah transaksi, penjualan, dan laba kotor hari ini. Grafik omset dan laba (hari ini, 7 hari, 30 hari). Daftar stok menipis (di bawah 10). Daftar barang minus hasil opname dan tombol **Ganti kerugian**. |
| **Produk** | Tab Produk, Kategori, dan Supplier (tambah, ubah, hapus, cari). Kode otomatis `PRD-001`, `KAT-001`, `SUP-001`. Foto produk JPG/PNG/WEBP, maksimal 2 MB. |
| **Stok** | Tambah stok (batch baru), detail batch per produk, stok mendekati expired, flash sale, buang stok expired, dan sesi stok opname. |
| **Transaksi** | Konfirmasi tutup shift kasir. Riwayat transaksi (termasuk HPP dan laba kotor), riwayat pembelian stok, dan riwayat stok opname, masing-masing dengan filter. |
| **Rekonsiliasi** | Menangani pembayaran QRIS yang uangnya masuk tetapi transaksinya belum bisa diselesaikan. Menampilkan 30 percobaan QRIS terakhir. |
| **Karyawan** | Kelola pengguna dan password (akun sendiri tidak bisa dihapus atau diubah perannya). Memperingatkan akun yang masih memakai password contoh. |
| **Audit Log** | Catatan aktivitas, filter tanggal dan jenis aksi, 50 baris per halaman. |
| **Ganti Password** | Mengganti password milik kepala toko sendiri. |

### Kasir

| Menu | Fungsi |
|---|---|
| **Kasir** | Katalog produk, filter kategori, pencarian instan, kelompok flash sale, dan keranjang. |
| **Pembayaran** | Tunai (tombol uang pas, 50.000, 100.000, 200.000, hitung kembalian) atau QRIS dinamis. Cetak struk PDF. |
| **Riwayat** | Transaksi milik sendiri pada hari ini, filter nomor struk dan metode. |
| **Duty/Shift** | Rekap tunai, QRIS, jumlah transaksi, dan tutup shift. |

Pintasan di halaman kasir:

| Tombol | Aksi |
|---|---|
| Ketik langsung | Fokus pindah ke kolom cari (perangkat dengan mouse/keyboard) |
| `/` | Fokus dan pilih isi kolom cari |
| `Esc` | Kosongkan pencarian |
| `Enter` | Masukkan produk ke keranjang bila kodenya cocok persis atau hasil cari hanya satu (mendukung scanner barcode) |

### Manager

| Menu | Fungsi |
|---|---|
| **Dashboard** | Filter tanggal atau semua data. Total penjualan, laba kotor, jumlah transaksi, qty expired yang dibuang, kerugian stok expired, nilai aset stok aktif, grafik tren, produk terlaris dan terendah. |
| **Opname** | Konfirmasi pembayaran ganti rugi stok opname. |
| **Laporan** | Ekspor PDF: Transaksi, Penjualan, Stok expired, Stok produk, Pembelian stok, dan Stok opname. |

---

## 2. Teknologi

| Lapisan | Teknologi |
|---|---|
| Backend | PHP 8.1+, OOP, autoloader sendiri (namespace `App\`) |
| Database | MySQL 8 atau MariaDB 10.5+, PDO prepared statement |
| Frontend | HTML, CSS (`assets/style.css`), JavaScript vanilla, grafik `<canvas>` |
| QR code | `assets/vendor/qrcode.js` (lisensi MIT, sudah disertakan) |
| Pembayaran | Midtrans Core API lewat cURL, tanpa SDK |
| PDF | Pembuat PDF internal (`src/Core/Pdf.php`) |
| Web server | Apache (XAMPP) atau Nginx |

Ekstensi PHP yang dibutuhkan: `pdo_mysql`, `mbstring`, `iconv`, `fileinfo`, `curl`, `json`.

---

## 3. Instalasi

Contoh berikut memakai XAMPP di Windows.

### 3.1 Ambil kode

```bash
cd C:\xampp\htdocs
git clone https://github.com/HandikArdiansyah/pos-bukit-tiara-mart.git pos
cd pos
```

### 3.2 Impor database (hanya instalasi baru)

```bash
C:\xampp\mysql\bin\mysql.exe -u root -p < database\pos_bukit_tiara_mart.sql
```

Bisa juga lewat phpMyAdmin → Import. File ini membuat database `pos_bukit_tiara_mart` beserta data contoh.

> **Peringatan:** file SQL berisi `DROP TABLE`. Jangan impor ulang pada database yang berisi data asli.

### 3.3 Siapkan `.env`

```bash
copy .env.example .env
```

Sesuaikan `APP_URL` dan kredensial database. Kunci Midtrans hanya diperlukan untuk QRIS.

### 3.4 Jalankan migration (wajib)

```bash
C:\xampp\php\php.exe database\migrate.php
```

Migration bersifat idempoten dan mempertahankan data lama. Tanpa langkah ini halaman kasir tidak bisa dipakai.

### 3.5 Izin tulis

Web server harus bisa menulis ke `uploads/produk/`, `storage/struk/`, `storage/laporan/`, dan `storage/logs/`.

### 3.6 Jalankan

Aktifkan Apache dan MySQL, lalu buka <http://localhost/pos/>.

<details>
<summary>Alternatif: server bawaan PHP (hanya untuk pengembangan lokal)</summary>

Set `APP_URL=http://127.0.0.1:8000` di `.env`, lalu:

```bash
php -S 127.0.0.1:8000 -t .
```

Server bawaan **tidak membaca `.htaccess`**, sehingga file seperti `.env` bisa diunduh. Jangan buka ke jaringan.
</details>

### Upgrade dari versi lama

1. Backup database.
2. Timpa file proyek dengan versi baru (simpan `.env` dan `uploads/`).
3. Jalankan `php database/migrate.php`.
4. Uji alur tunai, lalu QRIS.

---

## 4. Akun contoh

Semua password: `password123`

| Username | Peran | Halaman awal |
|---|---|---|
| `budi_kepala` | Kepala toko | `kepala/dashboard.php` |
| `sari_kasir1` | Kasir | `kasir/kasir.php` |
| `dedi_kasir2` | Kasir | lihat catatan |
| `rina_manager` | Manager | `manager/index.php` |

> Data contoh menyimpan tutup shift `dedi_kasir2` **pada hari impor** dengan status menunggu. Karena itu akun ini langsung masuk ke halaman "Menunggu konfirmasi" pada hari tersebut.

**Ganti semua password contoh sebelum dipakai sungguhan.**

---

## 5. Konfigurasi

Prioritas: environment variable server → file `.env` → nilai bawaan di `config/config.php`.

### Aplikasi dan database

| Variabel | Bawaan | Keterangan |
|---|---|---|
| `APP_URL` | `http://localhost/pos` | URL lengkap. Path-nya menjadi `base_url`. |
| `APP_ENV` | `production` | `production`, `local`, atau `testing` |
| `APP_DEBUG` | `false` | Tampilkan detail error |
| `APP_TIMEZONE` | `Asia/Jakarta` | Zona waktu PHP dan sesi MySQL |
| `DB_HOST` | `127.0.0.1` | |
| `DB_PORT` | `3306` | |
| `DB_NAME` | `pos_bukit_tiara_mart` | |
| `DB_USER` | `root` | |
| `DB_PASS` | kosong | |
| `SESSION_IDLE_SECONDS` | `1800` | Minimal 60 |
| `SESSION_MAX_SECONDS` | `43200` | Minimal 300 |

### Midtrans

| Variabel | Bawaan | Keterangan |
|---|---|---|
| `MIDTRANS_IS_PRODUCTION` | `false` | `false` = Sandbox |
| `MIDTRANS_SERVER_KEY` | kosong | Wajib untuk QRIS |
| `MIDTRANS_CLIENT_KEY` | kosong | Opsional |
| `MIDTRANS_MERCHANT_ID` | kosong | Bila diisi, dicocokkan dengan status pembayaran |
| `MIDTRANS_SIGNATURE_SECRET_KEY` | kosong | Bila kosong memakai Server Key |
| `MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS` | kosong | Untuk masa rotasi kunci |
| `MIDTRANS_QRIS_ACQUIRER` | `gopay` | |
| `MIDTRANS_QRIS_EXPIRY_MINUTES` | `15` | Rentang 1–60 |
| `MIDTRANS_NOTIFICATION_URL` | kosong | Override URL webhook per transaksi |
| `MIDTRANS_CA_BUNDLE` | kosong | Path `cacert.pem` bila muncul curl error 60 |

### Pengujian dan alat

| Variabel | Keterangan |
|---|---|
| `PAYMENT_GATEWAY` | `midtrans` (bawaan) atau `mock`. `mock` hanya aktif bila `APP_ENV=testing` dan bukan production. |
| `MOCK_GATEWAY_FILE` | File status gateway tiruan |
| `MYSQLDUMP_PATH` | Lokasi `mysqldump` untuk backup (environment variable, bukan `.env`) |

---

## 6. Arsitektur

```mermaid
flowchart TD
    B[Browser] --> P["Halaman PHP<br/>kasir/ kepala/ manager/"]
    M[Midtrans] -->|webhook| W[webhook/midtrans.php]
    P --> C["Core<br/>Auth, View, Logger, RateLimiter"]
    P --> S["Service<br/>aturan bisnis"]
    P --> R["Repository<br/>query"]
    W --> H[MidtransWebhookHandler]
    H --> S
    S --> R
    S --> G[PaymentGatewayInterface]
    G --> M
    R --> D[(MySQL / MariaDB)]
    S --> D
```

- **Halaman** menangani request, memeriksa akses, dan merender HTML.
- **Service** memuat aturan bisnis dan transaksi database.
- **Repository** memuat query (sebagian service juga menjalankan query sendiri).
- **Model** memetakan baris database ke objek.
- **Payment** mengisolasi gateway di balik interface, sehingga bisa diganti gateway tiruan saat pengujian.

### Struktur folder

```
pos/
├── index.php, login.php, logout.php, ganti-password.php
├── .env.example, .gitignore, .htaccess
├── config/config.php
├── api/chart.php
├── kasir/      kasir, pembayaran, pay, qris_create, qris_status, qris_cancel,
│               struk, riwayat, shift, menunggu
├── kepala/     dashboard, produk, stok, transaksi, rekonsiliasi, karyawan, audit
├── manager/    index, opname, laporan, export
├── webhook/midtrans.php
├── src/
│   ├── bootstrap.php   autoload, sesi, header keamanan, helper global
│   ├── Core/           Audit, Auth, Config, Database, Env, Logger, LoginGuard, Numbering,
│   │                   PasswordPolicy, Pdf, Period, RateLimiter, Schema, View
│   ├── Model/          Model, User, Category, Supplier, Product, StockBatch,
│   │                   StockOpname, Transaction, ShiftClosure
│   ├── Repository/     User, Category, Supplier, Product, Stock, StockReservation,
│   │                   Transaction, Payment, PaymentAttempt, Shift, WebhookLog
│   ├── Service/        Auth, User, Category, Supplier, Product, Stock, StockAllocator,
│   │                   Sales, Payment, Shift, Receipt, Report, Chart
│   └── Payment/        interface, factory, Midtrans, Mock, signature, webhook, exception
├── database/   pos_bukit_tiara_mart.sql, migrate.php
├── bin/        backup.php, backup.bat, sweep.php, hapus_transaksi.php, diagnose_db.php
├── assets/     app.js, style.css, vendor/qrcode.js
├── docs/       KEAMANAN.md, QRIS_MIDTRANS.md
├── tests/      pengujian logika, keamanan, HTTP, DOM, dan responsif
├── storage/    logs/, struk/, laporan/, backups/ (dibuat oleh backup)
└── uploads/produk/
```

---

## 7. Aturan bisnis

### 7.1 Stok per batch

- Setiap penambahan stok membuat **satu batch baru** dengan supplier, harga beli per karton, jumlah karton, isi per karton, dan tanggal expired.
- Total harga beli = harga per karton × jumlah karton.
- Modal per pcs (`unit_cost`) = harga per karton ÷ isi per karton.
- Penjualan memakai **FEFO** (*first expired, first out*).
- Laba kotor = penjualan − modal batch yang benar-benar terjual.

### 7.2 Siklus kedaluwarsa

| Kondisi batch | Perlakuan |
|---|---|
| Expired lebih dari 5 hari lagi | Dijual dengan harga normal |
| 5 hari atau kurang | Hilang dari katalog normal; kepala toko dapat mengaktifkan flash sale |
| Flash sale | Dijual seharga **modal batch** (dibulatkan) sampai sebelum tanggal expired |
| Sudah expired | Tidak dijual; dapat dibuang dan dicatat sebagai kerugian aset |

Produk flash sale tampil di bagian teratas katalog, terpisah dari harga normal.

### 7.3 Stok opname dan ganti rugi

Hanya produk yang diisi stok fisiknya yang diproses. Nomor sesi berformat `SOP-YYYYMMDD-NNN`.

| Selisih | Perlakuan |
|---|---|
| Minus | Stok dikurangi mulai dari batch yang paling dekat expired; kerugian dihitung dari modal |
| Nol | Dicatat sebagai cocok |
| Plus | Ditambahkan ke batch aktif, atau dibuat batch penyesuaian baru (modal dan tanggal expired wajib) |

```mermaid
stateDiagram-v2
    [*] --> BelumDiganti: opname minus
    BelumDiganti --> MenungguManager: kepala toko tekan Ganti kerugian
    MenungguManager --> Dikonfirmasi: manager tekan Konfirmasi
    Dikonfirmasi --> [*]: tercatat sebagai transaksi OPG
```

### 7.4 Tutup shift

1. Kasir menekan **Tutup shift**. Uang disetor = total penjualan tunai hari itu.
2. Status menjadi *menunggu*; kasir diarahkan ke halaman tunggu yang memuat ulang tiap 5 detik.
3. Kepala toko mengonfirmasi di menu **Transaksi**.
4. Kasir otomatis keluar dan tidak bisa login lagi pada hari yang sama.

Ketentuan: satu tutup shift per kasir per hari, ditolak bila masih ada QRIS menunggu, dan kasir tidak bisa log out manual.

### 7.5 Penghapusan data

- Produk, kategori, supplier, dan user dihapus secara **lunak** (`is_active = 0`) agar riwayat tetap utuh.
- Produk dengan stok aktif tidak bisa dihapus.
- Kategori yang masih dipakai produk aktif tidak bisa dihapus.

### 7.6 Penomoran

| Prefiks | Jenis | Contoh format |
|---|---|---|
| `TRX` | Penjualan | `TRX-YYYYMMDD-001` |
| `OPG` | Ganti rugi opname | `OPG-YYYYMMDD-001` |
| `SOP` | Sesi stok opname | `SOP-YYYYMMDD-001` |

---

## 8. QRIS dinamis (Midtrans)

Panduan lengkap: [`docs/QRIS_MIDTRANS.md`](docs/QRIS_MIDTRANS.md).

```mermaid
sequenceDiagram
    participant K as Kasir
    participant A as Aplikasi
    participant M as Midtrans
    participant P as Pelanggan
    K->>A: Pilih QRIS
    A->>A: Transaksi draft + reservasi stok
    A->>M: Charge
    M-->>A: qr_string
    A-->>K: Tampilkan QR
    P->>M: Scan dan bayar
    M->>A: Webhook
    A->>A: Verifikasi signature, order, nominal
    A->>M: Cek status resmi
    M-->>A: settlement
    A->>A: Kurangi stok, nomor struk, catat pembayaran
    K->>A: Polling tiap 3 detik
    A-->>K: Lunas
```

### Prinsip

- Browser hanya menampilkan. Status lunas selalu berasal dari Status API Midtrans.
- Harga dan total dihitung ulang di server dari database.
- Stok fisik baru berkurang setelah lunas. Selama menunggu, stok ditahan lewat reservasi (masa berlaku QR + 2 menit).
- Satu kasir hanya boleh punya satu QRIS pending.
- Pemrosesan idempoten: webhook ganda tidak menggandakan penjualan.
- Total QRIS harus rupiah bulat.
- Bila webhook tidak sampai, polling halaman pembayaran memeriksa status (dibatasi sekitar tiap 4 detik).

### Status pembayaran

| Status | Arti |
|---|---|
| `pending` | Menunggu pembayaran |
| `paid` | Lunas, transaksi selesai |
| `expired` | Kedaluwarsa, stok dilepas |
| `cancelled` | Dibatalkan |
| `failed` | Gagal atau ditolak |
| `needs_review` | Uang masuk tetapi perlu ditangani kepala toko |

`needs_review` terjadi antara lain bila pembayaran terlambat, stok sudah habis, atau nominal/jenis/mata uang/merchant tidak cocok. Kasus terlambat atau stok habis dapat diselesaikan dari menu **Rekonsiliasi** selama shift kasir hari itu belum ditutup. Selain itu, tangani di dashboard Midtrans lalu tandai **Sudah ditangani** (catatan minimal 5 karakter).

### Uji di Sandbox

1. Isi Server Key Sandbox, `MIDTRANS_IS_PRODUCTION=false`.
2. Login kasir → pilih produk → Bayar → QRIS.
3. Salin link QR, tempel di QRIS Simulator Midtrans. **Jangan scan dengan e-wallet asli.**
4. Pastikan struk bisa dicetak, laporan bertambah, dan stok berkurang satu kali.

Untuk webhook di lokal, gunakan tunnel (`ngrok http 80`) dan daftarkan:

```
https://<domain-tunnel>/pos/webhook/midtrans.php
```

---

## 9. Endpoint

| Method | Path | Akses | Input | Batas |
|---|---|---|---|---|
| POST | `kasir/pay.php` | Kasir + CSRF | `{method: "tunai", received}` | 30/menit |
| POST | `kasir/qris_create.php` | Kasir + CSRF | keranjang dari sesi | 3/menit |
| GET | `kasir/qris_status.php` | Kasir | `?id=` atau `?current=1` | 120/menit |
| POST | `kasir/qris_cancel.php` | Kasir + CSRF | `{id}` | 20/menit |
| GET | `kasir/struk.php` | Kasir pemilik transaksi | `?id=` | – |
| GET | `api/chart.php` | Kepala toko | `?range=hari_ini\|7_hari\|30_hari` | – |
| GET | `manager/export.php` | Manager | `tabel`, `mode`, `from`, `to` | – |
| POST | `webhook/midtrans.php` | Publik + signature | payload Midtrans | 300/menit per IP |

Nilai `tabel`: `transaksi`, `penjualan`, `stok_expired`, `stok_produk`, `pembelian_stok`, `stok_opname`.

Token CSRF dikirim lewat field `_csrf` atau header `X-CSRF-Token`.

| Kode | Arti |
|---|---|
| 401 / 403 | Belum login / peran tidak sesuai |
| 409 | Shift ditutup atau masih ada QRIS pending |
| 419 | Token CSRF tidak valid |
| 422 | Data tidak valid |
| 429 | Terlalu banyak permintaan |
| 502 | Gateway menolak atau tidak terjangkau |
| 503 | Webhook gagal cek status (Midtrans akan mengirim ulang) |

Signature webhook: `SHA512(order_id + status_code + gross_amount + SignatureSecretKey)`.

---

## 10. Basis data

```mermaid
erDiagram
    categories ||--o{ products : mengelompokkan
    products ||--o{ stock_batches : memiliki
    suppliers |o--o{ stock_batches : memasok
    stock_batches ||--o| batch_discards : dibuang
    products ||--o{ stock_opnames : dihitung
    stock_opnames ||--o{ stock_opname_batches : rincian
    stock_batches ||--o{ stock_opname_batches : disesuaikan
    users |o--o{ transactions : melayani
    transactions ||--o{ transaction_items : berisi
    transaction_items ||--o{ transaction_item_batches : diambil_dari
    stock_batches ||--o{ transaction_item_batches : sumber
    transactions ||--o| payments : dibayar
    transactions ||--o| receipts : struk
    transactions ||--o{ payment_attempts : percobaan_QRIS
    transactions ||--o{ stock_reservations : menahan
    users ||--o{ shift_closures : menutup
    users ||--o{ report_exports : mengekspor
```

| Kelompok | Tabel |
|---|---|
| Master | `users`, `categories`, `suppliers`, `products` |
| Stok | `stock_batches`, `batch_discards`, `stock_opnames`, `stock_opname_batches` |
| Penjualan | `transactions`, `transaction_items`, `transaction_item_batches`, `payments`, `receipts`, `shift_closures` |
| Laporan | `report_exports` |
| QRIS (migration) | `payment_attempts`, `stock_reservations`, `payment_webhook_logs` |
| Keamanan (migration) | `audit_logs`, `login_attempts`, `rate_limits` |
| Sistem (migration) | `schema_migrations` |

**View:** `v_product_stock`, `v_stock_low`, `v_stock_near_expiry`, `v_stock_expired`, `v_active_asset_value`, `v_total_asset_loss`, `v_transaction_profit`, `v_transaction_history`, `v_opname_minus_pending`, `v_opname_awaiting_manager`, `v_cashier_catalog`.

> Katalog kasir dan daftar mendekati expired memakai query di Repository dengan batas 5 hari, bukan `v_cashier_catalog` atau `v_stock_near_expiry` (view terakhir memakai batas 30 hari).

| Migration | Isi |
|---|---|
| `2026_12_13_001_qris_dynamic_midtrans` | Kolom gateway pada `payments` dan tabel QRIS |
| `2026_12_17_002_security_audit` | Audit log, pembatasan login, rate limit |
| `2026_12_20_003_attempt_active_plain_column` | Mengganti kolom virtual agar kompatibel dengan MariaDB XAMPP |

---

## 11. Keamanan

Rincian: [`docs/KEAMANAN.md`](docs/KEAMANAN.md).

| Ancaman | Kontrol |
|---|---|
| SQL injection | Prepared statement, emulasi dimatikan |
| XSS | Escape lewat `e()`, Content-Security-Policy |
| CSRF | Token pada form dan endpoint POST, cookie `SameSite=Lax` |
| Akses tanpa hak | `Auth::require()` / `requireApi()`, cek kepemilikan data |
| Brute force | 5 gagal per username+IP atau 20 per IP dalam 15 menit |
| Password | Bcrypt; 8–72 karakter, huruf dan angka, bukan password umum, tidak memuat username |
| Sesi | HttpOnly, Secure (HTTPS), ID diganti saat login, terikat User-Agent, batas idle dan umur |
| Upload | Validasi isi file, nama acak, maksimal 2 MB, skrip diblokir |
| Penyalahgunaan endpoint | Rate limit (tetap mengizinkan bila tabel tidak tersedia) |
| Kebocoran informasi | Error hanya ke log, kunci rahasia disamarkan, folder internal diblokir `.htaccess` |
| Pembayaran | Signature, pencocokan nominal, konfirmasi ulang ke Midtrans, penguncian baris |

Rate limit aplikasi **bukan** perlindungan DDoS. Gunakan firewall atau CDN.

---

## 12. Alat CLI dan pemeliharaan

| Perintah | Fungsi |
|---|---|
| `php database/migrate.php` | Membuat atau memperbarui struktur |
| `php bin/backup.php` | Backup ke `storage/backups/`, menyimpan 14 terbaru |
| `bin\backup.bat` | Untuk Windows Task Scheduler |
| `php bin/sweep.php` | Menutup QRIS lewat waktu dan melepas reservasi (opsional, tiap 5 menit) |
| `php bin/diagnose_db.php` | Uji INSERT yang selalu di-rollback |
| `php bin/hapus_transaksi.php --batal` | Hapus transaksi batal/draft |
| `php bin/hapus_transaksi.php --id=123` | Hapus satu penjualan dan kembalikan stok |
| `php bin/hapus_transaksi.php --semua` | Hapus semua penjualan, tutup shift, dan log webhook |

`hapus_transaksi.php` ditujukan untuk **data uji coba**. Alat ini backup otomatis, meminta konfirmasi ketik, dan menolak bila transaksi terkait masih menunggu QRIS. Opsi: `--konfirmasi="TEKS"`, `--tanpa-backup`.

Restore backup:

```bash
mysql -u root -p pos_bukit_tiara_mart < storage/backups/backup_pos_bukit_tiara_mart_YYYYMMDD_HHMMSS.sql
```

Log: `storage/logs/app.log` dan `storage/logs/php-error.log`.

---

## 13. Pengujian

> Gunakan database berakhiran `_test`. `tests/run.php` **menghapus lalu membuat ulang** database tersebut.

Skrip HTTP memakai klien `mariadb` dengan socket `/tmp/mysql.sock`, sehingga ditujukan untuk lingkungan Linux.

```bash
export APP_ENV=testing DB_NAME=pos_bukit_tiara_mart_test DB_HOST=127.0.0.1 \
       PAYMENT_GATEWAY=mock MIDTRANS_SERVER_KEY=test-key-bukan-asli \
       MOCK_GATEWAY_FILE=/tmp/mock_gateway.json

php tests/run.php                    # logika bisnis, QRIS, konkurensi
php tests/security.php               # kontrol keamanan (setelah run.php)
php tests/hapus_transaksi_test.php   # alat hapus transaksi
python3 tests/e2e_security.py        # header, SQLi, XSS, brute force, sesi
python3 tests/e2e_manager.py         # halaman manager
```

| Pengujian | Prasyarat tambahan |
|---|---|
| `tests/e2e_qris.py` | Jalankan dulu `APP_URL=http://127.0.0.1:8099 php -S 127.0.0.1:8099` |
| `tests/capture_pages.py` lalu `node tests/dom_kasir.js` / `dom_qris.js` | Node.js + `jsdom`; set `POS_ROOT` ke folder proyek |
| `tests/responsive_audit.py` | Playwright + Chromium, server di port 8093, folder `/tmp/shots` |

Pengujian memakai gateway tiruan, jadi **tidak** membuktikan koneksi ke Midtrans.

---

## 14. Checklist deployment

- [ ] `APP_ENV=production`, `APP_DEBUG=false`
- [ ] HTTPS dengan sertifikat valid
- [ ] Semua password contoh diganti; data contoh dibersihkan
- [ ] User database khusus, bukan `root` tanpa password
- [ ] `/.env` dan `/database/` menghasilkan *Forbidden*
- [ ] `/.git/config` tidak bisa diakses (`.htaccess` memblokirnya bila `mod_alias` aktif)
- [ ] Pada Nginx, buat aturan blokir sendiri karena `.htaccess` tidak dibaca
- [ ] Kunci Midtrans Production dan Notification URL Production terpasang
- [ ] Backup harian terjadwal dan restore sudah diuji
- [ ] Satu transaksi QRIS nominal kecil sudah diverifikasi

---

## 15. Pemecahan masalah

| Gejala | Solusi |
|---|---|
| "Database belum dimigrasi" | `php database/migrate.php` |
| "MIDTRANS_SERVER_KEY kosong" | Isi `.env` |
| curl error 60 | Isi `MIDTRANS_CA_BUNDLE`; jangan matikan verifikasi SSL |
| Webhook selalu `invalid_signature` | Isi `MIDTRANS_SIGNATURE_SECRET_KEY` |
| Kasir masuk halaman menunggu | Konfirmasi tutup shift dari akun kepala toko |
| Terkunci saat login | Tunggu sesuai pesan (maksimal sekitar 15 menit) |
| Tautan atau CSS rusak | Sesuaikan `APP_URL` dengan alamat sebenarnya |
| Foto produk contoh tidak tampil | Unggah ulang; isi `uploads/produk/` tidak disimpan di Git |
| SQLSTATE 1467 | Jalankan `migrate.php`, lalu `bin/diagnose_db.php` |

---

## 16. Keterbatasan yang diketahui

- Belum ada retur atau void penjualan lewat antarmuka.
- Belum ada 2FA. Kasir dan manager tidak bisa mengganti password sendiri.
- CSP masih mengizinkan skrip inline (`'unsafe-inline'`).
- Belum ada penetration test profesional.

---

## Kontribusi

1. Buat branch dari branch utama.
2. Jalankan pengujian di bagian 13.
3. Jangan commit `.env`, backup, atau data pelanggan.
4. Buat pull request disertai penjelasan perubahan.

## Dokumentasi lain

- [Keamanan sistem](docs/KEAMANAN.md)
- [Panduan QRIS Midtrans](docs/QRIS_MIDTRANS.md)
