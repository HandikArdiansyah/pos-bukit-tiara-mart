<?php
require __DIR__ . '/src/bootstrap.php';

// Kasir tidak bisa log out manual: keluar hanya terjadi otomatis setelah tutup shift dikonfirmasi kepala toko.
$u = \App\Core\Auth::user();
if ($u && $u['role'] === 'kasir') {
    flash_set('Kasir keluar dari sistem melalui tutup shift yang dikonfirmasi kepala toko.', 'error');
    redirect('kasir/shift.php');
}

\App\Core\Audit::log('logout', 'user', $u['id'] ?? null);
\App\Core\Auth::logout();
redirect('login.php');
