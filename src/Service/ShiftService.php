<?php
namespace App\Service;

use App\Repository\ShiftRepository;

final class ShiftService extends BaseService
{
    /**
     * Kasir menekan tutup shift: muncul di tabel tutup shift kepala toko (status menunggu).
     * Uang yang disetor otomatis = total transaksi metode cash (tunai) pada shift hari ini.
     */
    public function close(int $cashierId): void
    {
        $repo = new ShiftRepository();
        if ($repo->todayClosure($cashierId) !== null) {
            throw new \RuntimeException('Shift hari ini sudah ditutup.');
        }
        if (\App\Core\Schema::qrisReady() && (new \App\Repository\PaymentAttemptRepository())->pendingForCashier($cashierId) !== null) {
            throw new \RuntimeException('Masih ada pembayaran QRIS yang menunggu. Selesaikan atau batalkan dulu sebelum tutup shift.');
        }
        $r = $repo->recapToday($cashierId);
        $deposited = (float) $r['cash_sales'];
        $this->db->prepare(
            'INSERT INTO shift_closures (cashier_id, shift_date, cash_sales, qris_sales, transaction_count, total_sales, cash_deposited)
             VALUES (?, CURDATE(), ?, ?, ?, ?, ?)'
        )->execute([$cashierId, $r['cash_sales'], $r['qris_sales'], $r['transaction_count'], $r['total_sales'], $deposited]);
    }

    /** Kepala toko mengonfirmasi: kasir keluar dari sistem & tidak bisa login lagi di hari yang sama. */
    public function confirm(int $shiftId, int $headId): void
    {
        $st = $this->db->prepare("UPDATE shift_closures SET status = 'dikonfirmasi', confirmed_by = ?, confirmed_at = NOW() WHERE id = ? AND status = 'menunggu'");
        $st->execute([$headId, $shiftId]);
        if ($st->rowCount() === 0) {
            throw new \RuntimeException('Data tutup shift tidak ditemukan atau sudah dikonfirmasi.');
        }
    }
}
