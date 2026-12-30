<?php
/**
 * Migration aman untuk fitur QRIS dinamis (Midtrans).
 *
 * Cara pakai (dari folder proyek):   php database/migrate.php
 * XAMPP Windows:                     C:\xampp\php\php.exe database\migrate.php
 *
 * Sifat: idempoten (aman dijalankan berulang), TIDAK PERNAH memakai DROP/TRUNCATE/DELETE,
 * data lama dipertahankan. Hanya menambah tabel dan kolom baru.
 * BACKUP dulu database Anda (mysqldump / phpMyAdmin > Export) sebelum menjalankan.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya dapat dijalankan dari command line.');
}
define('APP_NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Database;

$db = Database::pdo();
$dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
echo "Database: $dbName\n";

function col_exists(PDO $db, string $t, string $c): bool {
    $st = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$t, $c]);
    return (int) $st->fetchColumn() > 0;
}
function table_exists(PDO $db, string $t): bool {
    $st = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $st->execute([$t]);
    return (int) $st->fetchColumn() > 0;
}
/** Khusus perbaikan struktur payment_attempts: hanya ALTER TABLE payment_attempts DROP INDEX/COLUMN yang diizinkan. */
function run_alter_payment_attempts(PDO $db, string $sql, string $label): void {
    if (!preg_match('/^ALTER TABLE payment_attempts DROP (INDEX|COLUMN) [a-z_]+$/i', trim($sql))) {
        throw new RuntimeException("Perintah tidak diizinkan: $label");
    }
    $db->exec($sql);
    echo "  [ok] $label\n";
}
function idx_exists(PDO $db, string $t, string $i): bool {
    $st = $db->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute([$t, $i]);
    return (int) $st->fetchColumn() > 0;
}
function run(PDO $db, string $sql, string $label): void {
    if (preg_match('/\b(DROP|TRUNCATE)\b|\bDELETE\s+FROM\b/i', $sql)) {
        throw new RuntimeException("Migration tidak boleh berisi DROP/TRUNCATE/DELETE FROM: $label");
    }
    $db->exec($sql);
    echo "  [ok] $label\n";
}

if (!table_exists($db, 'transactions') || !table_exists($db, 'payments') || !table_exists($db, 'stock_batches')) {
    fwrite(STDERR, "Tabel inti POS tidak ditemukan. Impor database/pos_bukit_tiara_mart.sql terlebih dahulu (hanya untuk instalasi BARU).\n");
    exit(1);
}

