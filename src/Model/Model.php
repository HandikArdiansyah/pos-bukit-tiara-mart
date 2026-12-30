<?php
namespace App\Model;

/** Basis entitas: memetakan baris database ke properti objek. */
abstract class Model
{
    public static function fromRow(array $row): static
    {
        $m = new static();
        foreach ($row as $k => $v) {
            if (property_exists($m, $k)) {
                $m->$k = $v;
            }
        }
        return $m;
    }
}
