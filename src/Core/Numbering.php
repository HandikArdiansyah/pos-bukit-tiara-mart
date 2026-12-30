<?php
namespace App\Core;

/** Penomoran struk harian: PREFIX-YYYYMMDD-NNN (TRX penjualan, OPN opname, OPG ganti kerugian). */
final class Numbering
{
    /** Panggil di dalam transaksi database (memakai FOR UPDATE). */
    public static function receipt(\PDO $db, string $prefix): string
    {
        $p = $prefix . '-' . date('Ymd') . '-';
        $st = $db->prepare(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(receipt_no, ?) AS UNSIGNED)), 0) + 1
               FROM transactions WHERE receipt_no LIKE ? FOR UPDATE"
        );
        $st->execute([strlen($p) + 1, $p . '%']);
        return $p . str_pad((string) $st->fetchColumn(), 3, '0', STR_PAD_LEFT);
    }
}
