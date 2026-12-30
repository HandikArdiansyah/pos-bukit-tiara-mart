<?php
// Bootstrap: autoload, sesi, dan fungsi bantu global.
define('ROOT_PATH', dirname(__DIR__));

spl_autoload_register(function (string $class): void {
    if (strpos($class, 'App\\') !== 0) {
        return;
    }
    $file = ROOT_PATH . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

\App\Core\Config::load(require ROOT_PATH . '/config/config.php');
date_default_timezone_set(\App\Core\Config::get('timezone'));

// Penanganan error: detail teknis (stack trace bisa memuat kredensial DB) hanya ke log, bukan ke browser.
$GLOBALS['APP_DEBUG'] = (bool) \App\Core\Config::get('debug');
ini_set('display_errors', $GLOBALS['APP_DEBUG'] ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', ROOT_PATH . '/storage/logs/php-error.log');
set_exception_handler(function (\Throwable $e): void {
    \App\Core\Logger::error('Exception tidak tertangani: ' . get_class($e) . ': ' . $e->getMessage(), ['file' => basename($e->getFile()), 'line' => $e->getLine()]);
    if (!headers_sent()) {
        http_response_code(500);
    }
    $wantsJson = defined('APP_JSON') || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'message' => 'Terjadi kesalahan pada server.']);
    } else {
        echo $GLOBALS['APP_DEBUG'] ? '<pre>' . htmlspecialchars((string) $e, ENT_QUOTES, 'UTF-8') . '</pre>' : 'Terjadi kesalahan pada server. Silakan coba lagi atau hubungi admin.';
    }
});

// Header keamanan dasar.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    // CSP: hanya sumber sendiri (+ Google Fonts yang dipakai tampilan). Tidak ada framing, base tag, atau form ke situs lain.
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

// Sesi: cookie HttpOnly + SameSite, mode strict. Endpoint webhook mendefinisikan APP_NO_SESSION agar tidak membuat sesi/cookie.
if (!defined('APP_NO_SESSION')) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    \App\Core\Auth::enforceSession();
    if (!empty($_SESSION['user']) && !headers_sent()) {
        header('Cache-Control: no-store, private');   // halaman setelah login tidak boleh tersimpan di cache/tombol Back setelah logout
    }
}

function e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function rupiah($n): string { return 'Rp ' . number_format((float) $n, 0, ',', '.'); }
function base_url(string $path = ''): string { return rtrim(\App\Core\Config::get('base_url'), '/') . '/' . ltrim($path, '/'); }
function redirect(string $path): void { header('Location: ' . base_url($path)); exit; }
// Di database metode = 'tunai'; pada tampilan riwayat ditulis 'cash'.
function tanggal($d): string {
    if (!$d) { return '-'; }
    $t = strtotime((string) $d);
    if ($t === false) { return (string) $d; }
    $bln = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return date('j', $t) . ' ' . $bln[(int) date('n', $t)] . ' ' . date('Y', $t);
}
function jam($t): string { return substr((string) $t, 0, 5); }
function method_label(?string $m): string { return $m === 'tunai' ? 'cash' : ($m ?? '-'); }

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function csrf_verify(): void {
    $t = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals(csrf_token(), (string) $t)) {
        http_response_code(419);
        exit('Token keamanan tidak valid.');
    }
}

function flash_set(string $msg, string $type = 'info'): void { $_SESSION['flash'] = [$type, $msg]; }
function flash_render(): string {
    if (empty($_SESSION['flash'])) {
        return '';
    }
    [$type, $msg] = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return '<div class="alert' . ($type === 'error' ? ' alert-error' : '') . '" role="alert">' . e($msg) . '</div>';
}

/** Respons JSON lalu berhenti. */
function json_response(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}
function app_url(string $path = ''): string { return rtrim((string) \App\Core\Config::get('app_url'), '/') . '/' . ltrim($path, '/'); }
