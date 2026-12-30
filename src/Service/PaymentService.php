<?php
namespace App\Service;

use App\Core\Audit;
use App\Core\Config;
use App\Core\Logger;
use App\Core\Numbering;
use App\Payment\GatewayException;
use App\Payment\GatewayNotFoundException;
use App\Payment\PaymentGatewayFactory;
use App\Payment\PaymentGatewayInterface;
use App\Repository\PaymentAttemptRepository;
use App\Repository\PaymentRepository;
use App\Repository\StockReservationRepository;
use PDO;

/**
 * Logika bisnis pembayaran QRIS dinamis.
 *
 * Prinsip:
 *  - Transaksi QRIS dibuat sebagai DRAFT + reservasi stok. Stok fisik BARU berkurang saat pembayaran terkonfirmasi.
 *  - Satu-satunya dasar penyelesaian: status resmi dari Midtrans (Status API server-to-server). Notifikasi webhook
 *    hanya pemicu; browser tidak pernah menjadi sumber kebenaran.
 *  - Semua perubahan status berjalan di dalam transaksi database dengan penguncian baris sehingga idempoten.
 */
final class PaymentService extends BaseService
{
    private PaymentAttemptRepository $attempts;
    private StockReservationRepository $reservations;
    private PaymentRepository $payments;

    public function __construct(private ?PaymentGatewayInterface $gateway = null)
    {
        parent::__construct();
        $this->attempts = new PaymentAttemptRepository();
        $this->reservations = new StockReservationRepository();
        $this->payments = new PaymentRepository();
    }

    private function gw(): PaymentGatewayInterface
    {
        return $this->gateway ??= PaymentGatewayFactory::make();
    }

    // ------------------------------------------------------------------ pembuatan QRIS

