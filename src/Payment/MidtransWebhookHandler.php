<?php
namespace App\Payment;

use App\Core\Config;
use App\Core\Logger;
use App\Repository\PaymentAttemptRepository;
use App\Repository\WebhookLogRepository;
use App\Service\PaymentService;

/**
 * Pemroses notifikasi Midtrans. Urutan pengamanan:
 *  1. bentuk & ukuran payload  2. signature (hash_equals)  3. order_id dikenal  4. gross_amount & transaction_id cocok dengan data tersimpan
 *  5. "challenge": status resmi diambil ulang dari Midtrans (server-to-server) dan HANYA itu yang dipakai untuk mengubah status.
 * Idempoten: notifikasi ganda tidak memproses pembayaran dua kali. Kode HTTP: 200 diterima, 4xx ditolak (tanpa retry), 5xx minta retry.
 */
final class MidtransWebhookHandler
{
    public function __construct(
        private PaymentService $payments,
        private MidtransSignature $signature,
        private PaymentAttemptRepository $attempts,
        private WebhookLogRepository $logs,
    ) {}

    public static function make(?PaymentGatewayInterface $gw = null): self
    {
        return new self(new PaymentService($gw), MidtransSignature::fromConfig((array) Config::get('midtrans')), new PaymentAttemptRepository(), new WebhookLogRepository());
    }

    /** @return array{0:int,1:array} [kode HTTP, body JSON] */
    public function handle(string $raw, ?string $ip = null): array
    {
        if (strlen($raw) > 65536) {
            return [413, ['status' => 'rejected', 'reason' => 'payload_too_large']];
        }
        $p = json_decode($raw, true);
        if (!is_array($p)) {
            $this->safeLog([], false, 'rejected', 'payload bukan JSON', $ip);
            return [400, ['status' => 'rejected', 'reason' => 'invalid_json']];
        }
        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key', 'transaction_status'] as $f) {
            if (!isset($p[$f]) || !is_string($p[$f]) || $p[$f] === '') {
                $this->safeLog($p, false, 'rejected', "field wajib hilang: $f", $ip);
                return [400, ['status' => 'rejected', 'reason' => 'missing_field']];
            }
        }
        if (!$this->signature->isConfigured()) {
            Logger::error('Webhook diterima tetapi kunci signature belum dikonfigurasi');
            $this->safeLog($p, false, 'error', 'kunci signature belum dikonfigurasi', $ip);
            return [500, ['status' => 'error', 'reason' => 'not_configured']];
        }
        if (!$this->signature->verify($p)) {
            $this->safeLog($p, false, 'rejected', 'signature tidak valid', $ip);
            return [403, ['status' => 'rejected', 'reason' => 'invalid_signature']];
        }

        try {
            $orderId = $p['order_id'];
            $a = $this->attempts->findByOrderId($orderId);
            if ($a === null) {
                $this->safeLog($p, true, 'ignored', 'order_id tidak dikenal', $ip);
                return [200, ['status' => 'ignored']];   // mis. tes notifikasi dari dashboard Midtrans
            }
            if (round((float) $p['gross_amount'], 2) !== round((float) $a['gross_amount'], 2)) {
                Logger::warning('Webhook: nominal tidak sesuai', ['order_id' => $orderId]);
                $this->safeLog($p, true, 'rejected', 'gross_amount tidak sesuai data tersimpan', $ip);
                return [400, ['status' => 'rejected', 'reason' => 'amount_mismatch']];
            }
            if (!empty($p['transaction_id']) && !empty($a['external_transaction_id']) && !hash_equals((string) $a['external_transaction_id'], (string) $p['transaction_id'])) {
                $this->safeLog($p, true, 'rejected', 'transaction_id tidak sesuai data tersimpan', $ip);
                return [400, ['status' => 'rejected', 'reason' => 'transaction_mismatch']];
            }

            $result = $this->payments->syncFromGateway($orderId, 'webhook');
            $proc = match ($result) {
                'duplicate' => 'duplicate',
                'ignored', 'unknown' => 'ignored',
                default => 'processed',
            };
            $this->safeLog($p, true, $proc, 'hasil: ' . $result, $ip);
            return [200, ['status' => 'ok', 'result' => $result]];
        } catch (GatewayException $e) {
            $this->safeLog($p, true, 'error', 'gagal memeriksa status ke Midtrans', $ip);
            return [503, ['status' => 'error', 'reason' => 'status_check_failed']];   // Midtrans akan mengirim ulang
        } catch (\Throwable $e) {
            Logger::error('Webhook gagal diproses', ['order_id' => $p['order_id'] ?? '', 'error' => $e->getMessage()]);
            $this->safeLog($p, true, 'error', 'kesalahan internal', $ip);
            return [500, ['status' => 'error', 'reason' => 'internal']];
        }
    }

    private function safeLog(array $p, bool $sigValid, string $processing, string $message, ?string $ip): void
    {
        try {
            $this->logs->log($p, $sigValid, $processing, $message, $ip);
        } catch (\Throwable $e) {
            Logger::error('Gagal menulis log webhook', ['error' => $e->getMessage()]);
        }
    }
}
