<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Period;
use App\Service\ChartService;

Auth::require('kepala_toko');
$key = Period::valid($_GET['range'] ?? '', ['hari_ini', '7_hari', '30_hari'], 'hari_ini');
[$from, $to] = Period::range($key);

header('Content-Type: application/json');
echo json_encode((new ChartService())->build($from, $to));
