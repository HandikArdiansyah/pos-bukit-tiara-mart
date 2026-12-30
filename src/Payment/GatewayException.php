<?php
namespace App\Payment;

/** Kegagalan komunikasi/penolakan dari payment gateway. Pesan sudah aman ditampilkan (tanpa rahasia). */
class GatewayException extends \RuntimeException
{
    public function __construct(string $message, private bool $retryable = true, private ?int $httpStatus = null, private ?string $gatewayCode = null)
    {
        parent::__construct($message);
    }
    public function isRetryable(): bool { return $this->retryable; }
    public function httpStatus(): ?int { return $this->httpStatus; }
    public function gatewayCode(): ?string { return $this->gatewayCode; }
}
