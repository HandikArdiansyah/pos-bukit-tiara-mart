<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\Schema;
use App\Core\View;
use App\Repository\PaymentAttemptRepository;
use App\Service\PaymentService;
use App\Repository\CategoryRepository;
use App\Repository\TransactionRepository;
use App\Service\SalesService;

$user = Auth::require('kasir');

if (isset($_GET['clear'])) {          // button batalkan
    unset($_SESSION['cart']);
    redirect('kasir/kasir.php');
}

if (!Schema::qrisReady()) {
    View::header('Kasir', View::nav('kasir'), 'kasir');
    echo '<div class="alert alert-error">Database belum dimigrasi untuk fitur QRIS. Jalankan: <code>php database/migrate.php</code> (lihat docs/QRIS_MIDTRANS.md).</div>';
    View::footer();
    exit;
}
// Rapikan pembayaran QRIS yang lewat waktu, lalu cek apakah ada yang masih menunggu / sudah lunas.
(new PaymentService())->sweep($user['id']);
$attRepo = new PaymentAttemptRepository();
$pending = $attRepo->pendingForCashier($user['id']);
if (!empty($_SESSION['qris_attempt'])) {
    $last = $attRepo->find((int) $_SESSION['qris_attempt']);
    if ($last && $last['status'] === 'paid') {
        unset($_SESSION['cart']);                 // sudah lunas & tercatat: keranjang tidak boleh dipakai lagi
        $paidNotice = $last;                      // tampilkan pemberitahuan (pembayaran lunas saat halaman pembayaran tidak terbuka)
    }
    if (!$last || $last['status'] !== 'pending') {
        unset($_SESSION['qris_attempt']);
    }
}

$catalog = (new TransactionRepository())->catalog();
$categories = (new CategoryRepository())->all();
$flashCards = array_filter($catalog, fn ($r) => (int) $r['is_flash_sale'] === 1);
$normalCards = array_filter($catalog, fn ($r) => (int) $r['is_flash_sale'] === 0);
$initial = (new SalesService())->priceCart($_SESSION['cart'] ?? [])['items'];

function product_card(array $r): string
{
    $flash = (int) $r['is_flash_sale'];
    $has = $r['photo_path'] && is_file(dirname(__DIR__) . '/' . ltrim((string) $r['photo_path'], '/'));
    $img = $has ? '<img src="' . e(base_url($r['photo_path'])) . '" alt="">' : '';
    return '<button type="button" class="product-card" data-code="' . e($r['product_code']) . '" data-search="' . e($r['product_code'] . ' ' . $r['product_name']) . '" data-name="' . e($r['product_name']) . '" data-cat="' . e($r['category_name']) . '"'
        . '" data-id="' . (int) $r['product_id'] . '" data-flash="' . $flash . '" data-price="' . (float) $r['price'] . '" data-qty="' . (int) $r['qty'] . '">'
        . '<div class="thumb">' . $img . ($flash ? '<span class="badge">Flash sale</span>' : '') . '</div>'
        . '<div class="code">' . e($r['product_code']) . '</div>'
        . '<div class="name">' . e($r['product_name']) . '</div>'
        . '<div class="meta"><span>' . rupiah($r['price']) . '</span><span>x' . (int) $r['qty'] . '</span></div></button>';
}

View::header('Kasir', View::nav('kasir'), 'kasir');
?>
<?php if (!empty($paidNotice)): ?>
<div class="alert" role="status" style="border-color:var(--primary);background:var(--primary-tint)">
  <strong>&#10004; Pembayaran QRIS berhasil</strong> (<?= e($paidNotice['order_id']) ?>, <?= rupiah($paidNotice['gross_amount']) ?>).
  <a href="<?= e(base_url('kasir/struk.php?id=' . (int) $paidNotice['transaction_id'])) ?>" target="_blank" rel="noopener"><strong>Cetak struk</strong></a></div>
<?php endif; ?>
<?php if ($pending): ?>
<div class="alert" role="status">Ada pembayaran QRIS yang masih menunggu (<?= e($pending['order_id']) ?>, <?= rupiah($pending['gross_amount']) ?>).
  <a href="<?= e(base_url('kasir/pembayaran.php')) ?>"><strong>Lanjutkan / batalkan pembayaran</strong></a></div>
