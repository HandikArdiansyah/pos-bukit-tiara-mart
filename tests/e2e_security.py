#!/usr/bin/env python3
"""Uji keamanan via HTTP (server PHP bawaan, DB *_test). Lihat docs/KEAMANAN.md untuk cara menjalankan."""
import urllib.request, urllib.parse, http.cookiejar, json, re, subprocess, os, sys, time

ok = bad = 0
def chk(n, c, d=''):
    global ok, bad
    if c: ok += 1; print('  [LULUS]', n)
    else: bad += 1; print('  [GAGAL]', n, d)

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None

class Client:
    def __init__(self, base):
        self.base = base; self.cj = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cj), NoRedirect)
    def req(self, path, data=None, headers=None):
        if isinstance(data, dict): data = urllib.parse.urlencode(data).encode()
        elif isinstance(data, str): data = data.encode()
        r = urllib.request.Request(self.base + path, data=data, headers=headers or {})
        try:
            x = self.op.open(r); return x.status, x.read(), x.headers
        except urllib.error.HTTPError as e: return e.code, e.read(), e.headers
    def csrf(self, path='/login.php'):
        s, b, _ = self.req(path); return re.search(r'"csrf":"([a-f0-9]+)"', b.decode()).group(1)
    def login(self, u, p):
        t = self.csrf(); return self.req('/login.php', {'_csrf': t, 'username': u, 'password': p})

def sql(q):
    subprocess.run(['mariadb', '--socket=/tmp/mysql.sock', '-uroot', os.environ['DB_NAME'], '-e', q], check=True)

def server(port, extra=None):
    env = dict(os.environ); env['APP_URL'] = f'http://127.0.0.1:{port}'; env.update(extra or {})
    return subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', os.getcwd()], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

PW = 'RahasiaKu2026'
phash = subprocess.check_output(['php', '-r', f"echo password_hash('{PW}', PASSWORD_DEFAULT);"]).decode()
sql(f"INSERT INTO users (username, password_hash, role) VALUES ('uji_e2e', '{phash}', 'kasir'), ('uji_kepala', '{phash}', 'kepala_toko') ON DUPLICATE KEY UPDATE password_hash='{phash}', is_active=1")
sql("DELETE FROM login_attempts; DELETE FROM rate_limits")

