<?php
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Auth;
use App\Core\View;
use App\Repository\CategoryRepository;
use App\Repository\ProductRepository;
use App\Repository\SupplierRepository;
use App\Service\CategoryService;
use App\Service\ProductService;
use App\Service\SupplierService;

Auth::require('kepala_toko');
$cats = new CategoryRepository();
$sups = new SupplierRepository();
$prodRepo = new ProductRepository();
$tabs = ['produk', 'kategori', 'supplier'];
$activeTab = in_array($_GET['tab'] ?? '', $tabs, true) ? $_GET['tab'] : 'produk';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $tab = in_array($_POST['tab'] ?? '', $tabs, true) ? $_POST['tab'] : 'produk';
    try {
        switch ($_POST['action'] ?? '') {
            case 'add_product':
                (new ProductService())->save($_POST, $_FILES['photo'] ?? null);
                \App\Core\Audit::log('product_create', 'product', null, \App\Core\Audit::pick($_POST, ['code', 'name', 'selling_price']));
                flash_set('Produk berhasil disimpan.');
                $tab = 'produk';
                break;
            case 'edit_product':
                $oldPrice = \App\Core\Database::pdo()->prepare('SELECT selling_price FROM products WHERE id = ?');
                $oldPrice->execute([(int) ($_POST['id'] ?? 0)]);
                $oldPrice = $oldPrice->fetchColumn();
                (new ProductService())->save($_POST, $_FILES['photo'] ?? null, (int) ($_POST['id'] ?? 0));
                \App\Core\Audit::log('product_update', 'product', (int) ($_POST['id'] ?? 0), ['harga_lama' => $oldPrice, 'harga_baru' => $_POST['selling_price'] ?? null, 'name' => $_POST['name'] ?? null]);
                flash_set('Produk berhasil diperbarui.');
                $tab = 'produk';
                break;
            case 'delete_product':
                (new ProductService())->delete((int) ($_POST['id'] ?? 0));
                \App\Core\Audit::log('product_delete', 'product', (int) ($_POST['id'] ?? 0));
                flash_set('Produk dihapus.');
                $tab = 'produk';
                break;
            case 'add_category':
                (new CategoryService())->save($_POST);
                flash_set('Kategori berhasil disimpan.');
                $tab = 'kategori';
                break;
            case 'edit_category':
                (new CategoryService())->save($_POST, (int) ($_POST['id'] ?? 0));
                flash_set('Kategori berhasil diperbarui.');
                $tab = 'kategori';
                break;
            case 'delete_category':
                (new CategoryService())->delete((int) ($_POST['id'] ?? 0));
                \App\Core\Audit::log('category_delete', 'category', (int) ($_POST['id'] ?? 0));
                flash_set('Kategori dihapus.');
                $tab = 'kategori';
                break;
            case 'add_supplier':
                (new SupplierService())->save($_POST);
                flash_set('Supplier berhasil disimpan.');
                $tab = 'supplier';
                break;
            case 'edit_supplier':
                (new SupplierService())->save($_POST, (int) ($_POST['id'] ?? 0));
                flash_set('Supplier berhasil diperbarui.');
                $tab = 'supplier';
                break;
            case 'delete_supplier':
                $sups->deactivate((int) ($_POST['id'] ?? 0));
                \App\Core\Audit::log('supplier_delete', 'supplier', (int) ($_POST['id'] ?? 0));
                flash_set('Supplier dihapus.');
                $tab = 'supplier';
                break;
        }
    } catch (\InvalidArgumentException | \RuntimeException $e) {
        flash_set($e->getMessage(), 'error');
    } catch (\PDOException $e) {
        flash_set($e->getCode() === '23000' ? 'Kode atau nama sudah digunakan.' : 'Gagal menyimpan data.', 'error');
    }
    redirect('kepala/produk.php?tab=' . $tab);
}

$products = $prodRepo->listAll();
$categories = $cats->all();
$suppliers = $sups->all();
$nextProductCode = $prodRepo->nextCode();
$nextCategoryCode = $cats->nextCode();
$nextSupplierCode = $sups->nextCode();

function category_options(array $categories): string
{
    $h = '';
    foreach ($categories as $c) {
        $h .= '<option value="' . (int) $c['id'] . '">' . e($c['name']) . '</option>';
    }
    return $h;
}

View::header('Produk', View::nav('kepala_toko'), 'produk');
?>
<div class="tabs" role="tablist">
  <button type="button" class="tab-btn <?= $activeTab === 'produk' ? 'is-active' : '' ?>" data-tab="tab-produk">Produk</button>
  <button type="button" class="tab-btn <?= $activeTab === 'kategori' ? 'is-active' : '' ?>" data-tab="tab-kategori">Kategori</button>
  <button type="button" class="tab-btn <?= $activeTab === 'supplier' ? 'is-active' : '' ?>" data-tab="tab-supplier">Supplier</button>
