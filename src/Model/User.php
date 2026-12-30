<?php
namespace App\Model;

final class User extends Model
{
    public int $id = 0;
    public string $username = '';
    public string $password_hash = '';
    public string $role = 'kasir';   // kepala_toko | kasir | manager
    public int $is_active = 1;

    public static function roleLabel(string $role): string
    {
        return ['kepala_toko' => 'kepala toko', 'kasir' => 'kasir', 'manager' => 'manager'][$role] ?? $role;
    }
}
