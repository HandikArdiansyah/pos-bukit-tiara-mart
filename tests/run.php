<?php
/**
 * Pengujian logika bisnis QRIS + regresi tunai. BUKAN pengujian ke Midtrans (memakai MockGateway).
 * Jalankan:  APP_ENV=testing DB_NAME=pos_bukit_tiara_mart_test PAYMENT_GATEWAY=mock \
 *            MIDTRANS_SERVER_KEY=test-key-bukan-asli MOCK_GATEWAY_FILE=/tmp/mock_gateway.json php tests/run.php
 * Database uji dibuat ulang dari database/pos_bukit_tiara_mart.sql + migration (aman: hanya untuk DB *_test).
 */
require __DIR__ . '/bootstrap_test.php';

use App\Core\Config;
use App\Core\Database;
use App\Payment\GatewayException;
use App\Payment\MidtransSignature;
use App\Payment\MidtransWebhookHandler;
use App\Payment\MockGateway;
use App\Repository\PaymentAttemptRepository;
use App\Repository\TransactionRepository;
use App\Service\InsufficientStockException;
use App\Service\PaymentService;
use App\Service\PendingPaymentException;
use App\Service\ReceiptService;
use App\Service\SalesService;
use App\Service\ShiftService;

$root = dirname(__DIR__);
$dbName = Config::get('db')['name'];

// ---------- siapkan database uji ----------
$c = Config::get('db');
$srv = new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$srv->exec("DROP DATABASE IF EXISTS `$dbName`");
$srv->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4");
$srv->exec("USE `$dbName`");
$srv->exec(str_replace('pos_bukit_tiara_mart', $dbName, file_get_contents($root . '/database/pos_bukit_tiara_mart.sql')));
$srv = null;
passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/database/migrate.php') . ' > /dev/null', $rc);
if ($rc !== 0) { fwrite(STDERR, "migration gagal\n"); exit(1); }
passthru(PHP_BINARY . ' ' . escapeshellarg($root . '/database/migrate.php') . ' > /dev/null', $rc2);   // idempoten: kedua kali tidak boleh gagal
if ($rc2 !== 0) { fwrite(STDERR, "migration kedua (idempoten) gagal\n"); exit(1); }

$db = Database::pdo();
$hash = password_hash('x', PASSWORD_DEFAULT);
for ($i = 10; $i < 16; $i++) {   // kasir tambahan untuk uji konkurensi
    $db->prepare("INSERT INTO users (id, username, password_hash, role) VALUES (?, ?, ?, 'kasir')")->execute([$i, "kasir_t$i", $hash]);
}

$mockFile = (string) getenv('MOCK_GATEWAY_FILE') ?: '/tmp/mock_gateway.json';
$gw = new MockGateway($mockFile);
$gw->reset();
$pay = new PaymentService($gw);
$hook = MidtransWebhookHandler::make($gw);
$sig = MidtransSignature::fromConfig(Config::get('midtrans'));
$KEY = (string) Config::get('midtrans')['server_key'];

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  [LULUS] ' : '  [GAGAL] ') . $name . ($ok || $detail === '' ? '' : "  => $detail") . "\n";
}
function q(string $sql, array $a = []) { global $db; $s = $db->prepare($sql); $s->execute($a); return $s; }
function one(string $sql, array $a = []) { return q($sql, $a)->fetchColumn(); }
function batchQty(int $id): int { return (int) one('SELECT remaining_qty FROM stock_batches WHERE id = ?', [$id]); }
function catalogQty(int $pid): int { foreach ((new TransactionRepository())->catalog() as $r) { if ((int) $r['product_id'] === $pid && !$r['is_flash_sale']) return (int) $r['qty']; } return 0; }
function cartOf(int $pid, int $qty): array { return [['product_id' => $pid, 'flash' => 0, 'price' => 0, 'qty' => $qty]]; }
function notif(string $order, string $status, string $amount, ?string $key = null, ?string $ext = null): string {
    global $sig, $KEY;
    $code = $status === 'settlement' ? '200' : '201';
    $p = ['order_id' => $order, 'status_code' => $code, 'gross_amount' => $amount, 'transaction_status' => $status, 'payment_type' => 'qris', 'currency' => 'IDR', 'fraud_status' => 'accept'];
    if ($ext) { $p['transaction_id'] = $ext; }
    $p['signature_key'] = $sig->sign($order, $code, $amount, $key ?? $KEY);
    return json_encode($p);
}
function attempt(int $id): array { return (new PaymentAttemptRepository())->find($id); }
function stale(int $id): void { q('UPDATE payment_attempts SET last_checked_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?', [$id]); }
function money(float $v): string { return number_format($v, 2, '.', ''); }

