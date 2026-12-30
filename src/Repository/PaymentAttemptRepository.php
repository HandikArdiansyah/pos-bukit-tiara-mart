<?php
namespace App\Repository;

use App\Core\Database;
use PDO;

/** Akses tabel payment_attempts. Dipakai di dalam transaksi database yang sama dengan PaymentService (koneksi singleton). */
final class PaymentAttemptRepository
{
    public const GRACE_SECONDS = 120;   // tenggang setelah expiry sebelum reservasi/percobaan dianggap benar-benar lewat
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    public function find(int $id, bool $forUpdate = false): ?array
    {
        $st = $this->db->prepare('SELECT * FROM payment_attempts WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function findByOrderId(string $orderId, bool $forUpdate = false): ?array
    {
        $st = $this->db->prepare('SELECT * FROM payment_attempts WHERE order_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $st->execute([$orderId]);
        return $st->fetch() ?: null;
    }

    public function pendingForCashier(int $cashierId): ?array
    {
        $st = $this->db->prepare("SELECT * FROM payment_attempts WHERE cashier_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
        $st->execute([$cashierId]);
        return $st->fetch() ?: null;
    }

    public function insert(array $a): int
    {
        $this->db->prepare(
            // active_cashier_id memegang "slot" satu-pending-per-kasir (UNIQUE); dikosongkan saat status bukan pending.
            "INSERT INTO payment_attempts (transaction_id, cashier_id, active_cashier_id, provider, payment_type, order_id, gross_amount, cart_hash, status, expiry_time)
             VALUES (?, ?, ?, ?, 'qris', ?, ?, ?, 'pending', ?)"
        )->execute([$a['transaction_id'], $a['cashier_id'], $a['cashier_id'], $a['provider'], $a['order_id'], $a['gross_amount'], $a['cart_hash'], $a['expiry_time']]);
        return (int) $this->db->lastInsertId();
    }

    /** Simpan hasil charge (QR + referensi gateway). Metadata respons disimpan terbatas & tanpa rahasia. */
    public function saveCharge(int $id, array $g): void
    {
        $meta = json_encode(array_intersect_key($g, array_flip(['gateway_status', 'status_code', 'payment_type', 'acquirer', 'merchant_id', 'transaction_time', 'expiry_time', 'currency'])));
        $this->db->prepare(
            'UPDATE payment_attempts SET external_transaction_id = ?, qr_string = ?, qr_url = ?, gateway_status = ?, fraud_status = ?, expiry_time = COALESCE(?, expiry_time), response_meta = ?, last_checked_at = NOW() WHERE id = ?'
        )->execute([$g['external_id'] ?: null, $g['qr_string'], $g['qr_url'] ?? null, $g['gateway_status'], $g['fraud_status'], $g['expiry_time'] ?? null, $meta, $id]);
    }

    public function setStatus(int $id, string $status, ?string $note = null, ?string $paidAt = null): void
    {
        $this->db->prepare("UPDATE payment_attempts SET status = ?, active_cashier_id = IF(? = 'pending', cashier_id, NULL), status_note = COALESCE(?, status_note), paid_at = COALESCE(?, paid_at) WHERE id = ?")
                 ->execute([$status, $status, $note !== null ? mb_substr($note, 0, 255) : null, $paidAt, $id]);
    }

    public function touchGateway(int $id, ?string $gatewayStatus, ?string $fraud, ?string $externalId): void
    {
        $this->db->prepare('UPDATE payment_attempts SET gateway_status = ?, fraud_status = ?, external_transaction_id = COALESCE(external_transaction_id, ?), last_checked_at = NOW() WHERE id = ?')
                 ->execute([$gatewayStatus, $fraud, $externalId ?: null, $id]);
    }

    /** Percobaan pending yang sudah lewat waktu (expiry + tenggang) dan perlu diselesaikan statusnya. */
    public function pendingDue(int $limit = 20, ?int $cashierId = null): array
    {
        $sql = "SELECT * FROM payment_attempts WHERE status = 'pending' AND qr_string IS NOT NULL AND expiry_time < DATE_SUB(NOW(), INTERVAL " . self::GRACE_SECONDS . " SECOND)"
             . ($cashierId !== null ? ' AND cashier_id = ?' : '') . ' ORDER BY id LIMIT ' . (int) $limit;
        $st = $this->db->prepare($sql);
        $st->execute($cashierId !== null ? [$cashierId] : []);
        return $st->fetchAll();
    }

    /** Percobaan pending tanpa QR (proses pembuatan terputus) yang sudah lebih dari 2 menit. */
    public function orphans(): array
    {
        return $this->db->query("SELECT * FROM payment_attempts WHERE status = 'pending' AND qr_string IS NULL AND created_at < DATE_SUB(NOW(), INTERVAL 2 MINUTE) LIMIT 20")->fetchAll();
    }

    /** Pembayaran yang uangnya sudah masuk tetapi transaksi belum bisa diselesaikan otomatis. */
    public function needsReview(): array
    {
        return $this->db->query(
            "SELECT pa.*, t.total_amount, t.cashier_id AS tx_cashier_id, u.username AS cashier_name
               FROM payment_attempts pa JOIN transactions t ON t.id = pa.transaction_id JOIN users u ON u.id = pa.cashier_id
              WHERE pa.status = 'needs_review' AND pa.reconciled_at IS NULL ORDER BY pa.id"
        )->fetchAll();
    }

    public function recent(int $limit = 30): array
    {
        $st = $this->db->prepare(
            'SELECT pa.id, pa.order_id, pa.status, pa.gateway_status, pa.gross_amount, pa.created_at, pa.paid_at, pa.status_note, pa.reconciled_at, u.username AS cashier_name
               FROM payment_attempts pa JOIN users u ON u.id = pa.cashier_id ORDER BY pa.id DESC LIMIT ' . (int) $limit
        );
        $st->execute();
        return $st->fetchAll();
    }

    public function markReconciled(int $id, int $userId, string $note): void
    {
        $this->db->prepare('UPDATE payment_attempts SET reconciled_at = NOW(), reconciled_by = ?, reconcile_note = ? WHERE id = ?')
                 ->execute([$userId, mb_substr($note, 0, 255), $id]);
    }
}