s1 = server(8097); s2 = server(8098, {'SESSION_IDLE_SECONDS': '60'}); time.sleep(1.5)
try:
    c = Client('http://127.0.0.1:8097')
    print('\n== Header keamanan ==')
    s, b, h = c.req('/login.php')
    csp = h.get('Content-Security-Policy', '')
    chk('CSP: default-src self, object-src none, base-uri self', "default-src 'self'" in csp and "object-src 'none'" in csp and "base-uri 'self'" in csp)
    chk('X-Frame-Options & nosniff & Referrer-Policy', h.get('X-Frame-Options') == 'SAMEORIGIN' and h.get('X-Content-Type-Options') == 'nosniff' and h.get('Referrer-Policy') == 'same-origin')
    chk('Permissions-Policy ada', 'camera=()' in h.get('Permissions-Policy', ''))
    ck = [x for x in h.get_all('Set-Cookie') or [] if 'PHPSESSID' in x]
    chk('cookie sesi HttpOnly + SameSite=Lax', bool(ck) and 'HttpOnly' in ck[0] and 'SameSite=Lax' in ck[0], str(ck))

    print('\n== CSRF & SQL injection pada login ==')
    s, b, _ = c.req('/login.php', {'username': 'uji_e2e', 'password': PW}); chk('login tanpa token CSRF ditolak (419)', s == 419)
    for u, p in [("' OR '1'='1", "' OR '1'='1"), ("admin'--", 'x'), ("uji_e2e' -- ", 'x'), ("' UNION SELECT 1,2,3,4,5 -- ", 'x'), ('uji_e2e', "' OR 1=1 -- ")]:
        s, b, _ = c.login(u, p)
        chk(f'SQLi login ditolak aman: {u[:22]!r}', s == 200 and b'salah' in b and b'Fatal' not in b and b'PDOException' not in b and b'SQLSTATE' not in b, f'status={s}')
    s, b, _ = c.login('uji_e2e', 'salah'); chk('pesan error generik (tidak membedakan user ada/tidak)', b'Username atau password salah' in b)

    print('\n== Brute force ==')
    bc = Client('http://127.0.0.1:8097')
    for i in range(5): bc.login('dedi_kasir2', 'salah%d' % i)
    s, b, _ = bc.login('dedi_kasir2', 'password123')
    chk('setelah 5 gagal, password BENAR pun ditolak (terkunci)', b'Terlalu banyak' in b and s == 200)
    oc = Client('http://127.0.0.1:8097')
    s, b, _ = oc.login('uji_e2e', PW); chk('akun lain tetap bisa login (tidak ikut terkunci)', s == 302)

    print('\n== Alur login & hak ganti password ==')
    fc = Client('http://127.0.0.1:8097')
    s, b, h = fc.login('sari_kasir1', 'password123'); chk('kasir login (password contoh) langsung ke halaman kasir, TANPA dialihkan ke ganti password', s == 302 and 'ganti-password' not in h.get('Location', ''), h.get('Location', ''))
    s, b, h = fc.req('/kasir/kasir.php'); chk('halaman kasir bisa diakses', s == 200)
    s, b, h = fc.req('/kasir/qris_status.php?current=1'); chk('endpoint JSON kasir bisa dipakai', s == 200)
    chk('Cache-Control no-store untuk halaman login-an', 'no-store' in h.get('Cache-Control', ''))
    s, b, h = fc.req('/ganti-password.php'); chk('kasir TIDAK bisa membuka halaman ganti password (hanya kepala toko)', s == 302)
    kc = Client('http://127.0.0.1:8097')
    s, b, h = kc.login('uji_kepala', PW); chk('kepala toko login', s == 302 and 'ganti-password' not in h.get('Location', ''))
    s, b, h = kc.req('/ganti-password.php'); chk('kepala toko bisa membuka halaman ganti password', s == 200)
    t = kc.csrf('/ganti-password.php')
    s, b, _ = kc.req('/ganti-password.php', {'_csrf': t, 'old_password': PW, 'new_password': 'abc', 'confirm_password': 'abc'}); chk('password baru lemah ditolak', b'minimal 8' in b)
    s, b, _ = kc.req('/ganti-password.php', {'_csrf': t, 'old_password': 'salahsalah1', 'new_password': 'Baru!Aman2026', 'confirm_password': 'Baru!Aman2026'}); chk('password lama salah ditolak', b'Password lama salah' in b)
    s, b, h = kc.req('/ganti-password.php', {'_csrf': t, 'old_password': PW, 'new_password': 'Baru!Aman2026', 'confirm_password': 'Baru!Aman2026'}); chk('kepala toko berhasil ganti password sendiri', s == 302)
    nc = Client('http://127.0.0.1:8097'); s, b, _ = nc.login('uji_kepala', PW); chk('password lama tidak berlaku lagi', b'salah' in b)
    s, b, h = kc.req('/kepala/karyawan.php'); chk('halaman Karyawan menampilkan peringatan akun ber-password contoh', s == 200 and b'password contoh' in b)

    print('\n== XSS ==')
    xs = '<img src=x onerror=alert(1)></script><script>alert(2)</script>'
    sql("UPDATE products SET name = '" + xs.replace("'", "''") + "' WHERE id = 4")
    s, b, _ = c.login('uji_e2e', PW)
    s, b, _ = c.req('/kasir/kasir.php'); body = b.decode()
    chk('nama produk berisi HTML/script tidak dieksekusi (di-escape)', '<img src=x onerror' not in body and '</script><script>alert(2)' not in body and s == 200)
    sql("UPDATE products SET name = 'Air Mineral 600ml' WHERE id = 4")

    print('\n== Akses tanpa hak ==')
    s, b, h = c.req('/kepala/dashboard.php'); chk('kasir membuka halaman kepala toko -> dialihkan', s == 302)
    s, b, h = c.req('/kepala/audit.php'); chk('kasir membuka audit log -> dialihkan', s == 302)
    s, b, _ = Client('http://127.0.0.1:8097').req('/kasir/pay.php', '{}', {'Content-Type': 'application/json'}); chk('endpoint pembayaran tanpa login -> 401', s == 401)

    print('\n== Audit log ==')
    n = subprocess.check_output(['mariadb', '--socket=/tmp/mysql.sock', '-uroot', os.environ['DB_NAME'], '-N', '-e', "SELECT GROUP_CONCAT(DISTINCT action) FROM audit_logs"]).decode()
    chk('login gagal/blok/sukses & ganti password tercatat', all(x in n for x in ['login_failed', 'login_blocked', 'login_success', 'password_changed']), n)

    print('\n== Rate limit webhook ==')
    # Jendela tetap per menit: isi hitungan ke 299 agar hasilnya deterministik (tidak bergantung batas menit).
    sql("INSERT INTO rate_limits (bucket, window_start, hits) VALUES ('webhook:127.0.0.1', FLOOR(UNIX_TIMESTAMP()/60)*60, 299) ON DUPLICATE KEY UPDATE hits = 299")
    codes = [Client('http://127.0.0.1:8097').req('/webhook/midtrans.php', '{}', {'Content-Type': 'application/json'})[0] for _ in range(4)]
    chk('permintaan ke-300 masih diproses (400 payload kosong), setelahnya dijawab 429', codes[0] == 400 and codes[1:] == [429, 429, 429], str(codes))

    print('\n== Sesi tidak aktif kedaluwarsa ==')
    ic = Client('http://127.0.0.1:8098'); ic.login('uji_e2e', PW)
    s, b, _ = ic.req('/kasir/kasir.php'); chk('sesi aktif: halaman kasir tampil', s == 200)
    time.sleep(35)
    s, b, _ = ic.req('/kasir/kasir.php'); chk('aktivitas dalam batas waktu memperpanjang sesi', s == 200)
    time.sleep(62)   # melewati batas tidak aktif (60 dtk)
    s, b, h = ic.req('/kasir/kasir.php'); chk('setelah tidak aktif > batas: sesi berakhir, diarahkan ke login', s == 302 and 'login' in h.get('Location', ''))
    s, b, h = ic.req('/kasir/qris_status.php?current=1'); chk('endpoint JSON setelah sesi berakhir -> 401', s == 401)
    s, b, _ = ic.req('/login.php'); chk('pesan "Sesi berakhir" ditampilkan', b'Sesi berakhir' in b)
finally:
    s1.terminate(); s2.terminate()
print(f'\nE2E keamanan: lulus {ok}, gagal {bad}'); sys.exit(1 if bad else 0)
