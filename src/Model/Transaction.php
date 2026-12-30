<?php
namespace App\Model;

final class Transaction extends Model
{
    public int $id = 0;
    public ?string $receipt_no = null;
    public string $transaction_type = 'penjualan';   // penjualan | opname_stok | opname_ganti_rugi
    public string $status = 'draft';
    public ?int $cashier_id = null;
    public ?int $opname_id = null;
    public float $total_amount = 0;
    public string $transacted_at = '';
}
