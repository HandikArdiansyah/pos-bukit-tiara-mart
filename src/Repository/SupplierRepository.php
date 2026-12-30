<?php
namespace App\Repository;

use App\Core\Database;
use PDO;

final class SupplierRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    public function all(): array
    {
        return $this->db->query(
            'SELECT id, code, name, phone, email, address FROM suppliers WHERE is_active = 1 ORDER BY code ASC, name ASC'
        )->fetchAll();
    }

    public function exists(int $id): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM suppliers WHERE id = ? AND is_active = 1');
        $st->execute([$id]);
        return (int) $st->fetchColumn() > 0;
    }

    public function codeTaken(string $code, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM suppliers WHERE code = ? AND is_active = 1 AND id <> ?');
        $st->execute([$code, $exceptId ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM suppliers WHERE name = ? AND is_active = 1 AND id <> ?');
        $st->execute([$name, $exceptId ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    public function nextCode(): string
    {
        $nums = $this->db->query(
            "SELECT CAST(SUBSTRING(code, 5) AS UNSIGNED)
               FROM suppliers WHERE is_active = 1 AND code REGEXP '^SUP-[0-9]+$'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $used = array_flip(array_map('intval', $nums));
        $n = 1;
        while (isset($used[$n])) {
            $n++;
        }
        return 'SUP-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    public function create(array $d): void
    {
        $st = $this->db->prepare('INSERT INTO suppliers (code, name, phone, email, address) VALUES (?, ?, ?, ?, ?)');
        $st->execute([$d['code'], $d['name'], $d['phone'], $d['email'], $d['address']]);
    }

    public function update(int $id, array $d): void
    {
        $st = $this->db->prepare('UPDATE suppliers SET name = ?, phone = ?, email = ?, address = ? WHERE id = ?');
        $st->execute([$d['name'], $d['phone'], $d['email'], $d['address'], $id]);
    }

    /** Hapus = nonaktifkan (supplier dipakai di riwayat batch stok). */
    public function deactivate(int $id): void
    {
        $this->db->prepare('UPDATE suppliers SET is_active = 0 WHERE id = ?')->execute([$id]);
    }
}
