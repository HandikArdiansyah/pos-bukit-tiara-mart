# Keamanan Sistem POS

Dokumen ini merangkum kontrol keamanan yang ada, batasannya, dan cara mengujinya.

## 1. Kontrol yang diterapkan
| Ancaman (OWASP) | Kontrol | Lokasi |
|---|---|---|
| **SQL Injection** (A03) | Seluruh query memakai prepared statement (PDO, `EMULATE_PREPARES` mati). Tidak ada input yang disambung ke SQL. Diuji dengan payload SQLi pada login dan audit otomatis kode. | `src/Repository/*`, `tests/security.php`, `tests/e2e_security.py` |
| **XSS** (A03) | Semua keluaran HTML lewat `e()` (htmlspecialchars). Data ke JavaScript lewat `json_encode` (karakter `/` di-escape). **CSP** membatasi sumber skrip/gambar/font, melarang `<object>`, `<base>` luar, dan framing situs lain. | `src/bootstrap.php`, `View.php` |
| **CSRF** (A01) | Token CSRF pada semua form dan endpoint POST (`hash_equals`), cookie sesi `SameSite=Lax`. | `csrf_verify()` |
| **Broken Access Control** (A01) | `Auth::require(role)` / `Auth::requireApi(role)` di setiap halaman; kasir hanya bisa melihat struknya sendiri; endpoint QRIS memeriksa kepemilikan. | `src/Core/Auth.php` |
| **Brute force / credential stuffing** (A07) | Pembatasan login: 5 gagal per (username+IP) dan 20 gagal per IP dalam 15 menit. Pesan error generik, waktu respons tidak membedakan user ada/tidak. | `LoginGuard`, `AuthService` |
| **Password lemah** (A07) | Minimal 8 karakter, huruf+angka, bukan password umum/memuat username, maks. 72. Hash bcrypt. Password kasir/manager hanya diatur oleh **kepala toko** (menu Karyawan); kepala toko mengganti password sendiri di menu Ganti Password. Halaman Karyawan memperingatkan bila masih ada akun ber-password contoh. | `PasswordPolicy`, `ganti-password.php` |
| **Session hijacking/fixation** (A07) | Cookie `HttpOnly`+`SameSite`+`Secure` (HTTPS), mode strict, ID sesi diganti saat login, kedaluwarsa bila tidak aktif (30 mnt) dan umur maks 12 jam, terikat User-Agent, `Cache-Control: no-store` setelah login. | `Auth::enforceSession` |
| **Logging & monitoring** (A09) | Audit log (login, perubahan produk/harga/stok/user, shift, QRIS, rekonsiliasi) tanpa password; halaman **Audit Log** untuk kepala toko; log aplikasi menyamarkan kunci. | `Audit`, `kepala/audit.php` |
| **Kebocoran informasi** (A05) | Error PHP tidak ditampilkan ke browser (hanya ke log); `.env`, `.sql`, `storage/`, `database/`, `tests/`, `bin/` diblokir `.htaccess`; kunci rahasia hanya di backend. | `bootstrap.php`, `.htaccess` |
| **Upload berbahaya** | Tipe divalidasi dari isi file (finfo + getimagesize), nama acak, maks 2 MB, skrip di folder upload tidak bisa dieksekusi. | `ProductService::upload`, `uploads/.htaccess` |
| **Penyalahgunaan endpoint** | Rate limit per pengguna/IP pada pembayaran, QRIS, ganti password, webhook (HTTP 429). | `RateLimiter` |
| **Integritas pembayaran** | Webhook diverifikasi (signature, nominal, order) + dikonfirmasi ulang ke Midtrans; idempoten; stok dikunci (`FOR UPDATE`). | lihat `QRIS_MIDTRANS.md` |
| **Kehilangan data** | `bin/backup.php` (backup harian + retensi 14). | `bin/` |

