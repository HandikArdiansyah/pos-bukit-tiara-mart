<?php
require __DIR__ . '/src/bootstrap.php';

use App\Core\Audit;
use App\Core\Auth;
use App\Core\LoginGuard;
use App\Core\View;
use App\Service\AuthService;

if ($u = Auth::user()) {
    redirect(Auth::home($u['role']));
}

$error = ($_GET['msg'] ?? '') === 'shift' ? 'Tutup shift Anda sudah dikonfirmasi kepala toko. Anda tidak dapat login kembali hari ini.' : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $uname = mb_substr(trim((string) ($_POST['username'] ?? '')), 0, 100);
    $ip = (string) Audit::ip();
    try {
        LoginGuard::assertAllowed($uname, $ip);
    } catch (\RuntimeException $ex) {
        Audit::log('login_blocked', 'user', null, ['username' => $uname], ['id' => null, 'username' => $uname]);
        $error = $ex->getMessage();
    }
    if ($error === '') {
        try {
            $user = (new AuthService())->attempt($uname, (string) ($_POST['password'] ?? ''));
            LoginGuard::record($uname, $ip, true);
            Auth::login($user);
            Audit::log('login_success', 'user', $user->id);
            redirect(Auth::home($user->role));
        } catch (\RuntimeException $ex) {
            LoginGuard::record($uname, $ip, false);
            Audit::log('login_failed', 'user', null, ['username' => $uname], ['id' => null, 'username' => $uname]);
            $error = $ex->getMessage();
        }
    }
}

View::header('Login', [], '', 'auth');
if ($error !== '') { echo '<div class="alert alert-error" role="alert">' . e($error) . '</div>'; }
?>
<form method="post">
  <?= csrf_field() ?>
  <p><label>Username<br><input type="text" name="username" placeholder="Masukkan nama pengguna" maxlength="100" autocomplete="username" required autofocus></label></p>
  <p><label>Password<br><input type="password" name="password" placeholder="Masukkan password" maxlength="200" autocomplete="current-password" required></label></p>
  <p><button type="submit" class="btn-primary">Masuk</button></p>
</form>
<?php View::footer();
