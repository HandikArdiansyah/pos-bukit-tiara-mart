<?php
namespace App\Model;

final class Product extends Model
{
    public int $id = 0;
    public string $code = '';
    public string $name = '';
    public int $category_id = 0;
    public float $selling_price = 0;
    public ?string $photo_path = null;
    public int $is_active = 1;
}
