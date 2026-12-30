# Audit tampilan responsif (HP/tablet/desktop) dengan Chromium via Playwright. Jalankan server (php -S 127.0.0.1:8093) dengan DB uji, lalu: python3 tests/responsive_audit.py
import os, json
from playwright.sync_api import sync_playwright
B='http://127.0.0.1:8093'
VIEWS={'hp':dict(viewport={'width':390,'height':844},device_scale_factor=2,is_mobile=True,has_touch=True,user_agent='Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148'),
       'tablet':dict(viewport={'width':820,'height':1180},device_scale_factor=1,is_mobile=True,has_touch=True),
       'desktop':dict(viewport={'width':1366,'height':768})}
JS_OVER='''() => { const de=document.documentElement, w=de.clientWidth, off=[];
  document.querySelectorAll('body *').forEach(el=>{ const r=el.getBoundingClientRect(); const cs=getComputedStyle(el);
    if(r.width>0 && r.height>0 && cs.visibility!=='hidden' && cs.display!=='none' && (r.right>w+1||r.left<-1)){
      let p=el.parentElement, sc=false; while(p&&p!==document.body){const c=getComputedStyle(p); if(['auto','scroll'].includes(c.overflowX)){sc=true;break;} p=p.parentElement;}
      if(!sc && !(el.className&&el.className.toString().includes('auth-bubble'))) off.push((el.id?('#'+el.id):el.tagName.toLowerCase())+' ['+Math.round(r.left)+'..'+Math.round(r.right)+']'); } });
  return {scrollW:de.scrollWidth, clientW:w, offenders:[...new Set(off)].slice(0,4)}; }'''
JS_TAP='''() => { const bad=[]; document.querySelectorAll('button,a[href],input:not([type=hidden]),select').forEach(el=>{ const r=el.getBoundingClientRect(); const cs=getComputedStyle(el);
  if(r.width>0&&r.height>0&&cs.visibility!=='hidden'&&cs.display!=='none'&&(r.height<36)){ bad.push((el.innerText||el.value||el.name||el.id||el.tagName).toString().trim().slice(0,20)+' '+Math.round(r.width)+'x'+Math.round(r.height)); } });
  return {small:bad.length, sample:bad.slice(0,4)}; }'''
def login(page,user):
    page.goto(B+'/login.php'); page.fill('input[name=username]',user); page.fill('input[name=password]','password123'); page.click('button[type=submit]'); page.wait_for_load_state('networkidle')
PAGES={'kasir':[('kasir','/kasir/kasir.php'),('riwayat','/kasir/riwayat.php'),('shift','/kasir/shift.php')],
       'kepala':[('k_dashboard','/kepala/dashboard.php'),('k_transaksi','/kepala/transaksi.php'),('k_produk','/kepala/produk.php'),('k_stok','/kepala/stok.php'),('k_karyawan','/kepala/karyawan.php'),('k_audit','/kepala/audit.php'),('k_rekon','/kepala/rekonsiliasi.php')],
       'manager':[('m_dashboard','/manager/index.php'),('m_opname','/manager/opname.php'),('m_laporan','/manager/laporan.php')]}
USERS={'kasir':'sari_kasir1','kepala':'budi_kepala','manager':'rina_manager'}
res=[]
with sync_playwright() as pw:
    br=pw.chromium.launch()
    for vn,vp in VIEWS.items():
        ctx=br.new_context(**vp); page=ctx.new_page(); page.goto(B+'/login.php'); page.wait_for_load_state('networkidle')
        page.screenshot(path=f'/tmp/shots/{vn}_login.png'); res.append((vn,'login',page.evaluate(JS_OVER),page.evaluate(JS_TAP)))
        for role,pgs in PAGES.items():
            c2=br.new_context(**vp); p=c2.new_page(); p.on('dialog', lambda d: d.accept()); login(p,USERS[role])
            for name,path in pgs:
                p.goto(B+path); p.wait_for_load_state('networkidle')
                if name=='kasir':
                    try: p.locator('.product-card').first.click(); p.wait_for_timeout(300)
                    except Exception: pass
                p.screenshot(path=f'/tmp/shots/{vn}_{name}.png')
                res.append((vn,name,p.evaluate(JS_OVER),p.evaluate(JS_TAP)))
            if role=='kasir':
                try:
                    p.goto(B+'/kasir/kasir.php'); p.wait_for_load_state('networkidle'); p.locator('.product-card').first.click(); p.wait_for_timeout(300)
                    p.click('#btn-pay'); p.wait_for_load_state('networkidle'); p.screenshot(path=f'/tmp/shots/{vn}_pembayaran.png')
                    res.append((vn,'pembayaran',p.evaluate(JS_OVER),p.evaluate(JS_TAP)))
                    p.click('#m-qris', timeout=4000); p.wait_for_timeout(1800); p.screenshot(path=f'/tmp/shots/{vn}_qris_dialog.png')
                    res.append((vn,'qris_dialog',p.evaluate(JS_OVER),p.evaluate(JS_TAP)))
                    p.click('#btn-cancel-qris', timeout=3000); p.wait_for_timeout(500)
                except Exception as e: res.append((vn,'pembayaran/qris','ERR '+str(e)[:100],{}))
            c2.close()
        ctx.close()
    br.close()
bad=0
print(f"{'view':8s}{'halaman':16s}{'isi/layar':12s}{'melebar?':34s}{'tombol<36px':>12s}")
for vn,name,o,t in res:
    if isinstance(o,str): print(vn,name,o); bad+=1; continue
    over=o['scrollW']>o['clientW']+1; bad+= 1 if over else 0
    print(f"{vn:8s}{name:16s}{o['scrollW']:>4}/{o['clientW']:<7}{('YA '+str(o['offenders'][:2])) if over else 'tidak':34s}{t['small']:>6} {t['sample'][:2] if (vn=='hp' and t['small']) else ''}")
print('HALAMAN MELEBAR / ERROR:',bad); json.dump(res,open('/tmp/audit.json','w'))
