<?php
define('APP_JSON', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Service\PaymentService;

$user = Auth::requireApi('kasir');
\App\Core\RateLimiter::enforce('qris_cancel:' . $user['id'], 20, 60);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'message' => 'Request tidak valid.'], 405);
}
csrf_verify();
$in = json_decode(file_get_contents('php://input'), true) ?: [];
try {
    json_response(['ok' => true] + (new PaymentService())->cancel((int) ($in['id'] ?? 0), $user['id']));
} catch (\RuntimeException $e) {
    json_response(['ok' => false, 'message' => $e->getMessage()], 404);
}