$AIR = 4; $AIR_BATCH = 7; $BERAS = 5 + 2; $BERAS_BATCH = 10;   // Air 600ml (stok 109, Rp4.000); Beras 5kg (stok 5, Rp70.000)
$BERAS = 7;
$cashier = 2;

echo "\n== 1. Pembayaran tunai (regresi) ==\n";
$before = batchQty($AIR_BATCH);
$r = (new SalesService())->checkout($cashier, [['product_id' => $AIR, 'flash' => 0, 'price' => 0, 'qty' => 2]], 'tunai', 50000);
check('tunai: kembalian benar (50.000 - 8.000 = 42.000)', abs($r['change'] - 42000) < 0.01 && abs($r['total'] - 8000) < 0.01);
check('tunai: stok berkurang 2', batchQty($AIR_BATCH) === $before - 2);
check('tunai: status selesai + nomor struk', one('SELECT status FROM transactions WHERE id = ?', [$r['transaction_id']]) === 'selesai' && str_starts_with($r['receipt_no'], 'TRX-'));
check('tunai: payments tercatat tunai/paid', one("SELECT CONCAT(method,'/',payment_status) FROM payments WHERE transaction_id = ?", [$r['transaction_id']]) === 'tunai/paid');
$pdf = (new ReceiptService())->generate($r['transaction_id'], $cashier);
check('tunai: struk PDF dapat dicetak', str_starts_with($pdf['content'], '%PDF'));
try { (new SalesService())->checkout($cashier, cartOf($AIR, 1), 'tunai', 1000); check('tunai: uang kurang ditolak', false); } catch (\InvalidArgumentException) { check('tunai: uang kurang ditolak', true); }
try { (new SalesService())->checkout($cashier, cartOf($AIR, 1), 'qris', 4000); check('qris tidak bisa "dikonfirmasi manual" lewat checkout', false); } catch (\InvalidArgumentException) { check('qris tidak bisa "dikonfirmasi manual" lewat checkout', true); }
$sum0 = (new TransactionRepository())->summary(null, null);
$shiftRepo = new App\Repository\ShiftRepository();
$rs0 = $shiftRepo->recapToday($cashier);

echo "\n== 2-3. QRIS dibuat & masih pending ==\n";
$stock0 = batchQty($AIR_BATCH); $cat0 = catalogQty($AIR);
$txCount0 = (int) one('SELECT COUNT(*) FROM transactions');
$v = $pay->createQris($cashier, cartOf($AIR, 3));
$a1 = attempt($v['attempt_id']);
check('QRIS dibuat: status pending + QR tersedia', $v['status'] === 'pending' && $v['qr_string'] !== null && $a1['qr_string'] !== null);
check('transaksi berstatus draft tanpa nomor struk', one('SELECT CONCAT(status,"/",COALESCE(receipt_no,"-")) FROM transactions WHERE id = ?', [$v['transaction_id']]) === 'draft/-');
check('stok fisik TIDAK berkurang saat QR dibuat', batchQty($AIR_BATCH) === $stock0);
check('stok tersedia kasir berkurang 3 (reservasi)', catalogQty($AIR) === $cat0 - 3, 'cat0=' . $cat0 . ' sekarang=' . catalogQty($AIR));
stale($v['attempt_id']);
$pay->status($v['attempt_id'], $cashier);
check('masih pending setelah dicek ke gateway', attempt($v['attempt_id'])['status'] === 'pending');
$sum1 = (new TransactionRepository())->summary(null, null);
check('laporan TIDAK menghitung transaksi pending', $sum1['tx_count'] === $sum0['tx_count'] && $sum1['sales'] === $sum0['sales']);
check('rekap shift tidak menghitung pending', $shiftRepo->recapToday($cashier) == $rs0);

echo "\n== 10. Permintaan pembuatan QRIS dikirim dua kali ==\n";
$v2 = $pay->createQris($cashier, cartOf($AIR, 3));
check('permintaan ganda (keranjang sama) memakai percobaan yang sama', $v2['attempt_id'] === $v['attempt_id'] && (int) one('SELECT COUNT(*) FROM transactions') === $txCount0 + 1);
try { $pay->createQris($cashier, cartOf($AIR, 5)); check('keranjang berbeda saat masih pending ditolak', false); } catch (PendingPaymentException) { check('keranjang berbeda saat masih pending ditolak', true); }
try { (new ShiftService())->close($cashier); check('tutup shift diblok saat ada QRIS pending', false); } catch (\RuntimeException $e) { check('tutup shift diblok saat ada QRIS pending', str_contains($e->getMessage(), 'QRIS')); }

