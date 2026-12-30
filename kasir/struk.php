<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Service\ReceiptService;

$user = Auth::require('kasir');

try {
    $r = (new ReceiptService())->generate((int) ($_GET['id'] ?? 0), $user['id']);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $r['name'] . '"');
    header('Content-Length: ' . strlen($r['content']));
    echo $r['content'];
} catch (\RuntimeException $e) {
    http_response_code(404);
    echo e($e->getMessage());
}
