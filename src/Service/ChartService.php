<?php
namespace App\Service;

use App\Core\Period;
use App\Repository\TransactionRepository;

/**
 * Data grafik omset & laba kotor. Sumbu X selalu lengkap (tetap tampil walau tidak ada transaksi):
 *  - hari ini  => jam (00-23)
 *  - 1 minggu  => nama hari
 *  - 1 bulan   => tanggal (dd/mm)
 *  - 1 tahun   => bulan (Jan-Des)
 *  - all       => tahun
 */
final class ChartService
{
    private const DAYS = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** Grafik sesuai kunci periode dashboard manager. */
    public function forPeriod(string $key): array
    {
        [$from, $to] = Period::range($key);
        return match ($key) {
            '1_tahun' => $this->byMonth($from, $to),
            'all'     => $this->byYear(),
            default   => $this->build($from, $to),
        };
    }

    /** Grafik untuk rentang tanggal bebas (null/null => semua tahun; >62 hari => per bulan). */
    public function forCustom(?string $from, ?string $to): array
    {
        if ($from === null && $to === null) {
            return $this->byYear();
        }
        $f = $from ?? $to;
        $t = $to ?? $from;
        $days = (new \DateTimeImmutable($f))->diff(new \DateTimeImmutable($t))->days + 1;
        return $days > 62 ? $this->byMonth($f, $t) : $this->build($f, $t);
    }

    /** 1 hari => per jam; 2-7 hari => nama hari; lebih => tanggal. */
    public function build(string $from, string $to): array
    {
        $repo = new TransactionRepository();
        $labels = [];
        $sales = [];
        $profit = [];

        $start = new \DateTimeImmutable($from);
        $days = $start->diff(new \DateTimeImmutable($to))->days + 1;

        if ($days === 1) {
            $byHour = [];
            foreach ($repo->hourly($from) as $r) {
                $byHour[(int) $r['h']] = $r;
            }
            for ($h = 0; $h < 24; $h++) {
                $labels[] = sprintf('%02d', $h);
                $sales[] = (float) ($byHour[$h]['sales'] ?? 0);
                $profit[] = (float) ($byHour[$h]['profit'] ?? 0);
            }
        } else {
            $byDate = [];
            foreach ($repo->daily($from, $to) as $r) {
                $byDate[$r['d']] = $r;
            }
            for ($i = 0; $i < $days; $i++) {
                $d = $start->modify("+$i days");
                $key = $d->format('Y-m-d');
                $labels[] = $days <= 7 ? self::DAYS[(int) $d->format('N') - 1] : $d->format('d/m');
                $sales[] = (float) ($byDate[$key]['sales'] ?? 0);
                $profit[] = (float) ($byDate[$key]['profit'] ?? 0);
            }
        }
        return $this->pack($labels, $sales, $profit);
    }

    /** Per bulan: semua bulan dalam rentang tampil (12 bulan). */
    private function byMonth(string $from, string $to): array
    {
        $by = [];
        foreach ((new TransactionRepository())->monthly($from, $to) as $r) {
            $by[$r['k']] = $r;
        }
        $labels = $sales = $profit = [];
        $m = (new \DateTimeImmutable($from))->modify('first day of this month');
        $end = (new \DateTimeImmutable($to))->modify('first day of this month');
        $multiYear = $m->format('Y') !== $end->format('Y');
        for (; $m <= $end; $m = $m->modify('+1 month')) {
            $k = $m->format('Y-m');
            $lbl = self::MONTHS[(int) $m->format('n') - 1];
            $labels[] = $multiYear ? ($lbl . " '" . $m->format('y')) : $lbl;
            $sales[] = (float) ($by[$k]['sales'] ?? 0);
            $profit[] = (float) ($by[$k]['profit'] ?? 0);
        }
        return $this->pack($labels, $sales, $profit);
    }

    /** Per tahun: dari tahun transaksi pertama sampai tahun ini. */
    private function byYear(): array
    {
        $by = [];
        foreach ((new TransactionRepository())->yearly() as $r) {
            $by[(int) $r['k']] = $r;
        }
        $now = (int) date('Y');
        $first = $by ? min(array_keys($by)) : $now;
        $labels = $sales = $profit = [];
        for ($y = $first; $y <= $now; $y++) {
            $labels[] = (string) $y;
            $sales[] = (float) ($by[$y]['sales'] ?? 0);
            $profit[] = (float) ($by[$y]['profit'] ?? 0);
        }
        return $this->pack($labels, $sales, $profit);
    }

    private function pack(array $labels, array $sales, array $profit): array
    {
        return ['labels' => $labels, 'series' => [['name' => 'Omset', 'data' => $sales], ['name' => 'Laba kotor', 'data' => $profit]]];
    }
}
