<?php
namespace App\Core;

/**
 * Pembuat PDF sederhana tanpa library eksternal (font Helvetica, teks & tabel, multi-halaman).
 */
final class Pdf
{
    private array $pages = [];
    private string $cur = '';
    private float $y = 0;

    public function __construct(private float $w = 595.28, private float $h = 841.89, private float $m = 36)
    {
        $this->y = $this->h - $this->m;
    }

    private function newPage(): void
    {
        $this->pages[] = $this->cur;
        $this->cur = '';
        $this->y = $this->h - $this->m;
    }

    private function enc(string $s): string
    {
        $c = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
        $c = $c === false ? '' : $c;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $c);
    }

    private function width(string $s, float $size): float { return mb_strlen($s) * $size * 0.55; }

    private function put(string $s, float $x, float $size, bool $bold): void
    {
        $this->putAt($s, $x, $this->y - $size, $size, $bold);
    }

    private function putAt(string $s, float $x, float $baseline, float $size, bool $bold): void
    {
        $this->cur .= sprintf("BT /%s %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $baseline, $this->enc($s));
    }

    private function advance(float $size): void
    {
        $this->y -= $size + 4;
    }

    private function ensure(float $size): void
    {
        if ($this->y - $size < $this->m) {
            $this->newPage();
        }
    }

    public function text(string $s, float $size = 10, bool $bold = false): void
    {
        $this->ensure($size);
        $this->put($s, $this->m, $size, $bold);
        $this->advance($size);
    }

    /** Satu baris: teks kiri + teks kanan (rata kanan). */
    public function line(string $left, string $right = '', float $size = 9, bool $bold = false): void
    {
        $this->ensure($size);
        $this->put($left, $this->m, $size, $bold);
        if ($right !== '') {
            $this->put($right, $this->w - $this->m - $this->width($right, $size), $size, $bold);
        }
        $this->advance($size);
    }

    public function rule(): void { $this->text(str_repeat('-', (int) (($this->w - 2 * $this->m) / 4.2)), 8); }
    public function space(float $pt = 8): void { $this->y -= $pt; }

    /**
     * Tabel bergaris: header tebal berlatar abu-abu, setiap sel berbingkai, header diulang di halaman baru.
     * @param string[] $headers @param array[] $rows @param float[] $widths bobot lebar kolom @param int[] $right indeks kolom rata kanan
     */
    public function table(array $headers, array $rows, array $widths, array $right = [], float $size = 8): void
    {
        $usable = $this->w - 2 * $this->m;
        $sum = array_sum($widths);
        $cols = [];
        $x = $this->m;
        foreach ($widths as $wt) {
            $cw = $usable * $wt / $sum;
            $cols[] = [$x, $cw];
            $x += $cw;
        }
        $rh = $size + 7;
        $draw = function (array $cells, bool $head) use ($cols, $right, $size, $rh): void {
            $top = $this->y;
            $bot = $top - $rh;
            foreach ($cells as $i => $cell) {
                [$cx, $cw] = $cols[$i];
                if ($head) {
                    $this->cur .= sprintf("0.85 g %.2f %.2f %.2f %.2f re f 0 g\n", $cx, $bot, $cw, $rh);
                }
                $this->cur .= sprintf("0.5 w %.2f %.2f %.2f %.2f re S\n", $cx, $bot, $cw, $rh);
                $max = max(1, (int) floor(($cw - 6) / ($size * 0.55)));
                $t = mb_strimwidth((string) $cell, 0, $max, '..');
                $tx = in_array($i, $right, true) ? $cx + $cw - $this->width($t, $size) - 3 : $cx + 3;
                $this->putAt($t, $tx, $bot + 3, $size, $head);
            }
            $this->y = $bot;
        };
        if ($this->y - 2 * $rh < $this->m) {
            $this->newPage();
        }
        $draw($headers, true);
        foreach ($rows as $r) {
            if ($this->y - $rh < $this->m) {
                $this->newPage();
                $draw($headers, true);
            }
            $draw($r, false);
        }
        if (!$rows) {
            $draw(array_merge(['(tidak ada data)'], array_fill(1, count($headers) - 1, '')), false);
        }
        $this->y -= 10;
    }

    public function output(): string
    {
        $pages = array_merge($this->pages, [$this->cur]);
        $n = count($pages);
        $objs = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        foreach ($pages as $i => $content) {
            $pid = 5 + 2 * $i;
            $cid = $pid + 1;
            $kids[] = "$pid 0 R";
            $objs[$pid] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $this->w, $this->h, $cid);
            $objs[$cid] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $n >>";
        ksort($objs);

        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "$id 0 obj\n$body\nendobj\n";
        }
        $max = max(array_keys($objs));
        $xref = strlen($out);
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $out .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
        return $out;
    }
}