run($db, "CREATE TABLE IF NOT EXISTS schema_migrations (
  version    VARCHAR(80) NOT NULL,
  applied_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB", 'tabel schema_migrations');

$version = '2026_12_13_001_qris_dynamic_midtrans';
$st = $db->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
$st->execute([$version]);
$already = (int) $st->fetchColumn() > 0;
echo $already ? "Migration $version sudah tercatat; memeriksa kelengkapan struktur...\n" : "Menjalankan migration $version ...\n";

// ---- 1. payments: tambah kolom informasi gateway (data lama = status 'paid') ----
$addedCreatedAt = false;
if (!col_exists($db, 'payments', 'provider')) {
    run($db, "ALTER TABLE payments ADD COLUMN provider VARCHAR(30) NULL AFTER method", 'payments.provider');
}
if (!col_exists($db, 'payments', 'payment_status')) {
    run($db, "ALTER TABLE payments ADD COLUMN payment_status ENUM('pending','paid','expired','failed','cancelled') NOT NULL DEFAULT 'paid' AFTER provider", 'payments.payment_status');
}
if (!col_exists($db, 'payments', 'external_transaction_id')) {
    run($db, "ALTER TABLE payments ADD COLUMN external_transaction_id VARCHAR(100) NULL AFTER payment_status", 'payments.external_transaction_id');
}
if (!col_exists($db, 'payments', 'created_at')) {
    run($db, "ALTER TABLE payments ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP", 'payments.created_at');
    $addedCreatedAt = true;
}
if (!col_exists($db, 'payments', 'updated_at')) {
    run($db, "ALTER TABLE payments ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP", 'payments.updated_at');
}
if ($addedCreatedAt) {
    // Data lama: samakan created_at dengan waktu bayar yang sebenarnya (bukan waktu migration).
    run($db, "UPDATE payments SET created_at = paid_at, updated_at = paid_at", 'payments.created_at data lama = paid_at');
}

// ---- 2. payment_attempts: setiap percobaan pembayaran QRIS ----
run($db, "CREATE TABLE IF NOT EXISTS payment_attempts (
  id                      INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  transaction_id          INT UNSIGNED  NOT NULL,
  cashier_id              INT UNSIGNED  NOT NULL,
  provider                VARCHAR(30)   NOT NULL DEFAULT 'midtrans',
  payment_type            VARCHAR(30)   NOT NULL DEFAULT 'qris',
  order_id                VARCHAR(50)   NOT NULL,
  external_transaction_id VARCHAR(100)  NULL,
  gross_amount            DECIMAL(15,2) NOT NULL,
  cart_hash               CHAR(64)      NOT NULL,
  qr_string               TEXT          NULL,
  qr_url                  VARCHAR(500)  NULL,
  status                  ENUM('pending','paid','expired','failed','cancelled','needs_review') NOT NULL DEFAULT 'pending',
  gateway_status          VARCHAR(30)   NULL,
  fraud_status            VARCHAR(30)   NULL,
  status_note             VARCHAR(255)  NULL,
  expiry_time             DATETIME      NOT NULL,
  paid_at                 DATETIME      NULL,
  last_checked_at         DATETIME      NULL,
  response_meta           TEXT          NULL,
  reconciled_at           DATETIME      NULL,
  reconciled_by           INT UNSIGNED  NULL,
  reconcile_note          VARCHAR(255)  NULL,
  created_at              DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at              DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  active_cashier_id       INT UNSIGNED  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attempt_order (order_id),
  UNIQUE KEY uq_attempt_one_pending_per_cashier (active_cashier_id),
  KEY idx_attempt_tx (transaction_id),
  KEY idx_attempt_status (status, expiry_time),
  KEY idx_attempt_external (external_transaction_id),
  CONSTRAINT fk_attempt_tx         FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  CONSTRAINT fk_attempt_cashier    FOREIGN KEY (cashier_id)     REFERENCES users(id),
  CONSTRAINT fk_attempt_reconciler FOREIGN KEY (reconciled_by)  REFERENCES users(id)
) ENGINE=InnoDB", 'tabel payment_attempts');

// ---- 3. stock_reservations: penahan stok selama QRIS menunggu pembayaran ----
run($db, "CREATE TABLE IF NOT EXISTS stock_reservations (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id  INT UNSIGNED NOT NULL,
  item_id         INT UNSIGNED NOT NULL,
  batch_id        INT UNSIGNED NOT NULL,
  qty             INT UNSIGNED NOT NULL,
  status          ENUM('active','converted','released') NOT NULL DEFAULT 'active',
  expires_at      DATETIME     NOT NULL,
  released_reason VARCHAR(40)  NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_res_batch_status (batch_id, status, expires_at),
  KEY idx_res_tx (transaction_id, status),
  CONSTRAINT fk_res_tx    FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  CONSTRAINT fk_res_item  FOREIGN KEY (item_id)        REFERENCES transaction_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_res_batch FOREIGN KEY (batch_id)       REFERENCES stock_batches(id),
  CONSTRAINT ck_res_qty   CHECK (qty > 0)
) ENGINE=InnoDB", 'tabel stock_reservations');

// ---- 4. payment_webhook_logs: catatan setiap notifikasi yang masuk (payload sudah disanitasi) ----
run($db, "CREATE TABLE IF NOT EXISTS payment_webhook_logs (
  id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider                VARCHAR(30)  NOT NULL DEFAULT 'midtrans',
  order_id                VARCHAR(50)  NULL,
  external_transaction_id VARCHAR(100) NULL,
  event_status            VARCHAR(30)  NULL,
  signature_valid         TINYINT(1)   NOT NULL DEFAULT 0,
  processing_status       ENUM('processed','duplicate','ignored','rejected','error') NOT NULL,
  message                 VARCHAR(255) NULL,
  payload                 TEXT         NULL,
  source_ip               VARCHAR(45)  NULL,
  created_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_whl_order (order_id, created_at),
  KEY idx_whl_created (created_at)
) ENGINE=InnoDB", 'tabel payment_webhook_logs');

if (!$already) {
    $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
}
echo "Struktur QRIS dinamis siap dipakai.\n";

// =====================================================================================
// Migration 2: keamanan (audit log, pembatasan login, rate limit, kewajiban ganti password)
// =====================================================================================
$version2 = '2026_12_17_002_security_audit';
$st = $db->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
$st->execute([$version2]);
$already2 = (int) $st->fetchColumn() > 0;
echo $already2 ? "Migration $version2 sudah tercatat; memeriksa kelengkapan struktur...\n" : "Menjalankan migration $version2 ...\n";

run($db, "CREATE TABLE IF NOT EXISTS audit_logs (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NULL,
  username   VARCHAR(100) NULL,
  action     VARCHAR(60)  NOT NULL,
  entity     VARCHAR(40)  NULL,
  entity_id  VARCHAR(60)  NULL,
  detail     TEXT         NULL,
  ip         VARCHAR(45)  NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_time (created_at),
  KEY idx_audit_action (action, created_at),
  KEY idx_audit_user (user_id, created_at)
) ENGINE=InnoDB", 'tabel audit_logs');

run($db, "CREATE TABLE IF NOT EXISTS login_attempts (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username   VARCHAR(100) NOT NULL,
  ip         VARCHAR(45)  NOT NULL,
  success    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_la_user_ip (username, ip, created_at),
  KEY idx_la_ip (ip, created_at)
) ENGINE=InnoDB", 'tabel login_attempts');

run($db, "CREATE TABLE IF NOT EXISTS rate_limits (
  bucket       VARCHAR(120) NOT NULL,
  window_start INT UNSIGNED NOT NULL,
  hits         INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB", 'tabel rate_limits');

if (!col_exists($db, 'users', 'password_changed_at')) {
    run($db, "ALTER TABLE users ADD COLUMN password_changed_at DATETIME NULL", 'users.password_changed_at');
}
if (!$already2) {
    $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version2]);
}

