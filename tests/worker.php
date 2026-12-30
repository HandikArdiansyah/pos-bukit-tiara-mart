<?php
// Proses anak untuk uji konkurensi: php tests/worker.php <mode:qris|tunai> <cashierId> <productId> <qty>
require __DIR__ . '/bootstrap_test.php';

use App\Payment\MockGateway;
use App\Service\PaymentService;
use App\Service\SalesService;

[, $mode, $cashier, $pid, $qty] = $argv;
$cart = [['product_id' => (int) $pid, 'flash' => 0, 'price' => 0, 'qty' => (int) $qty]];
try {
    if ($mode === 'qris') {
        (new PaymentService(new MockGateway((string) getenv('MOCK_GATEWAY_FILE'))))->createQris((int) $cashier, $cart);
    } else {
        (new SalesService())->checkout((int) $cashier, $cart, 'tunai', 1000000);
    }
    echo "OK\n";
} catch (\Throwable $e) {
    echo (str_contains($e->getMessage(), 'tidak mencukupi') ? 'NOSTOCK' : 'ERR:' . $e->getMessage()) . "\n";
}
