<?php
namespace App\Model;

final class Supplier extends Model
{
    public int $id = 0;
    public string $code = '';
    public string $name = '';
    public ?string $phone = null;
    public ?string $email = null;
    public ?string $address = null;
    public int $is_active = 1;
}
