<?php
namespace App\Service;

/** Kasir masih punya pembayaran QRIS yang menunggu; harus diselesaikan/dibatalkan dulu. */
final class PendingPaymentException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $attemptId) { parent::__construct($message); }
}