<?php endif; ?>
<div class="kasir-layout">
  <div class="kasir-main">
    <div class="kasir-top">
      <input type="search" id="q" placeholder="Cari kode / nama produk (langsung ketik)" autocomplete="off" autofocus aria-label="Cari produk">
      <span class="kasir-who">Kasir: <strong><?= e($user['username']) ?></strong></span>
    </div>
    <input type="hidden" id="fcat" value="">
    <div class="chips">
      <button type="button" class="chip cat-card is-active" data-cat="">Semua</button>
      <?php foreach ($categories as $c): ?>
        <button type="button" class="chip cat-card" data-cat="<?= e($c['name']) ?>"><?= e($c['name']) ?></button>
      <?php endforeach; ?>
    </div>

    <?php if ($flashCards): ?>
    <h2 class="section-title" id="flash-title">Flash Sale</h2>
    <div class="grid-produk" id="flash-card">
      <?php foreach ($flashCards as $r) { echo product_card($r); } ?>
    </div>
    <?php endif; ?>

    <h2 class="section-title" id="normal-title">Produk</h2>
    <div class="grid-produk" id="normal-card">
      <?php foreach ($normalCards as $r) { echo product_card($r); } ?>
    </div>
    <p id="kasir-empty" class="muted" hidden>Produk tidak ditemukan.</p>
  </div>

  <aside class="card cart">
    <h2>Keranjang</h2>
    <div class="cart-list" id="cart-body"></div>
    <div class="cart-total"><span class="card-title">Total</span><strong class="kpi-value" id="cart-total">Rp 0</strong></div>
    <form method="post" action="<?= e(base_url('kasir/pembayaran.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="cart" id="cart-json" value="[]">
      <button type="submit" id="btn-pay" class="btn-primary" disabled>Bayar</button>
      <button type="button" id="btn-cancel" class="btn-secondary">Batalkan</button>
    </form>
  </aside>
</div>

