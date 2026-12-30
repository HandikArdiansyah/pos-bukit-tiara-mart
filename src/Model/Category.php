<?php
namespace App\Model;

final class Category extends Model
{
    public int $id = 0;
    public string $code = '';
    public string $name = '';
    public ?string $description = null;
    public int $is_active = 1;
}
