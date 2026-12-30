<?php
namespace App\Core;

/**
 * Pembatasan percobaan login (anti brute-force / credential stuffing).
 * - 5 kegagalan untuk kombinasi (username + IP) dalam 15 menit => terkunci sementara.
 * - 20 kegagalan dari satu IP dalam 15 menit => IP tersebut terkunci.
 * Kombinasi username+IP dipilih agar penyerang tidak bisa mengunci akun pemilik asli dari IP lain.
 * Bila tabel belum ada (migration belum dijalankan), pembatasan dilewati dan dicatat di log.
 */
final class LoginGuard
{
    public const MAX_PER_USER_IP = 5;
    public const MAX_PER_IP = 20;
    public const WINDOW = 900;

    /** @throws \RuntimeException bila terkunci */
    public static function assertAllowed(string $username, string $ip): void
    {
        try {
            $db = Database::pdo();
            $u = self::norm($username);
            $st = $db->prepare('SELECT COUNT(*), MIN(created_at) FROM login_attempts WHERE username = ? AND ip = ? AND success = 0 AND created_at > DATE_SUB(NOW(), INTERVAL ' . self::WINDOW . ' SECOND)');
            $st->execute([$u, $ip]);
            [$n, $oldest] = $st->fetch(\PDO::FETCH_NUM);
            if ((int) $n >= self::MAX_PER_USER_IP) {
                throw new \RuntimeException(self::msg($oldest));
            }
            $st = $db->prepare('SELECT COUNT(*), MIN(created_at) FROM login_attempts WHERE ip = ? AND success = 0 AND created_at > DATE_SUB(NOW(), INTERVAL ' . self::WINDOW . ' SECOND)');
            $st->execute([$ip]);
            [$n, $oldest] = $st->fetch(\PDO::FETCH_NUM);
            if ((int) $n >= self::MAX_PER_IP) {
                throw new \RuntimeException(self::msg($oldest));
            }
        } catch (\PDOException $e) {
            Logger::error('LoginGuard tidak dapat memeriksa (migration belum dijalankan?)', ['error' => $e->getMessage()]);
        }
    }

    public static function record(string $username, string $ip, bool $success): void
    {
        try {
            $db = Database::pdo();
            $u = self::norm($username);
            $db->prepare('INSERT INTO login_attempts (username, ip, success) VALUES (?, ?, ?)')->execute([$u, $ip, $success ? 1 : 0]);
            if ($success) {
                $db->prepare('DELETE FROM login_attempts WHERE username = ? AND ip = ? AND success = 0')->execute([$u, $ip]);
            }
            if (random_int(1, 50) === 1) {   // bersihkan data lama
                $db->exec('DELETE FROM login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)');
            }
        } catch (\PDOException $e) {
            Logger::error('LoginGuard gagal mencatat', ['error' => $e->getMessage()]);
        }
    }

    private static function norm(string $u): string { return mb_substr(mb_strtolower(trim($u)), 0, 100); }

    private static function msg(?string $oldest): string
    {
        $wait = max(60, self::WINDOW - (time() - (int) strtotime((string) $oldest)));
        return 'Terlalu banyak percobaan login yang gagal. Coba lagi dalam ' . (int) ceil($wait / 60) . ' menit.';
    }
}
