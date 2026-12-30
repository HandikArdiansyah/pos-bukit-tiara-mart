<?php
/**
 * Alat pembersih data transaksi (CLI). Untuk membersihkan data UJI COBA, bukan untuk operasional harian.
 * Operasional (transaksi salah/batal setelah dibayar) harus lewat retur/void agar laporan & audit tetap benar.
 *
 *   php bin/hapus_transaksi.php --batal             Hapus transaksi QRIS yang batal/gagal/tertinggal (aman: stok & laporan tidak terpengaruh)
 *   php bin/hapus_transaksi.php --id=123            Hapus SATU transaksi penjualan (stok dikembalikan bila sudah selesai)
 *   php bin/hapus_transaksi.php --semua             Hapus SEMUA transaksi penjualan + tutup shift + log webhook; stok dikembalikan
 * Opsi: --konfirmasi="TEKS"  (lewati prompt; untuk otomasi)   --tanpa-backup  (tidak disarankan)
 *
 * Yang dilakukan: backup otomatis dulu; stok transaksi selesai dikembalikan ke batch asal (batch yang sudah 'dibuang' tidak
 * dihidupkan kembali); item, batch terpakai, pembayaran, struk (termasuk file PDF), percobaan QRIS, dan reservasi ikut dihapus.
 * Transaksi opname stok TIDAK disentuh. Semua berjalan dalam satu transaksi database (gagal = tidak ada yang berubah).
 */
if (PHP_SAPI !== 'cli') { exit; }
define('APP_NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Audit;
use App\Core\Database;

$opts = getopt('', ['batal', 'semua', 'id:', 'konfirmasi:', 'tanpa-backup']);
$modes = array_values(array_filter([isset($opts['batal']) ? 'batal' : null, isset($opts['semua']) ? 'semua' : null, isset($opts['id']) ? 'id' : null]));
if (count($modes) !== 1) {
    fwrite(STDERR, "Pilih tepat satu mode: --batal | --id=N | --semua\nLihat komentar di awal file untuk penjelasan.\n");
    exit(2);
}
$mode = $modes[0];
$db = Database::pdo();
$say = fn (string $s) => print($s . "\n");

// ---- tentukan transaksi yang akan dihapus ----
if ($mode === 'batal') {
    // 'draft' tanpa percobaan QRIS yang masih pending = sisa yang tidak punya QR hidup (aman dihapus).
    $sql = "SELECT id FROM transactions WHERE transaction_type = 'penjualan' AND (status = 'batal' OR (status = 'draft'
            AND NOT EXISTS (SELECT 1 FROM payment_attempts pa WHERE pa.transaction_id = transactions.id AND pa.status = 'pending')))";
    $ids = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
} elseif ($mode === 'semua') {
    $ids = $db->query("SELECT id FROM transactions WHERE transaction_type = 'penjualan'")->fetchAll(PDO::FETCH_COLUMN);
} else {
    $st = $db->prepare("SELECT id FROM transactions WHERE id = ? AND transaction_type = 'penjualan'");
    $st->execute([(int) $opts['id']]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) { fwrite(STDERR, "Transaksi penjualan dengan id {$opts['id']} tidak ditemukan.\n"); exit(1); }
}
if (!$ids) { $say('Tidak ada transaksi yang cocok. Tidak ada yang diubah.'); exit(0); }

// ---- pengaman: jangan hapus transaksi yang QRIS-nya masih menunggu pembayaran ----
$db->exec('CREATE TEMPORARY TABLE tmp_del_tx (id INT UNSIGNED NOT NULL PRIMARY KEY)');
foreach (array_chunk($ids, 500) as $chunk) {
    $db->exec('INSERT INTO tmp_del_tx (id) VALUES (' . implode('),(', array_map('intval', $chunk)) . ')');
}
$pending = (int) $db->query("SELECT COUNT(*) FROM payment_attempts pa JOIN tmp_del_tx t ON t.id = pa.transaction_id WHERE pa.status = 'pending'")->fetchColumn();
if ($pending > 0) {
    fwrite(STDERR, "Ditolak: $pending pembayaran QRIS masih MENUNGGU. Batalkan dulu lewat halaman kasir (agar QR-nya dibatalkan di Midtrans), lalu ulangi.\n");
    exit(1);
}

