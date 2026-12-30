<?php
namespace App\Core;

/**
 * Pembatas laju permintaan (fixed window) berbasis database. Melindungi dari penyalahgunaan/spam endpoint di level aplikasi.
 * PENTING: ini BUKAN perlindungan DDoS volumetrik. Serangan banjir trafik harus dihentikan di lapisan jaringan/server
 * (firewall, reverse proxy/CDN seperti Cloudflare, konfigurasi Apache) — lihat docs/KEAMANAN.md.
 * Bila tabel tidak tersedia, permintaan diizinkan (fail-open) agar kasir tidak berhenti.
 */
final class RateLimiter
{
    /** @return bool true bila masih dalam batas */
    public static function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        try {
            $db = Database::pdo();
            $start = intdiv(time(), $windowSeconds) * $windowSeconds;
            $key = mb_substr($bucket, 0, 120);
            $db->prepare('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1')->execute([$key, $start]);
            $st = $db->prepare('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?');
            $st->execute([$key, $start]);
            if (random_int(1, 200) === 1) {
                $db->exec('DELETE FROM rate_limits WHERE window_start < ' . (time() - 7200));
            }
            return (int) $st->fetchColumn() <= $limit;
        } catch (\PDOException $e) {
            Logger::error('RateLimiter tidak tersedia', ['error' => $e->getMessage()]);
            return true;
        }
    }

    /** Hentikan dengan HTTP 429 bila melewati batas. */
    public static function enforce(string $bucket, int $limit, int $windowSeconds): void
    {
        if (self::hit($bucket, $limit, $windowSeconds)) {
            return;
        }
        http_response_code(429);
        header('Retry-After: ' . $windowSeconds);
        if (defined('APP_JSON')) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'status' => 'rate_limited', 'message' => 'Terlalu banyak permintaan. Coba beberapa saat lagi.']);
        } else {
            echo 'Terlalu banyak permintaan. Coba beberapa saat lagi.';
        }
        exit;
    }
}
