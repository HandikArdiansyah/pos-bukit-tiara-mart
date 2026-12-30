<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\View;
use App\Repository\CategoryRepository;
use App\Repository\ShiftRepository;
use App\Repository\StockRepository;
use App\Repository\TransactionRepository;
use App\Repository\UserRepository;
use App\Service\ShiftService;

$user = Auth::require('kepala_toko');

// Konfirmasi tutup shift: kasir keluar dari sistem dan tidak bisa login lagi di hari yang sama.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_shift') {
    csrf_verify();
    try {
        (new ShiftService())->confirm((int) ($_POST['shift_id'] ?? 0), $user['id']);
        \App\Core\Audit::log('shift_confirm', 'shift', (int) ($_POST['shift_id'] ?? 0));
        flash_set('Tutup shift dikonfirmasi.');
    } catch (\RuntimeException $e) {
        flash_set($e->getMessage(), 'error');
    }
    redirect('kepala/transaksi.php');
}

$txRepo = new TransactionRepository();
$history = $txRepo->history(null, null);   // difilter di browser (rentang tanggal, dll.)
$txDetails = $txRepo->detailsForIds(array_column($history, 'transaction_id'));
$shifts = (new ShiftRepository())->pending();
$kasirs = (new UserRepository())->kasirList();
$categories = (new CategoryRepository())->all();
$stockRepo = new StockRepository();
$purchases = $stockRepo->purchaseHistory();
$opnames = $stockRepo->opnameHistory();

View::header('Transaksi', View::nav('kepala_toko'), 'transaksi');
?>
<section>
  <h2>Tutup shift</h2>
  <table>
    <thead><tr><th>Nama kasir</th><th>Uang yang disetor</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php foreach ($shifts as $s): ?>
      <tr>
        <td><?= e($s['username']) ?></td>
        <td><?= rupiah($s['cash_deposited']) ?></td>
        <td>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="confirm_shift">
            <input type="hidden" name="shift_id" value="<?= (int) $s['id'] ?>">
            <button type="submit" data-confirm="Konfirmasi tutup shift kasir ini?">Konfirmasi</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$shifts): ?><tr><td colspan="3">Tidak ada tutup shift yang menunggu.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>

<div class="tabs" role="tablist">
  <button type="button" class="tab-btn is-active" data-tab="tab-history">Riwayat transaksi</button>
  <button type="button" class="tab-btn" data-tab="tab-purchase">Riwayat pembelian stok</button>
  <button type="button" class="tab-btn" data-tab="tab-opname">Riwayat stok opname</button>
</div>

<section id="tab-history" class="tab-panel">
  <h2>Riwayat transaksi</h2>
  <div class="toolbar">
    <input type="search" id="q-receipt" placeholder="Cari no struk" autocomplete="off">
    <input type="text" id="h-range" class="date-btn" placeholder="Pilih rentang tanggal" autocomplete="off">
    <select id="f-method">
      <option value="">Semua metode</option>
      <option value="qris">qris</option>
      <option value="tunai">cash</option>
    </select>
    <select id="f-kasir">
      <option value="">Semua Kasir</option>
      <?php foreach ($kasirs as $k): ?><option value="<?= e($k['username']) ?>"><?= e($k['username']) ?></option><?php endforeach; ?>
    </select>
  </div>
  <p id="history-summary" class="muted" style="margin:0 0 12px"></p>
  <div class="table-scroll"><table id="tbl-history">
    <thead><tr><th>No</th><th>No struk</th><th>Tanggal</th><th>Waktu</th><th>Kasir</th><th>Metode</th><th>Total</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($history as $r):
      $tid = (int) $r['transaction_id'];
      $d = $txDetails[$tid] ?? ['amount_received' => $r['total_amount'], 'change_amount' => 0, 'cogs' => 0, 'items' => []];
      $profit = (float) $r['total_amount'] - (float) $d['cogs'];
      $payload = [
        'receipt_no' => $r['receipt_no'],
        'date_label' => tanggal($r['tx_date']),
        'time_label' => jam($r['tx_time']),
        'cashier'    => $r['cashier_label'],
        'method'     => method_label($r['method']),
        'total'      => rupiah($r['total_amount']),
        'received'   => rupiah($d['amount_received']),
        'change'     => rupiah($d['change_amount']),
        'cogs'       => rupiah($d['cogs']),
        'profit'     => rupiah($profit),
        'items'      => array_map(fn ($it, $i) => [
          'no'       => $i + 1,
          'code'     => $it['code'],
          'name'     => $it['name'] . ($it['is_flash_sale'] ? ' (flash sale)' : ''),
          'qty'      => $it['qty'],
          'price'    => rupiah($it['unit_price']),
          'subtotal' => rupiah($it['subtotal']),
        ], $d['items'], array_keys($d['items'])),
      ];
    ?>
      <tr data-receipt="<?= e($r['receipt_no']) ?>" data-date="<?= e($r['tx_date']) ?>" data-method="<?= e($r['method']) ?>" data-kasir="<?= e($r['cashier_label']) ?>" data-total="<?= (float) $r['total_amount'] ?>">
        <td><?= $no++ ?></td>
        <td><?= e($r['receipt_no']) ?></td>
        <td><?= e(tanggal($r['tx_date'])) ?></td>
        <td><?= e(jam($r['tx_time'])) ?></td>
        <td><?= e($r['cashier_label']) ?></td>
        <td><?= e(method_label($r['method'])) ?></td>
        <td><?= rupiah($r['total_amount']) ?></td>
        <td><button type="button" class="btn-tx-detail" data-detail="<?= e(json_encode($payload)) ?>">Detail</button></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>