</div>

<section id="tab-produk" class="tab-panel" <?= $activeTab !== 'produk' ? 'hidden' : '' ?>>
  <div class="toolbar">
    <input type="search" id="q" placeholder="Cari kode / nama produk" autocomplete="off">
    <select id="fcat">
      <option value="">Semua Kategori</option>
      <?php foreach ($categories as $c): ?><option value="<?= e($c['name']) ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
    </select>
    <button type="button" class="btn-primary" data-open="modal-add-product">Tambah produk</button>
  </div>
  <div class="table-scroll"><table id="tbl">
    <thead><tr><th>No</th><th>Kode</th><th>Nama produk</th><th>Kategori</th><th>Harga jual</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($products as $p):
      $hasPhoto = $p['photo_path'] && is_file(dirname(__DIR__) . '/' . ltrim((string) $p['photo_path'], '/'));
      $photoUrl = $hasPhoto ? base_url($p['photo_path']) : '';
    ?>
      <tr data-name="<?= e($p['code'] . ' ' . $p['name']) ?>" data-cat="<?= e($p['category_name']) ?>">
        <td><?= $no++ ?></td>
        <td><strong><?= e($p['code']) ?></strong></td>
        <td><?= e($p['name']) ?></td>
        <td><?= e($p['category_name']) ?></td>
        <td><?= rupiah($p['selling_price']) ?></td>
        <td>
          <div class="row-actions">
            <button type="button" data-open="modal-edit-product"
                    data-values="<?= e(json_encode(['id' => $p['id'], 'code' => $p['code'], 'name' => $p['name'], 'category_id' => $p['category_id'], 'selling_price' => (int) round((float) $p['selling_price']), 'photo_url' => $photoUrl])) ?>">Edit</button>
            <form method="post">
              <?= csrf_field() ?>
              <input type="hidden" name="tab" value="produk">
              <input type="hidden" name="action" value="delete_product">
              <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
              <button type="submit" data-confirm="Yakin ingin hapus produk?" class="btn-danger">Hapus</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$products): ?><tr><td colspan="6">Belum ada produk.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>

<section id="tab-kategori" class="tab-panel" <?= $activeTab !== 'kategori' ? 'hidden' : '' ?>>
  <div class="toolbar">
    <input type="search" id="q-cat" placeholder="Cari kode / nama kategori" autocomplete="off">
    <button type="button" class="btn-primary" data-open="modal-add-category">Tambah kategori</button>
  </div>
  <div class="table-scroll"><table id="tbl-cat">
    <thead><tr><th>No</th><th>Kode</th><th>Nama kategori</th><th>Keterangan</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($categories as $c): ?>
      <tr data-search="<?= e($c['code'] . ' ' . $c['name'] . ' ' . ($c['description'] ?? '')) ?>">
        <td><?= $no++ ?></td>
        <td><strong><?= e($c['code']) ?></strong></td>
        <td><?= e($c['name']) ?></td>
        <td><?= e($c['description'] ?: '-') ?></td>
        <td>
          <div class="row-actions">
            <button type="button" data-open="modal-edit-category"
                    data-values="<?= e(json_encode(['id' => $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'description' => $c['description']])) ?>">Edit</button>
            <form method="post">
              <?= csrf_field() ?>
              <input type="hidden" name="tab" value="kategori">
              <input type="hidden" name="action" value="delete_category">
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <button type="submit" data-confirm="Yakin ingin hapus kategori?" class="btn-danger">Hapus</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$categories): ?><tr><td colspan="5">Belum ada kategori.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>

<section id="tab-supplier" class="tab-panel" <?= $activeTab !== 'supplier' ? 'hidden' : '' ?>>
  <div class="toolbar">
    <input type="search" id="q-sup" placeholder="Cari kode / nama supplier" autocomplete="off">
    <button type="button" class="btn-primary" data-open="modal-add-supplier">Tambah supplier</button>
  </div>
  <div class="table-scroll"><table id="tbl-sup">
    <thead><tr><th>No</th><th>Kode</th><th>Nama supplier</th><th>No. Telp</th><th>Email</th><th>Alamat</th><th>Aksi</th></tr></thead>
    <tbody>
    <?php $no = 1; foreach ($suppliers as $s): ?>
      <tr data-search="<?= e($s['code'] . ' ' . $s['name'] . ' ' . ($s['phone'] ?? '')) ?>">
        <td><?= $no++ ?></td>
        <td><strong><?= e($s['code']) ?></strong></td>
        <td><?= e($s['name']) ?></td>
        <td><?= e($s['phone'] ?: '-') ?></td>
        <td><?= e($s['email'] ?: '-') ?></td>
        <td><?= e($s['address'] ?: '-') ?></td>
        <td>
          <div class="row-actions">
            <button type="button" data-open="modal-edit-supplier"
                    data-values="<?= e(json_encode(['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name'], 'phone' => $s['phone'], 'email' => $s['email'], 'address' => $s['address']])) ?>">Edit</button>
            <form method="post">
              <?= csrf_field() ?>
              <input type="hidden" name="tab" value="supplier">
              <input type="hidden" name="action" value="delete_supplier">
              <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <button type="submit" data-confirm="Yakin ingin hapus supplier?" class="btn-danger">Hapus</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$suppliers): ?><tr><td colspan="7">Belum ada supplier.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>

