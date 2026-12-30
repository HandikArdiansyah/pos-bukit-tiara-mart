<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Audit;
use App\Core\Auth;
use App\Core\View;
use App\Repository\StockRepository;
use App\Service\StockService;

$user = Auth::require('manager');

// Konfirmasi pembayaran stok opname: card hilang & tercatat di riwayat transaksi (kolom kasir 'opname').
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_opname') {
    csrf_verify();
    $r = (new StockService())->confirmCompensation($user['id']);
    Audit::log('compensation_confirm', 'opname', null, ['jumlah' => $r['count']]);
    flash_set($r['count'] > 0 ? 'Pembayaran stok opname dikonfirmasi.' : 'Tidak ada pembayaran yang perlu dikonfirmasi.');
    redirect('manager/opname.php');
}

$awaiting = (new StockRepository())->opnameAwaitingManager();
$total = array_sum(array_column($awaiting, 'loss_value'));

View::header('Konfirmasi Opname', View::nav('manager', ['opname' => count($awaiting)]), 'opname');
?>
<?php if ($awaiting): ?>
<section class="card" id="card-opname" style="max-width:640px">
  <h2>Pembayaran stok opname menunggu konfirmasi</h2>
  <p><span class="muted">Jumlah pembayaran</span><br><strong class="kpi-value"><?= rupiah($total) ?></strong></p>
  <table>
    <thead><tr><th>Produk</th><th>Qty</th><th>Nilai</th></tr></thead>
    <tbody>
    <?php foreach ($awaiting as $r): ?>
      <tr><td><?= e($r['product_name']) ?></td><td><?= (int) $r['qty'] ?></td><td><?= rupiah($r['loss_value']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="post" style="margin-top:16px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="confirm_opname">
    <button type="submit" class="btn-primary" data-confirm="Konfirmasi pembayaran stok opname ini?">Konfirmasi</button>
  </form>
</section>
<?php else: ?>
<section class="card" style="max-width:640px">
  <p>Tidak ada pembayaran stok opname yang menunggu konfirmasi.</p>
</section>
<?php endif; ?>
<?php View::footer();
