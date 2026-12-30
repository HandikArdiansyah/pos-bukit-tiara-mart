<?php
namespace App\Core;

/** Konversi kunci periode menjadi rentang tanggal [dari, sampai] (inklusif). */
final class Period
{
    public const LABELS = [
        'hari_ini' => 'Hari ini', '7_hari' => '1 minggu', '30_hari' => '1 bulan',
        '1_tahun' => '1 tahun', 'all' => 'All',
    ];

    public static function valid(?string $key, array $allowed, string $default): string
    {
        return in_array($key, $allowed, true) ? $key : $default;
    }

    /** @return array{0:?string,1:?string} */
    public static function range(string $key): array
    {
        $today = new \DateTimeImmutable('today');
        $from = match ($key) {
            'hari_ini' => $today,
            '7_hari'   => $today->modify('-6 days'),
            '30_hari'  => $today->modify('-29 days'),
            '1_bulan'  => $today->modify('-1 month +1 day'),
            '1_tahun'  => $today->modify('first day of this month')->modify('-11 months'),   // 12 bulan kalender s/d bulan ini
            default    => null,
        };
        return $from === null ? [null, null] : [$from->format('Y-m-d'), $today->format('Y-m-d')];
    }

    /** Parse rentang tanggal bebas (mode=all | custom from..to; default = hari ini). */
    public static function parseCustom(array $src): array
    {
        $validDate = static function (?string $s): ?string {
            $s = trim((string) $s);
            if ($s === '') { return null; }
            $d = \DateTimeImmutable::createFromFormat('Y-m-d', $s);
            return ($d && $d->format('Y-m-d') === $s) ? $s : null;
        };

        if (($src['mode'] ?? '') === 'all') {
            return ['mode' => 'all', 'from' => null, 'to' => null, 'label' => 'Semua', 'query' => 'mode=all'];
        }
        if (array_key_exists('from', $src) || array_key_exists('to', $src)) {
            $f = $validDate($src['from'] ?? '');
            $t = $validDate($src['to'] ?? '');
            if ($f === null && $t === null) {
                return ['mode' => 'all', 'from' => null, 'to' => null, 'label' => 'Semua', 'query' => 'mode=all'];
            }
            $f ??= $t;
            $t ??= $f;
            if ($f > $t) {
                [$f, $t] = [$t, $f];
            }
            $lbl = $f === $t ? tanggal($f) . ($f === date('Y-m-d') ? ' (Hari ini)' : '') : tanggal($f) . ' s/d ' . tanggal($t);
            return ['mode' => 'custom', 'from' => $f, 'to' => $t, 'label' => $lbl, 'query' => 'mode=custom&from=' . urlencode($f) . '&to=' . urlencode($t)];
        }
        $today = date('Y-m-d');
        return ['mode' => 'custom', 'from' => $today, 'to' => $today, 'label' => tanggal($today) . ' (Hari ini)', 'query' => 'mode=custom&from=' . urlencode($today) . '&to=' . urlencode($today)];
    }

    /** Potongan SQL " AND DATE(kolom) >= :xf AND DATE(kolom) <= :xt" + mengisi $params. */
    public static function clause(string $col, ?string $from, ?string $to, array &$params, string $tag = 'p'): string
    {
        $sql = '';
        if ($from !== null) {
            $sql .= " AND DATE($col) >= :{$tag}f";
            $params["{$tag}f"] = $from;
        }
        if ($to !== null) {
            $sql .= " AND DATE($col) <= :{$tag}t";
            $params["{$tag}t"] = $to;
        }
        return $sql;
    }
}
