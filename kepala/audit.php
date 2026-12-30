<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;

$user = Auth::require('kepala_toko');
$db = Database::pdo();

$action = trim((string) ($_GET['action'] ?? ''));
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-7 days'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
$page = max(1, (int) ($_GET['page'] ?? 1));
$per = 50;

$where = 'created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)';
$args = [$from, $to];
if ($action !== '') {
    $where .= ' AND action = ?';
    $args[] = mb_substr($action, 0, 60);
}
$st = $db->prepare("SELECT COUNT(*) FROM audit_logs WHERE $where");
$st->execute($args);
$total = (int) $st->fetchColumn();
$st = $db->prepare("SELECT * FROM audit_logs WHERE $where ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$st->execute($args);
$rows = $st->fetchAll();
$actions = $db->query('SELECT DISTINCT action FROM audit_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$pages = max(1, (int) ceil($total / $per));

View::header('Audit Log', View::nav('kepala_toko'), 'audit');
?>
<section class="card">
  <form method="get" class="filters" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    <label>Dari<br><input type="date" name="from" value="<?= e($from) ?>"></label>
    <label>Sampai<br><input type="date" name="to" value="<?= e($to) ?>"></label>
    <label>Aksi<br><select name="action"><option value="">Semua</option>
      <?php foreach ($actions as $a): ?><option value="<?= e($a) ?>"<?= $a === $action ? ' selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
    </select></label>
    <button type="submit" class="btn-primary">Tampilkan</button>
  </form>
  <p class="muted"><?= $total ?> catatan. Audit log bersifat hanya-baca dan tidak menyimpan password.</p>
  <table>
    <thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Objek</th><th>Detail</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= e((string) $r['created_at']) ?></td>
        <td><?= e((string) ($r['username'] ?? '-')) ?></td>
        <td><?= e($r['action']) ?></td>
        <td><?= e(trim(($r['entity'] ?? '') . ' ' . ($r['entity_id'] ?? ''))) ?></td>
        <td style="max-width:360px;word-break:break-word"><?= e((string) ($r['detail'] ?? '')) ?></td>
        <td><?= e((string) ($r['ip'] ?? '')) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6">Tidak ada catatan pada filter ini.</td></tr><?php endif; ?>
    </tbody>
  </table>
  <p>
    <?php $q = http_build_query(['from' => $from, 'to' => $to, 'action' => $action]); ?>
    <?php if ($page > 1): ?><a href="?<?= e($q) ?>&amp;page=<?= $page - 1 ?>">&laquo; Sebelumnya</a><?php endif; ?>
    Halaman <?= $page ?> / <?= $pages ?>
    <?php if ($page < $pages): ?><a href="?<?= e($q) ?>&amp;page=<?= $page + 1 ?>">Berikutnya &raquo;</a><?php endif; ?>
  </p>
</section>
<?php View::footer();
