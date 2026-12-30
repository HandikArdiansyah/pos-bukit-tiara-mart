<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\View;
use App\Repository\ShiftRepository;
use App\Service\ShiftService;

$user = Auth::require('kasir');   // bila shift sudah ditutup, otomatis diarahkan ke halaman menunggu

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        (new ShiftService())->close($user['id']);
        \App\Core\Audit::log('shift_close', 'user', $user['id']);
        flash_set('Shift ditutup. Menunggu konfirmasi kepala toko.');
        redirect('kasir/menunggu.php');
    } catch (\InvalidArgumentException | \RuntimeException $e) {
        flash_set($e->getMessage(), 'error');
        redirect('kasir/shift.php');
    }
}

$recap = (new ShiftRepository())->recapToday($user['id']);

View::header('Duty/Shift', View::nav('kasir'), 'shift');
?>
<div class="shift-grid">
<section class="card">
  <h2>Rekap shift</h2>
  <dl class="kv">
    <div><dt>Penjualan tunai</dt><dd><?= rupiah($recap['cash_sales']) ?></dd></div>
    <div><dt>Penjualan qris</dt><dd><?= rupiah($recap['qris_sales']) ?></dd></div>
    <div><dt>Transaksi</dt><dd><?= (int) $recap['transaction_count'] ?></dd></div>
  </dl>
  <div class="kv-total"><span>Total penjualan</span><span><?= rupiah($recap['total_sales']) ?></span></div>
</section>

<section class="card shift-card">
  <strong>Uang fisik yang disetor</strong>
  <p class="muted" style="margin:4px 0 0">Otomatis dari total transaksi cash.</p>
  <strong class="kpi-value"><?= rupiah($recap['cash_sales']) ?></strong>
  <form method="post">
    <?= csrf_field() ?>
    <button type="submit" class="btn-primary btn-block" data-confirm="Tutup shift sekarang?">Tutup shift</button>
  </form>
</section>
</div>
<?php View::footer();
