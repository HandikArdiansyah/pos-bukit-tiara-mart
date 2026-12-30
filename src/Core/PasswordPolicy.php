<?php
namespace App\Core;

/** Kebijakan password: minimal 8 karakter, mengandung huruf dan angka, bukan password umum, tidak memuat username. */
final class PasswordPolicy
{
    private const COMMON = ['password', 'password1', 'password123', '12345678', '123456789', 'qwerty123', 'admin123', 'admin1234', 'iloveyou1', 'abc12345', 'kasir123', 'toko12345'];

    /** @return string|null pesan kesalahan, atau null bila password memenuhi syarat */
    public static function validate(string $password, string $username = ''): ?string
    {
        if (strlen($password) < 8) {
            return 'Password minimal 8 karakter.';
        }
        if (strlen($password) > 72) {
            return 'Password maksimal 72 karakter.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Password harus mengandung huruf dan angka.';
        }
        if (in_array(strtolower($password), self::COMMON, true)) {
            return 'Password terlalu umum. Gunakan password lain.';
        }
        if ($username !== '' && stripos($password, $username) !== false) {
            return 'Password tidak boleh mengandung username.';
        }
        return null;
    }
}
