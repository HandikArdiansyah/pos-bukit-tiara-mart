<?php
/**
 * Backup database ke storage/backups/ (folder tidak bisa diakses web). Simpan 14 backup terbaru.
 * Jalankan manual:  C:\xampp\php\php.exe bin\backup.php
 * Otomatis: jadwalkan bin\backup.bat di Windows Task Scheduler (harian). Salin hasilnya ke flashdisk/cloud secara berkala.
 * Password database dikirim lewat environment variable MYSQL_PWD (tidak muncul di daftar proses).
 */
if (PHP_SAPI !== 'cli') { exit; }
define('APP_NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Config;

$c = Config::get('db');
$dir = dirname(__DIR__) . '/storage/backups';
if (!is_dir($dir) && !mkdir($dir, 0775, true)) { fwrite(STDERR, "Tidak dapat membuat $dir\n"); exit(1); }

$candidates = array_filter([getenv('MYSQLDUMP_PATH') ?: null, 'C:\\xampp\\mysql\\bin\\mysqldump.exe', '/opt/lampp/bin/mysqldump', 'mysqldump', 'mariadb-dump']);
$bin = null;
foreach ($candidates as $cand) {
    $probe = @shell_exec(escapeshellarg($cand) . ' --version 2>&1');
    if ($probe && stripos($probe, 'dump') !== false) { $bin = $cand; break; }
}
if ($bin === null) { fwrite(STDERR, "mysqldump tidak ditemukan. Isi MYSQLDUMP_PATH.\n"); exit(1); }

$file = $dir . '/backup_' . $c['name'] . '_' . date('Ymd_His') . '.sql';
$cmd = [$bin, '--host=' . $c['host'], '--port=' . ($c['port'] ?? 3306), '--user=' . $c['user'], '--single-transaction', '--routines', '--triggers', '--default-character-set=utf8mb4', '--result-file=' . $file, $c['name']];
$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['MYSQL_PWD' => (string) $c['pass']]));
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
$rc = proc_close($proc);
if ($rc !== 0 || !is_file($file) || filesize($file) < 1000) {
    @unlink($file);
    fwrite(STDERR, 'Backup gagal: ' . \App\Core\Logger::scrub($err) . "\n");
    exit(1);
}
@chmod($file, 0640);
$files = glob($dir . '/backup_*.sql') ?: [];
rsort($files);
foreach (array_slice($files, 14) as $old) { @unlink($old); }
echo 'Backup selesai: ' . basename($file) . ' (' . number_format(filesize($file) / 1024, 0) . " KB)\n";