// =====================================================================================
// Migration 3: payment_attempts — ganti kolom VIRTUAL berindeks menjadi kolom biasa.
// Alasan: MariaDB 10.4 (XAMPP) dapat gagal INSERT dengan "SQLSTATE 1467 Failed to read auto-increment value"
// pada tabel yang memiliki indeks pada kolom virtual yang bergantung pada kolom ber-foreign-key.
// Aturan "satu QRIS pending per kasir" tetap dipaksakan indeks UNIQUE; kolom dijaga oleh kode aplikasi.
// =====================================================================================
$version3 = '2026_12_20_003_attempt_active_plain_column';
$st = $db->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
$st->execute([$version3]);
$already3 = (int) $st->fetchColumn() > 0;
echo $already3 ? "Migration $version3 sudah tercatat; memeriksa kelengkapan struktur...\n" : "Menjalankan migration $version3 ...\n";

$st = $db->prepare("SELECT COALESCE(GENERATION_EXPRESSION, '') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_attempts' AND COLUMN_NAME = 'active_cashier_id'");
$st->execute();
$expr = $st->fetchColumn();
if ($expr === false) {
    run($db, "ALTER TABLE payment_attempts ADD COLUMN active_cashier_id INT UNSIGNED NULL", 'payment_attempts.active_cashier_id (kolom biasa)');
} elseif ($expr !== '') {
    if (idx_exists($db, 'payment_attempts', 'uq_attempt_one_pending_per_cashier')) {
        run_alter_payment_attempts($db, 'ALTER TABLE payment_attempts DROP INDEX uq_attempt_one_pending_per_cashier', 'hapus indeks unik lama');
    }
    run_alter_payment_attempts($db, 'ALTER TABLE payment_attempts DROP COLUMN active_cashier_id', 'hapus kolom virtual lama');
    run($db, "ALTER TABLE payment_attempts ADD COLUMN active_cashier_id INT UNSIGNED NULL", 'payment_attempts.active_cashier_id (kolom biasa)');
}
// Sinkronkan nilai: hanya percobaan 'pending' yang memegang slot kasir.
$db->exec("UPDATE payment_attempts SET active_cashier_id = CASE WHEN status = 'pending' THEN cashier_id ELSE NULL END");
echo "  [ok] nilai active_cashier_id disinkronkan\n";
if (!idx_exists($db, 'payment_attempts', 'uq_attempt_one_pending_per_cashier')) {
    run($db, "ALTER TABLE payment_attempts ADD UNIQUE KEY uq_attempt_one_pending_per_cashier (active_cashier_id)", 'indeks unik satu-pending-per-kasir');
}
if (!$already3) {
    $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version3]);
}
echo "Selesai.\n";
