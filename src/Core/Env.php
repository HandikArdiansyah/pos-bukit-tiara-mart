<?php
namespace App\Core;

/**
 * Pembaca konfigurasi dari environment variable atau file .env (opsional).
 * Nilai rahasia (Server Key, dll.) hanya dibaca di sisi server dan tidak pernah dicetak atau di-log.
 * Prioritas: environment variable server > file .env > nilai default.
 */
final class Env
{
    private static ?array $file = null;

    public static function get(string $key, ?string $default = null): ?string
    {
        $v = getenv($key);
        if (is_string($v) && $v !== '') {
            return $v;
        }
        if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];   // mis. Apache SetEnv (header HTTP selalu berawalan HTTP_, tidak bisa dipalsukan klien)
        }
        $f = self::file();
        return (isset($f[$key]) && $f[$key] !== '') ? $f[$key] : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        if ($v === null) {
            return $default;
        }
        return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default): int
    {
        $v = self::get($key);
        return ($v !== null && preg_match('/^-?\d+$/', trim($v))) ? (int) $v : $default;
    }

    private static function file(): array
    {
        if (self::$file !== null) {
            return self::$file;
        }
        self::$file = [];
        $path = dirname(__DIR__, 2) . '/.env';
        if (!is_file($path) || !is_readable($path)) {
            return self::$file;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v);
            if ($v !== '' && ($v[0] === '"' || $v[0] === "'")) {
                $q = $v[0];
                $end = strrpos($v, $q);
                $v = $end > 0 ? substr($v, 1, $end - 1) : substr($v, 1);
            } else {
                $v = trim((string) preg_replace('/\s+#.*$/', '', $v));
            }
            if (preg_match('/^[A-Z_][A-Z0-9_]*$/', $k)) {
                self::$file[$k] = $v;
            }
        }
        return self::$file;
    }
}
