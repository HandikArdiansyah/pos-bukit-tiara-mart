<?php
namespace App\Service;

use App\Repository\SupplierRepository;

final class SupplierService
{
    public function save(array $in, ?int $id = null): void
    {
        $d = [
            'name'    => trim((string) ($in['name'] ?? '')),
            'phone'   => trim((string) ($in['phone'] ?? '')) ?: null,
            'email'   => trim((string) ($in['email'] ?? '')) ?: null,
            'address' => trim((string) ($in['address'] ?? '')) ?: null,
        ];
        if ($d['name'] === '' || $d['phone'] === null || $d['email'] === null || $d['address'] === null) {
            throw new \InvalidArgumentException('Semua data supplier (nama, no. telp, email, dan alamat) wajib diisi.');
        }
        if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Format email tidak valid.');
        }
        $repo = new SupplierRepository();
        if ($repo->nameTaken($d['name'], $id)) {
            throw new \InvalidArgumentException('Nama supplier sudah ada.');
        }
        if ($id === null) {
            $d['code'] = $repo->nextCode();
            if ($repo->codeTaken($d['code'])) {
                throw new \InvalidArgumentException('Kode supplier sudah digunakan.');
            }
            $repo->create($d);
            return;
        }
        $repo->update($id, $d);
    }
}
