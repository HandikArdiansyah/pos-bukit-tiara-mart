<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Period;
use App\Core\View;
use App\Repository\StockRepository;
use App\Repository\TransactionRepository;
use App\Service\StockService;

$user = Auth::require('kepala_toko');

// Button ganti kerugian: status berubah menjadi "menunggu konfirmasi" dan data muncul di dashboard manager.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ganti_rugi') {
    csrf_verify();
    $n = (new StockService())->requestCompensation($user['id']);
    flash_set($n > 0 ? "$n data kerugian dikirim ke manager, menunggu konfirmasi." : 'Tidak ada kerugian yang perlu diganti.');
    redirect('kepala/dashboard.php');
}

[$from, $to] = Period::range('hari_ini');
$sum = (new TransactionRepository())->summary($from, $to);
$stock = new StockRepository();
$low = $stock->lowStock();
$minus = $stock->opnameUnconfirmed();          // tetap tampil sampai manager konfirmasi
$totalMinus = array_sum(array_column($minus, 'loss_value'));
$canRequest = count(array_filter($minus, fn ($r) => $r['compensation_status'] === 'belum')) > 0;

View::header('Dashboard', View::nav('kepala_toko'), 'dashboard');
?>
<h2 class="section-title">Ringkasan hari ini</h2>
<div class="kpi-row">
  <div class="kpi"><span class="label">Tanggal</span><strong class="kpi-value"><?= e(tanggal(date('Y-m-d'))) ?></strong></div>
  <div class="kpi"><span class="label">Waktu</span><strong class="kpi-value" id="clock"><?= e(date('H:i:s')) ?></strong></div>
  <div class="kpi"><span class="label">Jumlah transaksi</span><strong class="kpi-value"><?= (int) $sum['tx_count'] ?></strong></div>
  <div class="kpi"><span class="label">Penjualan</span><strong class="kpi-value"><?= rupiah($sum['sales']) ?></strong></div>
  <div class="kpi"><span class="label">Laba kotor</span><strong class="kpi-value"><?= rupiah($sum['profit']) ?></strong></div>
</div>

<div class="grid-2" style="grid-template-columns:minmax(0,2fr) minmax(0,1fr)">
  <section class="card">
    <h2>Grafik penjualan (omset &amp; laba kotor)</h2>
    <div class="toolbar">
      <label>Filter
        <select id="chart-range">
          <option value="hari_ini">Hari ini (per jam)</option>
          <option value="7_hari">7 hari (per hari)</option>
          <option value="30_hari">30 hari (per tanggal)</option>
        </select>
      </label>
    </div>
    <div class="chart-wrap"><canvas id="sales-chart" width="760" height="300"></canvas></div>
  </section>

  <section class="card">
    <h2>Stok menipis (di bawah 10)</h2>
    <ul class="list-lines">
    <?php foreach ($low as $r): ?>
      <li><strong><?= e($r['product_name']) ?></strong><span>Sisa <?= (int) $r['stock'] ?></span></li>
    <?php endforeach; ?>
    <?php if (!$low): ?><li class="muted">Tidak ada stok menipis.</li><?php endif; ?>
    </ul>
  </section>
</div>

<section class="card" style="margin-top:16px">
  <h2>Barang minus (stok opname)</h2>
  <table id="tbl-minus">
    <thead><tr><th>No</th><th>Nama produk</th><th>Selisih</th><th>Harga satuan</th><th>Kerugian</th><th>Status</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($minus as $r): ?>
      <tr>
        <td><?= $no++ ?></td>
        <td><?= e($r['product_name']) ?></td>
        <td class="text-danger"><strong><?= (int) $r['diff_qty'] ?></strong></td>
        <td><?= rupiah($r['unit_price']) ?></td>
        <td><?= rupiah($r['loss_value']) ?></td>
        <td><?= $r['compensation_status'] === 'belum' ? 'Belum diganti' : 'Menunggu konfirmasi manager' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$minus): ?><tr><td colspan="6">Tidak ada barang minus.</td></tr><?php endif; ?>
    </tbody>
  </table>
  <div class="minus-foot">
    <p><strong>Total minus</strong><br><span class="kpi-value text-danger"><?= rupiah($totalMinus) ?></span></p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="ganti_rugi">
      <button type="submit" class="btn-primary" <?= $canRequest ? '' : 'disabled' ?>>Ganti kerugian</button>
    </form>
  </div>
</section>

<script>
  paginateTable('#tbl-minus', 10);
  var chartEl = document.getElementById('sales-chart');
  function loadChart() {
    fetch(window.APP.base + 'api/chart.php?range=' + document.getElementById('chart-range').value)
      .then(function (r) { return r.json(); })
      .then(function (d) { drawChart(chartEl, 'bar', d.labels, d.series); });
  }
  document.getElementById('chart-range').addEventListener('change', loadChart);
  loadChart();
</script>
<?php View::footer();
