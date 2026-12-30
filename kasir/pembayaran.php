<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Schema;
use App\Core\View;
use App\Service\SalesService;

$user = Auth::require('kasir');

// Button bayar dari halaman kasir: simpan keranjang di sesi lalu tampilkan halaman pembayaran.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $raw = json_decode($_POST['cart'] ?? '[]', true);
    $_SESSION['cart'] = is_array($raw)
        ? array_map(fn ($c) => ['product_id' => (int) ($c['product_id'] ?? 0), 'flash' => !empty($c['flash']) ? 1 : 0, 'price' => (float) ($c['price'] ?? 0), 'qty' => (int) ($c['qty'] ?? 0)], $raw)
        : [];
    redirect('kasir/pembayaran.php');
}

$priced = (new SalesService())->priceCart($_SESSION['cart'] ?? []);
// Bila kasir sedang punya QRIS pending, halaman tetap dibuka agar bisa dilanjutkan/dibatalkan walau stok keranjang tertahan reservasi sendiri.
$hasPending = Schema::qrisReady() && (new \App\Repository\PaymentAttemptRepository())->pendingForCashier($user['id']) !== null;
if (!$priced['items'] && !$hasPending) {
    flash_set('Keranjang kosong.', 'error');
    redirect('kasir/kasir.php');
}
$total = $priced['total'];
if ($priced['adjusted'] && !$hasPending) {
    flash_set('Sebagian item disesuaikan karena stok berubah. Periksa ringkasan pesanan.', 'error');
}

View::header('Pembayaran', View::nav('kasir'), 'kasir');
?>
<script src="<?= e(base_url('assets/vendor/qrcode.js')) ?>"></script>
<div class="pay-layout">
<section class="card">
  <h2>Ringkasan pesanan</h2>
  <ul class="lines">
  <?php foreach ($priced['items'] as $i): ?>
    <li><span><?= (int) $i['qty'] ?> x <?= e($i['name']) ?><?= $i['flash'] ? ' (flash sale ' . rupiah($i['price']) . ')' : '' ?></span><span><?= rupiah($i['subtotal']) ?></span></li>
  <?php endforeach; ?>
  </ul>
  <div class="total-row"><h2 style="margin:0">Total harga</h2><strong class="kpi-value"><?= rupiah($total) ?></strong></div>
</section>

<section class="card">
  <h2>Metode pembayaran</h2>
  <div class="tiles">
    <button type="button" class="tile is-selected" id="m-tunai">Tunai</button>
    <button type="button" class="tile" id="m-qris">QRIS</button>
  </div>

  <div id="panel-tunai">
    <label>Uang diterima<br><input type="text" id="received" class="input-lg" inputmode="numeric" data-rupiah-input placeholder="0" autofocus></label>
    <div class="quick-row">
      <button type="button" class="quick" data-amount="<?= (int) ceil($total) ?>">Uang pas</button>
      <button type="button" class="quick" data-amount="50000">Rp 50.000</button>
      <button type="button" class="quick" data-amount="100000">Rp 100.000</button>
      <button type="button" class="quick" data-amount="200000">Rp 200.000</button>
    </div>
    <div class="box-kembalian"><span>Kembalian</span><strong id="change">Rp 0</strong></div>
    <div class="pay-actions">
      <button type="button" id="btn-confirm-cash" class="btn-primary" disabled>Konfirmasi pembayaran</button>
    </div>
  </div>

  <div id="panel-qris" hidden>
    <div class="pay-actions"><button type="button" id="btn-show-qris" class="btn-primary">Buat QRIS</button></div>
  </div>

  <div class="pay-actions" style="margin-top:12px"><a href="<?= e(base_url('kasir/kasir.php')) ?>"><button type="button">Kembali</button></a></div>
</section>
</div>