echo "\n== 7. Webhook signature tidak valid ==\n";
$order1 = $a1['order_id']; $amt1 = money(12000);
$gw->setStatus($order1, 'settlement');   // gateway memang sudah lunas, tetapi notifikasi palsu tidak boleh diproses
[$code, $body] = $hook->handle(notif($order1, 'settlement', $amt1, 'kunci-palsu'), '1.2.3.4');
check('signature palsu ditolak 403', $code === 403, "kode=$code");
check('status tidak berubah akibat signature palsu', attempt($v['attempt_id'])['status'] === 'pending' && batchQty($AIR_BATCH) === $stock0);
check('penolakan tercatat di webhook log', (int) one("SELECT COUNT(*) FROM payment_webhook_logs WHERE order_id = ? AND processing_status = 'rejected' AND signature_valid = 0", [$order1]) === 1);
[$code] = $hook->handle('bukan json', null);
check('payload bukan JSON ditolak 400', $code === 400);

echo "\n== 9. Nominal notifikasi tidak sesuai ==\n";
[$code] = $hook->handle(notif($order1, 'settlement', money(1000)), null);
check('gross_amount notifikasi tidak cocok ditolak 400', $code === 400 && attempt($v['attempt_id'])['status'] === 'pending' && batchQty($AIR_BATCH) === $stock0);

echo "\n== 4. Pembayaran QRIS berhasil (+ 8. webhook dikirim dua kali) ==\n";
[$code, $body] = $hook->handle(notif($order1, 'settlement', $amt1), '9.9.9.9');
check('webhook valid diproses (200, paid)', $code === 200 && ($body['result'] ?? '') === 'paid', json_encode($body));
$a1 = attempt($v['attempt_id']);
check('percobaan = paid', $a1['status'] === 'paid');
check('stok fisik berkurang 3 tepat saat lunas', batchQty($AIR_BATCH) === $stock0 - 3);
check('transaksi selesai + nomor struk', one('SELECT status FROM transactions WHERE id = ?', [$v['transaction_id']]) === 'selesai' && one('SELECT receipt_no FROM transactions WHERE id = ?', [$v['transaction_id']]) !== null);
check('payments qris/paid dengan referensi gateway', one("SELECT CONCAT(method,'/',payment_status,'/',provider) FROM payments WHERE transaction_id = ?", [$v['transaction_id']]) === 'qris/paid/midtrans');
check('reservasi dikonversi (tidak ada yang aktif)', (int) one("SELECT COUNT(*) FROM stock_reservations WHERE transaction_id = ? AND status = 'active'", [$v['transaction_id']]) === 0);
[$code, $body] = $hook->handle(notif($order1, 'settlement', $amt1), '9.9.9.9');
check('webhook kedua = duplicate, tanpa efek', $code === 200 && ($body['result'] ?? '') === 'duplicate' && batchQty($AIR_BATCH) === $stock0 - 3 && (int) one('SELECT COUNT(*) FROM payments WHERE transaction_id = ?', [$v['transaction_id']]) === 1);
check('batch terpakai (HPP) tercatat sekali', (int) one('SELECT SUM(tib.qty) FROM transaction_item_batches tib JOIN transaction_items ti ON ti.id = tib.item_id WHERE ti.transaction_id = ?', [$v['transaction_id']]) === 3);
$sum2 = (new TransactionRepository())->summary(null, null);
check('13. laporan menghitung transaksi QRIS yang lunas (+Rp12.000)', $sum2['tx_count'] === $sum1['tx_count'] + 1 && abs($sum2['sales'] - $sum1['sales'] - 12000) < 0.01);
$rs = $shiftRepo->recapToday($cashier);
check('rekap shift: qris +Rp12.000 setelah lunas', abs($rs['qris_sales'] - $rs0['qris_sales'] - 12000) < 0.01 && (int) $rs['transaction_count'] === (int) $rs0['transaction_count'] + 1);
$pdf = (new ReceiptService())->generate($v['transaction_id'], $cashier);
check('14. struk dapat dicetak setelah QRIS lunas', str_starts_with($pdf['content'], '%PDF'));

