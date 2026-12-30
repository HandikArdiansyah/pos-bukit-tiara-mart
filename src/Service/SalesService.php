<?php
namespace App\Service;

use App\Core\Numbering;
use App\Repository\PaymentRepository;
use App\Repository\TransactionRepository;
use PDO;

/** Keranjang & pembayaran penjualan. */
final class SalesService extends BaseService
{
    /**
     * Validasi keranjang terhadap katalog kasir (harga & stok dari database).
     * @param array<int,array{product_id:int,flash:int,qty:int}> $cart
     * @return array{items:array,total:float,adjusted:bool}
     */
    public function priceCart(array $cart): array
    {
        $catalog = [];
        foreach ((new TransactionRepository())->catalog() as $r) {
            $pKey = $r['is_flash_sale'] ? number_format((float) $r['price'], 2, '.', '') : '0.00';
            $catalog[$r['product_id'] . '|' . $r['is_flash_sale'] . '|' . $pKey] = $r;
        }
        $items = [];
        $total = 0.0;
        $adjusted = false;
        foreach ($cart as $c) {
            $flash = !empty($c['flash']) ? 1 : 0;
            $pKey = $flash ? number_format((float) ($c['price'] ?? 0), 2, '.', '') : '0.00';
            $r = $catalog[(int) $c['product_id'] . '|' . $flash . '|' . $pKey] ?? null;
            $qty = min((int) $c['qty'], (int) ($r['qty'] ?? 0));
            if ($r === null || $qty <= 0 || $qty < (int) $c['qty']) {
                $adjusted = true;   // stok berkurang / produk tidak lagi tersedia
            }
            if ($r === null || $qty <= 0) {
                continue;
            }
            $sub = (float) $r['price'] * $qty;
            $items[] = ['product_id' => (int) $r['product_id'], 'flash' => $flash, 'name' => $r['product_name'], 'qty' => $qty, 'price' => (float) $r['price'], 'subtotal' => $sub];
            $total += $sub;
        }
        return ['items' => $items, 'total' => $total, 'adjusted' => $adjusted];
    }

    /**
     * Pembayaran TUNAI: simpan transaksi + pembayaran, kurangi stok per batch (tanggal expired terdekat dulu).
     * unit_cost tiap batch disimpan agar laba kotor dihitung dari harga beli batch yang berbeda.
     * Stok yang sedang direservasi untuk QRIS yang menunggu pembayaran tidak ikut terjual (lihat StockAllocator).
     *
     * QRIS TIDAK lewat sini: transaksi QRIS hanya selesai lewat konfirmasi gateway (PaymentService).
     */
    public function checkout(int $cashierId, array $cart, string $method, float $received): array
    {
        if ($method !== 'tunai') {
            throw new \InvalidArgumentException('Pembayaran QRIS diproses lewat gateway pembayaran, bukan konfirmasi manual.');
        }
        if (!is_finite($received) || $received < 0 || $received > 1000000000) {
            throw new \InvalidArgumentException('Nominal uang diterima tidak valid.');
        }
        return $this->tx(function (PDO $db) use ($cashierId, $cart, $received) {
            $lines = StockAllocator::allocate($db, $cart);
            $total = 0.0;
            foreach ($lines as $l) {
                $total += $l['price'] * $l['qty'];
            }
            $total = round($total, 2);
            if ($received < $total) {
                throw new \InvalidArgumentException('Uang diterima kurang dari total transaksi.');
            }

            $receiptNo = Numbering::receipt($db, 'TRX');
            $db->prepare("INSERT INTO transactions (receipt_no, transaction_type, status, cashier_id, total_amount, transacted_at, completed_at)
                          VALUES (?, 'penjualan', 'selesai', ?, ?, NOW(), NOW())")
               ->execute([$receiptNo, $cashierId, $total]);
            $txId = (int) $db->lastInsertId();

            foreach ($lines as $l) {
                $db->prepare('INSERT INTO transaction_items (transaction_id, product_id, is_flash_sale, qty, unit_price) VALUES (?, ?, ?, ?, ?)')
                   ->execute([$txId, $l['product_id'], $l['flash'], $l['qty'], $l['price']]);
                $itemId = (int) $db->lastInsertId();
                self::deductStock($db, $itemId, $l['alloc']);
            }

            $change = round($received - $total, 2);
            (new PaymentRepository())->insertPaid($txId, 'tunai', null, null, $total, $received, $change);

            return ['transaction_id' => $txId, 'receipt_no' => $receiptNo, 'total' => $total, 'method' => 'tunai', 'received' => $received, 'change' => $change];
        });
    }

    /**
     * Kurangi stok batch sesuai alokasi dan catat batch yang terpakai (untuk HPP/laba kotor).
     * Pengurangan bersyarat (remaining_qty >= qty) sebagai pengaman terakhir terhadap stok negatif.
     * Dipakai juga oleh PaymentService saat QRIS terkonfirmasi lunas.
     */
    public static function deductStock(PDO $db, int $itemId, array $alloc): void
    {
        foreach ($alloc as [$batchId, $take, $unitCost]) {
            $db->prepare('INSERT INTO transaction_item_batches (item_id, batch_id, qty, unit_cost) VALUES (?, ?, ?, ?)')
               ->execute([$itemId, $batchId, $take, $unitCost]);
            $st = $db->prepare('UPDATE stock_batches SET remaining_qty = remaining_qty - ? WHERE id = ? AND remaining_qty >= ?');
            $st->execute([$take, $batchId, $take]);
            if ($st->rowCount() !== 1) {
                throw new InsufficientStockException('Stok batch berubah saat transaksi diproses. Silakan ulangi.');
            }
        }
    }
}
