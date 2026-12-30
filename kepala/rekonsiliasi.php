<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Schema;
use App\Core\View;
use App\Payment\GatewayException;
use App\Repository\PaymentAttemptRepository;
use App\Service\PaymentService;

$user = Auth::require('kepala_toko');

if (!Schema::qrisReady()) {
    View::header('Rekonsiliasi QRIS', View::nav('kepala_toko'), 'rekonsiliasi');
    echo '<div class="alert alert-error">Database belum dimigrasi. Jalankan <code>php database/migrate.php</code>.</div>';
    View::footer();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int) ($_POST['id'] ?? 0);
    try {
        $svc = new PaymentService();
        switch ($_POST['action'] ?? '') {
            case 'complete':
                $svc->reconcileComplete($id, $user['id']);
                flash_set('Transaksi diselesaikan dan masuk laporan.');
                break;
            case 'dismiss':
                $svc->reconcileDismiss($id, $user['id'], (string) ($_POST['note'] ?? ''));
                flash_set('Kasus ditandai sudah ditangani.');
                break;
            case 'check':
                $a = (new PaymentAttemptRepository())->find($id);
                if ($a) { $svc->syncFromGateway($a['order_id'], 'manual'); }
                flash_set('Status diperiksa ke Midtrans.');
                break;
        }
    } catch (GatewayException | \InvalidArgumentException | \RuntimeException $e) {
        flash_set($e->getMessage(), 'error');
    }
    redirect('kepala/rekonsiliasi.php');
}

$repo = new PaymentAttemptRepository();
$review = $repo->needsReview();
$recent = $repo->recent(30);
$notes = [
    'late_payment' => 'Dibayar setelah QRIS kedaluwarsa/dibatalkan',
    'stock_unavailable' => 'Dibayar, tetapi stok sudah tidak tersedia',
    'amount_mismatch' => 'Nominal dari Midtrans tidak sesuai',
    'tx_amount_mismatch' => 'Nominal transaksi tidak sesuai',
    'payment_type_mismatch' => 'Jenis pembayaran tidak sesuai',
];

View::header('Rekonsiliasi QRIS', View::nav('kepala_toko'), 'rekonsiliasi');
?>
<section class="card">
  <h2>Perlu ditangani</h2>
  <p class="muted">Uang sudah diterima di Midtrans tetapi transaksi belum bisa diselesaikan otomatis. Transaksi ini <strong>belum</strong> masuk laporan dan stok <strong>belum</strong> berkurang.</p>
  <table>
    <thead><tr><th>Order</th><th>Kasir</th><th>Nominal</th><th>Masalah</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php foreach ($review as $r): $canComplete = in_array($r['status_note'], ['late_payment', 'stock_unavailable'], true); ?>
      <tr>
        <td><?= e($r['order_id']) ?><br><span class="muted"><?= e(tanggal($r['created_at'])) ?> <?= e(jam(substr((string) $r['created_at'], 11))) ?></span></td>
        <td><?= e($r['cashier_name']) ?></td>
        <td><?= rupiah($r['gross_amount']) ?></td>
        <td><?= e($notes[$r['status_note']] ?? (string) $r['status_note']) ?></td>
        <td>
          <form method="post" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <?php if ($canComplete): ?><button name="action" value="complete" class="btn-primary" data-confirm="Selesaikan transaksi ini? Stok akan dikurangi dan masuk laporan.">Selesaikan transaksi</button><?php endif; ?>
            <button name="action" value="check" type="submit">Cek status</button>
            <input type="text" name="note" placeholder="Catatan (mis. sudah refund)" maxlength="200" style="min-width:180px">
            <button name="action" value="dismiss" type="submit" data-confirm="Tandai sudah ditangani di luar sistem (mis. refund manual)?">Sudah ditangani</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$review): ?><tr><td colspan="5">Tidak ada pembayaran yang perlu direkonsiliasi.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>

<section class="card" style="margin-top:16px">
  <h2>Percobaan QRIS terakhir</h2>
  <table>
    <thead><tr><th>Order</th><th>Kasir</th><th>Nominal</th><th>Status</th><th>Status Midtrans</th><th>Dibuat</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $r): ?>
      <tr><td><?= e($r['order_id']) ?></td><td><?= e($r['cashier_name']) ?></td><td><?= rupiah($r['gross_amount']) ?></td>
          <td><?= e($r['status']) ?><?= $r['reconciled_at'] ? ' (ditangani)' : '' ?></td><td><?= e((string) $r['gateway_status']) ?></td>
          <td><?= e(tanggal($r['created_at'])) ?> <?= e(jam(substr((string) $r['created_at'], 11))) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="6">Belum ada percobaan QRIS.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>
<?php View::footer();
