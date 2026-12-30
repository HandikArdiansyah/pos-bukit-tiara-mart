// Uji DOM dialog QRIS (jsdom): notifikasi lunas (bunyi + judul + pop-up), petunjuk pemeriksaan, polling pulih dari permintaan macet.
const { JSDOM } = require('jsdom'); const fs = require('fs');
let html = fs.readFileSync('/tmp/page_pembayaran.html', 'utf8');
const root = (process.env.POS_ROOT || '/home/claude/pos') + '/assets/';
html = html.replace(/<script src="[^"]*assets\/vendor\/qrcode\.js"><\/script>/, () => '<script>' + fs.readFileSync(root + 'vendor/qrcode.js', 'utf8') + '</script>')
           .replace(/<script src="[^"]*assets\/app\.js[^"]*"><\/script>/, () => '<script>' + fs.readFileSync(root + 'app.js', 'utf8') + '</script>');
let mode = 'pending', hang = false, statusCalls = 0, beeps = 0;
const dom = new JSDOM(html, { runScripts: 'dangerously', url: 'http://localhost/pos/kasir/pembayaran.php', pretendToBeVisual: true,
  beforeParse(w) {
    w.HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    w.HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    w.AudioContext = class { constructor() { this.state = 'running'; this.currentTime = 0; this.destination = {}; }
      createOscillator() { return { type: '', frequency: { value: 0 }, connect() {}, start() { beeps++; }, stop() {} }; }
      createGain() { return { gain: { value: 0 }, connect() {} }; } resume() {} };
    w.fetch = (url) => {
      const u = String(url);
      if (/qris_create/.test(u)) return Promise.resolve({ json: () => Promise.resolve({ ok: true, attempt_id: 7, transaction_id: 70, order_id: 'BTM70-abc', status: 'pending', amount: 8000, qr_string: '000201MOCK', seconds_left: 900, total_seconds: 900, sandbox: true, qr_url: 'https://x.test/q.png', gateway_status: null, message: 'Menunggu pembayaran.' }) });
      if (/current=1/.test(u)) return Promise.resolve({ json: () => Promise.resolve({ ok: true, pending: false }) });
      statusCalls++;
      if (hang) return new Promise(() => {});          // permintaan yang tidak pernah selesai
      const body = mode === 'paid' ? { ok: true, pending: true, attempt_id: 7, transaction_id: 70, status: 'paid', amount: 8000, seconds_left: 0, receipt_no: 'TRX-1', gateway_status: 'settlement', message: 'Pembayaran berhasil.' }
                                   : { ok: true, pending: true, attempt_id: 7, status: 'pending', amount: 8000, seconds_left: 800, total_seconds: 900, gateway_status: 'pending', message: 'Menunggu pembayaran.' };
      return Promise.resolve({ json: () => Promise.resolve(body) });
    };
    w.confirm = () => true; w.addEventListener('error', e => { console.log('JS ERROR:', e.message); process.exitCode = 1; });
  } });
const w = dom.window, d = w.document, $ = id => d.getElementById(id);
const sleep = ms => new Promise(r => setTimeout(r, ms));
let ok = 0, bad = 0; const chk = (n, c, x) => { c ? ok++ : bad++; console.log((c ? '  [LULUS] ' : '  [GAGAL] ') + n + (c ? '' : '  => ' + x)); };
(async () => {
  await sleep(200);
  $('btn-show-qris').click(); await sleep(200);
  chk('dialog QRIS terbuka dengan QR', $('modal-qris').hasAttribute('open') && !!$('q-qr').querySelector('svg'));
  $('btn-check-qris').click(); await sleep(150);
  chk('petunjuk pemeriksaan tampil: jam + status Midtrans', /Diperiksa \d\d:\d\d:\d\d/.test($('q-checked').textContent) && /status Midtrans: pending/.test($('q-checked').textContent), $('q-checked').textContent);
  // tab kembali terlihat -> periksa segera
  const before = statusCalls; d.dispatchEvent(new w.Event('visibilitychange')); await sleep(150);
  chk('tab kembali terlihat memicu pemeriksaan segera', statusCalls > before, statusCalls + ' vs ' + before);
  // permintaan macet: polling harus pulih
  hang = true; $('btn-check-qris').click(); await sleep(100); const stuckCalls = statusCalls;
  $('btn-check-qris').click(); await sleep(100);
  chk('saat permintaan macet, klik berikutnya tidak menumpuk', statusCalls === stuckCalls);
  console.log('   (menunggu batas waktu 15 detik untuk permintaan macet...)'); await sleep(15600);
  hang = false; $('btn-check-qris').click(); await sleep(150);
  chk('setelah batas waktu, polling PULIH dan memeriksa lagi', statusCalls > stuckCalls, statusCalls + ' vs ' + stuckCalls);
  // lunas
  mode = 'paid'; $('btn-check-qris').click(); await sleep(250);
  chk('POP-UP: dialog QRIS tertutup & dialog sukses terbuka', !$('modal-qris').hasAttribute('open') && $('modal-success').hasAttribute('open'));
  chk('pop-up menampilkan QRIS & total Rp 8.000', $('s-method').textContent === 'QRIS' && /8\.000/.test($('s-total').textContent));
  chk('BUNYI notifikasi diputar (2 nada)', beeps >= 2, beeps);
  chk('JUDUL TAB berubah menjadi pemberitahuan lunas', /berhasil/i.test(d.title), d.title);
  chk('tombol cetak struk tersedia di pop-up', !!d.getElementById('btn-print') || !!d.querySelector('#modal-success button'));
  console.log(`\nUji DOM QRIS: lulus ${ok}, gagal ${bad}`); process.exit(bad ? 1 : (process.exitCode || 0));
})();
