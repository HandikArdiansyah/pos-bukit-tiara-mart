<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\View;
use App\Repository\ShiftRepository;

// Halaman ini hanya untuk kasir yang sudah menekan tutup shift. Setelah kepala toko mengonfirmasi,
// Auth::require otomatis mengeluarkan kasir (tidak bisa login lagi di hari yang sama).
$user = Auth::require('kasir', true);
$closure = (new ShiftRepository())->todayClosure($user['id']);
if ($closure === null) {
    redirect('kasir/kasir.php');
}

View::header('Menunggu konfirmasi kepala toko', [], '', 'auth');
?>
<dl class="kv">
  <div><dt>Penjualan tunai</dt><dd><?= rupiah($closure->cash_sales) ?></dd></div>
  <div><dt>Penjualan qris</dt><dd><?= rupiah($closure->qris_sales) ?></dd></div>
  <div><dt>Transaksi</dt><dd><?= (int) $closure->transaction_count ?></dd></div>
  <div><dt>Uang fisik yang disetor</dt><dd><?= rupiah($closure->cash_deposited) ?></dd></div>
</dl>
<div class="kv-total"><span>Total penjualan</span><span><?= rupiah($closure->total_sales) ?></span></div>
<script>setTimeout(function () { location.reload(); }, 5000);</script>
<?php View::footer();
