<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\View;
use App\Repository\ProductRepository;
use App\Repository\StockRepository;
use App\Repository\SupplierRepository;
use App\Service\StockService;

$user = Auth::require('kepala_toko');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $svc = new StockService();
    try {
        switch ($_POST['action'] ?? '') {
            case 'opname':
                $res = $svc->opnameSession($user['id'], (string) ($_POST['period_label'] ?? ''), $_POST['items'] ?? []);
                \App\Core\Audit::log('stock_opname', 'opname', $res['session_no'], ['jumlah_produk' => $res['count']]);
                flash_set('Sesi stok opname ' . $res['session_no'] . ' tersimpan (' . $res['count'] . ' produk).');
                break;
            case 'add_stock':
                $svc->addStock($user['id'], (int) ($_POST['product_id'] ?? 0), (int) ($_POST['supplier_id'] ?? 0), (string) ($_POST['price'] ?? ''), (int) ($_POST['qty'] ?? 0), (int) ($_POST['per_carton'] ?? 0), (string) ($_POST['expiry'] ?? ''));
                \App\Core\Audit::log('stock_add', 'product', (int) ($_POST['product_id'] ?? 0), \App\Core\Audit::pick($_POST, ['supplier_id', 'price', 'qty', 'expiry']));
                flash_set('Stok berhasil ditambahkan sebagai batch baru.');
                break;
            case 'flash_sale':
                $svc->flashSale($user['id'], (int) ($_POST['batch_id'] ?? 0));
                \App\Core\Audit::log('flash_sale', 'batch', (int) ($_POST['batch_id'] ?? 0));
                flash_set('Flash sale diaktifkan; produk pindah ke keranjang kasir sebagai flash sale.');
                break;
            case 'discard':
                $svc->discard($user['id'], (int) ($_POST['batch_id'] ?? 0));
                \App\Core\Audit::log('batch_discard', 'batch', (int) ($_POST['batch_id'] ?? 0));
                flash_set('Batch expired dibuang dari stok aktif.');
                break;
        }
    } catch (\InvalidArgumentException | \RuntimeException $e) {
        flash_set($e->getMessage(), 'error');
    }
    redirect('kepala/stok.php');
}

$repo = new StockRepository();
$stock = $repo->productStock();
$near = $repo->nearExpiry();
$expired = $repo->expired();
$nearestExpiry = $repo->nearestExpiryByProduct();
$batchDetails = $repo->stockBatchesDetailByProduct();
$batchesByProduct = $repo->activeBatchesByProduct();
$latestCosts = $repo->latestUnitCostByProduct();
$productsList = (new ProductRepository())->listAll();
$suppliers = (new SupplierRepository())->all();

View::header('Stok', View::nav('kepala_toko'), 'stok');
?>
<div class="toolbar">
  <input type="search" id="q" placeholder="Cari nama produk" autocomplete="off">
  <button type="button" data-open="modal-opname">Stok opname</button>
  <button type="button" class="btn-primary" data-open="modal-add-stock">Tambah stok</button>
</div>

