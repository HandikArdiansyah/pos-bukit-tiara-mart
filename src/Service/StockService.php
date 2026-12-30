<?php
namespace App\Service;

use App\Core\Numbering;
use App\Model\StockBatch;
use PDO;

/** Aturan bisnis stok: tambah stok (batch), flash sale, buang expired, stok opname, ganti kerugian. */
final class StockService extends BaseService
{
    /** Tambah stok = 1 baris batch baru (batch 1, 2, ... berada di baris berbeda; juga riwayat pembelian). */
    public function addStock(int $userId, int $productId, int $supplierId, float|string $price, int $qty, int $perCarton, string $expiry): void
    {
        if (is_string($price)) {
            $clean = str_replace(['.', ' '], '', trim($price));
            $price = preg_match('/^\d+$/', $clean) ? (float) $clean : -1;
        }
        $d = \DateTime::createFromFormat('Y-m-d', $expiry);
        if ($productId <= 0 || $supplierId <= 0 || $price < 0 || $qty <= 0 || $perCarton <= 0 || !$d || $d->format('Y-m-d') !== $expiry) {
            throw new \InvalidArgumentException('Data tambah stok (termasuk supplier) wajib diisi dengan benar.');
        }
        if ($expiry <= date('Y-m-d')) {
            throw new \InvalidArgumentException('Tanggal expired harus lebih dari hari ini.');
        }
        $this->tx(function (PDO $db) use ($userId, $productId, $supplierId, $price, $qty, $perCarton, $expiry) {
            $st = $db->prepare('SELECT id FROM products WHERE id = ? AND is_active = 1 FOR UPDATE');
            $st->execute([$productId]);
            if (!$st->fetch()) {
                throw new \InvalidArgumentException('Produk tidak ditemukan.');
            }
            $stSup = $db->prepare('SELECT id FROM suppliers WHERE id = ? AND is_active = 1');
            $stSup->execute([$supplierId]);
            if (!$stSup->fetch()) {
                throw new \InvalidArgumentException('Supplier tidak valid atau tidak aktif.');
            }
            $st = $db->prepare('SELECT COALESCE(MAX(batch_no), 0) + 1 FROM stock_batches WHERE product_id = ?');
            $st->execute([$productId]);
            $batchNo = (int) $st->fetchColumn();
            // total_price = harga beli/karton x QTY (kolom generated di database).
            $db->prepare(
                'INSERT INTO stock_batches (product_id, supplier_id, batch_no, purchase_date, purchase_price_per_carton, qty, qty_per_carton, remaining_qty, expiry_date, created_by)
                 VALUES (?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, ?)'
            )->execute([$productId, $supplierId, $batchNo, $price, $qty, $perCarton, $qty * $perCarton, $expiry, $userId]);
        });
    }

    /** Flash sale: harga flash sale = harga modal (unit_cost) batch yang mendekati expired. */
    public function flashSale(int $userId, int $batchId): void
    {
        $this->tx(function (PDO $db) use ($userId, $batchId) {
            $b = $this->lockBatch($db, $batchId);
            if ($b->status !== 'aktif' || $b->remaining_qty <= 0 || !$b->isNearExpiry()) {
                throw new \InvalidArgumentException('Batch tidak berada di daftar stok mendekati expired.');
            }
            if ($b->is_flash_sale) {
                throw new \InvalidArgumentException('Batch ini sudah flash sale.');
            }
            $db->prepare('UPDATE stock_batches SET is_flash_sale = 1, flash_sale_price = ?, flash_sale_at = NOW(), flash_sale_by = ? WHERE id = ?')
               ->execute([round($b->unit_cost, 0), $userId, $batchId]);
        });
    }

    /** Buang batch expired: keluar dari stok aktif, tercatat sebagai kerugian asset. */
    public function discard(int $userId, int $batchId): void
    {
        $this->tx(function (PDO $db) use ($userId, $batchId) {
            $b = $this->lockBatch($db, $batchId);
            if ($b->status !== 'aktif' || $b->remaining_qty <= 0 || !$b->isExpired()) {
                throw new \InvalidArgumentException('Batch tidak berada di daftar stok expired.');
            }
            $db->prepare("UPDATE stock_batches SET status = 'dibuang' WHERE id = ?")->execute([$batchId]);
            $db->prepare('INSERT INTO batch_discards (batch_id, discarded_qty, unit_cost, loss_value, discarded_by) VALUES (?, ?, ?, ?, ?)')
               ->execute([$batchId, $b->remaining_qty, $b->unit_cost, round($b->remaining_qty * $b->unit_cost, 2), $userId]);
        });
    }

