<?php
/**
 * Pengujian kontrol keamanan (level aplikasi). Jalankan dengan env yang sama seperti tests/run.php, SETELAH run.php
 * (memakai database *_test yang sudah dibuat). Pengujian HTTP (header, SQLi, XSS, sesi) ada di tests/e2e_security.py.
 */
require __DIR__ . '/bootstrap_test.php';

use App\Core\Audit;
use App\Core\Database;
use App\Core\LoginGuard;
use App\Core\PasswordPolicy;
use App\Core\RateLimiter;
use App\Repository\UserRepository;
use App\Service\UserService;

$db = Database::pdo();
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  [LULUS] ' : '  [GAGAL] ') . $n . ($ok || $d === '' ? '' : "  => $d") . "\n"; }
function one(string $sql, array $a = []) { global $db; $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); }

echo "\n== Kebijakan password ==\n";
check('terlalu pendek ditolak', PasswordPolicy::validate('abc123') !== null);
check('tanpa angka ditolak', PasswordPolicy::validate('hanyahuruf') !== null);
check('tanpa huruf ditolak', PasswordPolicy::validate('1234567890') !== null);
check('password umum ditolak', PasswordPolicy::validate('password123') !== null);
check('memuat username ditolak', PasswordPolicy::validate('budi2026ok', 'budi') !== null);
check('lebih dari 72 byte ditolak (batas bcrypt)', PasswordPolicy::validate(str_repeat('a1', 40)) !== null);
check('password kuat diterima', PasswordPolicy::validate('Kopi!Hitam77') === null);

echo "
== Pengelolaan user oleh kepala toko ==\n";
$svc = new UserService();
try { $svc->save(['username' => 'baru1', 'password' => 'abc', 'role' => 'kasir']); check('password lemah ditolak saat membuat user', false); } catch (\InvalidArgumentException) { check('password lemah ditolak saat membuat user', true); }
try { $svc->save(['username' => "x'; DROP TABLE users;--", 'password' => 'Kopi!Hitam77', 'role' => 'kasir']); check('username berisi karakter berbahaya ditolak', false); } catch (\InvalidArgumentException) { check('username berisi karakter berbahaya ditolak', (int) one('SELECT COUNT(*) FROM users') > 3); }
$svc->save(['username' => 'baru1', 'password' => 'Kopi!Hitam77', 'role' => 'kasir']);
check('user baru dibuat oleh kepala toko dan bisa langsung login', (int) one("SELECT COUNT(*) FROM users WHERE username = 'baru1' AND is_active = 1") === 1);
check('password tersimpan sebagai hash (bukan teks asli)', !str_contains((string) one("SELECT password_hash FROM users WHERE username = 'baru1'"), 'Kopi') && password_verify('Kopi!Hitam77', (string) one("SELECT password_hash FROM users WHERE username = 'baru1'")));
check('audit mencatat user_create tanpa password', (int) one("SELECT COUNT(*) FROM audit_logs WHERE action = 'user_create' AND detail NOT LIKE '%Kopi%'") === 1);

$fails = function (callable $fn): bool { try { $fn(); return false; } catch (\InvalidArgumentException) { return true; } };
check('kepala toko tidak bisa menghapus akun sendiri', $fails(fn () => $svc->deactivate(1, 1)) && (int) one('SELECT is_active FROM users WHERE id = 1') === 1);
check('kepala toko tidak bisa mengubah peran sendiri', $fails(fn () => $svc->save(['username' => 'budi_kepala', 'password' => '', 'role' => 'kasir'], 1, 1)) && one('SELECT role FROM users WHERE id = 1') === 'kepala_toko');
check('pelaku yang bukan kepala toko aktif ditolak', $fails(fn () => $svc->deactivate(1, 2)));
$uid = (int) one("SELECT id FROM users WHERE username = 'baru1'");
$svc->deactivate($uid, 1);
check('kepala toko bisa menghapus user lain', (int) one('SELECT is_active FROM users WHERE id = ?', [$uid]) === 0);

echo "\n== Pembatasan login (brute force) ==\n";
$ip = '10.0.0.7';
for ($i = 0; $i < 4; $i++) { LoginGuard::record('korban', $ip, false); }
try { LoginGuard::assertAllowed('korban', $ip); check('4 kegagalan: belum terkunci', true); } catch (\RuntimeException) { check('4 kegagalan: belum terkunci', false); }
LoginGuard::record('korban', $ip, false);
try { LoginGuard::assertAllowed('korban', $ip); check('5 kegagalan: terkunci', false); } catch (\RuntimeException $e) { check('5 kegagalan: terkunci dengan pesan waktu tunggu', str_contains($e->getMessage(), 'menit')); }
try { LoginGuard::assertAllowed('korban', '10.9.9.9'); check('pemilik akun dari IP lain TIDAK ikut terkunci', true); } catch (\RuntimeException) { check('pemilik akun dari IP lain TIDAK ikut terkunci', false); }
LoginGuard::record('korban', '10.1.1.1', false); LoginGuard::record('KORBAN ', $ip, true);
try { LoginGuard::assertAllowed('korban', $ip); check('login berhasil mereset hitungan kegagalan', true); } catch (\RuntimeException) { check('login berhasil mereset hitungan kegagalan', false); }
for ($i = 0; $i < 20; $i++) { LoginGuard::record('u' . $i, '10.5.5.5', false); }
try { LoginGuard::assertAllowed('lain', '10.5.5.5'); check('IP dengan 20 kegagalan (password spraying) terkunci', false); } catch (\RuntimeException) { check('IP dengan 20 kegagalan (password spraying) terkunci', true); }

echo "\n== Rate limiter ==\n";
$ok = 0; for ($i = 0; $i < 7; $i++) { if (RateLimiter::hit('uji:a', 5, 60)) { $ok++; } }
check('permintaan ke-6 dan seterusnya ditolak (batas 5/menit)', $ok === 5);
check('bucket lain tidak terpengaruh', RateLimiter::hit('uji:b', 5, 60));

echo "\n== Audit log ==\n";
Audit::log('uji_aksi', 'x', 1, ['password' => 'RAHASIA', 'server_key' => 'KUNCI', 'catatan' => 'ok'], ['id' => 2, 'username' => 'sari_kasir1']);
$d = (string) one("SELECT detail FROM audit_logs WHERE action = 'uji_aksi'");
check('audit menyamarkan password/kunci', !str_contains($d, 'RAHASIA') && !str_contains($d, 'KUNCI') && str_contains($d, 'ok'));
check('audit menyimpan pelaku', one("SELECT username FROM audit_logs WHERE action = 'uji_aksi'") === 'sari_kasir1');

echo "\n== Audit kode: tidak ada SQL dari input yang disambung mentah ==\n";
$bad = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)) as $f) {
    $p = (string) $f;
    if (!str_ends_with($p, '.php') || str_contains($p, '/tests/') || str_contains($p, '/database/')) { continue; }
    foreach (file($p) as $n => $line) {
        if (preg_match('/->(query|exec|prepare)\(\s*["\'][^"\']*["\']\s*\.\s*\$_(GET|POST|REQUEST|COOKIE)/', $line) || preg_match('/->(query|exec|prepare)\(\s*"[^"]*\$_(GET|POST|REQUEST|COOKIE)/', $line)) {
            $bad[] = basename($p) . ':' . ($n + 1);
        }
    }
}
check('tidak ada query yang memuat $_GET/$_POST/$_REQUEST langsung', $bad === [], implode(', ', $bad));

echo "\nRingkasan keamanan: Lulus $pass, Gagal $fail\n";
exit($fail > 0 ? 1 : 0);