<div class="grid-2" style="grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);align-items:start">
<section class="card">
  <h2>Tabel stok</h2>
  <table id="tbl-stock">
    <thead><tr><th>No</th><th>Nama produk</th><th>Kategori</th><th>Stok</th><th>Exp terdekat</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php
      $no = 1;
      $todayDate = new DateTimeImmutable(date('Y-m-d'));
      $nearDays = \App\Model\StockBatch::NEAR_EXPIRY_DAYS;
      foreach ($stock as $r):
        $pid = (int) $r['product_id'];
        $nearExp = $nearestExpiry[$pid] ?? null;
        $nearExpDays = $nearExp !== null ? (int) $todayDate->diff(new DateTimeImmutable($nearExp))->format('%r%a') : null;
        $detailRows = [];
        foreach ($batchDetails[$pid] ?? [] as $b) {
            $dLeft = (int) $b['days_left'];
            if ($dLeft <= 0) {
                $stLabel = 'Expired (belum dibuang)';
                $stClass = 'text-danger';
            } elseif ((int) $b['is_flash_sale'] === 1) {
                $stLabel = 'Flash sale';
                $stClass = 'badge';
            } elseif ($dLeft <= $nearDays) {
                $stLabel = 'Mendekati expired';
                $stClass = 'text-danger';
            } else {
                $stLabel = 'Normal';
                $stClass = 'text-success';
            }
            $detailRows[] = [
                'batch_no'      => (int) $b['batch_no'],
                'supplier'      => (string) $b['supplier_name'],
                'purchase_date' => tanggal($b['purchase_date']),
                'expiry_date'   => tanggal($b['expiry_date']),
                'days_left'     => $dLeft,
                'remaining_qty' => (int) $b['remaining_qty'],
                'unit_cost'     => rupiah((float) $b['unit_cost']),
                'status'        => $stLabel,
                'status_class'  => $stClass,
            ];
        }
    ?>
      <tr data-name="<?= e($r['product_name']) ?>">
        <td><?= $no++ ?></td>
        <td><?= e($r['product_name']) ?></td>
        <td><?= e($r['category_name']) ?></td>
        <td><?= (int) $r['stock'] ?></td>
        <td>
          <?php if ($nearExp === null): ?>
            <span class="muted">-</span>
          <?php elseif ($nearExpDays <= $nearDays): ?>
            <span class="text-danger"><?= e(tanggal($nearExp)) ?></span>
          <?php else: ?>
            <?= e(tanggal($nearExp)) ?>
          <?php endif; ?>
        </td>
        <td>
          <button type="button" class="btn-stock-detail"
            data-product="<?= e($r['product_name']) ?>"
            data-stock="<?= (int) $r['stock'] ?>"
            data-batches="<?= e(json_encode($detailRows, JSON_UNESCAPED_UNICODE)) ?>">Detail</button>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<div class="stack">
<section class="card">
  <h2>Stok mendekati expired (5 hari)</h2>
  <table id="tbl-near">
    <thead><tr><th>No</th><th>Nama produk</th><th>Batch</th><th>Tgl expired</th><th>Stok</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($near as $r): ?>
      <tr>
        <td><?= $no++ ?></td>
        <td><?= e($r['product_name']) ?></td>
        <td>#<?= (int) $r['batch_no'] ?></td>
        <td><?= e(tanggal($r['expiry_date'])) ?></td>
        <td><?= (int) $r['stock'] ?></td>
        <td>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="flash_sale">
            <input type="hidden" name="batch_id" value="<?= (int) $r['batch_id'] ?>">
            <button type="submit">Flash sale</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$near): ?><tr><td colspan="6">Tidak ada stok mendekati expired.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h2>Stok expired</h2>
  <table id="tbl-expired">
    <thead><tr><th>No</th><th>Nama produk</th><th>Batch</th><th>Tgl expired</th><th>Stok</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($expired as $r): ?>
      <tr>
        <td><?= $no++ ?></td>
        <td><?= e($r['product_name']) ?></td>
        <td>#<?= (int) $r['batch_no'] ?></td>
        <td><?= e(tanggal($r['expiry_date'])) ?></td>
        <td><?= (int) $r['stock'] ?></td>
        <td>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="discard">
            <input type="hidden" name="batch_id" value="<?= (int) $r['batch_id'] ?>">
            <button type="submit" data-confirm="Buang stok expired ini?">Buang</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$expired): ?><tr><td colspan="6">Tidak ada stok expired.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>
</div>
</div>

