<?php
/**
 * Diagnosa database untuk error INSERT (mis. SQLSTATE 1467 "Failed to read auto-increment value").
 * Mencoba INSERT ke tiap tabel penting di dalam transaksi yang SELALU di-rollback: tidak ada data yang tersimpan.
 * Jalankan:  C:\xampp\php\php.exe bin\diagnose_db.php
 */
if (PHP_SAPI !== 'cli') { exit; }
define('APP_NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Database;

$db = Database::pdo();
$row = fn (string $sql) => $db->query($sql)->fetch(PDO::FETCH_NUM);
echo "Versi server : " . $db->query('SELECT VERSION()')->fetchColumn() . "\n";
echo "Database     : " . $db->query('SELECT DATABASE()')->fetchColumn() . "\n";
echo "Engine       : " . $db->query("SELECT GROUP_CONCAT(DISTINCT ENGINE) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchColumn() . "\n";
$fr = $db->query("SHOW VARIABLES LIKE 'innodb_force_recovery'")->fetch(PDO::FETCH_NUM);
echo "innodb_force_recovery: " . ($fr[1] ?? '?') . ($fr && $fr[1] !== '0' ? "   <-- SEHARUSNYA 0! Nilai selain 0 membuat InnoDB bermasalah saat menulis.\n" : "\n");

echo "\nNilai AUTO_INCREMENT per tabel (NULL = bermasalah):\n";
foreach ($db->query("SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND AUTO_INCREMENT IS NOT NULL OR (TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME IN ('payment_attempts','stock_reservations','transactions','transaction_items','payments','audit_logs')) ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_NUM) as [$t, $ai]) {
    printf("  %-28s %s\n", $t, $ai === null ? 'NULL  <-- periksa' : $ai);
}

$txId = $row('SELECT id FROM transactions ORDER BY id DESC LIMIT 1')[0] ?? null;
$productId = $row('SELECT id FROM products LIMIT 1')[0] ?? null;
$batchId = $row('SELECT id FROM stock_batches LIMIT 1')[0] ?? null;
$cashierId = $row("SELECT id FROM users WHERE role = 'kasir' LIMIT 1")[0] ?? null;
$itemId = $row('SELECT id FROM transaction_items LIMIT 1')[0] ?? null;
if (!$txId || !$productId || !$batchId || !$cashierId || !$itemId) {
    echo "\nData dasar belum lengkap (butuh minimal 1 transaksi, produk, batch, kasir). Diagnosa INSERT dilewati.\n";
    exit(0);
}

$tests = [
    'transactions'        => ["INSERT INTO transactions (receipt_no, transaction_type, status, cashier_id, total_amount, transacted_at) VALUES (NULL, 'penjualan', 'draft', $cashierId, 1000, NOW())"],
    'transaction_items'   => ["INSERT INTO transaction_items (transaction_id, product_id, is_flash_sale, qty, unit_price) VALUES ($txId, $productId, 0, 1, 0.37)"],
    'stock_reservations'  => ["INSERT INTO stock_reservations (transaction_id, item_id, batch_id, qty, status, expires_at) VALUES ($txId, $itemId, $batchId, 1, 'released', NOW())"],
    'payment_attempts'    => ["INSERT INTO payment_attempts (transaction_id, cashier_id, provider, payment_type, order_id, gross_amount, cart_hash, status, expiry_time) VALUES ($txId, $cashierId, 'midtrans', 'qris', 'DIAG-" . bin2hex(random_bytes(4)) . "', 1000, '" . str_repeat('a', 64) . "', 'pending', NOW())"],
    'payment_webhook_logs'=> ["INSERT INTO payment_webhook_logs (provider, processing_status, message) VALUES ('midtrans', 'ignored', 'diagnosa')"],
    'users'               => ["INSERT INTO users (username, password_hash, role) VALUES ('diag_" . bin2hex(random_bytes(3)) . "', 'x', 'kasir')"],
    'audit_logs'          => ["INSERT INTO audit_logs (action) VALUES ('diagnosa')"],
    'login_attempts'      => ["INSERT INTO login_attempts (username, ip, success) VALUES ('diag', '127.0.0.1', 0)"],
];
echo "\nUji INSERT (selalu di-rollback):\n";
$failed = 0;
foreach ($tests as $table => [$sql]) {
    try {
        $db->beginTransaction();
        $db->exec($sql);
        $id = $db->lastInsertId();
        $db->rollBack();
        printf("  %-22s OK   (id uji: %s)\n", $table, $id);
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        $failed++;
        printf("  %-22s GAGAL  %s\n", $table, mb_substr($e->getMessage(), 0, 160));
    }
}
echo $failed === 0 ? "\nSemua INSERT berhasil. Masalah mungkin sementara: restart MySQL lalu coba lagi.\n"
                   : "\n$failed tabel gagal. Kirim seluruh keluaran ini ke pengembang.\n";
