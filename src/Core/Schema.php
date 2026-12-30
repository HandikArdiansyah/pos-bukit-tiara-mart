<?php
namespace App\Core;

/** Pemeriksaan ringan apakah migration QRIS sudah dijalankan (agar pesan kesalahannya jelas, bukan error SQL). */
final class Schema
{
    private static ?bool $ready = null;

    public static function qrisReady(): bool
    {
        if (self::$ready === null) {
            $n = (int) Database::pdo()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('payment_attempts','stock_reservations','payment_webhook_logs')")->fetchColumn();
            self::$ready = $n === 3;
        }
        return self::$ready;
    }
}