## 2. DDoS — batasan yang harus dipahami
Aplikasi PHP **tidak dapat** menghentikan serangan DDoS volumetrik: begitu trafik membanjiri server, PHP sudah terlambat. `RateLimiter` hanya mencegah penyalahgunaan endpoint tertentu (spam, tebak password). Perlindungan DDoS yang benar berlapis di luar aplikasi:
1. **Jangan buka POS ke internet bila tidak perlu.** Sistem lokal (XAMPP) cukup dijangkau jaringan toko. Hanya `webhook/midtrans.php` yang perlu publik.
2. **Cloudflare (paket gratis)** di depan domain: menyaring DDoS dan bot. Untuk webhook, batasi ke IP Midtrans bila memungkinkan (lihat dokumentasi Midtrans).
3. **Firewall**: buka hanya port 443 (dan 80 untuk redirect); tutup port MySQL (3306) dari luar.
4. **Apache**: aktifkan `mod_reqtimeout` (anti slowloris), batasi `LimitRequestBody` (mis. 3 MB), dan `KeepAliveTimeout` kecil.
5. **Hosting**: gunakan VPS/hosting dengan perlindungan DDoS dari penyedia.

## 3. Checklist pengerasan (sebelum dipakai sungguhan)
- [ ] Jalankan `php database/migrate.php` (membuat tabel audit dan pembatasan).
- [ ] **Semua akun contoh sudah diganti password-nya oleh kepala toko** (menu Karyawan menampilkan daftar akun yang masih memakai password contoh); hapus akun/data contoh yang tidak dipakai.
- [ ] `APP_ENV=production`, `APP_DEBUG=false`.
- [ ] HTTPS dengan sertifikat valid (Let's Encrypt/Cloudflare).
- [ ] `php.ini`: `expose_php=Off`, `display_errors=Off`, `allow_url_include=Off`, `session.cookie_httponly=1`.
- [ ] MySQL: **jangan** memakai user `root` tanpa password. Buat user khusus (hak `SELECT, INSERT, UPDATE, DELETE` pada database POS saja) dan isi `DB_USER`/`DB_PASS` di `.env`. Hak `ALTER/CREATE` hanya dipakai saat migration.
- [ ] Jadwalkan `bin/backup.bat` harian; salin hasilnya ke media lain; **uji restore** minimal sekali.
- [ ] Buka `http://domain/pos/.env` dan `/pos/database/x.sql` — harus "Forbidden".
- [ ] Pantau **Audit Log** dan `storage/logs/app.log` secara berkala.

## 4. Restore backup
```
C:\xampp\mysql\bin\mysql.exe -u root -p pos_bukit_tiara_mart < storage\backups\backup_pos_bukit_tiara_mart_YYYYMMDD_HHMMSS.sql
```

## 5. Yang BELUM tercakup (jujur)
- Tidak ada autentikasi dua faktor (2FA). Kasir/manager tidak bisa mengganti password sendiri (sengaja: hanya kepala toko); bila kepala toko lupa password, pemulihan dilakukan lewat database.
- Akun contoh tidak dipaksa ganti password saat login; kepatuhan bergantung pada kepala toko mengikuti peringatan di halaman Karyawan.
- Rate limit memakai IP; di balik proxy tepercaya perlu penyesuaian agar IP klien yang benar terbaca.
- CSP masih mengizinkan skrip inline (`'unsafe-inline'`) karena halaman memakai skrip inline; langkah lanjut: pindahkan ke file/nonce.
- Pengujian penetrasi profesional (mis. OWASP ZAP/Burp) belum dilakukan; disarankan untuk laporan akhir.

## 6. Menjalankan pengujian keamanan
Gunakan database khusus uji (`*_test`) — pengujian akan MENOLAK database lain:
```
export APP_ENV=testing DB_NAME=pos_bukit_tiara_mart_test DB_HOST=127.0.0.1 PAYMENT_GATEWAY=mock \
       MIDTRANS_SERVER_KEY=test-key-bukan-asli MOCK_GATEWAY_FILE=/tmp/mock_gateway.json
php tests/run.php          # logika bisnis + QRIS (membuat ulang DB uji)
php tests/security.php     # kontrol keamanan level aplikasi
python3 tests/e2e_security.py   # via HTTP: header, SQLi, XSS, brute force, sesi (butuh server MySQL uji & php -S)
```
