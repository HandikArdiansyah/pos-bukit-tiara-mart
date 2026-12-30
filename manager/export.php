<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Period;
use App\Service\ReportService;

$user = Auth::require('manager');
$p = Period::parseCustom($_GET);

try {
    $r = (new ReportService())->generate((string) ($_GET['tabel'] ?? ''), $p['mode'], $user['id'], $p['from'], $p['to']);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $r['name'] . '"');
    header('Content-Length: ' . strlen($r['content']));
    echo $r['content'];
} catch (\InvalidArgumentException $e) {
    flash_set($e->getMessage(), 'error');
    redirect('manager/laporan.php?' . $p['query']);
}
