<?php
namespace App\Core;

/**
 * Log aplikasi ke storage/logs/app.log (folder storage tidak bisa diakses lewat web).
 * Semua konteks disanitasi: kunci rahasia dan header Authorization tidak pernah ikut tertulis.
 */
final class Logger
{
    private const SECRET_KEYS = ['server_key', 'client_key', 'signature_key', 'signature_secret_key', 'authorization', 'password', 'pass', 'secret', 'token'];

    public static function info(string $msg, array $ctx = []): void { self::write('INFO', $msg, $ctx); }
    public static function warning(string $msg, array $ctx = []): void { self::write('WARN', $msg, $ctx); }
    public static function error(string $msg, array $ctx = []): void { self::write('ERROR', $msg, $ctx); }

    private static function write(string $level, string $msg, array $ctx): void
    {
        $dir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $level . ' ' . self::scrub($msg)
              . ($ctx ? ' ' . json_encode(self::sanitize($ctx), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . PHP_EOL;
        @file_put_contents($dir . '/app.log', $line, FILE_APPEND | LOCK_EX);
    }

    /** Hapus nilai rahasia dari konteks (rekursif). */
    public static function sanitize(array $ctx): array
    {
        $out = [];
        foreach ($ctx as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::SECRET_KEYS, true)) {
                $out[$k] = '[disembunyikan]';
            } elseif (is_array($v)) {
                $out[$k] = self::sanitize($v);
            } elseif (is_string($v)) {
                $out[$k] = self::scrub($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** Samarkan pola Server Key Midtrans dan header Basic auth yang tidak sengaja masuk ke teks. */
    public static function scrub(string $s): string
    {
        $s = (string) preg_replace('/(SB-)?Mid-(server|client)-[A-Za-z0-9_\-]+/', '[kunci-disembunyikan]', $s);
        $s = (string) preg_replace('/Basic\s+[A-Za-z0-9+\/=]{8,}/i', 'Basic [disembunyikan]', $s);
        return mb_substr($s, 0, 2000);
    }
}