    /**
     * Sesi stok opname (banyak produk sekaligus, selisih boleh minus, cocok/0, atau plus).
     * @return array{session_no:string,count:int}
     */
    public function opnameSession(int $userId, string $periodLabel, array $entries): array
    {
        $periodLabel = trim($periodLabel);
        $pd = \DateTime::createFromFormat('Y-m-d', $periodLabel);
        if (!$pd || $pd->format('Y-m-d') !== $periodLabel) {
            throw new \InvalidArgumentException('Tanggal stok opname tidak valid.');
        }
        $selected = [];
        foreach ($entries as $pid => $e) {
            $rawQty = trim((string) ($e['new_qty'] ?? ''));
            if ($rawQty === '') {
                continue;
            }
            if (!preg_match('/^\d+$/', $rawQty)) {
                throw new \InvalidArgumentException('Stok fisik harus berupa bilangan bulat >= 0.');
            }
            $selected[] = [
                'product_id'      => (int) ($e['product_id'] ?? $pid),
                'new_qty'         => (int) $rawQty,
                'notes'           => trim((string) ($e['notes'] ?? '')) ?: null,
                'plus_mode'       => ($e['plus_mode'] ?? 'batch') === 'new' ? 'new' : 'batch',
                'target_batch_id' => (int) ($e['target_batch_id'] ?? 0),
                'new_unit_cost'   => (string) ($e['new_unit_cost'] ?? ''),
                'new_expiry'      => trim((string) ($e['new_expiry'] ?? '')),
            ];
        }
        if (!$selected) {
            throw new \InvalidArgumentException('Isi minimal satu stok fisik produk untuk disimpan.');
        }

        return $this->tx(function (PDO $db) use ($userId, $periodLabel, $selected) {
            $prefix = 'SOP-' . date('Ymd') . '-';
            $stNo = $db->prepare('SELECT COALESCE(MAX(CAST(SUBSTRING(session_no, ?) AS UNSIGNED)), 0) + 1 FROM stock_opnames WHERE session_no LIKE ? FOR UPDATE');
            $stNo->execute([strlen($prefix) + 1, $prefix . '%']);
            $sessionNo = $prefix . str_pad((string) $stNo->fetchColumn(), 3, '0', STR_PAD_LEFT);

            foreach ($selected as $row) {
                $pid = $row['product_id'];
                $newQty = $row['new_qty'];
                $st = $db->prepare('SELECT id, name FROM products WHERE id = ? AND is_active = 1 FOR UPDATE');
                $st->execute([$pid]);
                $prod = $st->fetch();
                if (!$prod) {
                    throw new \InvalidArgumentException('Produk tidak ditemukan.');
                }

                $st = $db->prepare("SELECT * FROM stock_batches WHERE product_id = ? AND status = 'aktif' ORDER BY expiry_date, batch_no FOR UPDATE");
                $st->execute([$pid]);
                $batches = array_map([StockBatch::class, 'fromRow'], $st->fetchAll());
                $old = array_sum(array_map(fn (StockBatch $b) => $b->remaining_qty, $batches));
                $diff = $newQty - $old;

                $insOp = $db->prepare('INSERT INTO stock_opnames (session_no, period_label, product_id, old_qty, new_qty, unit_price, loss_value, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');

                if ($diff < 0) {
                    $need = abs($diff);
                    $remain = $need;
                    $alloc = [];
                    $loss = 0.0;
                    foreach ($batches as $b) {
                        if ($remain <= 0) {
                            break;
                        }
                        $take = min($b->remaining_qty, $remain);
                        if ($take > 0) {
                            $alloc[] = [$b, $take];
                            $loss += $take * $b->unit_cost;
                            $remain -= $take;
                        }
                    }
                    $loss = round($loss, 2);
                    $insOp->execute([$sessionNo, $periodLabel, $pid, $old, $newQty, $loss / $need, $loss, $row['notes'], $userId]);
                    $opnameId = (int) $db->lastInsertId();
                    foreach ($alloc as [$b, $take]) {
                        $db->prepare('INSERT INTO stock_opname_batches (opname_id, batch_id, qty, unit_cost) VALUES (?, ?, ?, ?)')
                           ->execute([$opnameId, $b->id, $take, $b->unit_cost]);
                        $db->prepare('UPDATE stock_batches SET remaining_qty = remaining_qty - ? WHERE id = ?')->execute([$take, $b->id]);
                    }
                } elseif ($diff === 0) {
                    $insOp->execute([$sessionNo, $periodLabel, $pid, $old, $newQty, 0, 0, $row['notes'], $userId]);
                } else {
                    if ($row['plus_mode'] === 'batch') {
                        $target = null;
                        foreach ($batches as $b) {
                            if ($b->id === $row['target_batch_id'] && $b->remaining_qty > 0 && !$b->isExpired()) {
                                $target = $b;
                                break;
                            }
                        }
                        if ($target === null) {
                            throw new \InvalidArgumentException('Pilih batch tujuan yang masih aktif/belum expired atau buat batch penyesuaian baru untuk ' . $prod['name'] . '.');
                        }
                        $db->prepare('UPDATE stock_batches SET remaining_qty = remaining_qty + ? WHERE id = ?')->execute([$diff, $target->id]);
                        $insOp->execute([$sessionNo, $periodLabel, $pid, $old, $newQty, $target->unit_cost, 0, $row['notes'], $userId]);
                        $opnameId = (int) $db->lastInsertId();
                        $db->prepare('INSERT INTO stock_opname_batches (opname_id, batch_id, qty, unit_cost) VALUES (?, ?, ?, ?)')
                           ->execute([$opnameId, $target->id, $diff, $target->unit_cost]);
                    } else {
                        $cleanCost = str_replace(['.', ' '], '', $row['new_unit_cost']);
                        if (!preg_match('/^\d+$/', $cleanCost)) {
                            throw new \InvalidArgumentException('Harga modal satuan batch penyesuaian wajib diisi untuk ' . $prod['name'] . '.');
                        }
                        $unitCost = (float) $cleanCost;
                        $exp = $row['new_expiry'];
                        $d = \DateTime::createFromFormat('Y-m-d', $exp);
                        if (!$d || $d->format('Y-m-d') !== $exp) {
                            throw new \InvalidArgumentException('Tanggal expired batch penyesuaian tidak valid untuk ' . $prod['name'] . '.');
                        }
                        if ($exp <= date('Y-m-d')) {
                            throw new \InvalidArgumentException('Tanggal expired batch penyesuaian harus lebih dari hari ini untuk ' . $prod['name'] . '.');
                        }
                        $stB = $db->prepare('SELECT COALESCE(MAX(batch_no), 0) + 1 FROM stock_batches WHERE product_id = ?');
                        $stB->execute([$pid]);
                        $batchNo = (int) $stB->fetchColumn();
                        $db->prepare(
                            "INSERT INTO stock_batches (product_id, batch_no, purchase_date, purchase_price_per_carton, qty, qty_per_carton, remaining_qty, expiry_date, source, created_by)
                             VALUES (?, ?, CURDATE(), ?, ?, 1, ?, ?, 'opname', ?)"
                        )->execute([$pid, $batchNo, $unitCost, $diff, $diff, $exp, $userId]);
                        $newBatchId = (int) $db->lastInsertId();
                        $insOp->execute([$sessionNo, $periodLabel, $pid, $old, $newQty, $unitCost, 0, $row['notes'], $userId]);
                        $opnameId = (int) $db->lastInsertId();
                        $db->prepare('INSERT INTO stock_opname_batches (opname_id, batch_id, qty, unit_cost) VALUES (?, ?, ?, ?)')
                           ->execute([$opnameId, $newBatchId, $diff, $unitCost]);
                    }
                }
            }

            return ['session_no' => $sessionNo, 'count' => count($selected)];
        });
    }

