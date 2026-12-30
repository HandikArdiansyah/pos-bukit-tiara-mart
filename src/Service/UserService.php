<?php
namespace App\Service;

use App\Core\Audit;
use App\Core\Database;
use App\Core\PasswordPolicy;
use App\Repository\UserRepository;

final class UserService
{
    private const ROLES = ['kepala_toko', 'kasir', 'manager'];

    public function save(array $in, ?int $id = null): void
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
        $id === null ? $repo->create($username, $password, $role) : $repo->update($id, $username, $password !== '' ? $password : null, $role);
        $uid = $id ?? (int) Database::pdo()->lastInsertId();
        if ($password !== '') {
            Database::pdo()->prepare('UPDATE users SET password_changed_at = NOW() WHERE id = ?')->execute([$uid]);
        }
        Audit::log($id === null ? 'user_create' : 'user_update', 'user', $uid, ['username' => $username, 'role' => $role, 'password_diatur' => $password !== '']);
    }
}
