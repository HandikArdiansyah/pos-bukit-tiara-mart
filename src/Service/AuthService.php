<?php
namespace App\Service;

use App\Model\User;
use App\Repository\ShiftRepository;
use App\Repository\UserRepository;

final class AuthService
{
    /** @throws \RuntimeException bila login ditolak */
    public function attempt(string $username, string $password): User
    {
        $repo = new UserRepository();
        $user = $repo->findByUsername($username);
        // Tetap menghitung hash walau user tidak ada, agar waktu respons tidak membocorkan username yang valid.
        $hash = $user !== null ? $user->password_hash : '$2y$10$usesomesillystringforsaleeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
        $valid = UserRepository::verify($password, $hash);
        if ($user === null || !$valid) {
            throw new \RuntimeException('Username atau password salah.');
        }
        // Migrasi otomatis: hash SHA-256 lama (atau parameter hash usang) diganti hash baru saat login berhasil.
        if (UserRepository::isLegacyHash($user->password_hash) || password_needs_rehash($user->password_hash, PASSWORD_DEFAULT)) {
            $repo->upgradeHash($user->id, $password);
        }
        // Kasir yang tutup shift-nya sudah dikonfirmasi kepala toko tidak bisa login lagi di hari yang sama.
        if ($user->role === 'kasir' && (new ShiftRepository())->isConfirmedToday($user->id)) {
            throw new \RuntimeException('Kasir ini sudah menyelesaikan tutup shift hari ini dan tidak dapat login kembali.');
        }
        return $user;
    }
}
