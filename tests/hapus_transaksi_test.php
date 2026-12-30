<?php
/** Uji bin/hapus_transaksi.php pada DB *_test (jalankan setelah tests/run.php atau pada DB uji apa pun). */
require __DIR__ . '/bootstrap_test.php';

use App\Core\Database;
use App\Payment\MockGateway;
use App\Service\PaymentService;
use App\Service\ReceiptService;
use App\Service\SalesService;

$db = Database::pdo();
$pass = $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  [LULUS] ' : '  [GAGAL] ') . $n . ($ok || $d === '' ? '' : "  => $d") . "\n"; }
function one(string $sql, array $a = []) { global $db; $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); }
function stock(): array { global $db; return $db->query('SELECT id, remaining_qty FROM stock_batches ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR); }
function tool(string $args, ?int &$rc = null): string {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/hapus_transaksi.php') . ' ' . $args . ' 2>&1';
    exec($cmd, $out, $rc); return implode("\n", $out);
}
$cart = fn (int $pid, int $q) => [['product_id' => $pid, 'flash' => 0, 'price' => 0, 'qty' => $q]];

// kondisi bersih: tidak ada QRIS pending
$db->exec("UPDATE payment_attempts SET status = 'cancelled', active_cashier_id = NULL WHERE status = 'pending'");
$gw = new MockGateway((string) getenv('MOCK_GATEWAY_FILE')); $gw->reset(); $pay = new PaymentService($gw);
$opnameTx0 = (int) one("SELECT COUNT(*) FROM transactions WHERE transaction_type <> 'penjualan'");
$base = stock();
$sales0 = (int) one("SELECT COUNT(*) FROM transactions WHERE transaction_type = 'penjualan'");

echo "\n== Siapkan data uji: 2 tunai (1 dengan struk PDF), 1 QRIS lunas, 1 QRIS dibatalkan, 1 QRIS pending ==\n";
$beforeSales = stock();
$c1 = (new SalesService())->checkout(2, $cart(4, 3), 'tunai', 100000);
$c2 = (new SalesService())->checkout(2, $cart(6, 2), 'tunai', 100000);
$pdf = (new ReceiptService())->generate($c1['transaction_id'], 2);
$pdfPath = dirname(__DIR__) . '/storage/struk/' . ($pdf['name'] ?? '');
$q1 = $pay->createQris(2, $cart(4, 1)); $o1 = $db->query("SELECT order_id FROM payment_attempts WHERE id = {$q1['attempt_id']}")->fetchColumn();
$gw->setStatus($o1, 'settlement'); $pay->syncFromGateway($o1, 'uji');
$q2 = $pay->createQris(2, $cart(4, 2)); $pay->cancel($q2['attempt_id'], 2);
$afterSales = stock();
check('stok berkurang akibat penjualan uji', $afterSales !== $beforeSales);
$q3 = $pay->createQris(3, $cart(4, 1));
check('ada QRIS pending', (int) one("SELECT COUNT(*) FROM payment_attempts WHERE status = 'pending'") === 1);
$db->prepare("INSERT INTO shift_closures (cashier_id, shift_date, cash_sales, qris_sales, transaction_count, total_sales, cash_deposited) VALUES (2, DATE_SUB(CURDATE(), INTERVAL 40 DAY), 0, 0, 0, 0, 0)")->execute();

echo "\n== Pengaman ==\n";
$before = (int) one('SELECT COUNT(*) FROM transactions'); $out = tool('--semua --konfirmasi="salah" --tanpa-backup', $rc);
check('konfirmasi salah -> dibatalkan, tidak ada perubahan', $rc !== 0 && (int) one('SELECT COUNT(*) FROM transactions') === $before);
$out = tool('--semua --konfirmasi="HAPUS SEMUA TRANSAKSI" --tanpa-backup', $rc);
check('ada QRIS pending -> ditolak, tidak ada perubahan', $rc !== 0 && str_contains($out, 'MENUNGGU') && (int) one('SELECT COUNT(*) FROM transactions') === $before);
$out = tool('', $rc); check('tanpa mode -> bantuan, exit != 0', $rc !== 0);
$out = tool('--id=999999 --konfirmasi="x" --tanpa-backup', $rc); check('id tidak ada -> ditolak', $rc !== 0);

echo "\n== --batal (hanya yang batal/gagal) ==\n";
$pay->cancel($q3['attempt_id'], 3);
$completed = (int) one("SELECT COUNT(*) FROM transactions WHERE status = 'selesai' AND transaction_type = 'penjualan'");
$out = tool('--batal --konfirmasi="HAPUS TRANSAKSI BATAL" --tanpa-backup', $rc);
check('--batal sukses', $rc === 0, $out);
check('transaksi batal/draft terhapus', (int) one("SELECT COUNT(*) FROM transactions WHERE transaction_type = 'penjualan' AND status <> 'selesai'") === 0);
check('transaksi selesai TIDAK tersentuh', (int) one("SELECT COUNT(*) FROM transactions WHERE status = 'selesai' AND transaction_type = 'penjualan'") === $completed);
check('stok tidak berubah oleh --batal', stock() === $afterSales);

echo "\n== --id (satu transaksi tunai, stok kembali, struk PDF terhapus) ==\n";
check('file PDF struk ada sebelum dihapus', is_file($pdfPath));
$stockBefore = stock();
$out = tool('--id=' . $c1['transaction_id'] . ' --konfirmasi="HAPUS TRANSAKSI ' . $c1['transaction_id'] . '" --tanpa-backup', $rc);
check('--id sukses', $rc === 0, $out);
check('transaksi, item, pembayaran, struk terhapus', (int) one('SELECT COUNT(*) FROM transactions WHERE id = ?', [$c1['transaction_id']]) === 0 && (int) one('SELECT COUNT(*) FROM payments WHERE transaction_id = ?', [$c1['transaction_id']]) === 0 && (int) one('SELECT COUNT(*) FROM receipts WHERE transaction_id = ?', [$c1['transaction_id']]) === 0 && (int) one('SELECT COUNT(*) FROM transaction_items WHERE transaction_id = ?', [$c1['transaction_id']]) === 0);
clearstatcache();
check('file PDF struk ikut terhapus', !is_file($pdfPath));
$st = stock(); $diff = array_sum($st) - array_sum($stockBefore);
check("stok kembali tepat 3 unit (selisih=$diff)", $diff === 3);
check('transaksi lain tidak tersentuh', (int) one('SELECT COUNT(*) FROM transactions WHERE id = ?', [$c2['transaction_id']]) === 1);

echo "\n== --semua (kembali ke stok awal) ==\n";
// Ekspektasi: tiap batch kembali ke (stok sekarang + semua unit terjual di transaksi selesai), maksimal sebesar initial_qty.
$expected = $db->query("SELECT b.id, LEAST(b.initial_qty, b.remaining_qty + COALESCE(s.q, 0)) FROM stock_batches b LEFT JOIN (
    SELECT tib.batch_id, SUM(tib.qty) q FROM transaction_item_batches tib JOIN transaction_items ti ON ti.id = tib.item_id
      JOIN transactions t ON t.id = ti.transaction_id WHERE t.status = 'selesai' AND t.transaction_type = 'penjualan' GROUP BY tib.batch_id) s ON s.batch_id = b.id
    WHERE b.status = 'aktif'")->fetchAll(PDO::FETCH_KEY_PAIR);
$out = tool('--semua --konfirmasi="HAPUS SEMUA TRANSAKSI" --tanpa-backup', $rc);
check('--semua sukses', $rc === 0, $out);
check('semua transaksi penjualan, pembayaran, struk, item, QRIS, reservasi terhapus', (int) one("SELECT COUNT(*) FROM transactions WHERE transaction_type = 'penjualan'") === 0 && (int) one('SELECT COUNT(*) FROM payments') === 0 && (int) one('SELECT COUNT(*) FROM receipts') === 0 && (int) one('SELECT COUNT(*) FROM payment_attempts') === 0 && (int) one('SELECT COUNT(*) FROM stock_reservations') === 0 && (int) one('SELECT COUNT(*) FROM transaction_items ti JOIN transactions t ON t.id = ti.transaction_id WHERE t.transaction_type = \'penjualan\'') === 0);
check('rekap tutup shift & log webhook ikut bersih', (int) one('SELECT COUNT(*) FROM shift_closures') === 0 && (int) one('SELECT COUNT(*) FROM payment_webhook_logs') === 0);
$final = stock(); $bad = [];
foreach ($expected as $id => $q) { if ((int) $final[$id] !== (int) $q) { $bad[] = "batch $id: {$final[$id]} != $q"; } }
check('stok tiap batch aktif kembali = stok + unit terjual (maks. initial_qty)', $bad === [], implode('; ', $bad));
check('tidak ada batch yang melebihi initial_qty', (int) one('SELECT COUNT(*) FROM stock_batches WHERE remaining_qty > initial_qty') === 0);
check('penjualan tes sendiri: stok tiap batch >= stok sebelum penjualan tes', (function () use ($final, $beforeSales) { foreach ($beforeSales as $id => $q) { if ($final[$id] < $q) { return false; } } return true; })());
check('transaksi opname stok tidak tersentuh', (int) one("SELECT COUNT(*) FROM transactions WHERE transaction_type <> 'penjualan'") === $opnameTx0);
check('audit mencatat penghapusan', (int) one("SELECT COUNT(*) FROM audit_logs WHERE action = 'transaksi_dihapus_cli'") >= 3);
$p = $pay->createQris(2, $cart(4, 1)); $pay->cancel($p['attempt_id'], 2);
check('sistem tetap bisa dipakai setelah pembersihan (QRIS baru berhasil)', $p['status'] === 'pending');
echo "\nRingkasan hapus_transaksi: Lulus $pass, Gagal $fail\n"; exit($fail ? 1 : 0);
