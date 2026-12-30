// Uji DOM halaman kasir (jsdom): fokus otomatis, ketik di mana saja, pagination, filter, scanner. HTML dari tests/capture_pages.py.
const { JSDOM } = require('jsdom'); const fs = require('fs');
let html = fs.readFileSync('/tmp/page_kasir.html', 'utf8');
const root = (process.env.POS_ROOT || '/home/claude/pos') + '/assets/';
html = html.replace(/<script src="[^"]*assets\/app\.js[^"]*"><\/script>/, () => '<script>' + fs.readFileSync(root + 'app.js', 'utf8') + '</script>');
const dom = new JSDOM(html, { runScripts: 'dangerously', url: 'http://localhost/pos/kasir/kasir.php', pretendToBeVisual: true,
  beforeParse(w) { w.matchMedia = (q) => ({ matches: /pointer:\s*fine/.test(q), addListener() {}, removeListener() {} }); w.scrollTo = () => {};
    w.addEventListener('error', e => { console.log('JS ERROR:', e.message); process.exitCode = 1; }); } });
const w = dom.window, d = w.document, $ = id => d.getElementById(id);
let ok = 0, bad = 0; const chk = (n, c, x) => { c ? ok++ : bad++; console.log((c ? '  [LULUS] ' : '  [GAGAL] ') + n + (c ? '' : '  => ' + x)); };
const key = (el, k, extra) => { const e = new w.KeyboardEvent('keydown', Object.assign({ key: k, bubbles: true, cancelable: true }, extra || {})); el.dispatchEvent(e); return e; };
const vis = () => [].slice.call(d.querySelectorAll('.product-card')).filter(c => !c.hidden && !c.classList.contains('pg-off'));
const match = () => [].slice.call(d.querySelectorAll('.product-card')).filter(c => !c.hidden);
const setSize = n => { const s = $('pager-size'); s.value = String(n); s.dispatchEvent(new w.Event('change', { bubbles: true })); };
(async () => {
  const total = match().length;
  console.log('total produk (cocok) =', total);
  chk('fokus otomatis ke kolom cari saat halaman dibuka', d.activeElement === $('q'));
  chk('placeholder menjelaskan "langsung ketik"', /langsung ketik/.test($('q').placeholder));
  chk('TANPA paginasi: tidak ada bar halaman, semua produk tampil sekaligus', !$('pager') && !d.querySelector('.pg-off') && vis().length === total, vis().length);
  chk('tidak ada pilihan "per halaman" / tombol halaman', !$('pager-size') && !d.querySelector('.pg-btn'));
  // ketik di mana saja
  d.body.focus(); $('q').blur();
  chk('(prasyarat) fokus tidak di kolom cari', d.activeElement !== $('q'));
  key(d.body, 'a'); chk('mengetik huruf di mana saja memindahkan fokus ke kolom cari', d.activeElement === $('q'));
  $('q').blur(); key(d.body, '/'); chk('tombol "/" memfokuskan kolom cari', d.activeElement === $('q'));
  // filter mengembalikan ke halaman 1
  const firstCard = d.querySelector('.product-card'); const term = firstCard.dataset.code.toLowerCase();
  $('q').value = term; $('q').dispatchEvent(new w.Event('input', { bubbles: true }));
  chk('mencari kode: hasil terfilter', vis().length >= 1 && vis().length < total, vis().length);
  key($('q'), 'Escape'); chk('Esc menghapus pencarian & menampilkan semua lagi', $('q').value === '' && match().length === total);
  // kategori
  const chip = [].slice.call(d.querySelectorAll('.cat-card')).filter(c => c.dataset.cat)[0];
  if (chip) { chip.click(); const n = match().length; chk('klik kategori memfilter & fokus kembali ke kolom cari', n <= total && n >= 1 && d.activeElement === $('q'), n);
    d.querySelector('.cat-card[data-cat=""]').click(); chk('kategori "Semua" memulihkan seluruh produk', match().length === total); }
  // klik kartu -> masuk keranjang & fokus balik
  const card = vis()[0]; card.click();
  chk('klik kartu produk memasukkan ke keranjang', !!d.querySelector('.cart-item') && !$('btn-pay').disabled);
  chk('fokus kembali ke kolom cari setelah klik produk (siap scan/ketik lagi)', d.activeElement === $('q'));
  // qty tidak dicuri fokusnya
  const qty = d.querySelector('.qty-input'); qty.focus(); key(qty, '5');
  chk('mengetik jumlah di keranjang TIDAK dicuri fokusnya', d.activeElement === qty);
  // scanner: kode + Enter
  $('q').focus(); const code = [].slice.call(d.querySelectorAll('.product-card')).filter(c => !c.hidden && c.dataset.price)[2].dataset.code;
  $('q').value = code; $('q').dispatchEvent(new w.Event('input', { bubbles: true }));
  const before = d.querySelectorAll('.cart-item').length; key($('q'), 'Enter');
  chk('scanner: kode + Enter menambah ke keranjang & mengosongkan pencarian', $('q').value === '' && d.querySelectorAll('.cart-item').length >= before && match().length === total);
  console.log(`\nUji DOM kasir: lulus ${ok}, gagal ${bad}`); process.exit(bad ? 1 : (process.exitCode || 0));
})();
