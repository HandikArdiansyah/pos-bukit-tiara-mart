<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\View;
use App\Model\User;
use App\Repository\UserRepository;
use App\Service\UserService;

$me = Auth::require('kepala_toko');
$repo = new UserRepository();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        switch ($_POST['action'] ?? '') {
            case 'add_user':
                (new UserService())->save($_POST, null, (int) $me['id']);
                flash_set('User berhasil ditambahkan.');
                break;
            case 'edit_user':
                (new UserService())->save($_POST, (int) ($_POST['id'] ?? 0), (int) $me['id']);
                flash_set('User berhasil diperbarui.');
                break;
            case 'delete_user':
                (new UserService())->deactivate((int) ($_POST['id'] ?? 0), (int) $me['id']);
                flash_set('User dihapus.');
                break;
        }
    } catch (\InvalidArgumentException $e) {
        flash_set($e->getMessage(), 'error');
    }
    redirect('kepala/karyawan.php');
}

$users = $repo->all();
$roles = ['kepala_toko', 'kasir', 'manager'];

function role_options(array $roles): string
{
    $h = '';
    foreach ($roles as $r) {
        $h .= '<option value="' . e($r) . '">' . e(User::roleLabel($r)) . '</option>';
    }
    return $h;
}

View::header('Karyawan', View::nav('kepala_toko'), 'karyawan');
// Pengingat: akun yang masih memakai password contoh (tidak memaksa ganti, hanya memberi tahu kepala toko).
$weak = [];
foreach (\App\Core\Database::pdo()->query('SELECT username, password_hash FROM users WHERE is_active = 1')->fetchAll() as $row) {
    if (\App\Repository\UserRepository::verify('password123', (string) $row['password_hash'])) {
        $weak[] = $row['username'];
    }
}
if ($weak): ?>
<div class="alert" role="status"><strong>Perhatian keamanan:</strong> <?= count($weak) ?> akun masih memakai password contoh (<?= e(implode(', ', $weak)) ?>).
  Ubah lewat tombol edit pada tabel di bawah (password minimal 8 karakter, huruf dan angka).</div>
<?php endif; ?>
<div class="grid-2" style="grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);align-items:start">
<section class="card">
  <h2>Tabel user</h2>
  <table id="tbl-users">
    <thead><tr><th>No</th><th>Username</th><th>Peran</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($users as $u): ?>
      <tr>
        <td><?= $no++ ?></td>
        <td><?= e($u->username) ?></td>
        <td><?= e(User::roleLabel($u->role)) ?></td>
        <td>
          <div class="row-actions">
            <button type="button" data-open="modal-edit-user" data-values="<?= e(json_encode(['id' => $u->id, 'username' => $u->username, 'role' => $u->role, 'password' => ''])) ?>">Edit</button>
            <?php if ((int) $u->id !== (int) $me['id']): ?>
            <form method="post">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_user">
              <input type="hidden" name="id" value="<?= (int) $u->id ?>">
              <button type="submit" data-confirm="Yakin ingin hapus user?" class="btn-danger">Hapus</button>
            </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h2>Tambah user</h2>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_user">
    <p><label>Username<br><input type="text" name="username" required></label></p>
    <p><label>Password<br><input type="password" name="password" required></label></p>
    <p><label>Peran<br><select name="role" required><?= role_options($roles) ?></select></label></p>
    <p class="actions"><button type="submit" class="btn-primary">Tambah user</button> <button type="reset">Batal</button></p>
  </form>
</section>
</div>

<dialog id="modal-edit-user">
  <h2>Edit user</h2>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="id">
    <p><label>Username<br><input type="text" name="username" required></label></p>
    <p><label>Password (kosongkan bila tidak diganti)<br><input type="password" name="password" autocomplete="new-password"></label></p>
    <p><label>Peran<br><select name="role" required><?= role_options($roles) ?></select></label></p>
    <p class="actions">
      <button type="submit" name="action" value="edit_user" class="btn-primary">Simpan</button>
      <button type="button" data-close>Batal</button>
    </p>
  </form>
</dialog>
<script>paginateTable('#tbl-users', 10);</script>
<?php View::footer();