echo "\n== 5. QRIS kedaluwarsa & 6. gagal & pembatalan ==\n";
$cat0 = catalogQty($AIR);
$e = $pay->createQris($cashier, cartOf($AIR, 2));
$gw->setStatus(attempt($e['attempt_id'])['order_id'], 'expire');
stale($e['attempt_id']);
$gw_status = $pay->status($e['attempt_id'], $cashier);
check('expire dari Midtrans => expired', $gw_status['status'] === 'expired');
check('expired: transaksi batal, stok fisik & tersedia utuh', one('SELECT status FROM transactions WHERE id = ?', [$e['transaction_id']]) === 'batal' && catalogQty($AIR) === $cat0 && batchQty($AIR_BATCH) === $stock0 - 3);
check('expired: reservasi dilepas', (int) one("SELECT COUNT(*) FROM stock_reservations WHERE transaction_id = ? AND status = 'active'", [$e['transaction_id']]) === 0);
$f = $pay->createQris($cashier, cartOf($AIR, 2));
$gw->setStatus(attempt($f['attempt_id'])['order_id'], 'deny');
stale($f['attempt_id']);
check('deny => failed, stok utuh', $pay->status($f['attempt_id'], $cashier)['status'] === 'failed' && catalogQty($AIR) === $cat0);
$k = $pay->createQris($cashier, cartOf($AIR, 2));
$ck = $pay->cancel($k['attempt_id'], $cashier);
check('dibatalkan kasir => cancelled, stok utuh', $ck['status'] === 'cancelled' && catalogQty($AIR) === $cat0);
check('kasir lain tidak bisa melihat/membatalkan percobaan ini', (function () use ($pay, $k) { try { $pay->status($k['attempt_id'], 3); return false; } catch (\RuntimeException) { return true; } })());
// reservasi yang lewat waktu otomatis tidak menahan stok (tanpa menunggu sweeper)
$t = $pay->createQris($cashier, cartOf($AIR, 4));
check('reservasi aktif menahan stok', catalogQty($AIR) === $cat0 - 4);
q('UPDATE stock_reservations SET expires_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE transaction_id = ?', [$t['transaction_id']]);
check('reservasi lewat waktu tidak lagi menahan stok', catalogQty($AIR) === $cat0);
$pay->cancel($t['attempt_id'], $cashier);

