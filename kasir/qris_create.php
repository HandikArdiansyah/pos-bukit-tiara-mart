<?php
define('APP_JSON', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Schema;
use App\Payment\GatewayException;
use App\Service\PaymentService;
use App\Service\PendingPaymentException;
use App\Service\SalesService;

$user = Auth::requireApi('kasir');
\App\Core\RateLimiter::enforce('qris_create:' . $user['id'], 3, 60);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'message' => 'Request tidak valid.'], 405);
}
csrf_verify();
if (!Schema::qrisReady()) {
    json_response(['ok' => false, 'message' => 'Database belum dimigrasi. Jalankan: php database/migrate.php'], 500);
}

try {
    // Nominal & harga TIDAK diambil dari browser: keranjang di sesi dihitung ulang dari database.
    $priced = (new SalesService())->priceCart($_SESSION['cart'] ?? []);
    if (!$priced['items']) {
        throw new \InvalidArgumentException('Keranjang kosong.');
    }
    $cart = array_map(fn ($i) => ['product_id' => $i['product_id'], 'flash' => $i['flash'], 'price' => $i['price'], 'qty' => $i['qty']], $priced['items']);
    $view = (new PaymentService())->createQris($user['id'], $cart);
    $_SESSION['qris_attempt'] = $view['attempt_id'];
    json_response(['ok' => true] + $view);
} catch (PendingPaymentException $e) {
    json_response(['ok' => false, 'code' => 'pending_exists', 'attempt_id' => $e->attemptId, 'message' => $e->getMessage()], 409);
} catch (GatewayException $e) {
    json_response(['ok' => false, 'code' => 'gateway', 'message' => $e->getMessage()], 502);
} catch (\InvalidArgumentException | \RuntimeException $e) {
    json_response(['ok' => false, 'message' => $e->getMessage()], 422);
}
