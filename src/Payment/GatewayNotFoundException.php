<?php
namespace App\Payment;

/** Order tidak dikenal di sisi gateway (mis. charge sebelumnya tidak pernah sampai). */
final class GatewayNotFoundException extends GatewayException
{
    public function __construct(string $message = 'Transaksi tidak ditemukan di gateway.')
    {
        parent::__construct($message, false, 404, '404');
    }
}