echo "\n== 11. Stok tidak mencukupi & reservasi vs tunai ==\n";
$txN = (int) one('SELECT COUNT(*) FROM transactions');
try { $pay->createQris($cashier, cartOf($BERAS, 6)); check('QRIS 6 beras (stok 5) ditolak', false); } catch (InsufficientStockException) { check('QRIS 6 beras (stok 5) ditolak', (int) one('SELECT COUNT(*) FROM transactions') === $txN); }
$b = $pay->createQris($cashier, cartOf($BERAS, 4));
try { (new SalesService())->checkout(3, cartOf($BERAS, 2), 'tunai', 500000); check('tunai 2 beras ditolak saat 4 dari 5 direservasi QRIS', false); } catch (InsufficientStockException) { check('tunai 2 beras ditolak saat 4 dari 5 direservasi QRIS', true); }
$okc = (new SalesService())->checkout(3, cartOf($BERAS, 1), 'tunai', 70000);
check('tunai 1 beras (sisa tersedia) berhasil', $okc['total'] == 70000 && batchQty($BERAS_BATCH) === 4);
echo "\n== 12. Pembayaran terlambat (setelah kedaluwarsa) ==\n";
$gw->setStatus(attempt($b['attempt_id'])['order_id'], 'expire');
stale($b['attempt_id']);
$pay->status($b['attempt_id'], $cashier);
check('QRIS beras expired, reservasi lepas', attempt($b['attempt_id'])['status'] === 'expired');
$orderB = attempt($b['attempt_id'])['order_id'];
$gw->setStatus($orderB, 'settlement');   // pelanggan ternyata membayar terlambat
[$code, $body] = $hook->handle(notif($orderB, 'settlement', money(280000)), null);
check('pembayaran terlambat => needs_review (tidak diabaikan, tidak diselesaikan sembarangan)', ($body['result'] ?? '') === 'needs_review' && attempt($b['attempt_id'])['status'] === 'needs_review');
check('needs_review: stok & laporan tidak berubah, transaksi batal', batchQty($BERAS_BATCH) === 4 && one('SELECT status FROM transactions WHERE id = ?', [$b['transaction_id']]) === 'batal');
check('muncul di daftar rekonsiliasi', count(array_filter((new PaymentAttemptRepository())->needsReview(), fn ($r) => (int) $r['id'] === $b['attempt_id'])) === 1);
[$code, $body] = $hook->handle(notif($orderB, 'settlement', money(280000)), null);
check('notifikasi lanjutan untuk needs_review idempoten', ($body['result'] ?? '') === 'needs_review' && (int) one("SELECT COUNT(*) FROM payments WHERE transaction_id = ?", [$b['transaction_id']]) === 0);
// rekonsiliasi: stok beras tinggal 4 sedangkan transaksi butuh 4 => bisa diselesaikan
$pay->reconcileComplete($b['attempt_id'], 1);
check('rekonsiliasi oleh kepala toko: transaksi selesai, stok -4, payments tercatat', one('SELECT status FROM transactions WHERE id = ?', [$b['transaction_id']]) === 'selesai' && batchQty($BERAS_BATCH) === 0 && (int) one('SELECT COUNT(*) FROM payments WHERE transaction_id = ?', [$b['transaction_id']]) === 1);
try { $pay->reconcileComplete($b['attempt_id'], 1); check('rekonsiliasi kedua ditolak', false); } catch (\RuntimeException) { check('rekonsiliasi kedua ditolak', true); }
// amount mismatch dari status API resmi
$m = $pay->createQris($cashier, cartOf($AIR, 1));
$om = attempt($m['attempt_id'])['order_id'];
$gw->setStatus($om, 'settlement', 99999);
$stockM = batchQty($AIR_BATCH);
$rr = $pay->syncFromGateway($om, 'poll');
check('status resmi lunas tapi nominal beda => needs_review, stok utuh', $rr === 'needs_review' && batchQty($AIR_BATCH) === $stockM && attempt($m['attempt_id'])['status_note'] === 'amount_mismatch');
try { $pay->reconcileComplete($m['attempt_id'], 1); check('amount_mismatch tidak bisa di-"selesaikan" otomatis', false); } catch (\RuntimeException) { check('amount_mismatch tidak bisa di-"selesaikan" otomatis', true); }
$pay->reconcileDismiss($m['attempt_id'], 1, 'refund manual di dashboard');
check('ditandai sudah ditangani', attempt($m['attempt_id'])['reconciled_at'] !== null);

echo "\n== Kegagalan gateway & ketahanan ==\n";
$cat0 = catalogQty($AIR);
$gw->failNextCharge('network');
try { $pay->createQris($cashier, cartOf($AIR, 2)); check('gagal terhubung ke Midtrans => error', false); } catch (GatewayException) { check('gagal terhubung ke Midtrans => error', true); }
check('charge gagal: stok dilepas & kasir bisa mencoba lagi', catalogQty($AIR) === $cat0 && (new PaymentAttemptRepository())->pendingForCashier($cashier) === null);
$gw->failNextCharge('reject');
try { $pay->createQris($cashier, cartOf($AIR, 2)); check('Midtrans menolak => pesan jelas', false); } catch (GatewayException $e2) { check('Midtrans menolak => pesan jelas', str_contains($e2->getMessage(), 'QRIS')); }
$w = $pay->createQris($cashier, cartOf($AIR, 2));
$gw->statusApiDown(true);
stale($w['attempt_id']);
$st = $pay->status($w['attempt_id'], $cashier);
check('status API Midtrans down: tetap pending + peringatan, tidak dianggap lunas', $st['status'] === 'pending' && isset($st['warning']));
[$code] = $hook->handle(notif(attempt($w['attempt_id'])['order_id'], 'settlement', money(8000)), null);
check('webhook saat status API down => 503 (Midtrans akan retry), tidak lunas', $code === 503 && attempt($w['attempt_id'])['status'] === 'pending');
$gw->statusApiDown(false);
$pay->cancel($w['attempt_id'], $cashier);
// rotasi signature secret key
$p = json_decode(notif('X-1', 'pending', '1000.00', 'kunci-lama'), true);
$sigRot = new MidtransSignature(['kunci-baru', 'kunci-lama']);
check('rotasi: signature kunci lama & baru sama-sama diterima, kunci lain ditolak', $sigRot->verify($p) && !(new MidtransSignature(['kunci-baru']))->verify($p));
check('kunci rahasia tidak ada di webhook log & log aplikasi', (int) one("SELECT COUNT(*) FROM payment_webhook_logs WHERE payload LIKE ? OR message LIKE ?", ['%' . $KEY . '%', '%' . $KEY . '%']) === 0 && !str_contains((string) @file_get_contents($root . '/storage/logs/app.log'), $KEY));

