<?php
namespace App\Repository;

use App\Core\Database;
use PDO;

/** Akses tabel payments (satu baris per transaksi yang sudah dibayar). */
final class PaymentRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    public function findByTransaction(int $txId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM payments WHERE transaction_id = ?');
        $st->execute([$txId]);
        return $st->fetch() ?: null;
    }

    /** Catat pembayaran lunas. UNIQUE(transaction_id) mencegah pembayaran ganda untuk transaksi yang sama. */
    public function insertPaid(int $txId, string $method, ?string $provider, ?string $externalId, float $total, float $received, float $change, ?string $paidAt = null): int
    {
        $this->db->prepare(
            "INSERT INTO payments (transaction_id, method, provider, payment_status, external_transaction_id, total_amount, amount_received, change_amount, paid_at)
             VALUES (?, ?, ?, 'paid', ?, ?, ?, ?, COALESCE(?, NOW()))"
        )->execute([$txId, $method, $provider, $externalId, $total, $received, $change, $paidAt]);
        return (int) $this->db->lastInsertId();
    }
}