<dialog id="modal-opname" class="opname-modal">
  <h2>Sesi stok opname</h2>
  <form method="post" id="form-opname">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="opname">
    <div class="toolbar" style="margin-bottom:8px">
      <label style="flex:1 1 260px">Tanggal stok opname
        <input type="date" name="period_label" value="<?= e(date('Y-m-d')) ?>" required>
      </label>
      <label style="flex:1 1 220px">Cari produk
        <input type="search" id="op-search" placeholder="Filter nama produk..." autocomplete="off">
      </label>
    </div>
    <p class="muted" style="margin-bottom:6px">Isi <strong>Stok fisik</strong> hanya untuk produk yang dihitung (boleh lebih kecil, sama, atau lebih besar dari stok sistem).</p>
    <div class="opname-scroll">
      <table id="tbl-opname-form">
        <thead><tr><th>No</th><th>Nama produk</th><th>Stok sistem</th><th style="width:130px">Stok fisik</th><th style="width:80px">Selisih</th><th>Catatan</th></tr></thead>
        <tbody>
        <?php $no = 1; foreach ($stock as $r):
          $pid = (int) $r['product_id'];
          $oldStock = (int) $r['stock'];
          $pBatches = $batchesByProduct[$pid] ?? [];
          $lastCost = isset($latestCosts[$pid]) ? (int) round($latestCosts[$pid]) : '';
        ?>
          <tr class="op-row" data-name="<?= e($r['product_name']) ?>" data-pid="<?= $pid ?>" data-old="<?= $oldStock ?>">
            <td><?= $no++ ?></td>
            <td><strong><?= e($r['product_name']) ?></strong></td>
            <td><?= $oldStock ?></td>
            <td><input type="number" class="op-new" name="items[<?= $pid ?>][new_qty]" min="0" step="1" placeholder="-"></td>
            <td class="op-diff muted">-</td>
            <td><input type="text" name="items[<?= $pid ?>][notes]" maxlength="255" placeholder="Catatan alasan"></td>
          </tr>
          <tr class="op-plus-row" data-plus-for="<?= $pid ?>" hidden>
            <td colspan="6">
              <div class="op-plus-box">
                <strong>Penyesuaian stok (+):</strong>
                <label>Tujuan
                  <select name="items[<?= $pid ?>][plus_mode]" class="op-plus-mode" disabled>
                    <?php if ($pBatches): ?><option value="batch">Tambah ke batch aktif</option><?php endif; ?>
                    <option value="new">Buat batch penyesuaian baru</option>
                  </select>
                </label>
                <?php if ($pBatches): ?>
                <label class="op-wrap-batch">Batch
                  <select name="items[<?= $pid ?>][target_batch_id]" class="op-batch-sel" disabled>
                    <?php foreach ($pBatches as $b): ?>
                      <option value="<?= (int) $b['id'] ?>">Batch #<?= (int) $b['batch_no'] ?> (sisa <?= (int) $b['remaining_qty'] ?>, exp <?= e(tanggal($b['expiry_date'])) ?>, modal <?= rupiah($b['unit_cost']) ?>)</option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <?php endif; ?>
                <label class="op-wrap-new" <?= $pBatches ? 'hidden' : '' ?>>Modal/pcs
                  <input type="text" name="items[<?= $pid ?>][new_unit_cost]" class="op-new-cost" inputmode="numeric" data-rupiah-input value="<?= e($lastCost !== '' ? number_format($lastCost, 0, ',', '.') : '') ?>" placeholder="0" disabled>
                </label>
                <label class="op-wrap-new" <?= $pBatches ? 'hidden' : '' ?>>Expired
                  <input type="date" name="items[<?= $pid ?>][new_expiry]" class="op-new-exp" min="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" disabled>
                </label>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="minus-foot" style="margin-top:8px;padding-top:12px">
      <span class="muted" id="op-summary">0 produk diisi</span>
      <div class="row-actions">
        <button type="button" data-close>Batal</button>
        <button type="submit" class="btn-primary" id="btn-save-opname" disabled>Simpan sesi opname</button>
      </div>
    </div>
  </form>
</dialog>