echo "\n== Konkurensi: 6 kasir paralel memperebutkan 5 stok beras (2 unit/permintaan) ==\n";
q('UPDATE stock_batches SET remaining_qty = 5 WHERE id = ?', [$BERAS_BATCH]);
$procs = [];
foreach ([10, 11, 12, 13, 14, 15] as $cid) {
    $cmd = [PHP_BINARY, __DIR__ . '/worker.php', $cid % 2 ? 'qris' : 'tunai', (string) $cid, (string) $BERAS, '2'];
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $pipesAll[] = $pipes;
}
$out = [];
foreach ($procs as $i => $pr) { $out[] = trim(stream_get_contents($pipesAll[$i][1])); proc_close($pr); }
$ok = count(array_filter($out, fn ($o) => $o === 'OK')); $ns = count(array_filter($out, fn ($o) => $o === 'NOSTOCK'));
$reserved = (int) one("SELECT COALESCE(SUM(qty),0) FROM stock_reservations WHERE status = 'active' AND batch_id = ?", [$BERAS_BATCH]);
$sold = 5 - batchQty($BERAS_BATCH);
check("tepat 2 permintaan berhasil, sisanya stok tidak cukup (hasil: " . implode(',', $out) . ')', $ok === 2 && $ns === 4);
check("terjual+direservasi ($sold + $reserved) tidak melebihi 5 & stok tidak negatif", $sold + $reserved <= 5 && batchQty($BERAS_BATCH) >= 0);

echo "\n== Link QR khusus Sandbox ==\n";
q("UPDATE payment_attempts SET qr_url = 'https://contoh.test/qr.png' WHERE id = ?", [$m['attempt_id']]);
$cfgAll = ['db' => Config::get('db'), 'app_env' => 'testing', 'midtrans' => Config::get('midtrans')];
$rowM = attempt($m['attempt_id']); $rowM['status'] = 'pending';
$vs = $pay->present($rowM);
check('Sandbox: qr_url dikirim ke kasir', $vs['sandbox'] === true && $vs['qr_url'] === 'https://contoh.test/qr.png');
$prod = Config::get('midtrans'); $prod['is_production'] = true;
$orig = (function () { $r = new ReflectionClass(Config::class); $p = $r->getProperty('data'); $p->setAccessible(true); return $p; })();
$old = $orig->getValue(); $orig->setValue(null, array_merge($old, ['midtrans' => $prod]));
$vp = $pay->present($rowM);
$orig->setValue(null, $old);
check('Production: qr_url TIDAK pernah dikirim', $vp['sandbox'] === false && $vp['qr_url'] === null);

echo "\n== Slot satu-pending-per-kasir (kolom biasa, bukan kolom virtual) ==\n";
check('struktur: active_cashier_id BUKAN kolom generated', (string) one("SELECT COALESCE(GENERATION_EXPRESSION,'') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_attempts' AND COLUMN_NAME = 'active_cashier_id'") === '');
check('slot hanya terisi untuk percobaan pending', (int) one("SELECT COUNT(*) FROM payment_attempts WHERE (status <> 'pending' AND active_cashier_id IS NOT NULL) OR (status = 'pending' AND (active_cashier_id IS NULL OR active_cashier_id <> cashier_id))") === 0);
$slot = $pay->createQris(14, cartOf($AIR, 1));
try {
    q("INSERT INTO payment_attempts (transaction_id, cashier_id, active_cashier_id, provider, payment_type, order_id, gross_amount, cart_hash, status, expiry_time) VALUES (?, 14, 14, 'midtrans', 'qris', 'DUP-1', 1000, ?, 'pending', NOW())", [$slot['transaction_id'], str_repeat('b', 64)]);
    check('database menolak pending kedua untuk kasir yang sama', false);
} catch (\PDOException $e) {
    check('database menolak pending kedua untuk kasir yang sama (duplicate key)', ($e->errorInfo[1] ?? 0) === 1062);
}
$pay->cancel($slot['attempt_id'], 14);
check('setelah dibatalkan slot dilepas & kasir boleh membuat QRIS lagi', (new PaymentAttemptRepository())->pendingForCashier(14) === null && $pay->createQris(14, cartOf($AIR, 1))['status'] === 'pending');

echo "\n== Ringkasan ==\n";
echo "Lulus: $pass, Gagal: $fail\n";
exit($fail > 0 ? 1 : 0);
