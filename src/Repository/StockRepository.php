<?php
namespace App\Repository;

use App\Core\Database;
use App\Core\Period;
use PDO;

/** Query baca untuk stok, batch, expired, opname (menggunakan view dari skema). */
final class StockRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    /** Tabel stok: diurutkan dari stok paling sedikit; stok = akumulasi batch aktif. */
    public function productStock(): array
    {
        return $this->db->query('SELECT product_id, product_name, category_name, stock FROM v_product_stock ORDER BY stock ASC, product_name ASC')->fetchAll();
    }

    public function lowStock(): array
    {
        return $this->db->query('SELECT product_id, product_name, stock FROM v_stock_low ORDER BY stock ASC, product_name ASC')->fetchAll();
    }

    /**
     * Stok mendekati expired (5 hari). Batch yang sudah di-flash-sale tidak lagi tampil di sini
     * (pindah ke katalog kasir sebagai flash sale).
     */
    public function nearExpiry(): array
    {
        $d = \App\Model\StockBatch::NEAR_EXPIRY_DAYS;
        return $this->db->query(
            "SELECT b.id AS batch_id, p.name AS product_name, b.batch_no, b.remaining_qty AS stock, b.expiry_date
               FROM stock_batches b JOIN products p ON p.id = b.product_id AND p.is_active = 1
              WHERE b.status = 'aktif' AND b.is_flash_sale = 0 AND b.remaining_qty > 0
                AND b.expiry_date > CURDATE() AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL $d DAY)
              ORDER BY b.expiry_date, b.batch_no, p.name"
        )->fetchAll();
    }

    public function expired(): array
    {
        return $this->db->query(
            "SELECT b.id AS batch_id, p.name AS product_name, b.batch_no, b.remaining_qty AS stock, b.expiry_date
               FROM stock_batches b JOIN products p ON p.id = b.product_id AND p.is_active = 1
              WHERE b.status = 'aktif' AND b.remaining_qty > 0 AND b.expiry_date <= CURDATE()
              ORDER BY b.expiry_date, b.batch_no, p.name"
        )->fetchAll();
    }

    /** Riwayat pembelian stok (setiap batch pembelian = 1 baris). */
    public function purchaseHistory(?string $from = null, ?string $to = null): array
    {
        $p = [];
        $w = Period::clause('b.purchase_date', $from, $to, $p, 'pd');
        $st = $this->db->prepare(
            "SELECT b.purchase_date, p.code AS product_code, p.name AS product_name, c.name AS category_name,
                    s.code AS supplier_code, s.name AS supplier_name, s.phone AS supplier_phone,
                    s.email AS supplier_email, s.address AS supplier_address,
                    b.batch_no, b.purchase_price_per_carton, b.qty, b.qty_per_carton, b.initial_qty,
                    b.remaining_qty, b.unit_cost, b.expiry_date, b.total_price, b.status AS batch_status,
                    b.is_flash_sale, b.flash_sale_price, u.username AS created_by_name
               FROM stock_batches b
               JOIN products p ON p.id = b.product_id
               JOIN categories c ON c.id = p.category_id
               LEFT JOIN suppliers s ON s.id = b.supplier_id
               LEFT JOIN users u ON u.id = b.created_by
              WHERE b.source = 'pembelian' $w
              ORDER BY b.purchase_date DESC, b.id DESC"
        );
        $st->execute($p);
        return $st->fetchAll();
    }

    /** Batch yang dibuang (stok expired) pada periode. */
    public function discards(?string $from = null, ?string $to = null): array
    {
        $p = [];
        $w = Period::clause('d.discarded_at', $from, $to, $p, 'dd');
        $st = $this->db->prepare(
            "SELECT p.name AS product_name, d.discarded_qty, b.expiry_date, d.loss_value, d.discarded_at
               FROM batch_discards d
               JOIN stock_batches b ON b.id = d.batch_id
               JOIN products p ON p.id = b.product_id
              WHERE 1 = 1 $w
              ORDER BY d.discarded_at DESC, d.id DESC"
        );
        $st->execute($p);
        return $st->fetchAll();
    }

    public function assetValue(): float
    {
        return (float) $this->db->query('SELECT asset_value FROM v_active_asset_value')->fetchColumn();
    }

    /** Stok per produk + nilai asset stok aktif (untuk ekspor PDF). */
    public function stockWithAsset(): array
    {
        return $this->db->query(
            "SELECT s.product_name, s.category_name, s.stock, COALESCE(SUM(b.remaining_qty * b.unit_cost), 0) AS asset_value
               FROM v_product_stock s
               LEFT JOIN stock_batches b ON b.product_id = s.product_id AND b.status = 'aktif'
              GROUP BY s.product_id, s.product_name, s.category_name, s.stock
              ORDER BY s.stock ASC, s.product_name ASC"
        )->fetchAll();
    }

    public function opnameMinusPending(): array
    {
        return $this->db->query('SELECT opname_id, product_name, diff_qty, unit_price, loss_value FROM v_opname_minus_pending ORDER BY opname_id')->fetchAll();
    }

    public function opnameAwaitingManager(): array
    {
        return $this->db->query('SELECT opname_id, product_name, qty, loss_value FROM v_opname_awaiting_manager ORDER BY opname_id')->fetchAll();
    }

    /** Barang minus yang belum dikonfirmasi manager (status: belum diganti / menunggu konfirmasi). */
    public function opnameUnconfirmed(): array
    {
        return $this->db->query(
            "SELECT o.id AS opname_id, p.name AS product_name, o.diff_qty, o.unit_price, o.loss_value, o.compensation_status
               FROM stock_opnames o JOIN products p ON p.id = o.product_id
              WHERE o.diff_qty < 0 AND o.manager_confirmation = 'belum' ORDER BY o.id"
        )->fetchAll();
    }

    /** Daftar batch aktif bersisa stok & belum expired per produk untuk opsi penyesuaian opname plus. */
    public function activeBatchesByProduct(): array
    {
        $rows = $this->db->query(
            "SELECT id, product_id, batch_no, remaining_qty, unit_cost, expiry_date
               FROM stock_batches
              WHERE status = 'aktif' AND remaining_qty > 0 AND expiry_date > CURDATE()
              ORDER BY product_id, expiry_date, batch_no"
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['product_id']][] = $r;
        }
        return $out;
    }

    /** Modal/pcs dari batch terbaru per produk (dipakai untuk default input batch baru saat opname plus). */
    public function latestUnitCostByProduct(): array
    {
        $rows = $this->db->query(
            "SELECT b.product_id, b.unit_cost
               FROM stock_batches b
               JOIN (SELECT product_id, MAX(id) AS max_id FROM stock_batches GROUP BY product_id) m
                 ON m.max_id = b.id"
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['product_id']] = (float) $r['unit_cost'];
        }
        return $out;
    }

    /** Tanggal expired terdekat per produk dari batch aktif yang masih memiliki stok. */
    public function nearestExpiryByProduct(): array
    {
        $rows = $this->db->query(
            "SELECT product_id, MIN(expiry_date) AS nearest_expiry
               FROM stock_batches
              WHERE status = 'aktif' AND remaining_qty > 0
              GROUP BY product_id"
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['product_id']] = $r['nearest_expiry'];
        }
        return $out;
    }

    /** Detail batch aktif bersisa stok per produk beserta supplier dan sisa hari untuk modal detail stok. */
    public function stockBatchesDetailByProduct(): array
    {
        $rows = $this->db->query(
            "SELECT b.product_id, b.batch_no, b.purchase_date, b.expiry_date,
                    b.remaining_qty, b.unit_cost, b.is_flash_sale,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left,
                    COALESCE(s.name, '-') AS supplier_name
               FROM stock_batches b
               LEFT JOIN suppliers s ON s.id = b.supplier_id
              WHERE b.status = 'aktif' AND b.remaining_qty > 0
              ORDER BY b.product_id, b.expiry_date ASC, b.batch_no ASC"
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['product_id']][] = $r;
        }
        return $out;
    }

    /** Riwayat lengkap aktivitas stok opname (minus, cocok, maupun plus). */
    public function opnameHistory(?string $from = null, ?string $to = null): array
    {
        $p = [];
        $w = Period::clause('o.created_at', $from, $to, $p, 'op');
        $st = $this->db->prepare(
            "SELECT o.id AS opname_id, o.session_no, o.period_label, DATE(o.created_at) AS opname_date,
                    TIME(o.created_at) AS opname_time, o.created_at, p.name AS product_name,
                    o.old_qty, o.new_qty, o.diff_qty, o.unit_price, o.loss_value, o.notes,
                    o.compensation_status, o.manager_confirmation, u.username AS created_by_name
               FROM stock_opnames o
               JOIN products p ON p.id = o.product_id
               LEFT JOIN users u ON u.id = o.created_by
              WHERE 1 = 1 $w
              ORDER BY o.created_at DESC, o.id DESC"
        );
        $st->execute($p);
        return $st->fetchAll();
    }
}
