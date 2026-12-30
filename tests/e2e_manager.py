#!/usr/bin/env python3
"""Uji HTTP halaman manager (sidebar, hak akses, konfirmasi opname, ekspor). DB *_test + php -S."""
import urllib.request, urllib.parse, http.cookiejar, re, os, subprocess, sys, time
class NR(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*a,**k): return None
class C:
    def __init__(s,b): s.b=b; s.op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NR)
    def req(s,p,d=None):
        if isinstance(d,dict): d=urllib.parse.urlencode(d).encode()
        try: x=s.op.open(urllib.request.Request(s.b+p,data=d)); return x.status,x.read().decode(),x.headers
        except urllib.error.HTTPError as e: return e.code,e.read().decode(),e.headers
    def csrf(s,p='/login.php'): return re.search(r'"csrf":"([a-f0-9]+)"',s.req(p)[1]).group(1)
    def login(s,u,pw): return s.req('/login.php',{'_csrf':s.csrf(),'username':u,'password':pw})
ok=bad=0
def chk(n,c,d=''):
    global ok,bad
    if c: ok+=1; print('  [LULUS]',n)
    else: bad+=1; print('  [GAGAL]',n,d)
def sql(q): return subprocess.check_output(['mariadb','--socket=/tmp/mysql.sock','-uroot',os.environ['DB_NAME'],'-N','-e',q]).decode().strip()
sql("DELETE FROM login_attempts; DELETE FROM rate_limits")
# mulai dari kondisi bersih: opname yang menunggu (data contoh) dianggap sudah dikonfirmasi
sql("UPDATE stock_opnames SET manager_confirmation='dikonfirmasi', confirmed_at=NOW(), confirmed_by=4 WHERE compensation_status='diganti' AND manager_confirmation='belum'")
srv=subprocess.Popen(['php','-S','127.0.0.1:8095','-t',os.getcwd()],env=dict(os.environ,APP_URL='http://127.0.0.1:8095'),stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL); time.sleep(1.5)
try:
    m=C('http://127.0.0.1:8095'); s,b,h=m.login('rina_manager','password123'); chk('manager login',s==302)
    s,b,_=m.req('/manager/index.php'); chk('Dashboard: ada sidebar & menu Dashboard/Opname/Laporan/Log out', s==200 and 'class="sidebar"' in b and all(x in b for x in ['>Dashboard<','Opname','>Laporan<','>Log out<']))
    chk('Dashboard: menu aktif = Dashboard', re.search(r'class="is-active"[^>]*>Dashboard<',b) is not None)
    chk('Dashboard: tombol Log out lama & form ekspor lama sudah dipindah', 'btn-danger">Log out' not in b and 'name="tabel"' not in b)
    chk('Dashboard: KPI & grafik tetap ada', 'Total penjualan' in b and 'id="trend"' in b)
    s,b,_=m.req('/manager/laporan.php'); chk('Laporan: sidebar + form ekspor + jenis laporan', s==200 and 'class="sidebar"' in b and 'name="tabel"' in b and 'Stok opname' in b)
    chk('Laporan: menu aktif = Laporan', re.search(r'class="is-active"[^>]*>Laporan<',b) is not None)
    s,b,h=m.req('/manager/export.php?mode=all&tabel=penjualan'); chk('Ekspor PDF jalan', s==200 and b.startswith('%PDF'))
    s,b,h=m.req('/manager/export.php?mode=all&tabel=ngawur'); chk('jenis laporan tidak valid -> kembali ke halaman Laporan', s==302 and 'laporan.php' in h.get('Location',''))
    s,b,_=m.req('/manager/opname.php'); chk('Opname: kosong -> pesan tidak ada yang menunggu', s==200 and 'Tidak ada pembayaran stok opname' in b)
    # siapkan 1 opname menunggu konfirmasi manager (barang minus 2, sudah "diganti" oleh kepala toko)
    sql("INSERT INTO stock_opnames (session_no, product_id, old_qty, new_qty, unit_price, loss_value, compensation_status, manager_confirmation, created_by) VALUES ('OPN-UJI', 4, 10, 8, 4000, 8000, 'diganti', 'belum', 2)")
    chk('data uji opname menunggu ada', sql("SELECT COUNT(*) FROM v_opname_awaiting_manager")=='1')
    s,b,_=m.req('/manager/index.php'); chk('lencana (1) di menu Opname + banner di Dashboard', 'Opname (1)' in b and 'Buka Konfirmasi Opname' in b)
    s,b,_=m.req('/manager/opname.php'); chk('Opname: tabel item & tombol Konfirmasi', 'id="card-opname"' in b and 'Air Mineral' in b and 'Rp' in b)
    t=m.csrf('/manager/opname.php'); s,b,h=m.req('/manager/opname.php',{'_csrf':t,'action':'confirm_opname'}); chk('konfirmasi opname -> redirect', s==302)
    chk('setelah konfirmasi tidak ada lagi yang menunggu', sql("SELECT COUNT(*) FROM v_opname_awaiting_manager")=='0')
    chk('audit mencatat compensation_confirm', int(sql("SELECT COUNT(*) FROM audit_logs WHERE action='compensation_confirm'"))>=1)
    s,b,_=m.req('/manager/index.php'); chk('lencana & banner hilang', 'Buka Konfirmasi Opname' not in b and 'Opname (' not in b)
    s,b,h=m.req('/manager/opname.php',{'action':'confirm_opname'}); chk('POST konfirmasi tanpa token CSRF ditolak', s in (400,403,419))
    k=C('http://127.0.0.1:8095'); k.login('sari_kasir1','password123')
    for pth in ['/manager/index.php','/manager/opname.php','/manager/laporan.php','/manager/export.php?tabel=penjualan']:
        s,b,h=k.req(pth); chk(f'kasir ditolak mengakses {pth}', s==302 and 'login' in h.get('Location','') or s==302)
    s,b,h=m.req('/logout.php'); chk('Log out dari sidebar manager bekerja', s==302)
finally: srv.terminate()
print(f'\nE2E manager: lulus {ok}, gagal {bad}'); sys.exit(1 if bad else 0)