<section id="tab-purchase" class="tab-panel" hidden>
  <h2>Riwayat pembelian stok</h2>
  <div class="toolbar">
    <input type="search" id="q-product" placeholder="Cari produk / supplier" autocomplete="off">
    <select id="f-cat">
      <option value="">Semua Kategori</option>
      <?php foreach ($categories as $c): ?><option value="<?= e($c['name']) ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
    </select>
    <input type="text" id="p-range" class="date-btn" placeholder="Pilih rentang tanggal" autocomplete="off">
  </div>
  <div class="table-scroll"><table id="tbl-purchase">
    <thead>
      <tr><th>No</th><th>Tanggal beli</th><th>Produk</th><th>Kategori</th><th>Supplier</th><th>Batch</th><th>QTY</th><th>Total harga</th><th>Aksi</th></tr>
    </thead>
    <tbody>
    <?php $no = 1; foreach ($purchases as $r):
      $supLabel = $r['supplier_name'] ? (($r['supplier_code'] ? $r['supplier_code'] . ' - ' : '') . $r['supplier_name']) : '-';
      $statusBatch = $r['batch_status'] === 'dibuang'
        ? 'Dibuang'
        : ((int) $r['is_flash_sale'] === 1 ? 'Aktif (Flash sale ' . rupiah($r['flash_sale_price']) . ')' : 'Aktif');
      $pPayload = [
        'purchase_date'   => tanggal($r['purchase_date']),
        'product'         => ($r['product_code'] ? $r['product_code'] . ' - ' : '') . $r['product_name'],
        'category'        => $r['category_name'],
        'batch_no'        => 'Batch #' . (int) $r['batch_no'],
        'expiry_date'     => tanggal($r['expiry_date']),
        'created_by'      => $r['created_by_name'] ?: '-',
        'price_carton'    => rupiah($r['purchase_price_per_carton']),
        'qty'             => (int) $r['qty'] . ' karton',
        'per_carton'      => (int) $r['qty_per_carton'] . ' pcs',
        'initial_qty'     => (int) $r['initial_qty'] . ' pcs',
        'remaining_qty'   => (int) $r['remaining_qty'] . ' pcs',
        'unit_cost'       => rupiah($r['unit_cost']),
        'total_price'     => rupiah($r['total_price']),
        'batch_status'    => $statusBatch,
        'supplier'        => $supLabel,
        'supplier_phone'  => $r['supplier_phone'] ?: '-',
        'supplier_email'  => $r['supplier_email'] ?: '-',
        'supplier_addr'   => $r['supplier_address'] ?: '-',
      ];
    ?>
      <tr data-name="<?= e(($r['product_code'] ?? '') . ' ' . $r['product_name'] . ' ' . ($r['supplier_name'] ?? '')) ?>" data-cat="<?= e($r['category_name']) ?>" data-date="<?= e($r['purchase_date']) ?>">
        <td><?= $no++ ?></td>
        <td><?= e(tanggal($r['purchase_date'])) ?></td>
        <td><?= e($r['product_name']) ?></td>
        <td><?= e($r['category_name']) ?></td>
        <td><?= e($r['supplier_name'] ?: '-') ?></td>
        <td><?= (int) $r['batch_no'] ?></td>
        <td><?= (int) $r['qty'] ?></td>
        <td><?= rupiah($r['total_price']) ?></td>
        <td><button type="button" class="btn-purchase-detail" data-detail="<?= e(json_encode($pPayload)) ?>">Detail</button></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$purchases): ?><tr><td colspan="9">Belum ada riwayat pembelian stok.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>