<dialog id="modal-qris" class="qris-modal" data-state="loading">
  <div class="qris-head"><span class="qris-badge">QRIS</span><h2>Pembayaran QRIS</h2></div>
  <div class="qris-amount"><span>Total pembayaran</span><strong id="q-amount"></strong></div>
  <div class="qris-card">
    <div id="q-qr" class="qris-box" aria-label="Kode QRIS"></div>
    <div id="q-overlay" class="qris-overlay" hidden><span id="q-overlay-text"></span></div>
  </div>
  <div id="q-status" class="qris-status" role="status"><span class="qris-dot" aria-hidden="true"></span><span id="q-status-text">Membuat QRIS...</span></div>
  <div class="qris-timer">
    <div class="qris-bar" aria-hidden="true"><span id="q-bar"></span></div>
    <div class="qris-timer-row"><span>Berlaku hingga</span><strong id="q-timer">--:--</strong></div>
  </div>
  <p class="qris-checked" id="q-checked" aria-live="off">&nbsp;</p>
  <p class="qris-steps">Buka e-wallet atau m-banking, pilih <strong>Scan QR</strong>, lalu konfirmasi pembayaran.</p>
  <p class="qris-order">No. transaksi: <span id="q-order">-</span></p>
  <div id="q-sandbox" class="qris-sandbox" hidden>
    <strong>Mode Sandbox (uji coba)</strong>
    <p id="q-sandbox-note" class="muted" style="margin:4px 0"></p>
    <div id="q-sandbox-row" style="display:flex;gap:6px">
      <input type="text" id="q-url" readonly style="flex:1;min-width:0" aria-label="Link gambar QR untuk simulator">
      <button type="button" id="btn-copy-url">Salin link QR</button>
    </div>
  </div>
  <div class="actions">
    <button type="button" id="btn-retry-qris" class="btn-primary" hidden>Buat QRIS baru</button>
    <button type="button" id="btn-check-qris">Cek status</button>
    <button type="button" id="btn-cancel-qris" class="btn-outline-danger">Batalkan</button>
    <button type="button" id="btn-close-qris" hidden>Tutup</button>
  </div>
</dialog>

<dialog id="modal-success">
  <div class="icon-success"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#14231B" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>
  <h2>Pembayaran berhasil</h2>
  <dl class="kv">
    <div><dt>Total transaksi</dt><dd id="s-total"></dd></div>
    <div><dt>Metode pembayaran</dt><dd id="s-method"></dd></div>
    <div><dt>Uang diterima</dt><dd id="s-received"></dd></div>
    <div><dt>Uang kembalian</dt><dd id="s-change"></dd></div>
  </dl>
  <p class="actions">
    <a href="<?= e(base_url('kasir/kasir.php')) ?>"><button type="button" class="btn-primary">Transaksi baru</button></a>
    <button type="button" id="btn-print">Cetak struk</button>
  </p>
</dialog>

