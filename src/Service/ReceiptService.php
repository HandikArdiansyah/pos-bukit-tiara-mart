<?php
namespace App\Service;

use App\Core\Pdf;

/** Struk PDF: dibuat saat tombol cetak struk ditekan dan disimpan di storage/struk. */
final class ReceiptService extends BaseService
{
    /** @return array{name:string,content:string} */
    public function generate(int $transactionId, int $cashierId): array
    {
        $st = $this->db->prepare(
            "SELECT t.*, u.username FROM transactions t JOIN users u ON u.id = t.cashier_id
              WHERE t.id = ? AND t.cashier_id = ? AND t.transaction_type = 'penjualan' AND t.status = 'selesai'"
        );
        $st->execute([$transactionId, $cashierId]);
        $t = $st->fetch();
        if (!$t) {
            throw new \RuntimeException('Transaksi tidak ditemukan.');
        }
        $st = $this->db->prepare('SELECT pr.code, pr.name, ti.qty, ti.unit_price, ti.subtotal, ti.is_flash_sale FROM transaction_items ti JOIN products pr ON pr.id = ti.product_id WHERE ti.transaction_id = ? ORDER BY ti.id');
        $st->execute([$transactionId]);
        $items = $st->fetchAll();
        $st = $this->db->prepare('SELECT * FROM payments WHERE transaction_id = ?');
        $st->execute([$transactionId]);
        $pay = $st->fetch();

        $pdf = new Pdf(226.77, max(280, 150 + count($items) * 26 + 110), 14);
        $pdf->text('BUKIT TIARA MART', 11, true);
        $pdf->text('No: ' . $t['receipt_no'], 8);
        $pdf->text('Tanggal: ' . date('d/m/Y H:i', strtotime($t['transacted_at'])), 8);
        $pdf->text('Kasir: ' . $t['username'], 8);
        $pdf->rule();
        foreach ($items as $i) {
            $code = $i['code'] ? $i['code'] . ' ' : '';
            $pdf->line($i['qty'] . 'x ' . $code . $i['name'] . ($i['is_flash_sale'] ? ' (flash sale)' : ''), rupiah($i['subtotal']), 8);
            $pdf->text('   @ ' . rupiah($i['unit_price']), 7);
        }
        $pdf->rule();
        $pdf->line('TOTAL', rupiah($t['total_amount']), 9, true);
        $pdf->line('Metode', method_label($pay['method']), 8);
        if (($pay['method'] ?? '') === 'qris' && !empty($pay['external_transaction_id'])) {
            $pdf->text('Ref QRIS: ' . substr((string) $pay['external_transaction_id'], 0, 36), 7);
        }
        $pdf->line('Uang diterima', rupiah($pay['amount_received']), 8);
        $pdf->line('Kembalian', rupiah($pay['change_amount']), 8);
        $pdf->space(6);
        $pdf->text('Terima kasih', 8);

        $content = $pdf->output();
        $name = $t['receipt_no'] . '.pdf';
        file_put_contents(ROOT_PATH . '/storage/struk/' . $name, $content);
        $this->db->prepare('INSERT INTO receipts (transaction_id, file_path) VALUES (?, ?) ON DUPLICATE KEY UPDATE file_path = VALUES(file_path), generated_at = NOW()')
                 ->execute([$transactionId, '/storage/struk/' . $name]);
        return ['name' => $name, 'content' => $content];
    }
}
