<?php
define('APP_JSON', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Repository\PaymentAttemptRepository;
use App\Service\PaymentService;

$user = Auth::requireApi('kasir');
\App\Core\RateLimiter::enforce('qris_status:' . $user['id'], 120, 60);
try {
    $svc = new PaymentService();
    $id = (int) ($_GET['id'] ?? 0);
    if (isset($_GET['current'])) {   // lanjutkan pembayaran yang masih menunggu (mis. halaman dimuat ulang)
        $a = (new PaymentAttemptRepository())->pendingForCashier($user['id']);
        if (!$a) {
            json_response(['ok' => true, 'pending' => false]);
        }
        $id = (int) $a['id'];
    }
    $view = $svc->status($id, $user['id']);
    // Pembayaran sudah final di server: kosongkan keranjang sesi agar tidak terjual dua kali.
    if ($view['status'] === 'paid' && (int) ($_SESSION['qris_attempt'] ?? 0) === $view['attempt_id']) {
        unset($_SESSION['cart'], $_SESSION['qris_attempt']);
    }
    json_response(['ok' => true, 'pending' => true] + $view);
} catch (\RuntimeException $e) {
    json_response(['ok' => false, 'message' => $e->getMessage()], 404);
}
