#!/usr/bin/env python3
"""Simpan HTML halaman (login, kasir, kepala) ke /tmp untuk uji DOM (tests/dom_kasir.js). Butuh DB *_test + php -S."""
import urllib.request, urllib.parse, http.cookiejar, re, os, subprocess, time
class NR(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*a,**k): return None
def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NR)
B='http://127.0.0.1:8094'
def get(op,p,d=None):
    if isinstance(d,dict): d=urllib.parse.urlencode(d).encode()
    try: return op.open(urllib.request.Request(B+p,data=d)).read().decode()
    except urllib.error.HTTPError as e: return e.read().decode()
subprocess.run(['mariadb','--socket=/tmp/mysql.sock','-uroot',os.environ['DB_NAME'],'-e',"DELETE FROM login_attempts; DELETE FROM rate_limits; UPDATE payment_attempts SET status='cancelled', active_cashier_id=NULL WHERE status='pending'"],check=True)
srv=subprocess.Popen(['php','-S','127.0.0.1:8094','-t',os.getcwd()],env=dict(os.environ,APP_URL=B),stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL); time.sleep(1.5)
try:
    anon=client(); open('/tmp/page_login.html','w').write(get(anon,'/login.php'))
    for name,user,path in [('kasir','sari_kasir1','/kasir/kasir.php'),('kepala','budi_kepala','/kepala/dashboard.php'),('manager','rina_manager','/manager/index.php')]:
        op=client(); t=re.search(r'"csrf":"([a-f0-9]+)"',get(op,'/login.php')).group(1)
        get(op,'/login.php',{'_csrf':t,'username':user,'password':'password123'})
        html=get(op,path); open(f'/tmp/page_{name}.html','w').write(html)
        if name=='kasir':   # halaman pembayaran: masukkan keranjang lebih dulu
            import json as _j
            t2=re.search(r'"csrf":"([a-f0-9]+)"',html).group(1)
            get(op,'/kasir/pembayaran.php',{'_csrf':t2,'cart':_j.dumps([{'product_id':4,'flash':0,'price':0,'qty':2}])})
            open('/tmp/page_pembayaran.html','w').write(get(op,'/kasir/pembayaran.php'))
finally: srv.terminate()
print('ok')