<section id="tab-opname" class="tab-panel" hidden>
  <h2>Riwayat stok opname</h2>
  <div class="toolbar">
    <input type="search" id="q-opname" placeholder="Cari no sesi / produk / tanggal" autocomplete="off">
    <input type="text" id="o-range" class="date-btn" placeholder="Pilih rentang tanggal" autocomplete="off">
  </div>
  <?php
    $opSessions = [];
    foreach ($opnames as $r) {
      $key = $r['session_no'] ?: ('SOP-' . $r['opname_id']);
      $opDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($r['period_label'] ?? '')) ? $r['period_label'] : $r['opname_date'];
      if (!isset($opSessions[$key])) {
        $opSessions[$key] = [
          'session_no'   => $key,
          'opname_date'  => $opDate,
          'date_label'   => tanggal($opDate),
          'created_by'   => $r['created_by_name'] ?: '-',
          'total_loss'   => 0.0,
          'search_terms' => [$key, tanggal($opDate), $opDate],
          'items'        => [],
        ];
      }
      $diff = (int) $r['diff_qty'];
      $diffText = $diff > 0 ? '+' . $diff : (string) $diff;
      $kind = $diff < 0 ? 'minus' : ($diff > 0 ? 'plus' : 'cocok');
      $statusText = $diff < 0
        ? ($r['manager_confirmation'] === 'dikonfirmasi' ? 'Sudah diganti' : ($r['compensation_status'] === 'diganti' ? 'Menunggu manager' : 'Belum diganti'))
        : ($diff > 0 ? 'Penyesuaian (+)' : 'Cocok');
      $opSessions[$key]['total_loss'] += (float) $r['loss_value'];
      $opSessions[$key]['search_terms'][] = (string) $r['product_name'];
      $opSessions[$key]['items'][] = [
        'no'           => count($opSessions[$key]['items']) + 1,
        'session_no'   => $key,
        'date_label'   => tanggal($opDate),
        'product_name' => $r['product_name'],
        'old_qty'      => (int) $r['old_qty'],
        'new_qty'      => (int) $r['new_qty'],
        'diff_text'    => $diffText,
        'kind'         => $kind,
        'loss_text'    => rupiah($r['loss_value']),
        'notes'        => $r['notes'] ?: '-',
        'status'       => $statusText,
      ];
    }
  ?>
  <div class="table-scroll"><table id="tbl-opname">
    <thead>
      <tr><th>No</th><th>No sesi</th><th>Tanggal stok opname</th><th>Jumlah produk</th><th>Total kerugian</th><th>Petugas</th><th>Aksi</th></tr>
    </thead>
    <tbody>
    <?php $no = 1; foreach ($opSessions as $s): ?>
      <tr data-search="<?= e(implode(' ', $s['search_terms'])) ?>" data-date="<?= e($s['opname_date']) ?>">
        <td><?= $no++ ?></td>
        <td><?= e($s['session_no']) ?></td>
        <td><?= e($s['date_label']) ?></td>
        <td><?= count($s['items']) ?> produk</td>
        <td><?= rupiah($s['total_loss']) ?></td>
        <td><?= e($s['created_by']) ?></td>
        <td>
          <button type="button" class="btn-opname-detail" data-detail="<?= e(json_encode(['session_no' => $s['session_no'], 'date_label' => $s['date_label'], 'created_by' => $s['created_by'], 'items' => $s['items']])) ?>">Detail</button>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$opSessions): ?><tr><td colspan="7">Belum ada aktivitas stok opname.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>

<dialog id="modal-opname-detail" class="opname-modal">
  <h2>Detail stok opname <span id="opd-title"></span></h2>
  <p class="muted" id="opd-meta"></p>
  <div class="opname-scroll">
    <table>
      <thead>
        <tr><th>No</th><th>No sesi</th><th>Tanggal</th><th>Nama produk</th><th>Sistem</th><th>Fisik</th><th>Selisih</th><th>Kerugian</th><th>Catatan</th><th>Status</th></tr>
      </thead>
      <tbody id="opd-body"></tbody>
    </table>
  </div>
  <p class="actions" style="flex-direction:row;justify-content:flex-end">
    <button type="button" data-close style="width:auto">Tutup</button>
  </p>
</dialog>

