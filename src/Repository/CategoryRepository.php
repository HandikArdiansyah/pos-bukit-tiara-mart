<?php
namespace App\Repository;

use App\Core\Database;
use PDO;

final class CategoryRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    /** @return array<int,array{id:int,code:string,name:string,description:?string}> */
    public function all(): array
    {
        return $this->db->query('SELECT id, code, name, description FROM categories WHERE is_active = 1 ORDER BY code ASC, name ASC')->fetchAll();
    }

    public function exists(int $id): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM categories WHERE id = ? AND is_active = 1');
        $st->execute([$id]);
        return (int) $st->fetchColumn() > 0;
    }

    public function codeTaken(string $code, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM categories WHERE code = ? AND is_active = 1 AND id <> ?');
        $st->execute([$code, $exceptId ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM categories WHERE name = ? AND is_active = 1 AND id <> ?');
        $st->execute([$name, $exceptId ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    public function nextCode(): string
    {
        $nums = $this->db->query(
            "SELECT CAST(SUBSTRING(code, 5) AS UNSIGNED)
               FROM categories WHERE is_active = 1 AND code REGEXP '^KAT-[0-9]+$'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $used = array_flip(array_map('intval', $nums));
        $n = 1;
        while (isset($used[$n])) {
            $n++;
        }
        return 'KAT-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    public function create(string $code, string $name, ?string $description = null): void
    {
        $this->db->prepare('INSERT INTO categories (code, name, description) VALUES (?, ?, ?)')->execute([$code, $name, $description]);
    }

    public function update(int $id, string $name, ?string $description = null): void
    {
        $this->db->prepare('UPDATE categories SET name = ?, description = ? WHERE id = ?')->execute([$name, $description, $id]);
    }

    public function inUse(int $id): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM products WHERE category_id = ? AND is_active = 1');
        $st->execute([$id]);
        return (int) $st->fetchColumn() > 0;
    }

    public function deactivate(int $id): void
    {
        $this->db->prepare('UPDATE categories SET is_active = 0 WHERE id = ?')->execute([$id]);
    }
}
