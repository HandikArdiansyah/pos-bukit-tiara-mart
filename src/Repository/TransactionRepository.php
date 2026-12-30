<?php
namespace App\Repository;

use App\Core\Database;
use App\Core\Period;
use App\Model\Transaction;
use PDO;

final class TransactionRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    public function find(int $id): ?Transaction
    {
        $st = $this->db->prepare('SELECT * FROM transactions WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ? Transaction::fromRow($r) : null;
    }

    /** Ringkasan penjualan: jumlah transaksi, penjualan, laba kotor (laba dihitung dari unit_cost batch yang terjual). */
    public function summary(?string $from, ?string $to): array
    {
        $p = [];
        $w = Period::clause('transacted_at', $from, $to, $p);
        $st = $this->db->prepare(
            "SELECT COUNT(*) AS tx_count, COALESCE(SUM(sales), 0) AS sales, COALESCE(SUM(gross_profit), 0) AS profit
               FROM v_transaction_profit WHERE 1 = 1 $w"
        );
        $st->execute($p);
        return $st->fetch();
    }

    /** Deret harian omset & laba kotor untuk grafik. */
    public function daily(?string $from, ?string $to): array
    {
        $p = [];
        $w = Period::clause('transacted_at', $from, $to, $p);
        $st = $this->db->prepare(
            "SELECT DATE(transacted_at) AS d, SUM(sales) AS sales, SUM(gross_profit) AS profit
               FROM v_transaction_profit WHERE 1 = 1 $w
              GROUP BY DATE(transacted_at) ORDER BY d"
        );
        $st->execute($p);
        return $st->fetchAll();
    }

    /** Omset & laba kotor per bulan (kunci 'YYYY-MM'). */
    public function monthly(?string $from, ?string $to): array
    {
        $p = [];
        $w = Period::clause('transacted_at', $from, $to, $p);
        $st = $this->db->prepare(
            "SELECT DATE_FORMAT(transacted_at, '%Y-%m') AS k, SUM(sales) AS sales, SUM(gross_profit) AS profit
               FROM v_transaction_profit WHERE 1 = 1 $w GROUP BY DATE_FORMAT(transacted_at, '%Y-%m')"
        );
        $st->execute($p);
        return $st->fetchAll();
    }

    /** Omset & laba kotor per tahun (kunci 'YYYY'). */
    public function yearly(): array
    {
        return $this->db->query(
            "SELECT YEAR(transacted_at) AS k, SUM(sales) AS sales, SUM(gross_profit) AS profit
               FROM v_transaction_profit GROUP BY YEAR(transacted_at) ORDER BY k"
        )->fetchAll();
    }

    /** Riwayat transaksi. $cashierId diisi => hanya penjualan milik kasir tsb. */
    public function history(?string $from, ?string $to, ?int $cashierId = null): array
    {
        $p = [];
        $w = Period::clause('transacted_at', $from, $to, $p);
        if ($cashierId !== null) {
            $w .= " AND cashier_id = :cid AND transaction_type = 'penjualan'";
            $p['cid'] = $cashierId;
        }
        $st = $this->db->prepare(
            "SELECT transaction_id, receipt_no, tx_date, tx_time, cashier_id, cashier_label, method, total_amount
               FROM v_transaction_history WHERE 1 = 1 $w
              ORDER BY transacted_at DESC, transaction_id DESC"
        );
        $st->execute($p);
        return $st->fetchAll();
    }

    /** Ambil detail pembayaran, HPP, dan item produk untuk sekumpulan transaction_id. */
    public function detailsForIds(array $txIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $txIds))));
        if (!$ids) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $out = [];

        $st = $this->db->prepare(
            "SELECT t.id AS transaction_id, py.amount_received, py.change_amount,
                    COALESCE((SELECT SUM(tib.qty * tib.unit_cost)
                                FROM transaction_items ti
                                JOIN transaction_item_batches tib ON tib.item_id = ti.id
                               WHERE ti.transaction_id = t.id), 0) AS cogs
               FROM transactions t
               LEFT JOIN payments py ON py.transaction_id = t.id
              WHERE t.id IN ($ph)"
        );
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['transaction_id']] = [
                'amount_received' => (float) ($r['amount_received'] ?? 0),
                'change_amount'   => (float) ($r['change_amount'] ?? 0),
                'cogs'            => (float) ($r['cogs'] ?? 0),
                'items'           => [],
            ];
        }

        $st = $this->db->prepare(
            "SELECT ti.transaction_id, p.code AS product_code, p.name AS product_name,
                    ti.is_flash_sale, ti.qty, ti.unit_price, ti.subtotal
               FROM transaction_items ti
               JOIN products p ON p.id = ti.product_id
              WHERE ti.transaction_id IN ($ph)
              ORDER BY ti.transaction_id, ti.id"
        );
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) {
            $tid = (int) $r['transaction_id'];
            $out[$tid]['items'][] = [
                'code'          => (string) ($r['product_code'] ?? '-'),
                'name'          => (string) $r['product_name'],
                'is_flash_sale' => (int) $r['is_flash_sale'],
                'qty'           => (int) $r['qty'],
                'unit_price'    => (float) $r['unit_price'],
                'subtotal'      => (float) $r['subtotal'],
            ];
        }
        return $out;
    }

    public function methodTotals(?string $from, ?string $to): array
    {
        $p = [];
        $w = Period::clause('t.transacted_at', $from, $to, $p);
        $st = $this->db->prepare(
            "SELECT py.method, COUNT(*) AS cnt, COALESCE(SUM(t.total_amount), 0) AS total
               FROM transactions t JOIN payments py ON py.transaction_id = t.id
              WHERE t.transaction_type = 'penjualan' AND t.status = 'selesai' $w
              GROUP BY py.method ORDER BY py.method"
        );
        $st->execute($p);
        return $st->fetchAll();
    }

    /** Data semua produk aktif beserta qty terjual pada periode, diurutkan DESC (terbanyak) atau ASC (terendah). */
    public function productSales(?string $from, ?string $to, string $dir): array
    {
        $dir = $dir === 'ASC' ? 'ASC' : 'DESC';
        $p = [];
        $w = Period::clause('t.transacted_at', $from, $to, $p);
        $st = $this->db->prepare(
            "SELECT pr.name AS product_name, COALESCE(SUM(x.qty), 0) AS qty
               FROM products pr
               LEFT JOIN (
                    SELECT ti.product_id, ti.qty
                      FROM transaction_items ti
                      JOIN transactions t ON t.id = ti.transaction_id AND t.transaction_type = 'penjualan' AND t.status = 'selesai'
                     WHERE 1 = 1 $w
               ) x ON x.product_id = pr.id
              WHERE pr.is_active = 1
              GROUP BY pr.id, pr.name
              ORDER BY qty $dir, pr.name"
        );
        $st->execute($p);
        return $st->fetchAll();
    }

    /** Omset & laba kotor per jam pada satu tanggal (jam 0-23). */
    public function hourly(string $date): array
    {
        $st = $this->db->prepare(
            "SELECT HOUR(transacted_at) AS h, SUM(sales) AS sales, SUM(gross_profit) AS profit
               FROM v_transaction_profit WHERE DATE(transacted_at) = ? GROUP BY HOUR(transacted_at)"
        );
        $st->execute([$date]);
        return $st->fetchAll();
    }

    /**
     * Katalog kasir. Stok mendekati expired (<= 5 hari) dan expired TIDAK tampil di sini;
     * produk baru tampil sebagai flash sale setelah tombol flash sale ditekan.
     * Flash sale & non-flash sale = baris terpisah, flash sale di urutan atas.
     */
    public function catalog(): array
    {
        $d = \App\Model\StockBatch::NEAR_EXPIRY_DAYS;
        // qty = stok fisik batch - reservasi aktif (QRIS yang menunggu bayar). Reservasi yang lewat waktu otomatis tidak dihitung.
        $res = "LEFT JOIN (SELECT batch_id, SUM(qty) AS reserved FROM stock_reservations
                           WHERE status = 'active' AND expires_at > NOW() GROUP BY batch_id) rv ON rv.batch_id = b.id";
        $avail = 'SUM(GREATEST(b.remaining_qty - COALESCE(rv.reserved, 0), 0))';
        return $this->db->query(
            "SELECT p.id AS product_id, p.code AS product_code, p.name AS product_name, c.name AS category_name, p.photo_path,
                    1 AS is_flash_sale, b.flash_sale_price AS price, $avail AS qty
               FROM stock_batches b
               JOIN products p ON p.id = b.product_id AND p.is_active = 1
               JOIN categories c ON c.id = p.category_id
               $res
              WHERE b.status = 'aktif' AND b.is_flash_sale = 1 AND b.remaining_qty > 0 AND b.expiry_date > CURDATE()
              GROUP BY p.id, p.code, p.name, c.name, p.photo_path, b.flash_sale_price
             HAVING qty > 0
             UNION ALL
             SELECT p.id, p.code, p.name, c.name, p.photo_path, 0, p.selling_price, $avail AS qty
               FROM stock_batches b
               JOIN products p ON p.id = b.product_id AND p.is_active = 1
               JOIN categories c ON c.id = p.category_id
               $res
              WHERE b.status = 'aktif' AND b.is_flash_sale = 0 AND b.remaining_qty > 0
                AND b.expiry_date > DATE_ADD(CURDATE(), INTERVAL $d DAY)
              GROUP BY p.id, p.code, p.name, c.name, p.photo_path, p.selling_price
             HAVING qty > 0
              ORDER BY is_flash_sale DESC, product_code, product_name"
        )->fetchAll();
    }
}
