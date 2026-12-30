<?php
namespace App\Service;

/** Stok (setelah dikurangi reservasi aktif) tidak mencukupi. */
final class InsufficientStockException extends \RuntimeException {}
