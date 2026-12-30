<?php
namespace App\Payment;

use App\Core\Logger;

/**
 * Midtrans Core API (cURL, tanpa SDK). Server Key hanya dipakai di sini (header Authorization server-to-server)
 * dan tidak pernah dikirim ke browser maupun ditulis ke log.
 *  - Charge : POST {base}/v2/charge
 *  - Status : GET  {base}/v2/{order_id}/status
 *  - Cancel : POST {base}/v2/{order_id}/cancel
 */
final class MidtransGateway implements PaymentGatewayInterface
{
    private const SANDBOX = 'https://api.sandbox.midtrans.com';
    private const PRODUCTION = 'https://api.midtrans.com';

    private string $serverKey;
    private string $baseUrl;

    public function __construct(private array $cfg)
    {
        $this->serverKey = (string) ($cfg['server_key'] ?? '');
        if ($this->serverKey === '') {
            throw new GatewayException('Pembayaran QRIS belum dikonfigurasi (MIDTRANS_SERVER_KEY kosong). Hubungi admin.', false);
        }
        $this->baseUrl = !empty($cfg['is_production']) ? self::PRODUCTION : self::SANDBOX;
    }

    public function name(): string { return 'midtrans'; }

    public function createQris(string $orderId, int $grossAmount, int $expiryMinutes): array
    {
        $body = [
            'payment_type'        => 'qris',
            'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $grossAmount],
            'qris'                => ['acquirer' => (string) ($this->cfg['qris_acquirer'] ?? 'gopay')],
            'custom_expiry'       => ['expiry_duration' => $expiryMinutes, 'unit' => 'minute'],
        ];
        $headers = [];
        if (!empty($this->cfg['notification_url'])) {
            $headers[] = 'X-Override-Notification: ' . $this->cfg['notification_url'];
        }
        $r = $this->request('POST', '/v2/charge', $body, $headers);

        $code = (string) ($r['status_code'] ?? '');
        if (!in_array($code, ['200', '201'], true) || empty($r['qr_string'])) {
            throw $this->errorFrom($r, 'Gagal membuat QRIS di Midtrans');
        }
        $n = $this->normalize($r);
        $n['qr_string'] = (string) $r['qr_string'];
        $n['qr_url'] = null;
        foreach ((array) ($r['actions'] ?? []) as $a) {
            if (is_array($a) && ($a['name'] ?? '') === 'generate-qr-code' && !empty($a['url'])) {
                $n['qr_url'] = (string) $a['url'];
            }
        }
        return $n;
    }

    public function getStatus(string $orderId): array
    {
        $r = $this->request('GET', '/v2/' . rawurlencode($orderId) . '/status', null);
        if (!isset($r['transaction_status'])) {
            if ((string) ($r['status_code'] ?? '') === '404') {
                throw new GatewayNotFoundException();
            }
            throw $this->errorFrom($r, 'Gagal membaca status pembayaran dari Midtrans');
        }
        return $this->normalize($r);
    }

    public function cancel(string $orderId): array
    {
        $r = $this->request('POST', '/v2/' . rawurlencode($orderId) . '/cancel', null);
        if (!isset($r['transaction_status'])) {
            throw $this->errorFrom($r, 'Midtrans menolak pembatalan');
        }
        return $this->normalize($r);
    }

    /** Ubah respons Midtrans ke struktur normal (hanya field yang dibutuhkan). */
    private function normalize(array $r): array
    {
        return [
            'order_id'        => (string) ($r['order_id'] ?? ''),
            'external_id'     => (string) ($r['transaction_id'] ?? ''),
            'status_code'     => (string) ($r['status_code'] ?? ''),
            'gateway_status'  => strtolower((string) ($r['transaction_status'] ?? '')),
            'fraud_status'    => isset($r['fraud_status']) ? (string) $r['fraud_status'] : null,
            'gross_amount'    => (string) ($r['gross_amount'] ?? ''),
            'payment_type'    => (string) ($r['payment_type'] ?? ''),
            'currency'        => (string) ($r['currency'] ?? 'IDR'),
            'merchant_id'     => (string) ($r['merchant_id'] ?? ''),
            'transaction_time' => self::wib($r['transaction_time'] ?? null),
            'settlement_time' => self::wib($r['settlement_time'] ?? null),
            'expiry_time'     => self::wib($r['expiry_time'] ?? null),
            'acquirer'        => (string) ($r['acquirer'] ?? ''),
        ];
    }

    /** Waktu Midtrans = WIB; ubah ke zona waktu aplikasi. */
    private static function wib($v): ?string
    {
        if (!is_string($v) || $v === '') {
            return null;
        }
        try {
            $d = new \DateTimeImmutable($v, new \DateTimeZone('Asia/Jakarta'));
            return $d->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private function errorFrom(array $r, string $fallback): GatewayException
    {
        $code = (string) ($r['status_code'] ?? '');
        $msg = match ($code) {
            '401' => 'Server Key Midtrans ditolak. Periksa MIDTRANS_SERVER_KEY dan mode Sandbox/Production.',
            '402' => 'Metode QRIS belum aktif di akun Midtrans Anda.',
            '403' => 'Server Key tidak punya izin untuk operasi ini (cek permission Core API di Access Keys).',
            '412' => 'Transaksi tidak dapat diubah lagi di Midtrans.',
            default => $fallback . ($code !== '' ? " (kode $code)" : ''),
        };
        Logger::warning('Midtrans menolak permintaan', ['status_code' => $code, 'status_message' => (string) ($r['status_message'] ?? '')]);
        return new GatewayException($msg, !in_array($code, ['400', '401', '402', '403', '412'], true), null, $code);
    }

    private function request(string $method, string $path, ?array $body, array $extraHeaders = []): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $headers = array_merge([
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($this->serverKey . ':'),
        ], $extraHeaders);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,   // jangan dimatikan; bila error SSL di XAMPP isi MIDTRANS_CA_BUNDLE
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if (!empty($this->cfg['ca_bundle']) && is_file((string) $this->cfg['ca_bundle'])) {
            curl_setopt($ch, CURLOPT_CAINFO, (string) $this->cfg['ca_bundle']);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        } elseif ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
        }
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $errno !== 0) {
            Logger::warning('Koneksi ke Midtrans gagal', ['curl_errno' => $errno, 'error' => $err, 'path' => preg_replace('#/v2/[^/]+/#', '/v2/{order}/', $path)]);
            $hint = $errno === 60 ? ' (sertifikat SSL: isi MIDTRANS_CA_BUNDLE, lihat docs)' : '';
            throw new GatewayException('Tidak dapat terhubung ke Midtrans' . $hint . '. Periksa koneksi internet.', true);
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            Logger::warning('Respons Midtrans bukan JSON', ['http' => $http]);
            throw new GatewayException('Respons Midtrans tidak valid (HTTP ' . $http . ').', $http >= 500 || $http === 0, $http);
        }
        if ($http >= 500) {
            throw new GatewayException('Midtrans sedang bermasalah (HTTP ' . $http . '). Coba lagi.', true, $http);
        }
        return $data;
    }
}
