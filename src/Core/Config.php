<?php
namespace App\Core;

final class Config
{
    private static array $data = [];
    public static function load(array $d): void { self::$data = $d; }
    public static function get(string $key) { return self::$data[$key] ?? null; }
}
