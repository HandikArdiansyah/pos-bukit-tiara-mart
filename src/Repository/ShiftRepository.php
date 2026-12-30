<?php
namespace App\Repository;

use App\Core\Database;
use App\Model\ShiftClosure;
use PDO;

final class ShiftRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    /** True bila kasir sudah tutup shift hari ini DAN sudah dikonfirmasi kepala toko. */
    public function isConfirmedToday(int $cashierId): bool
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM shift_closures WHERE cashier_id = ? AND shift_date = CURDATE() AND status = 'dikonfirmasi'");
        $st->execute([$cashierId]);
        return (int) $st->fetchColumn() > 0;
    }

    public function todayClosure(int $cashierId): ?ShiftClosure
    {
        $st = $this->db->prepare('SELECT * FROM shift_closures WHERE cashier_id = ? AND shift_date = CURDATE()');
        $st->execute([$cashierId]);
        $r = $st->fetch();
        return $r ? ShiftClosure::fromRow($r) : null;
    }

    /** Rekap shift kasir hari ini: penjualan tunai, qris, jumlah transaksi, total. */
    public function recapToday(int $cashierId): array
    {
        $st = $this->db->prepare(
            "SELECT COALESCE(SUM(CASE WHEN py.method = 'tunai' THEN t.total_amount END), 0) AS cash_sales,
                    COALESCE(SUM(CASE WHEN py.method = 'qris'  THEN t.total_amount END), 0) AS qris_sales,
                    COUNT(*) AS transaction_count,
                    COALESCE(SUM(t.total_amount), 0) AS total_sales
               FROM transactions t JOIN payments py ON py.transaction_id = t.id
              WHERE t.cashier_id = ? AND t.transaction_type = 'penjualan' AND t.status = 'selesai'
                AND DATE(t.transacted_at) = CURDATE()"
        );
        $st->execute([$cashierId]);
        return $st->fetch();
    }

    /** Tutup shift yang menunggu konfirmasi kepala toko. */
    public function pending(): array
    {
        return $this->db->query(
            "SELECT s.id, u.username, s.cash_deposited, s.shift_date
               FROM shift_closures s JOIN users u ON u.id = s.cashier_id
              WHERE s.status = 'menunggu' ORDER BY s.closed_at"
        )->fetchAll();
    }
}