<dialog id="modal-add-product">
  <h2>Tambah produk</h2>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="tab" value="produk">
    <input type="hidden" name="action" value="add_product">
    <p><label>Kode produk<br><input type="text" name="code" maxlength="20" value="<?= e($nextProductCode) ?>" readonly required></label></p>
    <p><label>Nama produk<br><input type="text" name="name" maxlength="150" placeholder="Masukkan nama produk" required></label></p>
    <p><label>Kategori<br><select name="category_id" required><?= category_options($categories) ?></select></label></p>
    <p><label>Harga jual<br><input type="text" name="selling_price" inputmode="numeric" data-rupiah-input placeholder="Masukkan harga jual" required></label></p>
    <p><label>Foto produk<br><input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label></p>
    <p class="actions"><button type="submit" class="btn-primary">Simpan produk</button> <button type="button" data-close>Batal</button></p>
  </form>
</dialog>

<dialog id="modal-edit-product">
  <h2>Edit produk</h2>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="tab" value="produk">
    <input type="hidden" name="id">
    <p><label>Kode produk<br><input type="text" name="code" maxlength="20" readonly required></label></p>
    <p><label>Nama produk<br><input type="text" name="name" maxlength="150" placeholder="Masukkan nama produk" required></label></p>
    <p><label>Kategori<br><select name="category_id" required><?= category_options($categories) ?></select></label></p>
    <p><label>Harga jual<br><input type="text" name="selling_price" inputmode="numeric" data-rupiah-input placeholder="Masukkan harga jual" required></label></p>
    <p>
      <label>Foto produk (kosongkan bila tidak diganti)<br>
        <span class="edit-photo-wrap" hidden><img data-photo-preview src="" alt="Foto produk"></span>
        <input type="file" name="photo" id="edit-photo-input" accept="image/jpeg,image/png,image/webp">
      </label>
    </p>
    <p class="actions">
      <button type="submit" name="action" value="edit_product" class="btn-primary">Simpan</button>
      <button type="button" data-close>Batal</button>
    </p>
  </form>
</dialog>

<dialog id="modal-add-category">
  <h2>Tambah kategori</h2>
  <form method="post" id="form-add-category">
    <?= csrf_field() ?>
    <input type="hidden" name="tab" value="kategori">
    <input type="hidden" name="action" value="add_category">
    <p><label>Kode kategori<br><input type="text" name="code" maxlength="20" value="<?= e($nextCategoryCode) ?>" readonly required></label></p>
    <p><label>Nama kategori<br><input type="text" name="name" maxlength="80" placeholder="Masukkan nama kategori" required></label></p>
    <p><label>Keterangan<br><input type="text" name="description" maxlength="255" placeholder="Masukkan keterangan kategori" required></label></p>
    <p class="actions"><button type="submit" id="btn-add-category" class="btn-primary" disabled>Simpan kategori</button> <button type="button" data-close>Batal</button></p>
  </form>
</dialog>

<dialog id="modal-edit-category">
  <h2>Edit kategori</h2>
  <form method="post" id="form-edit-category">
    <?= csrf_field() ?>
    <input type="hidden" name="tab" value="kategori">
    <input type="hidden" name="action" value="edit_category">
    <input type="hidden" name="id">
    <p><label>Kode kategori<br><input type="text" name="code" maxlength="20" readonly required></label></p>
    <p><label>Nama kategori<br><input type="text" name="name" maxlength="80" placeholder="Masukkan nama kategori" required></label></p>
    <p><label>Keterangan<br><input type="text" name="description" maxlength="255" placeholder="Masukkan keterangan kategori" required></label></p>
    <p class="actions"><button type="submit" id="btn-edit-category" class="btn-primary">Simpan</button> <button type="button" data-close>Batal</button></p>
  </form>
</dialog>

