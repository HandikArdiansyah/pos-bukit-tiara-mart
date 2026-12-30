<?php
namespace App\Repository;

use App\Core\Database;
use App\Model\Product;
use PDO;

final class ProductRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    public function listAll(): array
    {
        return $this->db->query(
            'SELECT p.id, p.code, p.name, p.category_id, c.name AS category_name, p.selling_price, p.photo_path
               FROM products p JOIN categories c ON c.id = p.category_id
              WHERE p.is_active = 1 ORDER BY p.code ASC, p.name ASC'
        )->fetchAll();
    }

    public function find(int $id): ?Product
    {
        $st = $this->db->prepare('SELECT * FROM products WHERE id = ? AND is_active = 1');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ? Product::fromRow($r) : null;
    }

    public function codeTaken(string $code, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM products WHERE code = ? AND is_active = 1 AND id <> ?');
        $st->execute([$code, $exceptId ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM products WHERE name = ? AND is_active = 1 AND id <> ?');
        $st->execute([$name, $exceptId ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    public function nextCode(): string
    {
        $nums = $this->db->query(
            "SELECT CAST(SUBSTRING(code, 5) AS UNSIGNED)
               FROM products WHERE is_active = 1 AND code REGEXP '^PRD-[0-9]+$'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $used = array_flip(array_map('intval', $nums));
        $n = 1;
        while (isset($used[$n])) {
            $n++;
        }
        return 'PRD-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    public function activeStock(int $id): int
    {
        $st = $this->db->prepare("SELECT COALESCE(SUM(remaining_qty), 0) FROM stock_batches WHERE product_id = ? AND status = 'aktif'");
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    public function create(array $d): void
    {
        $st = $this->db->prepare(
            'INSERT INTO products (code, name, category_id, selling_price, photo_path) VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([$d['code'], $d['name'], $d['category_id'], $d['selling_price'], $d['photo_path']]);
    }

    /** $photo null = foto lama dipertahankan. */
    public function update(int $id, array $d, ?string $photo): void
    {
        $sql = 'UPDATE products SET name = ?, category_id = ?, selling_price = ?';
        $args = [$d['name'], $d['category_id'], $d['selling_price']];
        if ($photo !== null) {
            $sql .= ', photo_path = ?';
            $args[] = $photo;
        }
        $args[] = $id;
        $this->db->prepare($sql . ' WHERE id = ?')->execute($args);
    }

    /** Hapus = nonaktifkan (produk dipakai di batch & riwayat transaksi). */
    public function deactivate(int $id): void
    {
        $this->db->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([$id]);
    }
}
