<?php
// Endpoint notifikasi pembayaran Midtrans. Publik (tanpa login/sesi/CSRF); keasliannya diverifikasi lewat signature + Status API.
// Daftarkan di Midtrans Dashboard > Settings > Payment > Notification URL:  {APP_URL publik}/webhook/midtrans.php
define('APP_NO_SESSION', true);
define('APP_JSON', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Payment\MidtransWebhookHandler;

header('Content-Type: application/json');
\App\Core\RateLimiter::enforce('webhook:' . ($_SERVER['REMOTE_ADDR'] ?? '-'), 300, 60);   // batas wajar; Midtrans jarang mengirim lebih dari ini
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'reason' => 'method_not_allowed']);
    exit;
}
[$code, $body] = MidtransWebhookHandler::make()->handle((string) file_get_contents('php://input', false, null, 0, 65537), $_SERVER['REMOTE_ADDR'] ?? null);
http_response_code($code);
echo json_encode($body);