<dialog id="modal-add-supplier">
  <h2>Tambah supplier</h2>
  <form method="post" id="form-add-supplier">
    <?= csrf_field() ?>
    <input type="hidden" name="tab" value="supplier">
    <input type="hidden" name="action" value="add_supplier">
    <p><label>Kode supplier<br><input type="text" name="code" maxlength="20" value="<?= e($nextSupplierCode) ?>" readonly required></label></p>
    <p><label>Nama supplier<br><input type="text" name="name" maxlength="150" placeholder="Masukkan nama supplier" required></label></p>
    <p><label>No. Telp<br><input type="text" name="phone" maxlength="30" placeholder="Masukkan nomor telepon" required></label></p>
    <p><label>Email<br><input type="email" name="email" maxlength="120" placeholder="Masukkan alamat email" required></label></p>
    <p><label>Alamat<br><input type="text" name="address" maxlength="255" placeholder="Masukkan alamat lengkap" required></label></p>
    <p class="actions"><button type="submit" id="btn-add-supplier" class="btn-primary" disabled>Simpan supplier</button> <button type="button" data-close>Batal</button></p>
  </form>
</dialog>

<dialog id="modal-edit-supplier">
  <h2>Edit supplier</h2>
  <form method="post" id="form-edit-supplier">
    <?= csrf_field() ?>
    <input type="hidden" name="tab" value="supplier">
    <input type="hidden" name="action" value="edit_supplier">
    <input type="hidden" name="id">
    <p><label>Kode supplier<br><input type="text" name="code" maxlength="20" readonly required></label></p>
    <p><label>Nama supplier<br><input type="text" name="name" maxlength="150" placeholder="Masukkan nama supplier" required></label></p>
    <p><label>No. Telp<br><input type="text" name="phone" maxlength="30" placeholder="Masukkan nomor telepon" required></label></p>
    <p><label>Email<br><input type="email" name="email" maxlength="120" placeholder="Masukkan alamat email" required></label></p>
    <p><label>Alamat<br><input type="text" name="address" maxlength="255" placeholder="Masukkan alamat lengkap" required></label></p>
    <p class="actions"><button type="submit" id="btn-edit-supplier" class="btn-primary">Simpan</button> <button type="button" data-close>Batal</button></p>
  </form>
</dialog>

<script>
  bindFilter('#tbl tbody tr', [
    { el: document.getElementById('q'), attr: 'name', type: 'text' },
    { el: document.getElementById('fcat'), attr: 'cat', type: 'select' }
  ]);
  bindFilter('#tbl-cat tbody tr', [{ el: document.getElementById('q-cat'), attr: 'search', type: 'text' }]);
  bindFilter('#tbl-sup tbody tr', [{ el: document.getElementById('q-sup'), attr: 'search', type: 'text' }]);
  paginateTable('#tbl', 10);
  paginateTable('#tbl-cat', 10);
  paginateTable('#tbl-sup', 10);

  document.querySelectorAll('.tab-btn').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.tab-btn').forEach(function (x) { x.classList.toggle('is-active', x === b); });
      document.querySelectorAll('.tab-panel').forEach(function (p) { p.hidden = p.id !== b.dataset.tab; });
      var tbl = document.querySelector('#' + b.dataset.tab + ' table');
      if (tbl && typeof tbl._repaginate === 'function') { tbl._repaginate(false); }
    });
  });

  document.getElementById('edit-photo-input').addEventListener('change', function () {
    var modal = document.getElementById('modal-edit-product');
    var preview = modal.querySelector('[data-photo-preview]');
    if (this.files && this.files[0]) {
      preview.src = URL.createObjectURL(this.files[0]);
      preview.parentElement.hidden = false;
    }
  });

  // Wajib isi semua input pada modal tambah & edit kategori / supplier sebelum bisa disimpan.
  function bindRequireAll(modalId, formId, btnId) {
    var form = document.getElementById(formId);
    var btn = document.getElementById(btnId);
    if (!form || !btn) { return; }
    var fields = [].slice.call(form.querySelectorAll('input:not([type="hidden"])'));

    function sync() {
      var ok = fields.every(function (el) { return el.value.trim() !== ''; });
      btn.disabled = !ok;
      return ok;
    }

    fields.forEach(function (el) {
      el.addEventListener('input', sync);
      el.addEventListener('change', sync);
    });
    document.addEventListener('click', function (e) {
      if (e.target.closest('[data-open="' + modalId + '"]')) {
        setTimeout(sync, 0);
      }
    });
    form.addEventListener('submit', function (e) {
      if (!sync()) {
        e.preventDefault();
        var missing = fields.find(function (el) { return el.value.trim() === ''; });
        if (missing) {
          missing.setCustomValidity('Wajib diisi.');
          missing.reportValidity();
          missing.setCustomValidity('');
          missing.focus();
        }
      }
    });
    sync();
  }
  bindRequireAll('modal-add-category', 'form-add-category', 'btn-add-category');
  bindRequireAll('modal-edit-category', 'form-edit-category', 'btn-edit-category');
  bindRequireAll('modal-add-supplier', 'form-add-supplier', 'btn-add-supplier');
  bindRequireAll('modal-edit-supplier', 'form-edit-supplier', 'btn-edit-supplier');
</script>
<?php View::footer();
