<?php
namespace App\Model;

/** Satu baris pembelian stok (batch). */
final class StockBatch extends Model
{
    /** Batas hari menuju expired untuk dianggap 'mendekati expired'. */
    public const NEAR_EXPIRY_DAYS = 5;

    public int $id = 0;
    public int $product_id = 0;
    public int $batch_no = 1;
    public string $purchase_date = '';
    public float $purchase_price_per_carton = 0;
    public int $qty = 0;
    public int $qty_per_carton = 1;
    public float $unit_cost = 0;
    public float $total_price = 0;
    public int $remaining_qty = 0;
    public string $expiry_date = '';
    public string $status = 'aktif';   // aktif | dibuang
    public int $is_flash_sale = 0;
    public ?float $flash_sale_price = null;

    public function isExpired(): bool { return $this->expiry_date <= date('Y-m-d'); }

    /** Mendekati expired: dalam 5 hari menuju tanggal expired (belum lewat). */
    public function isNearExpiry(): bool
    {
        return $this->expiry_date > date('Y-m-d') && $this->expiry_date <= date('Y-m-d', strtotime('+' . self::NEAR_EXPIRY_DAYS . ' days'));
    }
}
