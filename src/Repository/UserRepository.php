<?php
namespace App\Repository;

use App\Core\Database;
use App\Model\User;
use PDO;

final class UserRepository
{
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    /** Hash password dengan algoritma bawaan PHP (bcrypt/argon, salt otomatis). */
    public static function hash(string $password): string { return password_hash($password, PASSWORD_DEFAULT); }

    /** Hash lama berupa SHA-256 (64 karakter heksadesimal) dari versi sebelumnya. */
    public static function isLegacyHash(string $stored): bool { return (bool) preg_match('/^[a-f0-9]{64}$/i', $stored); }

    /** Cocokkan password dengan hash tersimpan; tetap menerima hash SHA-256 lama. */
    public static function verify(string $password, string $stored): bool
    {
        if (self::isLegacyHash($stored)) {
            return hash_equals(strtolower($stored), hash('sha256', $password));
        }
        return password_verify($password, $stored);
    }

    /** Ganti hash user ke format baru (dipakai saat login berhasil dengan hash lama). */
    public function upgradeHash(int $id, string $password): void
    {
        $st = $this->db->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $st->execute([self::hash($password), $id]);
    }

    public function findByUsername(string $username): ?User
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE username = ? AND is_active = 1');
        $st->execute([$username]);
        $r = $st->fetch();
        return $r ? User::fromRow($r) : null;
    }

    public function find(int $id): ?User
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ? User::fromRow($r) : null;
    }

    /** @return User[] */
    public function all(): array
    {
        $rows = $this->db->query('SELECT * FROM users WHERE is_active = 1 ORDER BY role, username')->fetchAll();
        return array_map([User::class, 'fromRow'], $rows);
    }

    /** @return array<int,array{id:int,username:string}> */
    public function kasirList(): array
    {
        return $this->db->query("SELECT id, username FROM users WHERE role = 'kasir' AND is_active = 1 ORDER BY username")->fetchAll();
    }

    public function usernameTaken(string $username, ?int $exceptId = null): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM users WHERE username = ? AND is_active = 1 AND id <> ?');
        $st->execute([$username, $exceptId ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    public function create(string $username, string $password, string $role): void
    {
        $st = $this->db->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)');
        $st->execute([$username, self::hash($password), $role]);
    }

    public function update(int $id, string $username, ?string $password, string $role): void
    {
        if ($password !== null && $password !== '') {
            $st = $this->db->prepare('UPDATE users SET username = ?, role = ?, password_hash = ? WHERE id = ?');
            $st->execute([$username, $role, self::hash($password), $id]);
        } else {
            $st = $this->db->prepare('UPDATE users SET username = ?, role = ? WHERE id = ?');
            $st->execute([$username, $role, $id]);
        }
    }

    /** Hapus = nonaktifkan (user dipakai sebagai foreign key di transaksi/stok). */
    public function deactivate(int $id): void
    {
        $this->db->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([$id]);
    }
}
