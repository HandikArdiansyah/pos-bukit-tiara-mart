<?php
namespace App\Payment;

use App\Core\Config;
use App\Core\Env;

final class PaymentGatewayFactory
{
    public static function make(): PaymentGatewayInterface
    {
        $cfg = (array) Config::get('midtrans');
        if (Env::get('PAYMENT_GATEWAY', 'midtrans') === 'mock') {
            // Fail-closed: mock tidak boleh aktif di production atau di luar APP_ENV=testing.
            if (!empty($cfg['is_production']) || Config::get('app_env') !== 'testing') {
                throw new \RuntimeException('Gateway mock hanya boleh dipakai dengan APP_ENV=testing dan MIDTRANS_IS_PRODUCTION=false.');
            }
            return new MockGateway((string) Env::get('MOCK_GATEWAY_FILE', dirname(__DIR__, 2) . '/storage/mock_gateway.json'));
        }
        return new MidtransGateway($cfg);
    }
}
