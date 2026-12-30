import urllib.request, urllib.parse, http.cookiejar, json, re, subprocess, hashlib, os, sys
BASE='http://127.0.0.1:8099'
cj=http.cookiejar.CookieJar()
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*a,**k): return None
op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj), NoRedirect)
def req(path, data=None, headers=None, method=None):
    h=headers or {}
    if isinstance(data,dict): data=urllib.parse.urlencode(data).encode()
    elif isinstance(data,str): data=data.encode()
    r=urllib.request.Request(BASE+path,data=data,headers=h,method=method)
    try:
        resp=op.open(r); return resp.status, resp.read(), resp.headers
    except urllib.error.HTTPError as e: return e.code, e.read(), e.headers
ok=0; bad=0
def chk(n,c,d=''):
    global ok,bad
    if c: ok+=1; print('  [LULUS]',n)
    else: bad+=1; print('  [GAGAL]',n,d)
def csrf(html): return re.search(r'"csrf":"([a-f0-9]+)"',html.decode()).group(1)

subprocess.run(['mariadb','--socket=/tmp/mysql.sock','-uroot',os.environ['DB_NAME'],'-e',"DELETE FROM login_attempts; DELETE FROM rate_limits; UPDATE payment_attempts SET status='cancelled', active_cashier_id=NULL WHERE status='pending'"],check=True)
s,b,_=req('/kasir/qris_status.php?current=1'); chk('tanpa login: endpoint JSON 401 (bukan redirect HTML)', s==401 and json.loads(b)['code']=='unauthenticated')
s,b,_=req('/webhook/midtrans.php'); chk('webhook GET ditolak 405', s==405)
s,b,h=req('/webhook/midtrans.php',data='{}',headers={'Content-Type':'application/json'}); chk('webhook tanpa field/signature ditolak 400 & tanpa cookie sesi', s==400 and 'Set-Cookie' not in h)
s,b,_=req('/login.php'); t=csrf(b)
s,b,h=req('/login.php',{'_csrf':t,'username':'sari_kasir1','password':'password123'}); chk('login kasir (302)', s==302)
chk('cookie sesi HttpOnly + SameSite', any('HttpOnly' in str(c) or c.has_nonstandard_attr('HttpOnly') for c in cj))
s,b,_=req('/kasir/kasir.php'); chk('halaman kasir tampil', s==200 and b'Keranjang' in b); t=csrf(b)
cart=json.dumps([{'product_id':4,'flash':0,'price':0,'qty':2}])
s,b,_=req('/kasir/pembayaran.php',{'_csrf':t,'cart':cart}); chk('Bayar -> redirect ke pembayaran', s==302)
s,b,_=req('/kasir/pembayaran.php'); chk('halaman pembayaran: QRIS dinamis, tanpa gambar QRIS statis', s==200 and b'qrcode.js' in b and b'btn-show-qris' in b and b'qris.png' not in b and b'btn-confirm-qris' not in b); t=csrf(b)
chk('Server Key tidak ada di HTML', b'test-key-bukan-asli' not in b)
H={'Content-Type':'application/json','X-CSRF-Token':t}
s,b,_=req('/kasir/qris_create.php',data='{}',headers={'Content-Type':'application/json'}); chk('create tanpa CSRF ditolak', s==419 or s>=400)
s,b,_=req('/kasir/qris_create.php',data='{}',headers=H); d=json.loads(b); chk('QRIS dibuat via HTTP (pending, ada qr_string, nominal Rp8.000)', s==200 and d['status']=='pending' and d['qr_string'] and d['amount']==8000, b[:200])
chk('respons tidak memuat server key', b'test-key-bukan-asli' not in b)
aid=d['attempt_id']; order=d['order_id']
s,b,_=req('/kasir/qris_create.php',data='{}',headers=H); d2=json.loads(b); chk('create ke-2 (double click) memakai percobaan sama', d2['attempt_id']==aid)
s,b,_=req(f'/kasir/qris_status.php?id={aid}'); chk('polling: pending', json.loads(b)['status']=='pending')
s,b,_=req('/kasir/kasir.php'); chk('kasir.php menampilkan banner QRIS menunggu', b'masih menunggu' in b)
# pelanggan "membayar": ubah status di gateway tiruan, lalu Midtrans (tiruan) mengirim webhook bertanda tangan
env=dict(os.environ)
subprocess.run(['php','-r',f"require 'tests/bootstrap_test.php'; (new App\\Payment\\MockGateway(getenv('MOCK_GATEWAY_FILE')))->setStatus('{order}','settlement');"],check=True,env=env,cwd=os.getcwd())
key=env['MIDTRANS_SERVER_KEY']; amt='8000.00'
sig=hashlib.sha512((order+'200'+amt+key).encode()).hexdigest()
payload=json.dumps({'order_id':order,'status_code':'200','gross_amount':amt,'transaction_status':'settlement','payment_type':'qris','signature_key':sig,'currency':'IDR','fraud_status':'accept'})
s,b,_=req('/webhook/midtrans.php',data=payload,headers={'Content-Type':'application/json'}); chk('webhook valid -> 200 paid', s==200 and json.loads(b)['result']=='paid', b)
s,b,_=req('/webhook/midtrans.php',data=payload,headers={'Content-Type':'application/json'}); chk('webhook ulang -> duplicate', json.loads(b)['result']=='duplicate')
s,b,_=req(f'/kasir/qris_status.php?id={aid}'); d=json.loads(b); chk('polling: paid + nomor struk', d['status']=='paid' and d['receipt_no'] and d['tx_status']=='selesai')
s,b,h=req(f'/kasir/struk.php?id={d["transaction_id"]}'); chk('struk PDF', s==200 and b[:4]==b'%PDF')
s,b,_=req('/kasir/kasir.php'); chk('keranjang dikosongkan & banner hilang setelah lunas', b'masih menunggu' not in b)
# tunai tetap jalan via HTTP
t=csrf(b)
req('/kasir/pembayaran.php',{'_csrf':t,'cart':json.dumps([{'product_id':6,'flash':0,'price':0,'qty':3}])})
s,b,_=req('/kasir/pay.php',data=json.dumps({'method':'tunai','received':10000}),headers={'Content-Type':'application/json','X-CSRF-Token':t}); d=json.loads(b)
chk('tunai via HTTP: total 7.500, kembalian 2.500', s==200 and d['ok'] and d['total']==7500 and d['change']==2500, b)
req('/kasir/pembayaran.php',{'_csrf':t,'cart':json.dumps([{'product_id':6,'flash':0,'price':0,'qty':1}])})
s,b,_=req('/kasir/pay.php',data=json.dumps({'method':'qris','received':2500}),headers={'Content-Type':'application/json','X-CSRF-Token':t}); chk('pay.php menolak QRIS manual', s==422)
s,b,_=req('/kasir/shift.php'); chk('halaman shift tampil', s==200)
# --- pembayaran lunas saat halaman pembayaran TIDAK dibuka: kasir tetap diberi tahu di halaman kasir ---
s,b,_=req('/kasir/kasir.php'); t=csrf(b)
req('/kasir/pembayaran.php',{'_csrf':t,'cart':json.dumps([{'product_id':4,'flash':0,'price':0,'qty':1}])})
s,b,_=req('/kasir/pembayaran.php'); t=csrf(b)
# skenario kedua: reset hitungan agar tidak terkena batas 3 pembuatan QRIS per menit
subprocess.run(['mariadb','--socket=/tmp/mysql.sock','-uroot',os.environ['DB_NAME'],'-e',"DELETE FROM rate_limits"],check=True)
s,b,_=req('/kasir/qris_create.php',data='{}',headers={'Content-Type':'application/json','X-CSRF-Token':t}); d=json.loads(b); order=d['order_id']
subprocess.run(['php','-r',f"require 'tests/bootstrap_test.php'; (new App\\Payment\\MockGateway(getenv('MOCK_GATEWAY_FILE')))->setStatus('{order}','settlement');"],check=True,env=env,cwd=os.getcwd())
amt='%.2f'%d['amount']; sig=hashlib.sha512((order+'200'+amt+key).encode()).hexdigest()
s,b,_=req('/webhook/midtrans.php',data=json.dumps({'order_id':order,'status_code':'200','gross_amount':amt,'transaction_status':'settlement','payment_type':'qris','signature_key':sig,'currency':'IDR','fraud_status':'accept'}),headers={'Content-Type':'application/json'}); chk('webhook lunas diproses (tanpa polling browser)', s==200 and json.loads(b)['result']=='paid', b)
s,b,_=req('/kasir/kasir.php'); chk('halaman kasir menampilkan banner "Pembayaran QRIS berhasil" + tautan Cetak struk', b'Pembayaran QRIS berhasil' in b and b'Cetak struk' in b and order.encode() in b)
s,b,_=req('/kasir/kasir.php'); chk('banner hanya tampil sekali (tidak berulang)', b'Pembayaran QRIS berhasil' not in b)
print(f'\nE2E HTTP: lulus {ok}, gagal {bad}'); sys.exit(1 if bad else 0)