// ---- ringkasan sebelum eksekusi ----
$cnt = fn (string $sql) => (int) $db->query($sql)->fetchColumn();
$summary = [
    'transaksi dihapus'                => count($ids),
    '  - selesai (stok dikembalikan)'  => $cnt("SELECT COUNT(*) FROM transactions x JOIN tmp_del_tx t ON t.id = x.id WHERE x.status = 'selesai'"),
    '  - batal/draft'                  => $cnt("SELECT COUNT(*) FROM transactions x JOIN tmp_del_tx t ON t.id = x.id WHERE x.status <> 'selesai'"),
    'unit stok yang dikembalikan'      => $cnt("SELECT COALESCE(SUM(tib.qty),0) FROM transaction_item_batches tib JOIN transaction_items ti ON ti.id = tib.item_id JOIN transactions x ON x.id = ti.transaction_id JOIN tmp_del_tx t ON t.id = x.id WHERE x.status = 'selesai'"),
    'pembayaran'                       => $cnt('SELECT COUNT(*) FROM payments p JOIN tmp_del_tx t ON t.id = p.transaction_id'),
    'struk'                            => $cnt('SELECT COUNT(*) FROM receipts r JOIN tmp_del_tx t ON t.id = r.transaction_id'),
    'percobaan QRIS'                   => $cnt('SELECT COUNT(*) FROM payment_attempts a JOIN tmp_del_tx t ON t.id = a.transaction_id'),
];
if ($mode === 'semua') {
    $summary['rekap tutup shift (semua)'] = $cnt('SELECT COUNT(*) FROM shift_closures');
    $summary['log webhook (semua)'] = $cnt('SELECT COUNT(*) FROM payment_webhook_logs');
}
$say("Database: " . $db->query('SELECT DATABASE()')->fetchColumn() . "\nMode    : $mode\n");
foreach ($summary as $k => $v) { printf("  %-34s %d\n", $k, $v); }

// ---- konfirmasi ----
$phrase = $mode === 'semua' ? 'HAPUS SEMUA TRANSAKSI' : ($mode === 'id' ? 'HAPUS TRANSAKSI ' . (int) $opts['id'] : 'HAPUS TRANSAKSI BATAL');
if (isset($opts['konfirmasi'])) {
    $typed = (string) $opts['konfirmasi'];
} else {
    echo "\nOperasi ini TIDAK BISA dibatalkan (kecuali dari backup). Ketik persis: $phrase\n> ";
    $typed = trim((string) fgets(STDIN));
}
if ($typed !== $phrase) { fwrite(STDERR, "Konfirmasi tidak cocok. Dibatalkan, tidak ada yang diubah.\n"); exit(1); }

// ---- backup otomatis ----
if (!isset($opts['tanpa-backup'])) {
    $say("\nMembuat backup dulu...");
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/backup.php'), $rc);
    if ($rc !== 0) { fwrite(STDERR, "Backup gagal. Penghapusan dibatalkan demi keamanan (pakai --tanpa-backup hanya bila yakin).\n"); exit(1); }
}

// ---- eksekusi atomik ----
$files = [];
try {
    $db->beginTransaction();
    $db->exec("UPDATE stock_batches b JOIN (
                   SELECT tib.batch_id, SUM(tib.qty) AS q FROM transaction_item_batches tib
                     JOIN transaction_items ti ON ti.id = tib.item_id JOIN transactions x ON x.id = ti.transaction_id JOIN tmp_del_tx t ON t.id = x.id
                    WHERE x.status = 'selesai' GROUP BY tib.batch_id) s ON s.batch_id = b.id
                  SET b.remaining_qty = LEAST(b.initial_qty, b.remaining_qty + s.q) WHERE b.status = 'aktif'");
    $db->exec('DELETE s FROM stock_reservations s JOIN tmp_del_tx t ON t.id = s.transaction_id');
    $files = $db->query('SELECT r.file_path FROM receipts r JOIN tmp_del_tx t ON t.id = r.transaction_id')->fetchAll(PDO::FETCH_COLUMN);
    $db->exec('DELETE r FROM receipts r JOIN tmp_del_tx t ON t.id = r.transaction_id');
    $db->exec('DELETE p FROM payments p JOIN tmp_del_tx t ON t.id = p.transaction_id');
    $db->exec('DELETE a FROM payment_attempts a JOIN tmp_del_tx t ON t.id = a.transaction_id');
    $db->exec('DELETE i FROM transaction_items i JOIN tmp_del_tx t ON t.id = i.transaction_id');   // transaction_item_batches ikut terhapus (CASCADE)
    $db->exec('DELETE x FROM transactions x JOIN tmp_del_tx t ON t.id = x.id');
    if ($mode === 'semua') {
        $db->exec('DELETE FROM shift_closures');
        $db->exec('DELETE FROM payment_webhook_logs');
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) { $db->rollBack(); }
    fwrite(STDERR, "GAGAL, tidak ada yang berubah: " . $e->getMessage() . "\n");
    exit(1);
}

// ---- hapus file struk PDF (hanya di dalam storage/) ----
$root = realpath(dirname(__DIR__) . '/storage');
$deleted = 0;
foreach ($files as $f) {
    foreach ([dirname(__DIR__) . '/' . ltrim((string) $f, '/\\'), (string) $f] as $cand) {
        $real = @realpath($cand);
        if ($real !== false && $root !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR) && is_file($real) && @unlink($real)) { $deleted++; break; }
    }
}
Audit::log('transaksi_dihapus_cli', 'transaction', $mode === 'id' ? (int) $opts['id'] : null, ['mode' => $mode, 'jumlah' => count($ids)], ['id' => null, 'username' => 'cli']);
$say("\nSelesai. " . count($ids) . " transaksi dihapus, stok dikembalikan, $deleted file struk dihapus.");
