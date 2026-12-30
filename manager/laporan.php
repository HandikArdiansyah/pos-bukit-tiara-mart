<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Period;
use App\Core\View;
use App\Repository\StockRepository;
use App\Service\ReportService;

$user = Auth::require('manager');
$p = Period::parseCustom($_GET);
$awaiting = (new StockRepository())->opnameAwaitingManager();

View::header('Laporan', View::nav('manager', ['opname' => count($awaiting)]), 'laporan');
?>
<section class="card" style="max-width:760px">
  <h2>Ekspor laporan (PDF)</h2>
  <p class="muted">Pilih periode dan jenis laporan, lalu klik Ekspor PDF. Periode: <strong><?= e($p['label']) ?></strong></p>
  <form method="get" action="<?= e(base_url('manager/export.php')) ?>" id="r-form" class="toolbar-group" style="flex-wrap:wrap;align-items:end">
    <input type="hidden" name="mode" id="r-mode" value="<?= e($p['mode']) ?>">
    <input type="hidden" name="from" id="r-from" value="<?= e($p['from'] ?? '') ?>">
    <input type="hidden" name="to" id="r-to" value="<?= e($p['to'] ?? '') ?>">
    <label>Tanggal
      <input type="text" id="r-range" class="date-btn" data-from="<?= e($p['from'] ?? '') ?>" data-to="<?= e($p['to'] ?? '') ?>"
             value="<?= $p['from'] && $p['to'] ? e($p['from'] . ' s/d ' . $p['to']) : '' ?>" placeholder="Semua tanggal" autocomplete="off">
    </label>
    <label>Jenis laporan
      <select name="tabel" aria-label="Pilih jenis laporan">
        <?php foreach (ReportService::TYPES as $k => $label): ?>
          <option value="<?= e($k) ?>"><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button type="submit" class="btn-primary">Ekspor PDF</button>
  </form>
  <p style="margin-top:12px">
    <a href="<?= e(base_url('manager/laporan.php')) ?>">Hari ini</a> &middot;
    <a href="<?= e(base_url('manager/laporan.php?mode=all')) ?>">Semua tanggal</a>
  </p>
</section>
<script>
  var rRange = document.getElementById('r-range');
  rangePicker(rRange);
  rRange.addEventListener('change', function () {
    var f = rRange.dataset.from || '', t = rRange.dataset.to || '';
    document.getElementById('r-from').value = f;
    document.getElementById('r-to').value = t;
    document.getElementById('r-mode').value = (!f && !t) ? 'all' : 'custom';
  });
</script>
<?php View::footer();
