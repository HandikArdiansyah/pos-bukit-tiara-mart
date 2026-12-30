<?php
namespace App\Service;

use App\Core\Audit;
use App\Core\Database;
use App\Core\PasswordPolicy;
use App\Repository\UserRepository;

final class UserService
{
    private const ROLES = ['kepala_toko', 'kasir', 'manager'];

    public function save(array $in, ?int $id = null, ?int $actorId = null): void
    {
        $repo = new UserRepository();
        $username = trim($in['username'] ?? '');
        $password = (string) ($in['password'] ?? '');
        $role = $in['role'] ?? '';
        if ($username === '' || !in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('Username dan peran wajib diisi.');
        }
        if ($id === null && $password === '') {
            throw new \InvalidArgumentException('Password wajib diisi.');
        }
        if ($repo->usernameTaken($username, $id)) {
            throw new \InvalidArgumentException('Username sudah dipakai.');
        }
        if ($password !== '' && ($err = PasswordPolicy::validate($password, $username)) !== null) {
            throw new \InvalidArgumentException($err);
        }
        if (mb_strlen($username) > 50 || !preg_match('/^[A-Za-z0-9_.-]+$/', $username)) {
            throw new \InvalidArgumentException('Username hanya boleh huruf, angka, titik, garis bawah, atau strip (maks. 50 karakter).');
        }
        if ($id !== null && $id === $actorId && $role !== 'kepala_toko') {
            throw new \InvalidArgumentException('Anda tidak dapat mengubah peran akun sendiri.');
        }
        if ($id === null) {
            $repo->create($username, $password, $role);
        } else {
            $this->asHead($actorId, fn () => $repo->update($id, $username, $password !== '' ? $password : null, $role));
        }
        $uid = $id ?? (int) Database::pdo()->lastInsertId();
        if ($password !== '') {
            Database::pdo()->prepare('UPDATE users SET password_changed_at = NOW() WHERE id = ?')->execute([$uid]);
        }
        Audit::log($id === null ? 'user_create' : 'user_update', 'user', $uid, ['username' => $username, 'role' => $role, 'password_diatur' => $password !== '']);
    }

    /** Nonaktifkan user. Akun sendiri tidak bisa dihapus, sehingga selalu tersisa minimal satu kepala toko. */
    public function deactivate(int $id, int $actorId): void
    {
        if ($id === $actorId) {
            throw new \InvalidArgumentException('Anda tidak dapat menghapus akun sendiri.');
        }
        $this->asHead($actorId, fn () => (new UserRepository())->deactivate($id));
        Audit::log('user_deactivate', 'user', $id);
    }

    /**
     * Jalankan perubahan user sambil mengunci baris kepala toko aktif, lalu pastikan pelaku masih kepala toko aktif.
     * Mencegah dua kepala toko saling menghapus/menurunkan peran pada saat bersamaan.
     * $actorId null = pemanggil internal (mis. skrip uji) tanpa pelaku.
     */
    private function asHead(?int $actorId, callable $change): void
    {
        $db = Database::pdo();
        $db->beginTransaction();
        try {
            $heads = $db->query("SELECT id FROM users WHERE role = 'kepala_toko' AND is_active = 1 FOR UPDATE")->fetchAll(\PDO::FETCH_COLUMN);
            if ($actorId !== null && !in_array($actorId, array_map('intval', $heads), true)) {
                throw new \InvalidArgumentException('Akun Anda sudah tidak berhak mengelola user.');
            }
            $change();
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
