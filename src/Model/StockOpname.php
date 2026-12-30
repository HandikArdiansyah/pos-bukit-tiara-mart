<?php
namespace App\Model;

final class StockOpname extends Model
{
    public int $id = 0;
    public ?string $session_no = null;
    public ?string $period_label = null;
    public int $product_id = 0;
    public int $old_qty = 0;
    public int $new_qty = 0;
    public int $diff_qty = 0;
    public float $unit_price = 0;
    public float $loss_value = 0;
    public ?string $notes = null;
    public string $compensation_status = 'belum';    // belum | diganti
    public string $manager_confirmation = 'belum';   // belum | dikonfirmasi
}
