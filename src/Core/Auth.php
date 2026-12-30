<?php
namespace App\Core;

use App\Model\User;
use App\Repository\ShiftRepository;
use App\Repository\UserRepository;

/** Manajemen sesi ($_SESSION) dan pembatasan akses per role. */
final class Auth
{
    public static function login(User $u): void
    {
        session_regenerate_id(true);
        $_SESSION = [];   // jangan bawa data sesi lama (keranjang, flash) ke sesi baru
        $_SESSION['user'] = ['id' => (int) $u->id, 'username' => $u->username, 'role' => $u->role];
        $_SESSION['_start'] = $_SESSION['_last'] = time();
        $_SESSION['_ua'] = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    /**
     * Batas sesi: kedaluwarsa bila tidak aktif (SESSION_IDLE_SECONDS, bawaan 30 menit), umur maksimum 12 jam,
     * dan sesi terikat pada User-Agent pembuatnya (mempersulit pembajakan sesi). Dipanggil dari bootstrap.
     */
    public static function enforceSession(): void
    {
        if (empty($_SESSION['user'])) {
            return;
        }
        $now = time();
        $idle = (int) (Config::get('session_idle_seconds') ?: 1800);
        $max = (int) (Config::get('session_max_seconds') ?: 43200);
        $ua = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $reason = null;
        if (!hash_equals((string) ($_SESSION['_ua'] ?? ''), $ua)) {
            $reason = 'ua_mismatch';
        } elseif ($now - (int) ($_SESSION['_last'] ?? $now) > $idle) {
            $reason = 'idle';
        } elseif ($now - (int) ($_SESSION['_start'] ?? $now) > $max) {
            $reason = 'max_age';
        }
        if ($reason !== null) {
            Audit::log('session_expired', 'user', $_SESSION['user']['id'] ?? null, ['alasan' => $reason]);
            $_SESSION = [];
            session_regenerate_id(true);
            flash_set('Sesi berakhir. Silakan login kembali.', 'error');
            return;
        }
        $_SESSION['_last'] = $now;
    }


    public static function user(): ?array { return $_SESSION['user'] ?? null; }

    public static function logout(): void
    {
        $_SESSION = [];
        session_destroy();
    }

    public static function home(string $role): string
    {
        return match ($role) {
            'kepala_toko' => 'kepala/dashboard.php',
            'kasir'       => 'kasir/kasir.php',
            default       => 'manager/index.php',
        };
    }

    /**
     * Versi untuk endpoint JSON (fetch/AJAX): mengembalikan 401/403/409 berformat JSON, bukan redirect HTML.
     * Aturan akses sama persis dengan require().
     */
    public static function requireApi(string $role): array
    {
        $u = self::user();
        if ($u === null) {
            json_response(['ok' => false, 'code' => 'unauthenticated', 'message' => 'Sesi berakhir. Silakan login ulang.'], 401);
        }
        if ($u['role'] !== $role) {
            json_response(['ok' => false, 'code' => 'forbidden', 'message' => 'Akses ditolak.'], 403);
        }
        $fresh = (new UserRepository())->find((int) $u['id']);
        if ($fresh === null || $fresh->role !== $role) {
            self::logout();
            json_response(['ok' => false, 'code' => 'unauthenticated', 'message' => 'Sesi berakhir. Silakan login ulang.'], 401);
        }
        if ($role === 'kasir') {
            $closure = (new ShiftRepository())->todayClosure($u['id']);
            if ($closure && $closure->status === 'dikonfirmasi') {
                self::logout();
                json_response(['ok' => false, 'code' => 'unauthenticated', 'message' => 'Shift sudah dikonfirmasi. Silakan login ulang.'], 401);
            }
            if ($closure && $closure->status === 'menunggu') {
                json_response(['ok' => false, 'code' => 'shift_closed', 'message' => 'Shift sudah ditutup.'], 409);
            }
        }
        return $u;
    }

    /**
     * Wajib login dengan role tertentu.
     * Kasir: bila tutup shift sudah dikonfirmasi => otomatis keluar; bila masih menunggu => selalu diarahkan ke halaman menunggu.
     */
    public static function require(string $role, bool $allowWaiting = false): array
    {
        $u = self::user();
        if ($u === null || $u['role'] !== $role) {
            redirect('login.php');
        }
        $fresh = (new UserRepository())->find((int) $u['id']);
        if ($fresh === null || $fresh->role !== $role) {
            self::logout();
            redirect('login.php');
        }
        if ($role === 'kasir') {
            $closure = (new ShiftRepository())->todayClosure($u['id']);
            if ($closure && $closure->status === 'dikonfirmasi') {
                self::logout();
                redirect('login.php?msg=shift');
            }
            if ($closure && $closure->status === 'menunggu' && !$allowWaiting) {
                redirect('kasir/menunggu.php');
            }
        }
        return $u;
    }
}