<script>
  var TOTAL = <?= json_encode($total) ?>, method = 'tunai', lastTx = null;
  var received = document.getElementById('received'), btnCash = document.getElementById('btn-confirm-cash');

  function setMethod(m) {
    method = m;
    document.getElementById('panel-tunai').hidden = m !== 'tunai';
    document.getElementById('panel-qris').hidden = m !== 'qris';
    document.getElementById('m-tunai').classList.toggle('is-selected', m === 'tunai');
    document.getElementById('m-qris').classList.toggle('is-selected', m === 'qris');
    if (m === 'qris') { startQris(); }
    else { received.focus(); }
  }
  received.focus();
  document.getElementById('m-tunai').addEventListener('click', function () { setMethod('tunai'); });
  document.getElementById('m-qris').addEventListener('click', function () { setMethod('qris'); });
  document.getElementById('btn-show-qris').addEventListener('click', function () { startQris(); });

  function calcChange() {
    var v = parseRibuan(received.value);
    document.getElementById('change').textContent = rupiah(Math.max(0, v - TOTAL));
    btnCash.disabled = v < TOTAL;
  }
  received.addEventListener('input', calcChange);
  document.querySelectorAll('.quick').forEach(function (b) {
    b.addEventListener('click', function () { received.value = formatRibuan(b.dataset.amount); calcChange(); });
  });

  function pay(btn, recv) {
    btn.disabled = true;
    fetch(window.APP.base + 'kasir/pay.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.APP.csrf },
      body: JSON.stringify({ method: method, received: recv })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { alert(d.message || 'Pembayaran gagal.'); btn.disabled = false; return; }
      lastTx = d;
      document.getElementById('modal-qris').close();
      document.getElementById('s-total').textContent = rupiah(d.total);
      document.getElementById('s-method').textContent = d.method === 'tunai' ? 'Tunai' : 'QRIS';
      document.getElementById('s-received').textContent = rupiah(d.received);
      document.getElementById('s-change').textContent = rupiah(d.change);
      var m = document.getElementById('modal-success');
      m.addEventListener('cancel', function (e) { e.preventDefault(); });
      m.showModal();
    }).catch(function () { alert('Terjadi kesalahan jaringan.'); btn.disabled = false; });
  }
  btnCash.addEventListener('click', function () { pay(btnCash, parseRibuan(received.value)); });

  // ---------- QRIS dinamis (Midtrans). Browser HANYA menampilkan; status lunas selalu dari backend. ----------
  var qAttempt = null, qPoll = null, qTick = null, qExpiresAt = 0, qTotal = 900, qBusy = false;
  var $q = function (id) { return document.getElementById(id); };
  function qHeaders() { return { 'Content-Type': 'application/json', 'X-CSRF-Token': window.APP.csrf }; }
  function qSetStatus(text, cls) {
    $q('q-status-text').textContent = text;
    $q('modal-qris').dataset.state = cls === 'is-bad' ? 'bad' : (cls === 'is-warn' ? 'warn' : (cls === 'is-ok' ? 'ok' : 'wait'));
  }
  function qOverlay(text) { var o = $q('q-overlay'); o.hidden = !text; $q('q-overlay-text').textContent = text || ''; }
  function qBar(s) {
    var bar = $q('q-bar'); bar.style.width = Math.max(0, Math.min(100, s / qTotal * 100)) + '%';
    bar.dataset.level = s <= 30 ? 'crit' : (s <= 120 ? 'warn' : 'ok');
  }
  function qStop() { clearInterval(qPoll); clearInterval(qTick); qPoll = qTick = null; }
  function qDrawQr(str) {
    var box = $q('q-qr'); box.innerHTML = '';
    try {
      var qr = qrcode(0, 'M'); qr.addData(str); qr.make();
      box.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 2, scalable: true });
    } catch (e) { box.textContent = 'QR gagal ditampilkan. Gunakan "Buat QRIS baru".'; }
  }
  function qShow(d) {
    qAttempt = d.attempt_id;
    $q('q-amount').textContent = rupiah(d.amount);
    $q('q-order').textContent = d.order_id;
    if (d.qr_string) { qDrawQr(d.qr_string); }
    qSandbox(d);
    qExpiresAt = Date.now() + d.seconds_left * 1000;
    qTotal = Math.max(1, d.total_seconds || d.seconds_left);
    qOverlay('');
    var m = $q('modal-qris'); if (!m.open) { m.showModal(); }
    qSetStatus(d.message, '');
    $q('btn-retry-qris').hidden = true; $q('btn-close-qris').hidden = true;
    $q('btn-check-qris').hidden = false; $q('btn-cancel-qris').hidden = false;
    qStop();
    qTick = setInterval(function () {
      var s = Math.max(0, Math.round((qExpiresAt - Date.now()) / 1000));
      $q('q-timer').textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
      qBar(s);
      if (s === 0) { qSetStatus('Waktu habis. Memeriksa status akhir...', 'is-warn'); }
    }, 1000);
    qPoll = setInterval(qCheck, 3000);
  }
  function qSandbox(d) {
    var box = $q('q-sandbox');
    if (!d.sandbox) { box.hidden = true; return; }
    box.hidden = false;
    var has = !!d.qr_url;
    $q('q-url').value = d.qr_url || '';
    $q('q-sandbox-row').hidden = !has;
    $q('q-sandbox-note').textContent = has
      ? 'Salin link ini lalu tempel di QRIS Simulator Midtrans, klik "Scan QR". Jangan scan dengan e-wallet asli.'
      : 'Midtrans tidak mengirim link gambar QR untuk transaksi ini.';
  }
  $q('btn-copy-url').addEventListener('click', function () {
    var inp = $q('q-url'), b = this;
    var done = function () { b.textContent = 'Tersalin'; setTimeout(function () { b.textContent = 'Salin link QR'; }, 1500); };
    inp.select();
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(inp.value).then(done, function () { document.execCommand('copy'); done(); }); }
    else { document.execCommand('copy'); done(); }
  });
  function qFinal(d) {
    qStop();
    $q('q-sandbox').hidden = true;
    if (d.status === 'paid') {
      qNotifyPaid();
      lastTx = { transaction_id: d.transaction_id };
      $q('modal-qris').close();
      $q('s-total').textContent = rupiah(d.amount); $q('s-method').textContent = 'QRIS';
      $q('s-received').textContent = rupiah(d.amount); $q('s-change').textContent = rupiah(0);
      var m = $q('modal-success'); m.addEventListener('cancel', function (e) { e.preventDefault(); }); m.showModal();
      return;
    }
    $q('q-qr').innerHTML = '';
    qOverlay({ expired: 'Kedaluwarsa', cancelled: 'Dibatalkan', failed: 'Gagal', needs_review: 'Perlu diperiksa' }[d.status] || 'Selesai');
    qBar(0); $q('q-timer').textContent = '00:00';
    qSetStatus(d.message, 'is-bad');
    $q('btn-check-qris').hidden = true; $q('btn-cancel-qris').hidden = true;
    $q('btn-close-qris').hidden = false;
    $q('btn-retry-qris').hidden = d.status === 'needs_review';
  }
  function qApply(d) {
    if (!d.ok) { qSetStatus(d.message || 'Terjadi kesalahan.', 'is-bad'); return; }
    var now = new Date(), hh = ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2) + ':' + ('0' + now.getSeconds()).slice(-2);
    $q('q-checked').textContent = 'Diperiksa ' + hh + (d.gateway_status ? ' \u00B7 status Midtrans: ' + d.gateway_status : '');
    if (d.status === 'pending') { qExpiresAt = Date.now() + d.seconds_left * 1000; qSetStatus(d.warning || d.message, d.warning ? 'is-warn' : ''); }
    else { qFinal(d); }
  }
  // Pemeriksaan status ke backend. Dibatasi 15 detik agar satu permintaan macet tidak menghentikan polling selamanya.
  function qCheck() {
    if (qBusy || !qAttempt) { return; }
    qBusy = true;
    var ctl = ('AbortController' in window) ? new AbortController() : null;
    var to = setTimeout(function () { if (ctl) { ctl.abort(); } qBusy = false; }, 15000);
    fetch(window.APP.base + 'kasir/qris_status.php?id=' + encodeURIComponent(qAttempt), { headers: { 'Accept': 'application/json' }, signal: ctl ? ctl.signal : undefined })
      .then(function (r) { return r.json(); }).then(qApply)
      .catch(function () { qSetStatus('Koneksi bermasalah. Mencoba lagi...', 'is-warn'); })
      .then(function () { clearTimeout(to); qBusy = false; });
  }
  // Tab di latar belakang (mis. saat membuka simulator) diperlambat browser: periksa segera begitu tab kembali dibuka.
  document.addEventListener('visibilitychange', function () { if (!document.hidden && qAttempt && qPoll) { qCheck(); } });

  // ---------- Notifikasi pembayaran berhasil: bunyi + judul tab berkedip + pop-up ----------
  var audioCtx = null, titleTimer = null, baseTitle = document.title;
  function primeAudio() {
    try { var AC = window.AudioContext || window.webkitAudioContext; if (AC && !audioCtx) { audioCtx = new AC(); } if (audioCtx && audioCtx.state === 'suspended') { audioCtx.resume(); } } catch (e) {}
  }
  function beep() {
    if (!audioCtx) { return; }
    try { [880, 1320].forEach(function (f, i) {
      var o = audioCtx.createOscillator(), g = audioCtx.createGain(); o.type = 'sine'; o.frequency.value = f; g.gain.value = 0.18;
      o.connect(g); g.connect(audioCtx.destination); var t = audioCtx.currentTime + i * 0.2; o.start(t); o.stop(t + 0.17);
    }); } catch (e) {}
  }
  function flashTitle(msg) {
    clearInterval(titleTimer); var n = 0; document.title = msg;
    titleTimer = setInterval(function () { document.title = (n++ % 2) ? baseTitle : msg; if (n > 14) { clearInterval(titleTimer); document.title = baseTitle; } }, 900);
  }
  function qNotifyPaid() { beep(); flashTitle('\u2714 Pembayaran QRIS berhasil'); }
  function startQris() {
    primeAudio();   // dijalankan dari klik pengguna agar browser mengizinkan bunyi notifikasi
    var m = $q('modal-qris');
    $q('q-qr').innerHTML = ''; $q('q-order').textContent = '-'; $q('q-timer').textContent = '--:--'; qOverlay(''); $q('q-bar').style.width = '100%'; $q('q-bar').dataset.level = 'ok';
    m.dataset.state = 'loading';
    $q('q-amount').textContent = rupiah(TOTAL);
    qSetStatus('Membuat QRIS...', '');
    $q('btn-check-qris').hidden = true; $q('btn-cancel-qris').hidden = true; $q('btn-retry-qris').hidden = true; $q('btn-close-qris').hidden = true;
    if (!m.open) { m.showModal(); }
    fetch(window.APP.base + 'kasir/qris_create.php', { method: 'POST', headers: qHeaders(), body: '{}' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok) { qShow(d); return; }
        if (d.code === 'pending_exists' && d.attempt_id) { qAttempt = d.attempt_id; qSetStatus(d.message, 'is-warn'); $q('btn-check-qris').hidden = false; $q('btn-cancel-qris').hidden = false; qPoll = setInterval(qCheck, 3000); qCheck(); return; }
        qSetStatus(d.message || 'Gagal membuat QRIS.', 'is-bad'); $q('btn-close-qris').hidden = false;
      })
      .catch(function () { qSetStatus('Koneksi bermasalah saat membuat QRIS.', 'is-bad'); $q('btn-close-qris').hidden = false; });
  }
  $q('btn-check-qris').addEventListener('click', qCheck);
  $q('btn-retry-qris').addEventListener('click', startQris);
  $q('btn-close-qris').addEventListener('click', function () { qStop(); $q('modal-qris').close(); setMethod('tunai'); });
  $q('btn-cancel-qris').addEventListener('click', function () {
    if (!qAttempt || !confirm('Batalkan pembayaran QRIS ini?')) { return; }
    this.disabled = true; var b = this;
    fetch(window.APP.base + 'kasir/qris_cancel.php', { method: 'POST', headers: qHeaders(), body: JSON.stringify({ id: qAttempt }) })
      .then(function (r) { return r.json(); }).then(qApply)
      .catch(function () { qSetStatus('Gagal membatalkan: koneksi bermasalah.', 'is-warn'); })
      .then(function () { b.disabled = false; });
  });
  $q('modal-qris').addEventListener('cancel', function (e) { e.preventDefault(); });   // Esc tidak menutup saat QR aktif
  // Halaman dimuat ulang saat ada QRIS yang masih menunggu: lanjutkan.
  fetch(window.APP.base + 'kasir/qris_status.php?current=1', { headers: { 'Accept': 'application/json' } })
    .then(function (r) { return r.json(); })
    .then(function (d) { if (d.ok && d.pending && d.status === 'pending') { $q('panel-tunai').hidden = true; $q('panel-qris').hidden = false; $q('m-tunai').classList.remove('is-selected'); $q('m-qris').classList.add('is-selected'); method = 'qris'; qShow(d); } })
    .catch(function () {});

  // Cetak struk: PDF dibuat server dan tersimpan di storage/struk.
  document.getElementById('btn-print').addEventListener('click', function () {
    if (lastTx) { window.open(window.APP.base + 'kasir/struk.php?id=' + lastTx.transaction_id, '_blank'); }
  });
</script>
<?php View::footer();
