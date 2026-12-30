<?php
namespace App\Service;

use App\Repository\CategoryRepository;
use App\Repository\ProductRepository;

final class ProductService
{
    public function save(array $in, ?array $file, ?int $id = null): void
    {
        $rawPrice = str_replace(['.', ' '], '', trim((string) ($in['selling_price'] ?? '')));
        $d = [
            'name'          => trim((string) ($in['name'] ?? '')),
            'category_id'   => (int) ($in['category_id'] ?? 0),
            'selling_price' => preg_match('/^\d+$/', $rawPrice) ? (float) $rawPrice : -1,
        ];
        if ($d['name'] === '' || $d['selling_price'] < 0) {
            throw new \InvalidArgumentException('Nama produk dan harga jual wajib diisi dengan benar.');
        }
        if (!(new CategoryRepository())->exists($d['category_id'])) {
            throw new \InvalidArgumentException('Kategori tidak valid.');
        }
        $repo = new ProductRepository();
        if ($repo->nameTaken($d['name'], $id)) {
            throw new \InvalidArgumentException('Nama produk sudah ada.');
        }
        if ($id === null) {
            $d['code'] = $repo->nextCode();
            if ($repo->codeTaken($d['code'])) {
                throw new \InvalidArgumentException('Kode produk sudah digunakan.');
            }
        }
        $oldPhoto = $id !== null ? ($repo->find($id)?->photo_path) : null;
        $photo = $this->upload($file);
        try {
            $id === null ? $repo->create($d + ['photo_path' => $photo]) : $repo->update($id, $d, $photo);
            if ($photo !== null && $oldPhoto !== null && $oldPhoto !== $photo) {
                $this->deletePhotoFile($oldPhoto);
            }
        } catch (\PDOException $e) {
            if ($photo !== null) {
                $this->deletePhotoFile($photo);
            }
            if ($e->getCode() === '23000') {
                throw new \InvalidArgumentException('Kode atau nama produk sudah ada.');
            }
            throw $e;
        }
    }

    public function delete(int $id): void
    {
        $repo = new ProductRepository();
        $stock = $repo->activeStock($id);
        if ($stock > 0) {
            throw new \InvalidArgumentException("Produk masih memiliki stok aktif ($stock) dan tidak dapat dihapus.");
        }
        $oldPhoto = $repo->find($id)?->photo_path;
        $repo->deactivate($id);
        if ($oldPhoto !== null) {
            $this->deletePhotoFile($oldPhoto);
        }
    }

    /** Hapus file foto upload lama (p_*) yang tidak lagi dipakai. */
    private function deletePhotoFile(string $path): void
    {
        $base = basename($path);
        if (!preg_match('/^p_[a-f0-9]+\.(jpg|png|webp)$/', $base)) {
            return;
        }
        $full = ROOT_PATH . '/uploads/produk/' . $base;
        if (is_file($full)) {
            @unlink($full);
        }
    }

    /** Simpan foto ke uploads/produk. Mengembalikan path (mis. /uploads/produk/x.jpg) atau null bila tidak ada file. */
    private function upload(?array $f): ?string
    {
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
            throw new \InvalidArgumentException('Foto gagal diunggah (maksimal 2 MB).');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
        if ($ext === null) {
            throw new \InvalidArgumentException('Format foto harus JPG, PNG, atau WEBP.');
        }
        $info = @getimagesize($f['tmp_name']);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000) {
            throw new \InvalidArgumentException('File bukan gambar yang valid.');
        }
        $name = 'p_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], ROOT_PATH . '/uploads/produk/' . $name)) {
            throw new \RuntimeException('Foto gagal disimpan.');
        }
        return '/uploads/produk/' . $name;
    }
}
