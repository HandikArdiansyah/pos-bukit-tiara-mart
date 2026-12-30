<?php
// Bootstrap pengujian: HANYA untuk database berakhiran _test dan APP_ENV=testing. Gateway = MockGateway (bukan Midtrans).
define('APP_NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Config;

if (Config::get('app_env') !== 'testing' || !str_ends_with((string) Config::get('db')['name'], '_test')) {
    fwrite(STDERR, "Ditolak: set APP_ENV=testing dan DB_NAME=<nama>_test. Pengujian tidak boleh menyentuh database asli.\n");
    exit(2);
}