<dialog id="modal-tx-detail" class="opname-modal">
  <h2>Detail transaksi <span id="txd-title"></span></h2>
  <p class="muted" id="txd-meta"></p>
  <div class="opname-scroll">
    <table>
      <thead><tr><th>No</th><th>Kode</th><th>Nama produk</th><th>Qty</th><th>Harga satuan</th><th>Subtotal</th></tr></thead>
      <tbody id="txd-body"></tbody>
    </table>
  </div>
  <dl class="kv">
    <div><dt>Metode pembayaran</dt><dd id="txd-method"></dd></div>
    <div><dt>Total belanja</dt><dd><strong id="txd-total"></strong></dd></div>
    <div><dt>Uang dibayar</dt><dd id="txd-received"></dd></div>
    <div><dt>Uang kembalian</dt><dd id="txd-change"></dd></div>
    <div><dt>Total modal (HPP)</dt><dd id="txd-cogs"></dd></div>
    <div><dt>Laba kotor</dt><dd><strong class="text-success" id="txd-profit"></strong></dd></div>
  </dl>
  <p class="actions" style="flex-direction:row;justify-content:flex-end">
    <button type="button" data-close style="width:auto">Tutup</button>
  </p>
</dialog>

<dialog id="modal-purchase-detail" class="wide">
  <h2>Detail pembelian stok <span id="pd-batch"></span></h2>
  <p class="muted" id="pd-meta"></p>
  <dl class="kv">
    <div><dt>Produk</dt><dd><strong id="pd-product"></strong></dd></div>
    <div><dt>Kategori</dt><dd id="pd-cat"></dd></div>
    <div><dt>Tanggal expired</dt><dd id="pd-exp"></dd></div>
    <div><dt>Harga beli/karton</dt><dd id="pd-price-carton"></dd></div>
    <div><dt>QTY beli</dt><dd id="pd-qty"></dd></div>
    <div><dt>Isi per karton</dt><dd id="pd-per-carton"></dd></div>
    <div><dt>Total stok masuk</dt><dd id="pd-initial"></dd></div>
    <div><dt>Sisa stok batch saat ini</dt><dd><strong id="pd-remaining"></strong></dd></div>
    <div><dt>Harga modal satuan</dt><dd id="pd-unit"></dd></div>
    <div><dt>Status batch</dt><dd id="pd-status"></dd></div>
    <div><dt>Total harga beli</dt><dd><strong id="pd-total"></strong></dd></div>
    <div><dt>Supplier</dt><dd><strong id="pd-supplier"></strong></dd></div>
    <div><dt>No. Telp supplier</dt><dd id="pd-sup-phone"></dd></div>
    <div><dt>Email supplier</dt><dd id="pd-sup-email"></dd></div>
    <div><dt>Alamat supplier</dt><dd id="pd-sup-addr"></dd></div>
  </dl>
  <p class="actions" style="flex-direction:row;justify-content:flex-end">
    <button type="button" data-close style="width:auto">Tutup</button>
  </p>
</dialog>

