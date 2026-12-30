<?php
/** Opsional: rapikan QRIS yang lewat waktu & lepas reservasi. Jadwalkan tiap 5 menit (cron / Windows Task Scheduler). */
if (PHP_SAPI !== 'cli') { exit; }
define('APP_NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';
(new App\Service\PaymentService())->sweep();
echo "OK\n";
