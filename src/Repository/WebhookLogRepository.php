<?php
namespace App\Repository;

use App\Core\Database;
use PDO;

/** Catatan notifikasi masuk. Payload hanya berisi field whitelist (tanpa signature_key, tanpa data pelanggan). */
final class WebhookLogRepository
{
    private const ALLOWED = ['transaction_time', 'transaction_status', 'transaction_id', 'status_message', 'status_code', 'payment_type', 'order_id',
                             'merchant_id', 'gross_amount', 'fraud_status', 'currency', 'settlement_time', 'expiry_time', 'acquirer', 'issuer'];
    private PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    public static function sanitizePayload(array $p): array
    {
        $out = [];
        foreach (self::ALLOWED as $k) {
            if (isset($p[$k]) && is_scalar($p[$k])) {
                $out[$k] = mb_substr((string) $p[$k], 0, 200);
            }
        }
        return $out;
    }

    public function log(array $payload, bool $signatureValid, string $processing, string $message, ?string $ip): void
    {
        $this->db->prepare(
            'INSERT INTO payment_webhook_logs (provider, order_id, external_transaction_id, event_status, signature_valid, processing_status, message, payload, source_ip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'midtrans',
            isset($payload['order_id']) && is_scalar($payload['order_id']) ? mb_substr((string) $payload['order_id'], 0, 50) : null,
            isset($payload['transaction_id']) && is_scalar($payload['transaction_id']) ? mb_substr((string) $payload['transaction_id'], 0, 100) : null,
            isset($payload['transaction_status']) && is_scalar($payload['transaction_status']) ? mb_substr((string) $payload['transaction_status'], 0, 30) : null,
            $signatureValid ? 1 : 0,
            $processing,
            mb_substr($message, 0, 255),
            json_encode(self::sanitizePayload($payload)),
            $ip !== null ? mb_substr($ip, 0, 45) : null,
        ]);
    }
}
