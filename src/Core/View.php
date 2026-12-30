<?php
namespace App\Core;

/** Kerangka HTML (tanpa CSS) dan navbar sidebar per role. */
final class View
{
    /** @param array<string,int> $badges jumlah yang ditampilkan di samping label menu, mis. ['opname' => 2] */
    public static function nav(string $role, array $badges = []): array
    {
        $nav = match ($role) {
            'kepala_toko' => [
                'dashboard' => ['Dashboard', 'kepala/dashboard.php'],
                'produk'    => ['Produk', 'kepala/produk.php'],
                'stok'      => ['Stok', 'kepala/stok.php'],
                'transaksi' => ['Transaksi', 'kepala/transaksi.php'],
                'rekonsiliasi' => ['Rekonsiliasi', 'kepala/rekonsiliasi.php'],
                'karyawan'  => ['Karyawan', 'kepala/karyawan.php'],
                'audit'     => ['Audit Log', 'kepala/audit.php'],
                'password'  => ['Ganti Password', 'ganti-password.php'],
                'logout'    => ['Log out', 'logout.php'],
            ],
            'kasir' => [
                'kasir'   => ['Kasir', 'kasir/kasir.php'],
                'riwayat' => ['Riwayat', 'kasir/riwayat.php'],
                'shift'   => ['Duty/Shift', 'kasir/shift.php'],
            ],
            'manager' => [
                'dashboard' => ['Dashboard', 'manager/index.php'],
                'opname'    => ['Opname', 'manager/opname.php'],
                'laporan'   => ['Laporan', 'manager/laporan.php'],
                'logout'    => ['Log out', 'logout.php'],
            ],
            default => [],
        };
        foreach ($badges as $key => $n) {
            if (isset($nav[$key]) && (int) $n > 0) {
                $nav[$key][0] .= ' (' . (int) $n . ')';
            }
        }
        return $nav;
    }

    private static string $layout = 'app';
    private static bool $isLogin = false;

    private static function logoUrl(): ?string
    {
        $logoPath = ROOT_PATH . '/assets/logo-login.png';
        return is_file($logoPath)
            ? e(base_url('assets/logo-login.png')) . '?v=' . (@filemtime($logoPath) ?: 1)
            : null;
    }

    /**
     * Kerangka halaman.
     * $layout: 'app' (sidebar + konten), 'plain' (tanpa sidebar, lebar penuh), 'auth' (kartu di tengah).
     */
    public static function header(string $title, array $nav = [], string $active = '', string $layout = 'app'): void
    {
        self::$layout = $layout;
        self::$isLogin = ($layout === 'auth' && $title === 'Login');
        $logoUrl = self::logoUrl();
        $cssVer = @filemtime(ROOT_PATH . '/assets/style.css') ?: 1;
        $jsVer = @filemtime(ROOT_PATH . '/assets/app.js') ?: 1;
        echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>' . e($title) . ' - Bukit Tiara Mart</title>'
           . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
           . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&amp;display=swap">'
           . '<link rel="stylesheet" href="' . e(base_url('assets/style.css')) . '?v=' . $cssVer . '">'
           . '<script>window.APP=' . json_encode(['base' => base_url(), 'csrf' => csrf_token()]) . ';</script>'
           . '<script src="' . e(base_url('assets/app.js')) . '?v=' . $jsVer . '"></script></head><body>';

        if ($layout === 'auth') {
            $bgBubbles = '<div class="auth-bg" aria-hidden="true"><span class="auth-bubble b1"></span><span class="auth-bubble b2"></span><span class="auth-bubble b3"></span><span class="auth-bubble b4"></span><span class="auth-bubble b5"></span></div>';
            $cardLogo = ($logoUrl !== null)
                ? '<img src="' . $logoUrl . '" alt="Bukit Tiara Mart" class="auth-card-logo' . (self::$isLogin ? ' is-login' : '') . '">'
                : '';
            echo '<div class="auth">' . $bgBubbles . '<section class="card">' . $cardLogo . '<h1 class="page-title">' . e($title === 'Login' ? 'Bukit Tiara Mart' : $title) . '</h1>' . flash_render();
            return;
        }
        if ($layout === 'plain') {
            $head = $logoUrl !== null
                ? '<div class="plain-brand"><div class="plain-brand-mark"><img src="' . $logoUrl . '" alt="Bukit Tiara Mart"></div><div><span class="plain-brand-sub">Bukit Tiara Mart</span><h1 class="page-title">' . e($title) . '</h1></div></div>'
                : '<h1 class="page-title">' . e($title) . '</h1>';
            echo '<main class="page wide">' . $head . flash_render();
            return;
        }
        echo '<div id="layout">';
        if ($nav) {
            $brand = $logoUrl !== null
                ? '<div class="logo"><img src="' . $logoUrl . '" alt="Bukit Tiara Mart" class="brand-logo"><span class="brand-name">POS</span><span class="brand-sub">Bukit Tiara Mart</span></div>'
                : '<div class="logo">POS</div>';
            echo '<aside class="sidebar">' . $brand . '<nav><ul>';
            foreach ($nav as $key => [$label, $url]) {
                $classes = array_filter([$key === $active ? 'is-active' : '', $key === 'logout' ? 'nav-logout' : '']);
                $cls = $classes ? ' class="' . implode(' ', $classes) . '"' : '';
                echo '<li><a' . $cls . ' href="' . e(base_url($url)) . '">' . e($label) . '</a></li>';
            }
            echo '</ul></nav></aside>';
        }
        echo '<main class="page"><h1 class="page-title">' . e($title) . '</h1>' . flash_render();
    }

    public static function footer(): void
    {
        $authOverlay = '';
        if (self::$layout === 'auth' && self::$isLogin) {
            $logoUrl = self::logoUrl();
            if ($logoUrl !== null) {
                $authOverlay = '<div class="auth-watermark" aria-hidden="true">'
                    . '<img src="' . $logoUrl . '" alt="" class="auth-logo-back">'
                    . '<img src="' . $logoUrl . '" alt="" class="auth-logo-front">'
                    . '</div>';
            }
        }
        echo match (self::$layout) {
            'auth'  => '</section>' . $authOverlay . '</div></body></html>',
            'plain' => '</main></body></html>',
            default => '</main></div></body></html>',
        };
    }
}
