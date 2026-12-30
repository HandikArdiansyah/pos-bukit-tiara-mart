<?php
namespace App\Core;

/**
 * Audit log: siapa melakukan apa dan kapan. Tidak pernah menyimpan password/kunci (disanitasi) dan tidak boleh
 * menggagalkan proses bisnis bila gagal menulis (hanya dicatat di app.log).
 */
final class Audit
{
    public static function log(string $action, ?string $entity = null, $entityId = null, array $detail = [], ?array $actor = null): void
    {
        try {
            $u = $actor ?? Auth::user();
            Database::pdo()->prepare('INSERT INTO audit_logs (user_id, username, action, entity, entity_id, detail, ip) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $u['id'] ?? null,
                    isset($u['username']) ? mb_substr((string) $u['username'], 0, 100) : null,
                    mb_substr($action, 0, 60),
                    $entity !== null ? mb_substr($entity, 0, 40) : null,
                    $entityId !== null ? mb_substr((string) $entityId, 0, 60) : null,
                    $detail ? mb_substr((string) json_encode(Logger::sanitize($detail), JSON_UNESCAPED_UNICODE), 0, 4000) : null,
                    self::ip(),
                ]);
        } catch (\Throwable $e) {
            Logger::error('Gagal menulis audit log', ['aksi' => $action, 'error' => $e->getMessage()]);
        }
    }

    /** Alamat klien. Sengaja TIDAK memakai X-Forwarded-For karena mudah dipalsukan bila tidak ada reverse proxy tepercaya. */
    public static function ip(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        return is_string($ip) ? mb_substr($ip, 0, 45) : null;
    }

    /** Ambil hanya kunci tertentu dari input (untuk detail audit). */
    public static function pick(array $src, array $keys): array
    {
        return array_intersect_key($src, array_flip($keys));
    }
}
