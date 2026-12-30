<?php
namespace App\Service;

use App\Model\StockBatch;
use PDO;

/**
 * Alokasi stok per batch (expired terdekat dulu) dengan penguncian baris (SELECT ... FOR UPDATE).
 * Dipakai bersama oleh pembayaran tunai (checkout) dan reservasi QRIS, supaya dua kasir tidak bisa menjual stok yang sama.
 * Stok tersedia = remaining_qty - reservasi aktif milik transaksi LAIN (yang belum lewat waktu).
 * WAJIB dipanggil di dalam transaksi database.
 */
final class StockAllocator
{
    public const MAX_QTY_PER_LINE = 100000;

    /**
     * @param array<int,array{product_id:int,flash?:int,qty:int,price?:float}> $lines
     * @param int|null $excludeTxId reservasi milik transaksi ini tidak dihitung sebagai "terpakai" (saat menyelesaikan transaksi sendiri)
     * @return array<int,array{product_id:int,flash:int,qty:int,price:float,name:string,ref:mixed,alloc:array<int,array{0:int,1:int,2:string}>}>
     */
    public static function allocate(PDO $db, array $lines, ?int $excludeTxId = null): array
    {
        $merged = [];
        foreach ($lines as $l) {
            $pid = (int) ($l['product_id'] ?? 0);
            $flash = !empty($l['flash']) ? 1 : 0;
            $qty = (int) ($l['qty'] ?? 0);
            $price = round((float) ($l['price'] ?? 0), 2);
            if ($pid <= 0 || $qty <= 0 || $qty > self::MAX_QTY_PER_LINE || $price < 0) {
                throw new \InvalidArgumentException('Item keranjang tidak valid.');
            }
            $key = $pid . '|' . $flash . '|' . ($flash ? number_format($price, 2, '.', '') : '0.00');
            if (!isset($merged[$key])) {
                $merged[$key] = ['product_id' => $pid, 'flash' => $flash, 'qty' => 0, 'price' => $price, 'ref' => $l['ref'] ?? null];
            }
            $merged[$key]['qty'] += $qty;   // baris duplikat digabung, tidak dialokasikan dua kali
        }
        if (!$merged) {
            throw new \InvalidArgumentException('Keranjang kosong.');
        }
        // Urutan penguncian konsisten antar-transaksi (mencegah deadlock).
        uasort($merged, fn ($a, $b) => [$a['product_id'], $a['flash'], $a['price']] <=> [$b['product_id'], $b['flash'], $b['price']]);

        $taken = [];
        $out = [];
        $days = StockBatch::NEAR_EXPIRY_DAYS;
        foreach ($merged as $m) {
            $st = $db->prepare('SELECT name, selling_price FROM products WHERE id = ? AND is_active = 1');
            $st->execute([$m['product_id']]);
            $p = $st->fetch();
            if (!$p) {
                throw new \InvalidArgumentException('Item keranjang tidak valid.');
            }
            $expiryRule = $m['flash'] ? 'expiry_date > CURDATE()' : "expiry_date > DATE_ADD(CURDATE(), INTERVAL $days DAY)";
            $priceRule = ($m['flash'] && $m['price'] > 0) ? ' AND flash_sale_price = ?' : '';
            $st = $db->prepare("SELECT id, remaining_qty, unit_cost, flash_sale_price FROM stock_batches
                                 WHERE product_id = ? AND status = 'aktif' AND is_flash_sale = ? AND remaining_qty > 0 AND $expiryRule$priceRule
                                 ORDER BY expiry_date, batch_no FOR UPDATE");
            $args = [$m['product_id'], $m['flash']];
            if ($priceRule !== '') {
                $args[] = $m['price'];
            }
            $st->execute($args);
            $batches = $st->fetchAll();

            $price = (float) $p['selling_price'];
            if ($m['flash']) {
                if (!$batches) {
                    throw new InsufficientStockException('Stok ' . $p['name'] . ' tidak mencukupi.');
                }
                $price = (float) $batches[0]['flash_sale_price'];
                $batches = array_values(array_filter($batches, fn ($b) => (float) $b['flash_sale_price'] === $price));
            }

            $reserved = self::reservedByOthers($db, array_map(fn ($b) => (int) $b['id'], $batches), $excludeTxId);
            $alloc = [];
            $remain = $m['qty'];
            foreach ($batches as $b) {
                $avail = (int) $b['remaining_qty'] - ($reserved[(int) $b['id']] ?? 0) - ($taken[(int) $b['id']] ?? 0);
                if ($avail <= 0) {
                    continue;
                }
                $take = min($avail, $remain);
                $alloc[] = [(int) $b['id'], $take, (string) $b['unit_cost']];
                $taken[(int) $b['id']] = ($taken[(int) $b['id']] ?? 0) + $take;
                $remain -= $take;
                if ($remain <= 0) {
                    break;
                }
            }
            if ($remain > 0) {
                throw new InsufficientStockException('Stok ' . $p['name'] . ' tidak mencukupi.');
            }
            $out[] = ['product_id' => $m['product_id'], 'flash' => $m['flash'], 'qty' => $m['qty'], 'price' => $price, 'name' => (string) $p['name'], 'ref' => $m['ref'], 'alloc' => $alloc];
        }
        return $out;
    }

    /**
     * Jumlah reservasi aktif per batch. Memakai pembacaan terkunci (current read) agar tidak membaca snapshot lama
     * pada isolasi REPEATABLE READ; baris batch sudah terkunci sehingga pembuat reservasi lain pasti sudah commit.
     * @return array<int,int>
     */
    private static function reservedByOthers(PDO $db, array $batchIds, ?int $excludeTxId): array
    {
        if (!$batchIds) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($batchIds), '?'));
        $sql = "SELECT batch_id, SUM(qty) AS q FROM stock_reservations
                 WHERE status = 'active' AND expires_at > NOW() AND batch_id IN ($ph)" . ($excludeTxId !== null ? ' AND transaction_id <> ?' : '') . '
                 GROUP BY batch_id FOR UPDATE';
        $st = $db->prepare($sql);
        $st->execute($excludeTxId !== null ? array_merge($batchIds, [$excludeTxId]) : $batchIds);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['batch_id']] = (int) $r['q'];
        }
        return $out;
    }
}
