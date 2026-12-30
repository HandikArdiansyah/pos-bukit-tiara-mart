<?php
namespace App\Payment;

/**
 * Gateway TIRUAN untuk pengujian logika bisnis tanpa kredensial Midtrans. TIDAK terhubung ke Midtrans.
 * Status disimpan di file JSON agar bisa dipakai lintas proses (uji konkurensi / uji HTTP).
 * Hanya dapat dibuat lewat PaymentGatewayFactory bila APP_ENV=testing dan bukan mode production.
 */
final class MockGateway implements PaymentGatewayInterface
{
    public function __construct(private string $file) {}

    public function name(): string { return 'midtrans'; }   // dicatat sebagai provider yang sama agar alur data identik

    public function createQris(string $orderId, int $grossAmount, int $expiryMinutes): array
    {
        $mode = $this->mutate(function (array &$s) { $m = $s['_fail_next'] ?? null; unset($s['_fail_next']); return $m; });
        if ($mode === 'network') {
            throw new GatewayException('Tidak dapat terhubung ke Midtrans (mock).', true);
        }
        if ($mode === 'reject') {
            throw new GatewayException('Metode QRIS belum aktif di akun Midtrans Anda.', false, null, '402');
        }
        $ext = 'mock-' . bin2hex(random_bytes(8));
        $expiry = date('Y-m-d H:i:s', time() + $expiryMinutes * 60);
        $row = ['order_id' => $orderId, 'external_id' => $ext, 'amount' => $grossAmount, 'status' => 'pending', 'expiry' => $expiry,
                'time' => date('Y-m-d H:i:s'), 'settlement_time' => null, 'amount_override' => null];
        $this->mutate(function (array &$s) use ($orderId, $row) { $s[$orderId] = $row; });
        return $this->shape($row) + ['qr_string' => '00020101021226MOCK' . $orderId, 'qr_url' => null];
    }

    public function getStatus(string $orderId): array
    {
        $s = $this->read();
        if (!isset($s[$orderId])) {
            throw new GatewayNotFoundException();
        }
        if (($s['_status_error'] ?? false) === true) {
            throw new GatewayException('Midtrans sedang bermasalah (mock).', true, 503);
        }
        $row = $s[$orderId];
        if ($row['status'] === 'pending' && strtotime($row['expiry']) < time()) {
            $row['status'] = 'expire';
        }
        return $this->shape($row);
    }

    public function cancel(string $orderId): array
    {
        $result = null;
        $this->mutate(function (array &$s) use ($orderId, &$result) {
            if (!isset($s[$orderId])) { $result = 'notfound'; return; }
            if ($s[$orderId]['status'] === 'pending') { $s[$orderId]['status'] = 'cancel'; $result = 'ok'; return; }
            $result = 'conflict';
        });
        if ($result === 'notfound') { throw new GatewayNotFoundException(); }
        if ($result === 'conflict') { throw new GatewayException('Transaksi tidak dapat diubah lagi di Midtrans.', false, null, '412'); }
        return $this->getStatus($orderId);
    }

    // ---------- Helper khusus pengujian ----------
    public function reset(): void { @file_put_contents($this->file, '{}', LOCK_EX); }
    public function setStatus(string $orderId, string $status, ?int $amountOverride = null): void
    {
        $this->mutate(function (array &$s) use ($orderId, $status, $amountOverride) {
            $s[$orderId]['status'] = $status;
            $s[$orderId]['amount_override'] = $amountOverride;
            $s[$orderId]['settlement_time'] = $status === 'settlement' ? date('Y-m-d H:i:s') : null;
        });
    }
    public function failNextCharge(string $mode): void { $this->mutate(function (array &$s) use ($mode) { $s['_fail_next'] = $mode; }); }
    public function statusApiDown(bool $down): void { $this->mutate(function (array &$s) use ($down) { $s['_status_error'] = $down; }); }
    public function all(): array { return $this->read(); }

    private function shape(array $row): array
    {
        $amount = $row['amount_override'] ?? $row['amount'];
        return [
            'order_id' => $row['order_id'], 'external_id' => $row['external_id'], 'status_code' => $row['status'] === 'settlement' ? '200' : '201',
            'gateway_status' => $row['status'], 'fraud_status' => 'accept', 'gross_amount' => number_format((float) $amount, 2, '.', ''),
            'payment_type' => 'qris', 'currency' => 'IDR', 'merchant_id' => 'MOCK', 'transaction_time' => $row['time'],
            'settlement_time' => $row['settlement_time'], 'expiry_time' => $row['expiry'], 'acquirer' => 'gopay',
        ];
    }

    private function read(): array
    {
        $raw = @file_get_contents($this->file);
        $d = $raw ? json_decode($raw, true) : [];
        return is_array($d) ? $d : [];
    }

    private function mutate(callable $fn)
    {
        $fh = fopen($this->file, 'c+');
        flock($fh, LOCK_EX);
        $raw = stream_get_contents($fh);
        $s = $raw ? (json_decode($raw, true) ?: []) : [];
        $ret = $fn($s);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($s));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $ret;
    }
}
