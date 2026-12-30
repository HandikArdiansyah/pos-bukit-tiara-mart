<?php
namespace App\Payment;

/**
 * Verifikasi signature_key notifikasi Midtrans:
 *   SHA512(order_id + status_code + gross_amount + SignatureSecretKey)
 * Sejak 28 Okt 2026 kuncinya adalah Signature Secret Key (terpisah dari Server Key; nilainya sama untuk akun lama
 * sampai Anda membuat Server Key baru / me-regenerate Signature Secret Key). Beberapa kunci kandidat diterima
 * agar rotasi kunci tidak menolak notifikasi retry. Pembandingan memakai hash_equals (anti timing attack).
 */
final class MidtransSignature
{
    /** @var string[] */
    private array $keys;

    /** @param string[] $keys kunci kandidat; nilai kosong diabaikan */
    public function __construct(array $keys)
    {
        $this->keys = array_values(array_filter(array_map('strval', $keys), fn ($k) => $k !== ''));
    }

    public static function fromConfig(array $cfg): self
    {
        $primary = (string) ($cfg['signature_secret_key'] ?? '');
        $keys = [$primary !== '' ? $primary : (string) ($cfg['server_key'] ?? '')];
        if (!empty($cfg['signature_secret_key_previous'])) {
            $keys[] = (string) $cfg['signature_secret_key_previous'];
        }
        return new self($keys);
    }

    public function isConfigured(): bool { return $this->keys !== []; }

    public function sign(string $orderId, string $statusCode, string $grossAmount, ?string $key = null): string
    {
        return hash('sha512', $orderId . $statusCode . $grossAmount . ($key ?? ($this->keys[0] ?? '')));
    }

    public function verify(array $payload): bool
    {
        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $f) {
            if (!isset($payload[$f]) || !is_string($payload[$f]) || $payload[$f] === '') {
                return false;
            }
        }
        $given = strtolower($payload['signature_key']);
        $ok = false;
        foreach ($this->keys as $key) {   // tanpa early-return agar waktu proses konstan
            $expected = hash('sha512', $payload['order_id'] . $payload['status_code'] . $payload['gross_amount'] . $key);
            $ok = hash_equals($expected, $given) || $ok;
        }
        return $ok;
    }
}
