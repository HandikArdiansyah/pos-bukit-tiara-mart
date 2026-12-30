<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Period;
use App\Core\View;
use App\Repository\StockRepository;
use App\Repository\TransactionRepository;
use App\Service\ChartService;
use App\Service\StockService;

$user = Auth::require('manager');

// Filter tanggal: default hari ini; bisa pilih 1 tanggal, rentang tanggal, atau Semua.
$p = Period::parseCustom($_GET);
$from = $p['from'];
$to = $p['to'];
$mode = $p['mode'];
$query = $p['query'];

$tx = new TransactionRepository();
$stock = new StockRepository();
$sum = $tx->summary($from, $to);
$chart = (new ChartService())->forCustom($from, $to);
$mostSold = $tx->productSales($from, $to, 'DESC');
$leastSold = $tx->productSales($from, $to, 'ASC');
$discards = $stock->discards($from, $to);
$expiredQty = array_sum(array_column($discards, 'discarded_qty'));
$lossTotal = array_sum(array_column($discards, 'loss_value'));   // kerugian dari stok expired saja
$asset = $stock->assetValue();
$awaiting = $stock->opnameAwaitingManager();
$awaitingTotal = array_sum(array_column($awaiting, 'loss_value'));

View::header('Dashboard Manager', View::nav('manager', ['opname' => count($awaiting)]), 'dashboard');
?>
<div class="toolbar between">
  <div class="toolbar-group">
    <form method="get" id="m-filter-form" class="toolbar-group">
      <input type="hidden" name="mode" id="m-mode" value="<?= e($mode) ?>">
      <input type="hidden" name="from" id="m-from" value="<?= e($from ?? '') ?>">
      <input type="hidden" name="to" id="m-to" value="<?= e($to ?? '') ?>">
      <label>Tanggal
        <input type="text" id="m-range" class="date-btn" data-from="<?= e($from ?? '') ?>" data-to="<?= e($to ?? '') ?>" value="<?= $from && $to ? e($from . ' s/d ' . $to) : '' ?>" placeholder="Semua tanggal" autocomplete="off">
      </label>
      <a href="<?= e(base_url('manager/index.php')) ?>"><button type="button">Hari ini</button></a>
      <a href="<?= e(base_url('manager/index.php?mode=all')) ?>"><button type="button">Semua</button></a>
    </form>

  </div>

  <div class="toolbar-group">
    <span class="kasir-who">Login sebagai: <strong><?= e($user['username']) ?></strong></span>
  </div>
</div>

<h2 class="section-title">Ringkasan (<?= e($p['label']) ?>)</h2>
<div class="kpi-row">
  <div class="kpi"><span class="label">Total penjualan</span><strong class="kpi-value"><?= rupiah($sum['sales']) ?></strong></div>
  <div class="kpi"><span class="label">Laba kotor</span><strong class="kpi-value"><?= rupiah($sum['profit']) ?></strong></div>
  <div class="kpi"><span class="label">Transaksi</span><strong class="kpi-value"><?= (int) $sum['tx_count'] ?></strong></div>
  <div class="kpi"><span class="label">Stok expired (qty dibuang)</span><strong class="kpi-value"><?= (int) $expiredQty ?></strong></div>
  <div class="kpi"><span class="label">Kerugian total asset (stok expired)</span><strong class="kpi-value"><?= rupiah($lossTotal) ?></strong></div>
  <div class="kpi"><span class="label">Nilai asset stok aktif</span><strong class="kpi-value"><?= rupiah($asset) ?></strong></div>
</div>

<?php if ($awaiting): ?>
<div class="alert" role="status">Ada pembayaran stok opname menunggu konfirmasi: <strong><?= rupiah($awaitingTotal) ?></strong> (<?= count($awaiting) ?> item).
  <a href="<?= e(base_url('manager/opname.php')) ?>"><strong>Buka Konfirmasi Opname</strong></a></div>
<?php endif; ?>
<section class="card" style="margin-bottom:16px">
  <h2>Tren penjualan dan laba kotor</h2>
  <div class="chart-wrap"><canvas id="trend" width="760" height="300"></canvas></div>
</section>

<div class="grid-3">
  <section class="card">
    <h2>Penjualan terbanyak</h2>
    <table id="tbl-most">
      <thead><tr><th>No</th><th>Nama produk</th><th>Qty</th></tr></thead>
      <tbody>
      <?php foreach ($mostSold as $i => $r): ?>
        <tr><td><?= $i + 1 ?></td><td><?= e($r['product_name']) ?></td><td><?= (int) $r['qty'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <section class="card">
    <h2>Penjualan terendah</h2>
    <table id="tbl-least">
      <thead><tr><th>No</th><th>Nama produk</th><th>Qty</th></tr></thead>
      <tbody>
      <?php foreach ($leastSold as $i => $r): ?>
        <tr><td><?= $i + 1 ?></td><td><?= e($r['product_name']) ?></td><td><?= (int) $r['qty'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <section class="card">
    <h2>Tabel stok expired</h2>
    <table id="tbl-discard">
      <thead><tr><th>No</th><th>Nama produk</th><th>Qty</th></tr></thead>
      <tbody>
      <?php $no = 1; foreach ($discards as $r): ?>
        <tr><td><?= $no++ ?></td><td><?= e($r['product_name']) ?></td><td><?= (int) $r['discarded_qty'] ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$discards): ?><tr><td colspan="3">Tidak ada stok expired yang dibuang pada periode ini.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </section>
</div>

<script>
  var mRange = document.getElementById('m-range');
  rangePicker(mRange);
  mRange.addEventListener('change', function () {
    var f = mRange.dataset.from || '', t = mRange.dataset.to || '';
    document.getElementById('m-from').value = f;
    document.getElementById('m-to').value = t;
    document.getElementById('m-mode').value = (!f && !t) ? 'all' : 'custom';
    document.getElementById('m-filter-form').submit();
  });
  drawChart(document.getElementById('trend'), 'line', <?= json_encode($chart['labels']) ?>, <?= json_encode($chart['series']) ?>);
  paginateTable('#tbl-most', 10);
  paginateTable('#tbl-least', 10);
  paginateTable('#tbl-discard', 10);
</script>
<?php View::footer();