    /** Kepala toko menekan 'ganti kerugian': semua opname minus yang belum diganti diteruskan ke manager. */
    public function requestCompensation(int $userId): int
    {
        $st = $this->db->prepare("UPDATE stock_opnames SET compensation_status = 'diganti', compensation_requested_at = NOW(), compensation_requested_by = ? WHERE diff_qty < 0 AND compensation_status = 'belum'");
        $st->execute([$userId]);
        return $st->rowCount();
    }

    /** Manager menekan 'konfirmasi': card hilang & status opname minus menjadi dikonfirmasi. */
    public function confirmCompensation(int $managerId): array
    {
        return $this->tx(function (PDO $db) use ($managerId) {
            $rows = $db->query("SELECT id, loss_value FROM stock_opnames WHERE diff_qty < 0 AND compensation_status = 'diganti' AND manager_confirmation = 'belum' FOR UPDATE")->fetchAll();
            $total = 0.0;
            foreach ($rows as $r) {
                $db->prepare("UPDATE stock_opnames SET manager_confirmation = 'dikonfirmasi', confirmed_at = NOW(), confirmed_by = ? WHERE id = ?")
                   ->execute([$managerId, $r['id']]);
                $db->prepare("INSERT INTO transactions (receipt_no, transaction_type, status, cashier_id, opname_id, total_amount, transacted_at, completed_at)
                              VALUES (?, 'opname_ganti_rugi', 'selesai', NULL, ?, ?, NOW(), NOW())")
                   ->execute([Numbering::receipt($db, 'OPG'), $r['id'], $r['loss_value']]);
                $total += (float) $r['loss_value'];
            }
            return ['count' => count($rows), 'total' => $total];
        });
    }

    private function lockBatch(PDO $db, int $id): StockBatch
    {
        $st = $db->prepare('SELECT * FROM stock_batches WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $r = $st->fetch();
        if (!$r) {
            throw new \InvalidArgumentException('Batch tidak ditemukan.');
        }
        return StockBatch::fromRow($r);
    }
}
