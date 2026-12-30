<?php
namespace App\Model;

final class ShiftClosure extends Model
{
    public int $id = 0;
    public int $cashier_id = 0;
    public string $shift_date = '';
    public float $cash_sales = 0;
    public float $qris_sales = 0;
    public int $transaction_count = 0;
    public float $total_sales = 0;
    public float $cash_deposited = 0;
    public string $status = 'menunggu';   // menunggu | dikonfirmasi
}
