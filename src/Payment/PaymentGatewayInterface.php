<?php
namespace App\Payment;

/**
 * Kontrak payment gateway. Semua metode mengembalikan struktur ter-normalisasi:
 *  order_id, external_id, status_code, gateway_status (pending|settlement|expire|cancel|deny|failure|...),
 *  fraud_status, gross_amount (string), payment_type, currency, merchant_id,
 *  transaction_time, settlement_time, expiry_time (Y-m-d H:i:s zona aplikasi), acquirer.
 * createQris() menambahkan: qr_string, qr_url.
 */
interface PaymentGatewayInterface
{
    public function name(): string;

    /** @throws GatewayException */
    public function createQris(string $orderId, int $grossAmount, int $expiryMinutes): array;

    /** Status resmi dari gateway (server-to-server). @throws GatewayException|GatewayNotFoundException */
    public function getStatus(string $orderId): array;

    /** Batalkan transaksi pending. @throws GatewayException */
    public function cancel(string $orderId): array;
}
