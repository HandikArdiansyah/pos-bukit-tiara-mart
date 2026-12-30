<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Period;
use App\Core\View;
use App\Repository\TransactionRepository;

$user = Auth::require('kasir');
[$from, $to] = Period::range('hari_ini');
// Hanya transaksi milik akun kasir yang sedang login pada hari ini.
$repo = new TransactionRepository();
$rows = $repo->history($from, $to, $user['id']);
$txDetails = $repo->detailsForIds(array_column($rows, 'transaction_id'));

View::header('Riwayat', View::nav('kasir'), 'riwayat');
?>
<div class="toolbar">
  <input type="search" id="q" placeholder="Cari no struk" autocomplete="off">
  <select id="f-method">
    <option value="">Semua metode</option>
    <option value="tunai">cash</option>
    <option value="qris">qris</option>
  </select>
</div>
<section class="card">
<p id="riwayat-summary" class="muted" style="margin:0 0 12px"></p>
<table id="tbl">
  <thead><tr><th>No</th><th>No struk</th><th>Tanggal</th><th>Waktu</th><th>Metode</th><th>Total</th><th>Aksi</th></tr></thead>
  <tbody>
  <?php $no = 1; foreach ($rows as $r):
    $tid = (int) $r['transaction_id'];
    $d = $txDetails[$tid] ?? ['amount_received' => $r['total_amount'], 'change_amount' => 0, 'items' => []];
    $payload = [
      'id'         => $tid,
      'receipt_no' => $r['receipt_no'],
      'date_label' => tanggal($r['tx_date']),
      'time_label' => jam($r['tx_time']),
      'cashier'    => $r['cashier_label'],
      'method'     => method_label($r['method']),
      'total'      => rupiah($r['total_amount']),
      'received'   => rupiah($d['amount_received']),
      'change'     => rupiah($d['change_amount']),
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
    <tr data-receipt="<?= e($r['receipt_no']) ?>" data-method="<?= e($r['method']) ?>" data-total="<?= (float) $r['total_amount'] ?>">
      <td><?= $no++ ?></td>
      <td><?= e($r['receipt_no']) ?></td>
      <td><?= e(tanggal($r['tx_date'])) ?></td>
      <td><?= e(jam($r['tx_time'])) ?></td>
      <td><?= e(method_label($r['method'])) ?></td>
      <td><?= rupiah($r['total_amount']) ?></td>
      <td><button type="button" class="btn-tx-detail" data-detail="<?= e(json_encode($payload)) ?>">Detail</button></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7">Belum ada transaksi hari ini.</td></tr><?php endif; ?>
  </tbody>
</table></section>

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
  </dl>
  <p class="actions" style="flex-direction:row;justify-content:flex-end;gap:8px">
    <a id="txd-print" href="#" target="_blank" style="width:auto"><button type="button" class="btn-primary" style="width:auto">Cetak struk</button></a>
    <button type="button" data-close style="width:auto">Tutup</button>
  </p>
</dialog>

<script>
  var $ = function (id) { return document.getElementById(id); };
  bindFilter('#tbl tbody tr', [
    { el: $('q'), attr: 'receipt', type: 'text' },
    { el: $('f-method'), attr: 'method', type: 'select' }
  ]);
  function updateRiwayatSummary() {
    var rows = [].slice.call(document.querySelectorAll('#tbl tbody tr[data-total]'));
    var cnt = 0, sum = 0;
    rows.forEach(function (r) {
      if (r.dataset.filteredOut !== '1') {
        cnt++;
        sum += parseFloat(r.dataset.total || '0') || 0;
      }
    });
    $('riwayat-summary').textContent = 'Menampilkan ' + cnt + ' transaksi | Total: ' + rupiah(sum);
  }
  $('q').addEventListener('input', updateRiwayatSummary);
  $('f-method').addEventListener('change', updateRiwayatSummary);
  updateRiwayatSummary();
  paginateTable('#tbl', 10);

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
    $('txd-print').href = window.APP.base + 'kasir/struk.php?id=' + encodeURIComponent(d.id || 0);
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
</script>
<?php View::footer();
