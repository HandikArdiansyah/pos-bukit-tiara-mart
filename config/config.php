<?php
// Konfigurasi aplikasi. Nilai diambil dari environment variable / file .env (lihat .env.example).
// Bila tidak diisi, dipakai nilai bawaan di bawah ini (sama seperti sebelumnya, jadi instalasi lama tetap jalan).
use App\Core\Env;

$appUrl = rtrim((string) Env::get('APP_URL', 'http://localhost/pos'), '/');

return [
    'db' => [
        'host'    => Env::get('DB_HOST', '127.0.0.1'),
        'port'    => Env::get('DB_PORT', '3306'),
        'name'    => Env::get('DB_NAME', 'pos_bukit_tiara_mart'),
        'user'    => Env::get('DB_USER', 'root'),
        'pass'    => Env::get('DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
    // URL lengkap aplikasi (dipakai untuk dokumentasi URL webhook). base_url = bagian path-nya (contoh '/pos').
    'app_url'  => $appUrl,
    'base_url' => (string) parse_url($appUrl, PHP_URL_PATH),
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Jakarta'),
    // production | local | testing. Gateway tiruan (mock) HANYA boleh aktif bila APP_ENV=testing.
    'app_env'  => Env::get('APP_ENV', 'production'),
    'debug'    => Env::bool('APP_DEBUG', false),
    // Batas sesi (detik): tidak aktif 30 menit, umur maksimum 12 jam.
    'session_idle_seconds' => max(60, Env::int('SESSION_IDLE_SECONDS', 1800)),
    'session_max_seconds'  => max(300, Env::int('SESSION_MAX_SECONDS', 43200)),

    'midtrans' => [
        'is_production'        => Env::bool('MIDTRANS_IS_PRODUCTION', false),
        'server_key'           => (string) Env::get('MIDTRANS_SERVER_KEY', ''),
        'client_key'           => (string) Env::get('MIDTRANS_CLIENT_KEY', ''),
        'merchant_id'          => (string) Env::get('MIDTRANS_MERCHANT_ID', ''),
        // Sejak 28 Okt 2026 Midtrans memakai Signature Secret Key terpisah untuk memverifikasi notifikasi.
        // Bila kosong, dipakai Server Key (berlaku untuk akun lama yang kuncinya masih sama).
        'signature_secret_key' => (string) Env::get('MIDTRANS_SIGNATURE_SECRET_KEY', ''),
        // Isi kunci lama selama masa rotasi agar notifikasi retry yang masih bertanda tangan lama tetap diterima.
        'signature_secret_key_previous' => (string) Env::get('MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS', ''),
        'qris_acquirer'        => (string) Env::get('MIDTRANS_QRIS_ACQUIRER', 'gopay'),
        'qris_expiry_minutes'  => max(1, min(60, Env::int('MIDTRANS_QRIS_EXPIRY_MINUTES', 15))),
        // Opsional: URL notifikasi per-transaksi (header X-Override-Notification), berguna bila URL tunnel berubah-ubah.
        'notification_url'     => (string) Env::get('MIDTRANS_NOTIFICATION_URL', ''),
        // Opsional: path file CA bundle bila PHP di XAMPP Windows belum punya sertifikat (curl error 60).
        'ca_bundle'            => (string) Env::get('MIDTRANS_CA_BUNDLE', ''),
    ],
];
