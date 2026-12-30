<?php
namespace App\Service;

use App\Repository\CategoryRepository;

final class CategoryService
{
    public function save(array $in, ?int $id = null): void
    {
        $name = trim((string) ($in['name'] ?? ''));
        $desc = trim((string) ($in['description'] ?? ''));
        if ($name === '' || $desc === '') {
            throw new \InvalidArgumentException('Semua data kategori (nama dan keterangan) wajib diisi.');
        }
        $repo = new CategoryRepository();

        if ($id === null) {
            $code = $repo->nextCode();
            if ($repo->codeTaken($code)) {
                throw new \InvalidArgumentException('Kode kategori sudah digunakan.');
            }
            if ($repo->nameTaken($name)) {
                throw new \InvalidArgumentException('Nama kategori sudah ada.');
            }
            $repo->create($code, $name, $desc);
            return;
        }

        if ($repo->nameTaken($name, $id)) {
            throw new \InvalidArgumentException('Nama kategori sudah ada.');
        }
        $repo->update($id, $name, $desc);
    }

    public function delete(int $id): void
    {
        $repo = new CategoryRepository();
        if ($repo->inUse($id)) {
            throw new \InvalidArgumentException('Kategori masih digunakan oleh produk aktif dan tidak dapat dihapus.');
        }
        $repo->deactivate($id);
    }
}