<dialog id="modal-add-stock">
  <h2>Tambah stok</h2>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_stock">
    <div style="margin:0 0 12px"><label>Nama produk</label>
      <div class="ss" data-select-search>
        <input type="hidden" name="product_id" required>
        <button type="button" class="ss-btn is-placeholder">Pilih produk</button>
        <div class="ss-panel" hidden>
          <input type="search" class="ss-search" placeholder="Cari kode / nama produk..." autocomplete="off">
          <div class="ss-list">
            <?php foreach ($productsList as $p): ?>
              <button type="button" class="ss-opt" data-val="<?= (int) $p['id'] ?>" data-label="<?= e($p['code'] . ' - ' . $p['name']) ?>"><?= e($p['code'] . ' - ' . $p['name']) ?></button>
            <?php endforeach; ?>
          </div>
          <div class="ss-empty" hidden>Produk tidak ditemukan.</div>
        </div>
      </div>
    </div>
    <div style="margin:0 0 12px"><label>Supplier</label>
      <div class="ss" data-select-search>
        <input type="hidden" name="supplier_id" id="as-supplier-id" required>
        <button type="button" class="ss-btn is-placeholder">Pilih supplier</button>
        <div class="ss-panel" hidden>
          <input type="search" class="ss-search" placeholder="Cari kode / nama supplier..." autocomplete="off">
          <div class="ss-list">
            <?php foreach ($suppliers as $s): ?>
              <button type="button" class="ss-opt" data-val="<?= (int) $s['id'] ?>" data-label="<?= e($s['code'] . ' - ' . $s['name']) ?>"><?= e($s['code'] . ' - ' . $s['name']) ?></button>
            <?php endforeach; ?>
          </div>
          <div class="ss-empty" hidden>Supplier tidak ditemukan.</div>
        </div>
      </div>
    </div>
    <p><label>Harga beli/karton<br><input type="text" name="price" id="as-price" inputmode="numeric" data-rupiah-input required></label></p>
    <p><label>QTY<br><input type="number" name="qty" id="as-qty" min="1" step="1" required></label></p>
    <p><label>QTY/karton<br><input type="number" name="per_carton" min="1" step="1" required></label></p>
    <p><label>Tanggal expired<br><input type="date" name="expiry" min="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" required></label></p>
    <p><label>Total harga<br><input type="text" id="as-total" readonly value="Rp 0"></label></p>
    <p class="actions"><button type="submit" class="btn-primary">Simpan stok</button> <button type="button" data-close>Batal</button></p>
  </form>
</dialog>

<dialog id="modal-stock-detail" class="opname-modal">
  <h2 id="sd-title">Detail Batch Stok</h2>
  <p id="sd-meta" class="muted"></p>
  <div class="opname-scroll">
    <table>
      <thead>
        <tr><th>No</th><th>Batch</th><th>Supplier</th><th>Tgl beli</th><th>Tgl expired</th><th>Sisa hari</th><th>Sisa stok</th><th>Modal/pcs</th><th>Status</th></tr>
      </thead>
      <tbody id="sd-body"></tbody>
    </table>
  </div>
  <p class="actions"><button type="button" data-close>Tutup</button></p>
</dialog>