<script>
  var cart = {};
  <?= 'var initial = ' . json_encode($initial) . ';' ?>

  // Filter instan sejak 1 huruf diketik + filter kategori (card).
  var qInput = document.getElementById('q'), fcat = document.getElementById('fcat');
  bindFilter('.product-card', [
    { el: qInput, attr: 'search', type: 'text' },
    { el: fcat, attr: 'cat', type: 'select' }
  ]);
  // Filter instan: produk yang tidak cocok disembunyikan; judul grup disembunyikan bila kosong.
  function updateCatalogState() {
    var all = [].slice.call(document.querySelectorAll('.product-card'));
    var vis = all.filter(function (c) { return !c.hidden; });
    var fc = document.getElementById('flash-card'), ft = document.getElementById('flash-title');
    if (fc && ft) {
      var fVis = [].slice.call(fc.querySelectorAll('.product-card')).some(function (c) { return !c.hidden; });
      ft.hidden = fc.hidden = !fVis;
    }
    var nc = document.getElementById('normal-card'), nt = document.getElementById('normal-title');
    if (nc && nt) {
      var nVis = [].slice.call(nc.querySelectorAll('.product-card')).some(function (c) { return !c.hidden; });
      nt.hidden = nc.hidden = !nVis;
    }
    document.getElementById('kasir-empty').hidden = vis.length > 0;
  }
  qInput.addEventListener('input', updateCatalogState);
  fcat.addEventListener('change', updateCatalogState);
  updateCatalogState();

  // ---------- Fokus: kolom cari selalu siap diketik (hanya di perangkat dengan mouse/keyboard) ----------
  var fine = !!(window.matchMedia && window.matchMedia('(pointer: fine)').matches);
  function focusSearch(select) {
    if (!fine) { return; }
    qInput.focus({ preventScroll: true });
    if (select) { qInput.select(); }
  }
  focusSearch(false);
  document.addEventListener('keydown', function (e) {
    if (e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) { return; }
    var t = e.target, tag = t && t.tagName;
    var editing = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (t && t.isContentEditable);
    if (editing && t !== qInput) { return; }          // sedang mengetik di kolom lain (mis. jumlah di keranjang)
    if (e.key === 'Escape') { qInput.value = ''; qInput.dispatchEvent(new Event('input')); focusSearch(false); return; }   // 'input' memicu filter
    if (e.key === '/' && t !== qInput) { e.preventDefault(); focusSearch(true); return; }
    if (!editing && e.key.length === 1 && (e.key !== ' ' || t === document.body)) { focusSearch(false); }   // karakter ikut masuk ke kolom cari
  });

  document.querySelectorAll('.cat-card').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.cat-card').forEach(function (x) { x.classList.toggle('is-active', x === b); });
      fcat.value = b.dataset.cat;
      fcat.dispatchEvent(new Event('change'));
      focusSearch(false);
    });
  });

  // Dukungan scanner barcode: tekan Enter saat mencari kode/produk unik untuk langsung masuk keranjang.
  qInput.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') { return; }
    e.preventDefault();
    var val = qInput.value.trim().toLowerCase();
    if (!val) { return; }
    var vis = [].slice.call(document.querySelectorAll('.product-card')).filter(function (c) { return !c.hidden; });
    var exact = vis.filter(function (c) { return (c.dataset.code || '').toLowerCase() === val; });
    var target = exact.length === 1 ? exact[0] : (vis.length === 1 ? vis[0] : null);
    if (target) {
      addItem(+target.dataset.id, +target.dataset.flash, target.dataset.name, +target.dataset.price, +target.dataset.qty, 1);
      qInput.value = '';
      qInput.dispatchEvent(new Event('input'));
      qInput.focus();
    }
  });

  function addItem(id, flash, name, price, max, qty) {
    var key = id + '|' + flash + '|' + price;
    var it = cart[key] || (cart[key] = { id: id, flash: flash, name: name, price: price, max: max, qty: 0 });
    it.qty = Math.min(max, it.qty + qty);
    render();
  }

  // Card dipencet => produk otomatis masuk keranjang.
  document.querySelectorAll('.product-card').forEach(function (c) {
    c.addEventListener('click', function () {
      addItem(+c.dataset.id, +c.dataset.flash, c.dataset.name, +c.dataset.price, +c.dataset.qty, 1);
      focusSearch(false);
    });
  });
  initial.forEach(function (i) {
    var card = document.querySelector('.product-card[data-id="' + i.product_id + '"][data-flash="' + i.flash + '"][data-price="' + i.price + '"]');
    if (card) { addItem(i.product_id, i.flash, i.name, i.price, +card.dataset.qty, i.qty); }
  });

  function syncSummary() {
    var total = 0, out = [];
    Object.keys(cart).forEach(function (k) {
      var it = cart[k];
      if (it.qty > 0) {
        total += it.price * it.qty;
        out.push({ product_id: it.id, flash: it.flash, price: it.price, qty: it.qty });
      }
    });
    document.getElementById('cart-total').textContent = rupiah(total);
    document.getElementById('cart-json').value = JSON.stringify(out);
    document.getElementById('btn-pay').disabled = out.length === 0;
    return out.length;
  }

  function render() {
    var body = document.getElementById('cart-body');
    body.innerHTML = '';
    Object.keys(cart).forEach(function (k) {
      var it = cart[k];
      if (it.qty <= 0) { delete cart[k]; return; }
      var sub = it.price * it.qty;
      var row = document.createElement('div'); row.className = 'cart-item';
      var top = document.createElement('div'); top.className = 'row';
      var nm = document.createElement('strong'); nm.textContent = it.name + (it.flash ? ' (flash sale ' + rupiah(it.price) + ')' : '');
      var pr = document.createElement('span'); pr.textContent = rupiah(sub);
      top.appendChild(nm); top.appendChild(pr); row.appendChild(top);
      var st = document.createElement('div'); st.className = 'stepper';
      var minus = document.createElement('button'), plus = document.createElement('button'), q = document.createElement('input');
      minus.type = 'button'; minus.textContent = '\u2212';
      minus.addEventListener('click', function () { it.qty -= 1; render(); });
      q.type = 'number'; q.className = 'qty-input'; q.min = '0'; q.max = String(it.max); q.step = '1'; q.value = String(it.qty);
      q.setAttribute('aria-label', 'Jumlah ' + it.name);
      q.addEventListener('input', function () {
        var n = parseInt(q.value, 10);
        if (isNaN(n) || n < 0) { n = 0; }
        if (n > it.max) { n = it.max; q.value = String(n); }
        it.qty = n;
        pr.textContent = rupiah(it.price * it.qty);
        plus.disabled = it.qty >= it.max;
        syncSummary();
      });
      q.addEventListener('change', function () {
        if (it.qty <= 0 || q.value.trim() === '') { it.qty = 0; render(); }
        else { q.value = String(it.qty); }
      });
      plus.type = 'button'; plus.textContent = '+'; plus.disabled = it.qty >= it.max;
      plus.addEventListener('click', function () { it.qty = Math.min(it.max, it.qty + 1); render(); });
      st.appendChild(minus); st.appendChild(q); st.appendChild(plus); row.appendChild(st);
      body.appendChild(row);
    });
    if (!syncSummary()) { body.innerHTML = '<div class="cart-empty">Keranjang masih kosong.</div>'; }
  }
  document.getElementById('btn-cancel').addEventListener('click', function () {
    location.href = '<?= e(base_url('kasir/kasir.php?clear=1')) ?>';
  });
  render();
</script>
<?php View::footer();