    /**
     * Buat (atau lanjutkan) pembayaran QRIS untuk keranjang yang sudah divalidasi SalesService::priceCart().
     * Idempoten: permintaan ganda untuk keranjang yang sama mengembalikan QR yang sama (tidak membuat transaksi baru).
     * @return array tampilan percobaan (lihat present())
     */
    public function createQris(int $cashierId, array $cart): array
    {
        $gw = $this->gw();   // gagal lebih awal bila konfigurasi Midtrans belum diisi
        $this->sweep($cashierId);

        $norm = [];
        foreach ($cart as $c) {
            $flash = !empty($c['flash']) ? 1 : 0;
            $norm[] = ['product_id' => (int) ($c['product_id'] ?? 0), 'flash' => $flash,
                       'price' => $flash ? round((float) ($c['price'] ?? 0), 2) : 0.0, 'qty' => (int) ($c['qty'] ?? 0)];
        }
        if (!$norm) {
            throw new \InvalidArgumentException('Keranjang kosong.');
        }
        usort($norm, fn ($a, $b) => [$a['product_id'], $a['flash'], $a['price']] <=> [$b['product_id'], $b['flash'], $b['price']]);
        $hash = hash('sha256', $cashierId . '|' . json_encode($norm));

        if ($existing = $this->attempts->pendingForCashier($cashierId)) {
            return $this->reuseOrBlock($existing, $hash);
        }

        $expiryMin = (int) Config::get('midtrans')['qris_expiry_minutes'];
        try {
            $created = $this->tx(function (PDO $db) use ($cashierId, $norm, $hash, $expiryMin) {
                $lines = StockAllocator::allocate($db, $norm);
                $total = 0.0;
                foreach ($lines as $l) {
                    $total += $l['price'] * $l['qty'];
                }
                $total = round($total, 2);
                if ($total < 1 || abs($total - round($total)) > 0.001) {
                    throw new \InvalidArgumentException('Total harus bilangan bulat rupiah dan minimal Rp 1 untuk pembayaran QRIS.');
                }
                $db->prepare("INSERT INTO transactions (receipt_no, transaction_type, status, cashier_id, total_amount, transacted_at)
                              VALUES (NULL, 'penjualan', 'draft', ?, ?, NOW())")->execute([$cashierId, $total]);
                $txId = (int) $db->lastInsertId();
                $expiry = date('Y-m-d H:i:s', time() + $expiryMin * 60);
                $holdUntil = date('Y-m-d H:i:s', time() + $expiryMin * 60 + PaymentAttemptRepository::GRACE_SECONDS);
                foreach ($lines as $l) {
                    $db->prepare('INSERT INTO transaction_items (transaction_id, product_id, is_flash_sale, qty, unit_price) VALUES (?, ?, ?, ?, ?)')
                       ->execute([$txId, $l['product_id'], $l['flash'], $l['qty'], $l['price']]);
                    $itemId = (int) $db->lastInsertId();
                    foreach ($l['alloc'] as [$batchId, $take]) {
                        $this->reservations->insert($txId, $itemId, (int) $batchId, (int) $take, $holdUntil);
                    }
                }
                $orderId = 'BTM' . $txId . '-' . bin2hex(random_bytes(3));
                $attemptId = $this->attempts->insert(['transaction_id' => $txId, 'cashier_id' => $cashierId, 'provider' => $this->gw()->name(),
                    'order_id' => $orderId, 'gross_amount' => $total, 'cart_hash' => $hash, 'expiry_time' => $expiry]);
                return ['attempt_id' => $attemptId, 'tx_id' => $txId, 'order_id' => $orderId, 'total' => $total];
            });
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {   // balapan: request lain sudah membuat percobaan pending untuk kasir ini
                $existing = $this->attempts->pendingForCashier($cashierId);
                if ($existing) {
                    return $this->reuseOrBlock($existing, $hash);
                }
            }
            throw $e;
        }

        // Panggil Midtrans DI LUAR transaksi database (tidak menahan kunci selama request HTTP).
        try {
            $g = $gw->createQris($created['order_id'], (int) round($created['total']), $expiryMin);
        } catch (GatewayException $e) {
            if ($e->isRetryable()) {
                try { $gw->cancel($created['order_id']); } catch (\Throwable) { /* jika charge ternyata sampai, upayakan dibatalkan */ }
            }
            $this->failAttempt($created['attempt_id'], 'charge_failed');
            Logger::warning('Pembuatan QRIS gagal', ['order_id' => $created['order_id'], 'retryable' => $e->isRetryable()]);
            throw $e;
        }

        $mismatch = ($g['order_id'] !== '' && $g['order_id'] !== $created['order_id'])
            || ($g['gross_amount'] !== '' && round((float) $g['gross_amount'], 2) !== round($created['total'], 2));
        if ($mismatch) {
            try { $gw->cancel($created['order_id']); } catch (\Throwable) {}
            $this->failAttempt($created['attempt_id'], 'charge_response_mismatch');
            Logger::error('Respons charge Midtrans tidak cocok', ['order_id' => $created['order_id']]);
            throw new GatewayException('Respons Midtrans tidak sesuai. Pembayaran dibatalkan, silakan coba lagi.', false);
        }

        $this->tx(function () use ($created, $g) {
            $a = $this->attempts->find($created['attempt_id'], true);
            if ($a === null || $a['status'] !== 'pending') {
                return;   // sudah ditutup proses lain
            }
            $this->attempts->saveCharge($created['attempt_id'], $g);
            $a = $this->attempts->find($created['attempt_id']);
            $this->reservations->setExpiryForTx($created['tx_id'], date('Y-m-d H:i:s', strtotime($a['expiry_time']) + PaymentAttemptRepository::GRACE_SECONDS));
        });
        Logger::info('QRIS dibuat', ['order_id' => $created['order_id'], 'amount' => $created['total']]);
        return $this->present($this->attempts->find($created['attempt_id']));
    }

    private function reuseOrBlock(array $existing, string $hash): array
    {
        if (hash_equals((string) $existing['cart_hash'], $hash) && $existing['qr_string'] !== null && strtotime($existing['expiry_time']) > time()) {
            return $this->present($existing) + ['reused' => true];
        }
        throw new PendingPaymentException('Masih ada pembayaran QRIS yang menunggu (' . $existing['order_id'] . '). Selesaikan atau batalkan dulu sebelum membuat QRIS baru.', (int) $existing['id']);
    }

    // ------------------------------------------------------------------ status & sinkronisasi dengan Midtrans

    /** Status untuk polling kasir. Memicu pengecekan ke Midtrans (dibatasi tiap ±4 detik) bila masih pending. */
    public function status(int $attemptId, int $cashierId, bool $refresh = true): array
    {
        $a = $this->attempts->find($attemptId);
        if ($a === null || (int) $a['cashier_id'] !== $cashierId) {
            throw new \RuntimeException('Pembayaran tidak ditemukan.');
        }
        $warning = null;
        if ($refresh && $a['status'] === 'pending' && $a['qr_string'] !== null) {
            $last = $a['last_checked_at'] ? strtotime($a['last_checked_at']) : 0;
            if (time() - $last >= 4) {
                try {
                    $this->syncFromGateway($a['order_id'], 'poll');
                } catch (GatewayException $e) {
                    $warning = 'Belum dapat memeriksa status ke Midtrans. Mencoba lagi...';
                }
                $a = $this->attempts->find($attemptId);
            }
        }
        $this->sweep($cashierId);
        $a = $this->attempts->find($attemptId);
        return $this->present($a) + ($warning ? ['warning' => $warning] : []);
    }

    /**
     * Tanyakan status resmi ke Midtrans lalu terapkan. Dipakai webhook (sebagai "challenge"), polling, dan sweeper.
     * @return string paid|duplicate|pending|expired|cancelled|failed|needs_review|ignored|unknown
     * @throws GatewayException bila Midtrans tidak dapat dihubungi (pemanggil memutuskan retry)
     */
    public function syncFromGateway(string $orderId, string $source = 'poll'): string
    {
        $a = $this->attempts->findByOrderId($orderId);
        if ($a === null) {
            return 'unknown';
        }
        if (in_array($a['status'], ['paid'], true)) {
            return 'duplicate';
        }
        try {
            $g = $this->gw()->getStatus($orderId);
        } catch (GatewayNotFoundException) {
            if ($a['status'] === 'pending' && $a['qr_string'] === null) {
                $this->failAttempt((int) $a['id'], 'not_found_at_gateway');
                return 'failed';
            }
            return 'ignored';
        }
        return $this->applyGatewayState($orderId, $g, $source);
    }

    /** Terapkan status resmi gateway ke database secara atomik & idempoten. */
    public function applyGatewayState(string $orderId, array $g, string $source): string
    {
        $result = $this->tx(function () use ($orderId, $g) {
            $a = $this->attempts->findByOrderId($orderId, true);
            if ($a === null) {
                return 'unknown';
            }
            if ($g['order_id'] !== '' && !hash_equals((string) $a['order_id'], $g['order_id'])) {
                Logger::error('order_id respons tidak cocok', ['order_id' => $orderId]);
                return 'ignored';
            }
            if ($a['external_transaction_id'] && $g['external_id'] !== '' && !hash_equals((string) $a['external_transaction_id'], $g['external_id'])) {
                Logger::error('transaction_id gateway tidak cocok dengan data tersimpan', ['order_id' => $orderId]);
                return 'ignored';
            }
            $this->attempts->touchGateway((int) $a['id'], $g['gateway_status'], $g['fraud_status'], $g['external_id']);

            $cur = $a['status'];
            if ($cur === 'paid') {
                return 'duplicate';
            }
            if ($cur === 'needs_review') {
                return 'needs_review';
            }
            $new = self::mapStatus($g['gateway_status']);
            if ($new === null) {
                return 'ignored';
            }
            if ($new === 'pending') {
                return $cur === 'pending' ? 'pending' : 'ignored';   // notifikasi pending yang datang terlambat/tidak berurutan diabaikan
            }
            if ($new === 'paid') {
                if ($problem = $this->validatePaid($a, $g)) {
                    $this->markNeedsReview($a, $problem);
                    return 'needs_review';
                }
                if ($cur !== 'pending') {
                    $this->markNeedsReview($a, 'late_payment');   // dibayar setelah kedaluwarsa/dibatalkan: rekonsiliasi manual
                    return 'needs_review';
                }
                return $this->completeSale($a, $g);
            }
            if ($cur === 'pending') {   // expired | cancelled | failed
                $this->closeAttempt($a, $new, 'gateway_' . $g['gateway_status']);
                return $new;
            }
            return 'ignored';
        });
        if (in_array($result, ['paid', 'needs_review', 'expired', 'cancelled', 'failed'], true)) {
            Logger::info('Status pembayaran berubah', ['order_id' => $orderId, 'hasil' => $result, 'sumber' => $source]);
            Audit::log('qris_' . $result, 'payment', $orderId, ['sumber' => $source], ['id' => null, 'username' => 'sistem']);
        }
        return $result;
    }

    private static function mapStatus(string $gatewayStatus): ?string
    {
        return match ($gatewayStatus) {
            'settlement'     => 'paid',
            'pending'        => 'pending',
            'expire'         => 'expired',
            'cancel'         => 'cancelled',
            'deny', 'failure' => 'failed',
            default          => null,   // capture/refund/chargeback/dll: tidak mengubah penjualan secara otomatis
        };
    }

    /** @return string|null catatan masalah bila data lunas dari gateway tidak cocok dengan catatan lokal */
    private function validatePaid(array $a, array $g): ?string
    {
        if (round((float) $g['gross_amount'], 2) !== round((float) $a['gross_amount'], 2)) {
            return 'amount_mismatch';
        }
        if ($g['payment_type'] !== '' && $g['payment_type'] !== 'qris') {
            return 'payment_type_mismatch';
        }
        if ($g['currency'] !== '' && $g['currency'] !== 'IDR') {
            return 'currency_mismatch';
        }
        if ($g['fraud_status'] !== null && !in_array($g['fraud_status'], ['', 'accept'], true)) {
            return 'fraud_status_' . substr(preg_replace('/\W/', '', $g['fraud_status']), 0, 20);
        }
        $merchant = (string) (Config::get('midtrans')['merchant_id'] ?? '');
        if ($merchant !== '' && $g['merchant_id'] !== '' && !hash_equals($merchant, $g['merchant_id'])) {
            return 'merchant_mismatch';
        }
        return null;
    }

    /**
     * Selesaikan transaksi: alokasi ulang stok (terkunci), kurangi stok, beri nomor struk, catat pembayaran.
     * Dipanggil di dalam transaksi database dengan baris percobaan sudah terkunci.
     * @return string paid|duplicate|needs_review
     */
    private function completeSale(array $a, array $g): string
    {
        $db = $this->db;
        $st = $db->prepare('SELECT * FROM transactions WHERE id = ? FOR UPDATE');
        $st->execute([$a['transaction_id']]);
        $tx = $st->fetch();
        if (!$tx) {
            $this->markNeedsReview($a, 'transaction_missing');
            return 'needs_review';
        }
        if ($tx['status'] === 'selesai') {
            $this->attempts->setStatus((int) $a['id'], 'paid');
            return 'duplicate';
        }
        if (round((float) $tx['total_amount'], 2) !== round((float) $a['gross_amount'], 2)) {
            $this->markNeedsReview($a, 'tx_amount_mismatch');
            return 'needs_review';
        }
        $st = $db->prepare('SELECT id, product_id, is_flash_sale, qty, unit_price FROM transaction_items WHERE transaction_id = ? ORDER BY id');
        $st->execute([$tx['id']]);
        $lines = [];
        foreach ($st->fetchAll() as $i) {
            $lines[] = ['product_id' => (int) $i['product_id'], 'flash' => (int) $i['is_flash_sale'], 'qty' => (int) $i['qty'], 'price' => (float) $i['unit_price'], 'ref' => (int) $i['id']];
        }
        try {
            $alloc = StockAllocator::allocate($db, $lines, (int) $tx['id']);   // reservasi milik transaksi ini tidak dihitung sebagai terpakai
        } catch (InsufficientStockException | \InvalidArgumentException) {
            $this->markNeedsReview($a, 'stock_unavailable');
            return 'needs_review';
        }
        foreach ($alloc as $l) {
            SalesService::deductStock($db, (int) $l['ref'], $l['alloc']);
        }
        $receiptNo = Numbering::receipt($db, 'TRX');
        $db->prepare("UPDATE transactions SET status = 'selesai', receipt_no = ?, transacted_at = NOW(), completed_at = NOW() WHERE id = ?")
           ->execute([$receiptNo, $tx['id']]);
        $total = round((float) $tx['total_amount'], 2);
        $paidAt = $g['settlement_time'] ?: null;
        $this->payments->insertPaid((int) $tx['id'], 'qris', $this->gw()->name(), $g['external_id'] ?: $a['external_transaction_id'], $total, $total, 0.0, $paidAt);
        $this->attempts->setStatus((int) $a['id'], 'paid', null, $paidAt ?: date('Y-m-d H:i:s'));
        $this->reservations->convertForTx((int) $tx['id']);
        return 'paid';
    }

    private function closeAttempt(array $a, string $status, string $note): void
    {
        $this->attempts->setStatus((int) $a['id'], $status, $note);
        $this->db->prepare("UPDATE transactions SET status = 'batal' WHERE id = ? AND status = 'draft'")->execute([$a['transaction_id']]);
        $this->reservations->releaseForTx((int) $a['transaction_id'], $status);
    }

    private function markNeedsReview(array $a, string $note): void
    {
        $this->attempts->setStatus((int) $a['id'], 'needs_review', $note);
        $this->db->prepare("UPDATE transactions SET status = 'batal' WHERE id = ? AND status = 'draft'")->execute([$a['transaction_id']]);
        $this->reservations->releaseForTx((int) $a['transaction_id'], 'needs_review');
        Logger::warning('Pembayaran perlu rekonsiliasi', ['order_id' => $a['order_id'], 'catatan' => $note]);
    }

    private function failAttempt(int $attemptId, string $note): void
    {
        $this->tx(function () use ($attemptId, $note) {
            $a = $this->attempts->find($attemptId, true);
            if ($a && $a['status'] === 'pending') {
                $this->closeAttempt($a, 'failed', $note);
            }
        });
    }

    // ------------------------------------------------------------------ pembatalan oleh kasir

    /** Batalkan QRIS pending: minta Midtrans membatalkan dulu agar pelanggan tidak bisa membayar lagi. */
    public function cancel(int $attemptId, int $cashierId): array
    {
        $a = $this->attempts->find($attemptId);
        if ($a === null || (int) $a['cashier_id'] !== $cashierId) {
            throw new \RuntimeException('Pembayaran tidak ditemukan.');
        }
        if ($a['status'] !== 'pending') {
            return $this->present($a);   // idempoten
        }
        try {
            $g = $this->gw()->cancel($a['order_id']);
            $this->applyGatewayState($a['order_id'], $g, 'cancel');
        } catch (GatewayException $e) {
            // Mungkin sudah dibayar/kedaluwarsa (Midtrans menolak), atau jaringan bermasalah: cek status resmi.
            try {
                $this->syncFromGateway($a['order_id'], 'cancel');
            } catch (GatewayException) {
                // abaikan; hasil akhir ditentukan dari status di bawah
            }
        }
        $a = $this->attempts->find($attemptId);
        $view = $this->present($a);
        if ($a['status'] === 'pending') {
            $view['message'] = 'Belum dapat membatalkan di Midtrans. QR tetap berlaku sampai ' . date('H:i', strtotime($a['expiry_time'])) . '. Coba batalkan lagi atau tunggu kedaluwarsa.';
        }
        return $view;
    }

    // ------------------------------------------------------------------ pembersihan (sweeper)

    /** Selesaikan percobaan yang lewat waktu & lepas reservasi yatim. Aman dipanggil sering; dibatasi jumlah panggilan ke Midtrans. */
    public function sweep(?int $cashierId = null): void
    {
        try {
            foreach ($this->attempts->orphans() as $o) {
                if ($cashierId === null || (int) $o['cashier_id'] === $cashierId) {
                    $this->failAttempt((int) $o['id'], 'orphan_no_qr');
                }
            }
            $calls = 0;
            foreach ($this->attempts->pendingDue(20, $cashierId) as $a) {
                if ($calls++ >= 5) {
                    break;
                }
                try {
                    $r = $this->syncFromGateway($a['order_id'], 'sweep');
                    if ($r === 'pending' && time() > strtotime($a['expiry_time']) + 600) {
                        // Midtrans masih "pending" 10 menit lewat batas: tutup lokal. Bila ternyata dibayar nanti => rekonsiliasi.
                        $this->tx(function () use ($a) {
                            $cur = $this->attempts->find((int) $a['id'], true);
                            if ($cur && $cur['status'] === 'pending') {
                                $this->closeAttempt($cur, 'expired', 'local_timeout');
                            }
                        });
                    }
                } catch (GatewayException) {
                    // Midtrans tidak terjangkau: biarkan pending, coba lagi nanti.
                }
            }
            $this->reservations->releaseOrphans();
        } catch (\Throwable $e) {
            Logger::error('Sweep pembayaran gagal', ['error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------ rekonsiliasi (kepala toko)

    /** Selesaikan transaksi dari pembayaran terlambat/stok sempat habis, setelah memastikan ulang status lunas ke Midtrans. */
    public function reconcileComplete(int $attemptId, int $headId): void
    {
        $a = $this->attempts->find($attemptId);
        if ($a === null || $a['status'] !== 'needs_review' || $a['reconciled_at'] !== null) {
            throw new \RuntimeException('Data tidak ditemukan atau sudah ditangani.');
        }
        if (!in_array($a['status_note'], ['late_payment', 'stock_unavailable'], true)) {
            throw new \RuntimeException('Kasus ini (' . $a['status_note'] . ') tidak dapat diselesaikan otomatis. Periksa di dashboard Midtrans lalu tandai sudah ditangani.');
        }
        $g = $this->gw()->getStatus($a['order_id']);   // konfirmasi ulang resmi: harus benar-benar lunas
        if ($g['gateway_status'] !== 'settlement' || ($problem = $this->validatePaid($a, $g))) {
            throw new \RuntimeException('Midtrans tidak mengonfirmasi pembayaran lunas yang sesuai. Tidak ada perubahan dilakukan.');
        }
        $this->tx(function () use ($a, $headId, $g) {
            $cur = $this->attempts->find((int) $a['id'], true);
            if ($cur['status'] !== 'needs_review' || $cur['reconciled_at'] !== null) {
                throw new \RuntimeException('Data sudah ditangani.');
            }
            $st = $this->db->prepare('SELECT COUNT(*) FROM shift_closures WHERE cashier_id = ? AND shift_date = CURDATE()');
            $st->execute([$cur['cashier_id']]);
            if ((int) $st->fetchColumn() > 0) {
                throw new \RuntimeException('Shift kasir hari ini sudah ditutup. Lakukan refund manual lewat dashboard Midtrans, lalu tandai sudah ditangani.');
            }
            $r = $this->completeSale($cur, $g);
            if ($r !== 'paid') {
                throw new InsufficientStockException('Stok tidak mencukupi untuk menyelesaikan transaksi. Lakukan refund manual lewat dashboard Midtrans, lalu tandai sudah ditangani.');
            }
            $this->attempts->markReconciled((int) $cur['id'], $headId, 'Diselesaikan oleh kepala toko setelah rekonsiliasi');
        });
        Logger::info('Rekonsiliasi: transaksi diselesaikan', ['order_id' => $a['order_id'], 'oleh' => $headId]);
        Audit::log('qris_reconcile_complete', 'payment', $a['order_id']);
    }

    /** Tandai kasus sudah ditangani di luar sistem (mis. refund manual di dashboard Midtrans). */
    public function reconcileDismiss(int $attemptId, int $headId, string $note): void
    {
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw new \InvalidArgumentException('Isi catatan penanganan (minimal 5 karakter).');
        }
        $this->tx(function () use ($attemptId, $headId, $note) {
            $a = $this->attempts->find($attemptId, true);
            if ($a === null || $a['status'] !== 'needs_review' || $a['reconciled_at'] !== null) {
                throw new \RuntimeException('Data tidak ditemukan atau sudah ditangani.');
            }
            $this->attempts->markReconciled($attemptId, $headId, $note);
        });
        Audit::log('qris_reconcile_dismiss', 'payment', $attemptId, ['catatan' => $note]);
    }

    // ------------------------------------------------------------------ tampilan

    /** Bentuk data aman untuk browser (tanpa Server Key / metadata internal). */
    public function present(array $a): array
    {
        $st = $this->db->prepare('SELECT status, receipt_no FROM transactions WHERE id = ?');
        $st->execute([$a['transaction_id']]);
        $tx = $st->fetch() ?: ['status' => null, 'receipt_no' => null];
        $left = max(0, strtotime($a['expiry_time']) - time());
        $sandbox = empty(Config::get('midtrans')['is_production']);
        $messages = [
            'pending'      => 'Menunggu pembayaran. Minta pelanggan memindai QR.',
            'paid'         => 'Pembayaran berhasil.',
            'expired'      => 'QRIS kedaluwarsa. Pembayaran tidak diterima. Stok tidak dikurangi.',
            'failed'       => 'Pembayaran gagal atau ditolak. Stok tidak dikurangi.',
            'cancelled'    => 'Pembayaran dibatalkan. Stok tidak dikurangi.',
            'needs_review' => 'Pembayaran perlu diperiksa kepala toko (rekonsiliasi). Transaksi belum diselesaikan.',
        ];
        return [
            'attempt_id'     => (int) $a['id'],
            'transaction_id' => (int) $a['transaction_id'],
            'order_id'       => $a['order_id'],
            'status'         => $a['status'],
            'tx_status'      => $tx['status'],
            'receipt_no'     => $tx['receipt_no'],
            'amount'         => (float) $a['gross_amount'],
            'qr_string'      => $a['status'] === 'pending' ? $a['qr_string'] : null,
            // Khusus Sandbox: link gambar QR untuk ditempel ke QRIS Simulator Midtrans. Tidak pernah dikirim di Production.
            'sandbox'        => $sandbox,
            'gateway_status' => $sandbox ? $a['gateway_status'] : null,   // membantu uji: status mentah dari Midtrans
            'checked_at'     => $a['last_checked_at'] ? date('H:i:s', strtotime($a['last_checked_at'])) : null,
            'qr_url'         => ($sandbox && $a['status'] === 'pending') ? $a['qr_url'] : null,
            'expires_at'     => date('c', strtotime($a['expiry_time'])),
            'seconds_left'   => $left,
            'total_seconds'  => max(1, strtotime($a['expiry_time']) - strtotime($a['created_at'])),
            'message'        => $messages[$a['status']] ?? '',
        ];
    }
}
