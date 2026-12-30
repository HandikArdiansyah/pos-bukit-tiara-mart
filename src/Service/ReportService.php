<?php
namespace App\Service;

use App\Core\Pdf;
use App\Core\Period;
use App\Repository\StockRepository;
use App\Repository\TransactionRepository;

/** Ekspor PDF Manager (berbentuk tabel) sesuai pilihan tabel dan filter periode. */
final class ReportService extends BaseService
{
    public const TYPES = [
        'transaksi'      => 'Transaksi',
        'penjualan'      => 'Penjualan',
        'stok_expired'   => 'Stok expired / stok yang dibuang',
        'stok_produk'    => 'Stok produk yang masih ada',
        'pembelian_stok' => 'Tambah stok / pembelian stok',
        'stok_opname'    => 'Stok opname',
    ];

    /** @return array{name:string,content:string} */
    public function generate(string $type, string $periodKey, int $userId, ?string $customFrom = null, ?string $customTo = null): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Pilihan laporan tidak valid.');
        }
        if ($periodKey === 'custom' || $customFrom !== null || $customTo !== null) {
            $from = $customFrom;
            $to = $customTo;
            $periodKey = ($from === null && $to === null) ? 'all' : 'custom';
            $periodText = $periodKey === 'all'
                ? 'Semua'
                : ($from === $to ? tanggal($from) : tanggal($from) . ' s/d ' . tanggal($to) . " ($from s/d $to)");
        } else {
            if (!isset(Period::LABELS[$periodKey])) {
                throw new \InvalidArgumentException('Pilihan laporan tidak valid.');
            }
            [$from, $to] = Period::range($periodKey);
            $periodText = Period::LABELS[$periodKey] . ($from ? " ($from s/d $to)" : '');
        }
        $tx = new TransactionRepository();
        $stock = new StockRepository();

        $pdf = new Pdf();
        $pdf->text('BUKIT TIARA MART', 14, true);
        $pdf->text('Laporan: ' . self::TYPES[$type], 11, true);
        $pdf->text('Periode: ' . $periodText, 9);
        $pdf->text('Dibuat: ' . date('d/m/Y H:i'), 9);
        $pdf->space(6);

        switch ($type) {
            case 'transaksi':
                $rows = $tx->history($from, $to);
                $details = $tx->detailsForIds(array_column($rows, 'transaction_id'));
                if (!$rows) {
                    $pdf->text('(tidak ada data transaksi pada periode ini)', 9);
                    break;
                }
                foreach ($rows as $idx => $r) {
                    $d = $details[(int) $r['transaction_id']] ?? ['amount_received' => $r['total_amount'], 'change_amount' => 0, 'items' => []];
                    $pdf->line(($idx + 1) . '. ' . $r['receipt_no'] . '  (' . tanggal($r['tx_date']) . ' ' . jam($r['tx_time']) . ' | Kasir: ' . $r['cashier_label'] . ')', method_label($r['method']), 9, true);
                    $pdf->line('   Total: ' . rupiah($r['total_amount']) . '   |   Bayar: ' . rupiah($d['amount_received']) . '   |   Kembali: ' . rupiah($d['change_amount']), '', 8);
                    $itemRows = array_map(fn ($it) => [
                        $it['code'],
                        $it['name'] . ($it['is_flash_sale'] ? ' (flash sale)' : ''),
                        (int) $it['qty'],
                        rupiah($it['unit_price']),
                        rupiah($it['subtotal']),
                    ], $d['items']);
                    $pdf->table(['Kode', 'Nama produk', 'Qty', 'Harga', 'Subtotal'], $itemRows, [1.6, 4.4, 0.9, 2.0, 2.1], [2, 3, 4], 8);
                    $pdf->space(4);
                }
                break;

            case 'penjualan':
                $s = $tx->summary($from, $to);
                $pdf->text('Ringkasan penjualan', 10, true);
                $pdf->table(['Keterangan', 'Nilai'], [
                    ['Total penjualan', rupiah($s['sales'])],
                    ['Jumlah transaksi', (string) $s['tx_count']],
                    ['Laba kotor', rupiah($s['profit'])],
                ], [3, 2], [1], 9);
                $pdf->text('Metode pembayaran', 10, true);
                $pdf->table(['Metode', 'Transaksi', 'Total'], array_map(fn ($r) => [method_label($r['method']), $r['cnt'], rupiah($r['total'])], $tx->methodTotals($from, $to)), [2, 2, 3], [1, 2], 9);
                $rank = function (string $dir) use ($tx, $from, $to): array {
                    $out = [];
                    foreach ($tx->productSales($from, $to, $dir) as $i => $r) {
                        $out[] = [$i + 1, $r['product_name'], (int) $r['qty']];
                    }
                    return $out;
                };
                $pdf->text('Penjualan terbanyak', 10, true);
                $pdf->table(['No', 'Nama produk', 'Qty'], $rank('DESC'), [1, 6, 1.5], [0, 2], 9);
                $pdf->text('Penjualan terendah', 10, true);
                $pdf->table(['No', 'Nama produk', 'Qty'], $rank('ASC'), [1, 6, 1.5], [0, 2], 9);
                break;

            case 'stok_expired':
                $rows = array_map(fn ($r) => [$r['product_name'], $r['discarded_qty'], $r['expiry_date'], rupiah($r['loss_value'])], $stock->discards($from, $to));
                $pdf->table(['Nama produk', 'Qty', 'Tanggal expired', 'Kerugian'], $rows, [4, 1, 2, 2.5], [1, 3]);
                break;

            case 'stok_produk':
                $pdf->text('Catatan: menampilkan posisi stok aktif dan nilai asset saat laporan dicetak (' . date('d/m/Y H:i') . ').', 8);
                $pdf->space(4);
                $rows = array_map(fn ($r) => [$r['product_name'], $r['category_name'], $r['stock'], rupiah($r['asset_value'])], $stock->stockWithAsset());
                $pdf->table(['Nama produk', 'Kategori', 'Stok', 'Nilai asset stok aktif'], $rows, [4, 2, 1, 3], [2, 3]);
                $pdf->table(['Keterangan', 'Nilai'], [['Total nilai asset stok aktif', rupiah($stock->assetValue())]], [3, 2], [1], 9);
                break;

            case 'pembelian_stok':
                $rows = array_map(fn ($r) => [$r['purchase_date'], $r['product_name'], $r['supplier_name'] ?: '-', $r['batch_no'], rupiah($r['purchase_price_per_carton']), $r['qty'], $r['qty_per_carton'], rupiah($r['unit_cost']), $r['expiry_date'], rupiah($r['total_price'])], $stock->purchaseHistory($from, $to));
                $pdf->table(['Tgl beli', 'Produk', 'Supplier', 'Batch', 'Harga/karton', 'QTY', 'QTY/krt', 'Hrg satuan', 'Expired', 'Total'], $rows, [1.8, 2.5, 2.5, 0.9, 2.0, 0.9, 1.1, 1.8, 1.8, 2.2], [3, 4, 5, 6, 7, 9], 7);
                break;

            case 'stok_opname':
                $rows = array_map(function ($r) {
                    $diff = (int) $r['diff_qty'];
                    $diffLbl = $diff > 0 ? '+' . $diff : (string) $diff;
                    $stLbl = $diff < 0
                        ? ($r['manager_confirmation'] === 'dikonfirmasi' ? 'Diganti' : ($r['compensation_status'] === 'diganti' ? 'Menunggu' : 'Belum ganti'))
                        : ($diff > 0 ? 'Penyesuaian +' : 'Cocok');
                    $opDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($r['period_label'] ?? '')) ? $r['period_label'] : $r['opname_date'];
                    return [
                        $r['session_no'] ?: '-',
                        tanggal($opDate),
                        $r['product_name'],
                        (int) $r['old_qty'],
                        (int) $r['new_qty'],
                        $diffLbl,
                        rupiah($r['loss_value']),
                        $r['notes'] ?: '-',
                        $stLbl,
                    ];
                }, $stock->opnameHistory($from, $to));
                $pdf->table(['No sesi', 'Tanggal', 'Produk', 'Sistem', 'Fisik', 'Selisih', 'Kerugian', 'Catatan', 'Status'], $rows, [2.4, 2.0, 2.8, 1.0, 1.0, 1.1, 1.9, 2.6, 1.8], [3, 4, 5, 6], 7);
                break;
        }

        $content = $pdf->output();
        $name = $type . '_' . $periodKey . '_' . date('Ymd_His') . '.pdf';
        file_put_contents(ROOT_PATH . '/storage/laporan/' . $name, $content);
        $this->db->prepare("INSERT INTO report_exports (report_type, period, date_from, date_to, file_path, generated_by) VALUES (?, ?, ?, ?, ?, ?)")
                 ->execute([$type, $periodKey, $from, $to, '/storage/laporan/' . $name, $userId]);
        return ['name' => $name, 'content' => $content];
    }
}
