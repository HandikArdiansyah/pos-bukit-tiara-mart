<?php
define('APP_JSON', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Service\SalesService;

$user = Auth::requireApi('kasir');
\App\Core\RateLimiter::enforce('pay:' . $user['id'], 30, 60);
header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new \RuntimeException('Request tidak valid.');
    }
    csrf_verify();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];

    $sales = new SalesService();
    $priced = $sales->priceCart($_SESSION['cart'] ?? []);
    if (!$priced['items']) {
        throw new \InvalidArgumentException('Keranjang kosong.');
    }
    $cart = array_map(fn ($i) => ['product_id' => $i['product_id'], 'flash' => $i['flash'], 'price' => $i['price'], 'qty' => $i['qty']], $priced['items']);

    // Hanya TUNAI yang diselesaikan di sini. QRIS selesai lewat konfirmasi gateway (kasir/qris_*.php + webhook).
    $result = $sales->checkout($user['id'], $cart, (string) ($in['method'] ?? ''), (float) ($in['received'] ?? 0));
    unset($_SESSION['cart']);
    echo json_encode(['ok' => true] + $result);
} catch (\InvalidArgumentException | \RuntimeException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