<script>
  var $ = function (id) { return document.getElementById(id); };
  rangePicker($('h-range'));
  rangePicker($('p-range'));
  rangePicker($('o-range'));
  bindFilter('#tbl-history tbody tr', [
    { el: $('q-receipt'), attr: 'receipt', type: 'text' },
    { el: $('h-range'), attr: 'date', type: 'range' },
    { el: $('f-method'), attr: 'method', type: 'select' },
    { el: $('f-kasir'), attr: 'kasir', type: 'select' }
  ]);
  function updateHistorySummary() {
    var rows = [].slice.call(document.querySelectorAll('#tbl-history tbody tr[data-total]'));
    var cnt = 0, sum = 0;
    rows.forEach(function (r) {
      if (r.dataset.filteredOut !== '1') {
        cnt++;
        sum += parseFloat(r.dataset.total || '0') || 0;
      }
    });
    $('history-summary').textContent = 'Menampilkan ' + cnt + ' transaksi | Total: ' + rupiah(sum);
  }
  ['q-receipt', 'h-range', 'f-method', 'f-kasir'].forEach(function (id) {
    $(id).addEventListener(id === 'q-receipt' ? 'input' : 'change', updateHistorySummary);
  });
  updateHistorySummary();
  bindFilter('#tbl-purchase tbody tr', [
    { el: $('q-product'), attr: 'name', type: 'text' },
    { el: $('f-cat'), attr: 'cat', type: 'select' },
    { el: $('p-range'), attr: 'date', type: 'range' }
  ]);
  bindFilter('#tbl-opname tbody tr', [
    { el: $('q-opname'), attr: 'search', type: 'text' },
    { el: $('o-range'), attr: 'date', type: 'range' }
  ]);
  paginateTable('#tbl-history', 10);
  paginateTable('#tbl-purchase', 10);
  paginateTable('#tbl-opname', 10);

  document.querySelectorAll('.tab-btn').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.tab-btn').forEach(function (x) { x.classList.toggle('is-active', x === b); });
      document.querySelectorAll('.tab-panel').forEach(function (p) { p.hidden = p.id !== b.dataset.tab; });
      var tbl = document.querySelector('#' + b.dataset.tab + ' table');
      if (tbl && typeof tbl._repaginate === 'function') { tbl._repaginate(false); }
    });
  });

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.btn-opname-detail');
    if (!btn) { return; }
    var d = JSON.parse(btn.dataset.detail || '{}');
    $('opd-title').textContent = '(' + (d.session_no || '-') + ')';
    $('opd-meta').textContent = 'Tanggal stok opname: ' + (d.date_label || '-') + ' | Petugas: ' + (d.created_by || '-');
    var body = $('opd-body');
    body.innerHTML = '';
    (d.items || []).forEach(function (it) {
      var tr = document.createElement('tr');
      var cls = it.kind === 'minus' ? 'text-danger' : (it.kind === 'plus' ? 'text-success' : 'muted');
      var vals = [it.no, it.session_no, it.date_label, it.product_name, it.old_qty, it.new_qty, it.diff_text, it.loss_text, it.notes, it.status];
      vals.forEach(function (v, idx) {
        var td = document.createElement('td');
        if (idx === 6) {
          td.className = cls;
          var st = document.createElement('strong');
          st.textContent = v;
          td.appendChild(st);
        } else {
          td.textContent = v;
        }
        tr.appendChild(td);
      });
      body.appendChild(tr);
    });
    $('modal-opname-detail').showModal();
  });

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.btn-tx-detail');
    if (!btn) { return; }
    var d = JSON.parse(btn.dataset.detail || '{}');
    $('txd-title').textContent = '(' + (d.receipt_no || '-') + ')';
    $('txd-meta').textContent = 'Tanggal: ' + (d.date_label || '-') + ' ' + (d.time_label || '') + ' | Kasir: ' + (d.cashier || '-') + ' | Status: Selesai';
    $('txd-method').textContent = d.method || '-';
    $('txd-total').textContent = d.total || 'Rp 0';
    $('txd-received').textContent = d.received || 'Rp 0';
    $('txd-change').textContent = d.change || 'Rp 0';
    $('txd-cogs').textContent = d.cogs || 'Rp 0';
    $('txd-profit').textContent = d.profit || 'Rp 0';
    var body = $('txd-body');
    body.innerHTML = '';
    (d.items || []).forEach(function (it) {
      var tr = document.createElement('tr');
      [it.no, it.code, it.name, it.qty, it.price, it.subtotal].forEach(function (v) {
        var td = document.createElement('td');
        td.textContent = v;
        tr.appendChild(td);
      });
      body.appendChild(tr);
    });
    $('modal-tx-detail').showModal();
  });

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.btn-purchase-detail');
    if (!btn) { return; }
    var d = JSON.parse(btn.dataset.detail || '{}');
    $('pd-batch').textContent = '(' + (d.batch_no || '-') + ')';
    $('pd-meta').textContent = 'Tanggal beli: ' + (d.purchase_date || '-') + ' | Diinput oleh: ' + (d.created_by || '-');
    $('pd-product').textContent = d.product || '-';
    $('pd-cat').textContent = d.category || '-';
    $('pd-exp').textContent = d.expiry_date || '-';
    $('pd-price-carton').textContent = d.price_carton || 'Rp 0';
    $('pd-qty').textContent = d.qty || '-';
    $('pd-per-carton').textContent = d.per_carton || '-';
    $('pd-initial').textContent = d.initial_qty || '-';
    $('pd-remaining').textContent = d.remaining_qty || '-';
    $('pd-unit').textContent = d.unit_cost || 'Rp 0';
    $('pd-status').textContent = d.batch_status || '-';
    $('pd-total').textContent = d.total_price || 'Rp 0';
    $('pd-supplier').textContent = d.supplier || '-';
    $('pd-sup-phone').textContent = d.supplier_phone || '-';
    $('pd-sup-email').textContent = d.supplier_email || '-';
    $('pd-sup-addr').textContent = d.supplier_addr || '-';
    $('modal-purchase-detail').showModal();
  });
</script>
<?php View::footer();
