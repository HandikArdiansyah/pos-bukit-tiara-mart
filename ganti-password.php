<?php
require __DIR__ . '/src/bootstrap.php';

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\PasswordPolicy;
use App\Core\RateLimiter;
use App\Core\View;
use App\Repository\UserRepository;

// Perubahan password dikelola kepala toko. Kepala toko mengganti password sendiri di sini;
// password kasir/manager diatur kepala toko lewat menu Karyawan.
$u = Auth::require('kepala_toko');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    RateLimiter::enforce('chgpw:' . $u['id'], 10, 900);   // cegah tebak password lama lewat sesi yang dicuri
    $repo = new UserRepository();
    $row = $repo->find((int) $u['id']);
    $old = (string) ($_POST['old_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $conf = (string) ($_POST['confirm_password'] ?? '');
    if ($row === null || !UserRepository::verify($old, $row->password_hash)) {
        $error = 'Password lama salah.';
        Audit::log('password_change_failed', 'user', $u['id']);
    } elseif ($new !== $conf) {
        $error = 'Konfirmasi password baru tidak sama.';
    } elseif (hash_equals($old, $new)) {
        $error = 'Password baru harus berbeda dari password lama.';
    } elseif (($err = PasswordPolicy::validate($new, $u['username'])) !== null) {
        $error = $err;
    } else {
        $repo->upgradeHash((int) $u['id'], $new);
        Database::pdo()->prepare('UPDATE users SET password_changed_at = NOW() WHERE id = ?')->execute([$u['id']]);
        session_regenerate_id(true);
        Audit::log('password_changed', 'user', $u['id']);
        flash_set('Password berhasil diganti.');
        redirect(Auth::home($u['role']));
    }
}

View::header('Ganti Password', View::nav('kepala_toko'), 'password');
if ($error !== '') { echo '<div class="alert alert-error" role="alert">' . e($error) . '</div>'; }
?>
<form method="post" autocomplete="off" style="max-width:420px">
  <?= csrf_field() ?>
  <p><label>Password lama<br><input type="password" name="old_password" autocomplete="current-password" maxlength="200" required autofocus></label></p>
  <p><label>Password baru<br><input type="password" name="new_password" autocomplete="new-password" minlength="8" maxlength="72" required></label>
     <span class="muted">Minimal 8 karakter, kombinasi huruf dan angka.</span></p>
  <p><label>Ulangi password baru<br><input type="password" name="confirm_password" autocomplete="new-password" minlength="8" maxlength="72" required></label></p>
  <p><button type="submit" class="btn-primary">Simpan password</button></p>
</form>
<?php View::footer();