<script>
  bindFilter('#tbl-stock tbody tr', [{ el: document.getElementById('q'), attr: 'name', type: 'text' }]);
  paginateTable('#tbl-stock', 10);
  paginateTable('#tbl-near', 10);
  paginateTable('#tbl-expired', 10);

  // Logika form sesi stok opname (banyak produk, selisih -, 0, +, penyesuaian batch).
  function syncPlusBox(plusRow, isPlus) {
    var modeSel = plusRow.querySelector('.op-plus-mode');
    var batchWrap = plusRow.querySelector('.op-wrap-batch');
    var batchSel = plusRow.querySelector('.op-batch-sel');
    var newWraps = plusRow.querySelectorAll('.op-wrap-new');
    var newCost = plusRow.querySelector('.op-new-cost');
    var newExp = plusRow.querySelector('.op-new-exp');
    plusRow.dataset.activePlus = isPlus ? '1' : '0';

    if (!isPlus) {
      modeSel.disabled = true;
      if (batchSel) { batchSel.disabled = true; }
      if (newCost) { newCost.disabled = true; newCost.required = false; }
      if (newExp) { newExp.disabled = true; newExp.required = false; }
      return;
    }
    modeSel.disabled = false;
    var isNew = modeSel.value === 'new';
    if (batchWrap && batchSel) {
      batchWrap.hidden = isNew;
      batchSel.disabled = isNew;
    }
    newWraps.forEach(function (w) { w.hidden = !isNew; });
    if (newCost) { newCost.disabled = !isNew; newCost.required = isNew; }
    if (newExp) { newExp.disabled = !isNew; newExp.required = isNew; }
  }

  function refreshOpnameRows() {
    var q = (document.getElementById('op-search').value || '').trim().toLowerCase();
    var count = 0;
    document.querySelectorAll('#tbl-opname-form .op-row').forEach(function (row) {
      var pid = row.dataset.pid;
      var oldQ = parseInt(row.dataset.old, 10) || 0;
      var inp = row.querySelector('.op-new');
      var diffEl = row.querySelector('.op-diff');
      var plusRow = document.querySelector('#tbl-opname-form .op-plus-row[data-plus-for="' + pid + '"]');
      var match = !q || (row.dataset.name || '').toLowerCase().indexOf(q) !== -1;
      row.hidden = !match;

      var val = inp.value.trim();
      if (val === '') {
        diffEl.textContent = '-';
        diffEl.className = 'op-diff muted';
        syncPlusBox(plusRow, false);
        plusRow.hidden = true;
      } else {
        count++;
        var diff = (parseInt(val, 10) || 0) - oldQ;
        if (diff < 0) {
          diffEl.textContent = String(diff);
          diffEl.className = 'op-diff text-danger';
          syncPlusBox(plusRow, false);
          plusRow.hidden = true;
        } else if (diff === 0) {
          diffEl.textContent = '0';
          diffEl.className = 'op-diff muted';
          syncPlusBox(plusRow, false);
          plusRow.hidden = true;
        } else {
          diffEl.textContent = '+' + diff;
          diffEl.className = 'op-diff text-success';
          syncPlusBox(plusRow, true);
          plusRow.hidden = !match;
        }
      }
    });
    document.getElementById('op-summary').textContent = count + ' produk diisi';
    document.getElementById('btn-save-opname').disabled = count === 0;
  }

  document.getElementById('op-search').addEventListener('input', refreshOpnameRows);
  document.querySelectorAll('#tbl-opname-form .op-new').forEach(function (inp) {
    inp.addEventListener('input', refreshOpnameRows);
  });
  document.querySelectorAll('#tbl-opname-form .op-plus-mode').forEach(function (sel) {
    sel.addEventListener('change', function () {
      var plusRow = sel.closest('.op-plus-row');
      syncPlusBox(plusRow, plusRow.dataset.activePlus === '1');
    });
  });

  // Total harga = harga beli/karton x QTY.
  function calcTotal() {
    var p = parseRibuan(document.getElementById('as-price').value);
    var q = parseInt(document.getElementById('as-qty').value, 10) || 0;
    document.getElementById('as-total').value = rupiah(p * q);
  }
  document.getElementById('as-price').addEventListener('input', calcTotal);
  document.getElementById('as-qty').addEventListener('input', calcTotal);

  var asSup = document.getElementById('as-supplier-id'), prevSup = '';
  asSup.addEventListener('change', function () {
    if (prevSup && asSup.value !== prevSup) {
      document.getElementById('as-price').value = '';
      calcTotal();
    }
    prevSup = asSup.value;
  });

  // Modal detail batch per produk di Tabel stok.
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('.btn-stock-detail');
    if (!btn) return;
    var dlg = document.getElementById('modal-stock-detail');
    var batches = [];
    try { batches = JSON.parse(btn.dataset.batches || '[]'); } catch (e) {}

    document.getElementById('sd-title').textContent = 'Detail Batch: ' + (btn.dataset.product || '');
    document.getElementById('sd-meta').textContent = 'Total stok aktif: ' + (btn.dataset.stock || '0') + ' pcs (' + batches.length + ' batch aktif)';

    var tbody = document.getElementById('sd-body');
    tbody.innerHTML = '';
    if (!batches.length) {
      var trEmpty = document.createElement('tr');
      var tdEmpty = document.createElement('td');
      tdEmpty.colSpan = 9;
      tdEmpty.className = 'muted';
      tdEmpty.textContent = 'Tidak ada batch aktif bersisa stok.';
      trEmpty.appendChild(tdEmpty);
      tbody.appendChild(trEmpty);
    } else {
      batches.forEach(function (b, idx) {
        var tr = document.createElement('tr');
        var dLeft = Number(b.days_left);
        var sisaText = dLeft < 0 ? ('Lewat ' + Math.abs(dLeft) + ' hr') : (dLeft === 0 ? 'Hari ini' : (dLeft + ' hr'));
        var cells = [
          String(idx + 1),
          '#' + b.batch_no,
          b.supplier,
          b.purchase_date,
          b.expiry_date,
          sisaText,
          String(b.remaining_qty),
          b.unit_cost
        ];
        cells.forEach(function (val) {
          var td = document.createElement('td');
          td.textContent = val;
          tr.appendChild(td);
        });
        var tdStatus = document.createElement('td');
        var span = document.createElement('span');
        span.className = b.status_class || '';
        span.textContent = b.status;
        tdStatus.appendChild(span);
        tr.appendChild(tdStatus);
        tbody.appendChild(tr);
      });
    }
    dlg.showModal();
  });
</script>
<?php View::footer();
