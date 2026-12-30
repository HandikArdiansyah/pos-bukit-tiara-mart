<?php
namespace App\Repository;

use App\Core\Database;
use PDO;

/** Reservasi stok (penahan) untuk transaksi QRIS yang menunggu pembayaran. Stok fisik (remaining_qty) tidak berubah sampai bayar. */
final class StockReservationRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    public function insert(int $txId, int $itemId, int $batchId, int $qty, string $expiresAt): void
    {
        $this->db->prepare("INSERT INTO stock_reservations (transaction_id, item_id, batch_id, qty, status, expires_at) VALUES (?, ?, ?, ?, 'active', ?)")
                 ->execute([$txId, $itemId, $batchId, $qty, $expiresAt]);
    }

    public function releaseForTx(int $txId, string $reason): int
    {
        $st = $this->db->prepare("UPDATE stock_reservations SET status = 'released', released_reason = ? WHERE transaction_id = ? AND status = 'active'");
        $st->execute([$reason, $txId]);
        return $st->rowCount();
    }

    public function convertForTx(int $txId): int
    {
        $st = $this->db->prepare("UPDATE stock_reservations SET status = 'converted' WHERE transaction_id = ? AND status = 'active'");
        $st->execute([$txId]);
        return $st->rowCount();
    }

    public function setExpiryForTx(int $txId, string $expiresAt): void
    {
        $this->db->prepare("UPDATE stock_reservations SET expires_at = ? WHERE transaction_id = ? AND status = 'active'")->execute([$expiresAt, $txId]);
    }

    /** Lepas reservasi aktif milik percobaan yang sudah tidak pending (jaring pengaman bila ada proses terputus). */
    public function releaseOrphans(): int
    {
        $st = $this->db->prepare(
            "UPDATE stock_reservations r JOIN payment_attempts pa ON pa.transaction_id = r.transaction_id
                SET r.status = 'released', r.released_reason = 'attempt_not_pending'
              WHERE r.status = 'active' AND pa.status <> 'pending'"
        );
        $st->execute();
        return $st->rowCount();
    }
}
