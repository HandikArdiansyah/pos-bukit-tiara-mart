CREATE DATABASE IF NOT EXISTS pos_bukit_tiara_mart CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE pos_bukit_tiara_mart;

SET FOREIGN_KEY_CHECKS = 0;

DROP VIEW IF EXISTS v_cashier_catalog,
                    v_opname_awaiting_manager,
                    v_opname_minus_pending,
                    v_transaction_history,
                    v_transaction_profit,
                    v_total_asset_loss,
                    v_active_asset_value,
                    v_stock_expired,
                    v_stock_near_expiry,
                    v_stock_low,
                    v_product_stock;

DROP TABLE IF EXISTS report_exports,
                     shift_closures,
                     receipts,
                     payments,
                     transaction_item_batches,
                     transaction_items,
                     transactions,
                     stock_opname_batches,
                     stock_opnames,
                     batch_discards,
                     stock_batches,
                     products,
                     suppliers,
                     categories,
                     users;

SET FOREIGN_KEY_CHECKS = 1;

-- ==========================================
-- 1. MASTER DATA
-- ==========================================
CREATE TABLE users (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username        VARCHAR(50)  NOT NULL,
  password_hash   VARCHAR(255) NOT NULL,
  role            ENUM('kepala_toko','kasir','manager') NOT NULL,
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  active_username VARCHAR(50)  GENERATED ALWAYS AS (IF(is_active = 1, username, NULL)) VIRTUAL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_active_username (active_username),
  KEY idx_users_role (role)
) ENGINE=InnoDB;

CREATE TABLE categories (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code        VARCHAR(20)  NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  description VARCHAR(255) NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  active_code VARCHAR(20)  GENERATED ALWAYS AS (IF(is_active = 1, code, NULL)) VIRTUAL,
  active_name VARCHAR(80)  GENERATED ALWAYS AS (IF(is_active = 1, name, NULL)) VIRTUAL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_active_code (active_code),
  UNIQUE KEY uq_categories_active_name (active_name)
) ENGINE=InnoDB;

CREATE TABLE suppliers (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code        VARCHAR(20)  NOT NULL,
  name        VARCHAR(150) NOT NULL,
  phone       VARCHAR(30)  NULL,
  email       VARCHAR(120) NULL,
  address     VARCHAR(255) NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  active_code VARCHAR(20)  GENERATED ALWAYS AS (IF(is_active = 1, code, NULL)) VIRTUAL,
  active_name VARCHAR(150) GENERATED ALWAYS AS (IF(is_active = 1, name, NULL)) VIRTUAL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suppliers_active_code (active_code),
  UNIQUE KEY uq_suppliers_active_name (active_name)
) ENGINE=InnoDB;

CREATE TABLE products (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  code           VARCHAR(20)   NOT NULL,
  name           VARCHAR(150)  NOT NULL,
  category_id    INT UNSIGNED  NOT NULL,
  selling_price  DECIMAL(15,2) NOT NULL,
  photo_path     VARCHAR(255)  NULL,
  is_active      TINYINT(1)    NOT NULL DEFAULT 1,
  active_code    VARCHAR(20)   GENERATED ALWAYS AS (IF(is_active = 1, code, NULL)) VIRTUAL,
  active_name    VARCHAR(150)  GENERATED ALWAYS AS (IF(is_active = 1, name, NULL)) VIRTUAL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_active_code (active_code),
  UNIQUE KEY uq_products_active_name (active_name),
  KEY idx_products_category (category_id),
  CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id),
  CONSTRAINT ck_products_price CHECK (selling_price >= 0)
) ENGINE=InnoDB;

-- ==========================================
-- 2. STOK PER BATCH, EXPIRED & OPNAME
-- ==========================================
CREATE TABLE stock_batches (
  id                        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  product_id                INT UNSIGNED  NOT NULL,
  supplier_id               INT UNSIGNED  NULL,
  batch_no                  INT UNSIGNED  NOT NULL,
  purchase_date             DATE          NOT NULL,
  purchase_price_per_carton DECIMAL(15,2) NOT NULL,
  qty                       INT UNSIGNED  NOT NULL,
  qty_per_carton            INT UNSIGNED  NOT NULL DEFAULT 1,
  unit_cost                 DECIMAL(15,4) GENERATED ALWAYS AS (purchase_price_per_carton / qty_per_carton) STORED,
  total_price               DECIMAL(15,2) GENERATED ALWAYS AS (purchase_price_per_carton * qty) STORED,
  initial_qty               INT UNSIGNED  GENERATED ALWAYS AS (qty * qty_per_carton) STORED,
  remaining_qty             INT UNSIGNED  NOT NULL,
  expiry_date               DATE          NOT NULL,
  status                    ENUM('aktif','dibuang') NOT NULL DEFAULT 'aktif',
  source                    ENUM('pembelian','opname') NOT NULL DEFAULT 'pembelian',
  is_flash_sale             TINYINT(1)    NOT NULL DEFAULT 0,
  flash_sale_price          DECIMAL(15,2) NULL,
  flash_sale_at             DATETIME      NULL,
  flash_sale_by             INT UNSIGNED  NULL,
  created_by                INT UNSIGNED  NOT NULL,
  created_at                DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_batch_product_no (product_id, batch_no),
  KEY idx_batch_active_expiry (status, expiry_date),
  KEY idx_batch_product_status (product_id, status),
  KEY idx_batch_purchase_date (purchase_date),
  KEY idx_batch_supplier (supplier_id),
  CONSTRAINT fk_batch_product  FOREIGN KEY (product_id)    REFERENCES products(id),
  CONSTRAINT fk_batch_supplier FOREIGN KEY (supplier_id)   REFERENCES suppliers(id),
  CONSTRAINT fk_batch_creator  FOREIGN KEY (created_by)    REFERENCES users(id),
  CONSTRAINT fk_batch_flash_by FOREIGN KEY (flash_sale_by) REFERENCES users(id),
  CONSTRAINT ck_batch_qty      CHECK (qty > 0 AND qty_per_carton > 0),
  CONSTRAINT ck_batch_price    CHECK (purchase_price_per_carton >= 0),
  CONSTRAINT ck_batch_flash    CHECK (is_flash_sale = 0 OR flash_sale_price IS NOT NULL)
) ENGINE=InnoDB;

CREATE TABLE batch_discards (
  id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  batch_id      INT UNSIGNED  NOT NULL,
  discarded_qty INT UNSIGNED  NOT NULL,
  unit_cost     DECIMAL(15,4) NOT NULL,
  loss_value    DECIMAL(15,2) NOT NULL,
  discarded_by  INT UNSIGNED  NOT NULL,
  discarded_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_discard_batch (batch_id),
  KEY idx_discard_at (discarded_at),
  CONSTRAINT fk_discard_batch FOREIGN KEY (batch_id)     REFERENCES stock_batches(id),
  CONSTRAINT fk_discard_user  FOREIGN KEY (discarded_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE stock_opnames (
  id                        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  session_no                VARCHAR(30)   NULL,
  period_label              VARCHAR(100)  NULL,
  product_id                INT UNSIGNED  NOT NULL,
  old_qty                   INT UNSIGNED  NOT NULL,
  new_qty                   INT UNSIGNED  NOT NULL,
  diff_qty                  INT           GENERATED ALWAYS AS (CAST(new_qty AS SIGNED) - CAST(old_qty AS SIGNED)) STORED,
  unit_price                DECIMAL(15,4) NOT NULL,
  loss_value                DECIMAL(15,2) NOT NULL,
  notes                     VARCHAR(255)  NULL,
  compensation_status       ENUM('belum','diganti') NOT NULL DEFAULT 'belum',
  compensation_requested_at DATETIME      NULL,
  compensation_requested_by INT UNSIGNED  NULL,
  manager_confirmation      ENUM('belum','dikonfirmasi') NOT NULL DEFAULT 'belum',
  confirmed_at              DATETIME      NULL,
  confirmed_by              INT UNSIGNED  NULL,
  created_by                INT UNSIGNED  NOT NULL,
  created_at                DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_opname_session (session_no),
  KEY idx_opname_product (product_id),
  KEY idx_opname_status (compensation_status, manager_confirmation),
  KEY idx_opname_created (created_at),
  CONSTRAINT fk_opname_product   FOREIGN KEY (product_id)                REFERENCES products(id),
  CONSTRAINT fk_opname_creator   FOREIGN KEY (created_by)                REFERENCES users(id),
  CONSTRAINT fk_opname_requester FOREIGN KEY (compensation_requested_by) REFERENCES users(id),
  CONSTRAINT fk_opname_confirmer FOREIGN KEY (confirmed_by)              REFERENCES users(id),
  CONSTRAINT ck_opname_flow      CHECK (manager_confirmation = 'belum' OR compensation_status = 'diganti')
) ENGINE=InnoDB;

CREATE TABLE stock_opname_batches (
  id        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  opname_id INT UNSIGNED  NOT NULL,
  batch_id  INT UNSIGNED  NOT NULL,
  qty       INT UNSIGNED  NOT NULL,
  unit_cost DECIMAL(15,4) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_opname_batch (opname_id, batch_id),
  KEY idx_sob_batch (batch_id),
  CONSTRAINT fk_sob_opname FOREIGN KEY (opname_id) REFERENCES stock_opnames(id),
  CONSTRAINT fk_sob_batch  FOREIGN KEY (batch_id)  REFERENCES stock_batches(id)
) ENGINE=InnoDB;

-- ==========================================
-- 3. TRANSAKSI, PEMBAYARAN, STRUK & SHIFT
-- ==========================================
CREATE TABLE transactions (
  id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  receipt_no       VARCHAR(30)   NULL,
  transaction_type ENUM('penjualan','opname_stok','opname_ganti_rugi') NOT NULL DEFAULT 'penjualan',
  status           ENUM('draft','selesai','batal') NOT NULL DEFAULT 'draft',
  cashier_id       INT UNSIGNED  NULL,
  opname_id        INT UNSIGNED  NULL,
  total_amount     DECIMAL(15,2) NOT NULL DEFAULT 0,
  transacted_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at     DATETIME      NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tx_receipt (receipt_no),
  KEY idx_tx_type_time (transaction_type, status, transacted_at),
  KEY idx_tx_cashier_time (cashier_id, transacted_at),
  KEY idx_tx_opname (opname_id),
  CONSTRAINT fk_tx_cashier FOREIGN KEY (cashier_id) REFERENCES users(id),
  CONSTRAINT fk_tx_opname  FOREIGN KEY (opname_id)  REFERENCES stock_opnames(id),
  CONSTRAINT ck_tx_kind CHECK (
       (transaction_type = 'penjualan' AND cashier_id IS NOT NULL AND opname_id IS NULL)
    OR (transaction_type <> 'penjualan' AND opname_id IS NOT NULL)),
  CONSTRAINT ck_tx_receipt CHECK (status <> 'selesai' OR receipt_no IS NOT NULL)
) ENGINE=InnoDB;

CREATE TABLE transaction_items (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  transaction_id INT UNSIGNED  NOT NULL,
  product_id     INT UNSIGNED  NOT NULL,
  is_flash_sale  TINYINT(1)    NOT NULL DEFAULT 0,
  qty            INT UNSIGNED  NOT NULL,
  unit_price     DECIMAL(15,2) NOT NULL,
  subtotal       DECIMAL(15,2) GENERATED ALWAYS AS (unit_price * qty) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_item_unique (transaction_id, product_id, is_flash_sale, unit_price),
  KEY idx_item_product (product_id),
  CONSTRAINT fk_item_tx      FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_item_product FOREIGN KEY (product_id)     REFERENCES products(id),
  CONSTRAINT ck_item_qty CHECK (qty > 0)
) ENGINE=InnoDB;

CREATE TABLE transaction_item_batches (
  id        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  item_id   INT UNSIGNED  NOT NULL,
  batch_id  INT UNSIGNED  NOT NULL,
  qty       INT UNSIGNED  NOT NULL,
  unit_cost DECIMAL(15,4) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tib (item_id, batch_id),
  KEY idx_tib_batch (batch_id),
  CONSTRAINT fk_tib_item  FOREIGN KEY (item_id)  REFERENCES transaction_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_tib_batch FOREIGN KEY (batch_id) REFERENCES stock_batches(id)
) ENGINE=InnoDB;

CREATE TABLE payments (
  id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  transaction_id  INT UNSIGNED  NOT NULL,
  method          ENUM('tunai','qris') NOT NULL DEFAULT 'tunai',
  total_amount    DECIMAL(15,2) NOT NULL,
  amount_received DECIMAL(15,2) NOT NULL,
  change_amount   DECIMAL(15,2) NOT NULL DEFAULT 0,
  paid_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_tx (transaction_id),
  KEY idx_payment_method (method),
  CONSTRAINT fk_payment_tx FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  CONSTRAINT ck_payment_amount CHECK (amount_received >= total_amount AND change_amount >= 0)
) ENGINE=InnoDB;

CREATE TABLE receipts (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id INT UNSIGNED NOT NULL,
  file_path      VARCHAR(255) NOT NULL,
  generated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_receipt_tx (transaction_id),
  CONSTRAINT fk_receipt_tx FOREIGN KEY (transaction_id) REFERENCES transactions(id)
) ENGINE=InnoDB;

CREATE TABLE shift_closures (
  id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  cashier_id        INT UNSIGNED  NOT NULL,
  shift_date        DATE          NOT NULL,
  cash_sales        DECIMAL(15,2) NOT NULL DEFAULT 0,
  qris_sales        DECIMAL(15,2) NOT NULL DEFAULT 0,
  transaction_count INT UNSIGNED  NOT NULL DEFAULT 0,
  total_sales       DECIMAL(15,2) NOT NULL DEFAULT 0,
  cash_deposited    DECIMAL(15,2) NOT NULL,
  closed_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status            ENUM('menunggu','dikonfirmasi') NOT NULL DEFAULT 'menunggu',
  confirmed_by      INT UNSIGNED  NULL,
  confirmed_at      DATETIME      NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shift_cashier_date (cashier_id, shift_date),
  KEY idx_shift_status (status, shift_date),
  CONSTRAINT fk_shift_cashier   FOREIGN KEY (cashier_id)   REFERENCES users(id),
  CONSTRAINT fk_shift_confirmer FOREIGN KEY (confirmed_by) REFERENCES users(id),
  CONSTRAINT ck_shift_confirm CHECK (status = 'menunggu' OR (confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL))
) ENGINE=InnoDB;

CREATE TABLE report_exports (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  report_type  ENUM('transaksi','penjualan','stok_expired','stok_produk','pembelian_stok','stok_opname') NOT NULL,
  period       ENUM('hari_ini','7_hari','30_hari','3_bulan','1_tahun','all','custom') NOT NULL,
  date_from    DATE         NULL,
  date_to      DATE         NULL,
  file_path    VARCHAR(255) NOT NULL,
  generated_by INT UNSIGNED NOT NULL,
  generated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_report_type_time (report_type, generated_at),
  CONSTRAINT fk_report_user FOREIGN KEY (generated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ==========================================
-- 4. VIEWS PERHITUNGAN & TAMPILAN
-- ==========================================
CREATE VIEW v_product_stock AS
SELECT
  p.id AS product_id,
  p.name AS product_name,
  c.name AS category_name,
  p.selling_price,
  p.photo_path,
  COALESCE(SUM(b.remaining_qty), 0) AS stock
FROM products p
JOIN categories c ON c.id = p.category_id
LEFT JOIN stock_batches b ON b.product_id = p.id AND b.status = 'aktif'
WHERE p.is_active = 1
GROUP BY p.id, p.name, c.name, p.selling_price, p.photo_path;

CREATE VIEW v_stock_low AS
SELECT product_id, product_name, stock
FROM v_product_stock
WHERE stock < 10;

CREATE VIEW v_stock_near_expiry AS
SELECT
  b.id AS batch_id,
  p.id AS product_id,
  p.name AS product_name,
  b.remaining_qty AS stock,
  b.expiry_date,
  b.unit_cost,
  b.is_flash_sale,
  b.flash_sale_price
FROM stock_batches b
JOIN products p ON p.id = b.product_id
WHERE b.status = 'aktif'
  AND b.remaining_qty > 0
  AND b.expiry_date > CURDATE()
  AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY);

CREATE VIEW v_stock_expired AS
SELECT
  b.id AS batch_id,
  p.id AS product_id,
  p.name AS product_name,
  b.remaining_qty AS stock,
  b.expiry_date,
  b.unit_cost,
  (b.remaining_qty * b.unit_cost) AS potential_loss
FROM stock_batches b
JOIN products p ON p.id = b.product_id
WHERE b.status = 'aktif'
  AND b.remaining_qty > 0
  AND b.expiry_date <= CURDATE();

CREATE VIEW v_active_asset_value AS
SELECT COALESCE(SUM(remaining_qty * unit_cost), 0) AS asset_value
FROM stock_batches
WHERE status = 'aktif';

CREATE VIEW v_total_asset_loss AS
SELECT COALESCE(SUM(loss_value), 0) AS total_loss
FROM batch_discards;

CREATE VIEW v_transaction_profit AS
SELECT
  t.id AS transaction_id,
  t.receipt_no,
  t.cashier_id,
  t.transacted_at,
  t.total_amount AS sales,
  COALESCE(SUM(tib.qty * tib.unit_cost), 0) AS cogs,
  t.total_amount - COALESCE(SUM(tib.qty * tib.unit_cost), 0) AS gross_profit
FROM transactions t
LEFT JOIN transaction_items ti        ON ti.transaction_id = t.id
LEFT JOIN transaction_item_batches tib ON tib.item_id = ti.id
WHERE t.transaction_type = 'penjualan'
  AND t.status = 'selesai'
GROUP BY t.id, t.receipt_no, t.cashier_id, t.transacted_at, t.total_amount;

CREATE VIEW v_transaction_history AS
SELECT
  t.id AS transaction_id,
  t.receipt_no,
  DATE(t.transacted_at) AS tx_date,
  TIME(t.transacted_at) AS tx_time,
  t.transacted_at,
  t.cashier_id,
  u.username AS cashier_label,
  py.method,
  t.total_amount,
  t.transaction_type
FROM transactions t
LEFT JOIN users u     ON u.id = t.cashier_id
LEFT JOIN payments py ON py.transaction_id = t.id
WHERE t.status = 'selesai'
  AND t.transaction_type = 'penjualan';

CREATE VIEW v_opname_minus_pending AS
SELECT
  o.id AS opname_id,
  p.name AS product_name,
  o.diff_qty,
  o.unit_price,
  o.loss_value
FROM stock_opnames o
JOIN products p ON p.id = o.product_id
WHERE o.diff_qty < 0
  AND o.compensation_status = 'belum';

CREATE VIEW v_opname_awaiting_manager AS
SELECT
  o.id AS opname_id,
  p.name AS product_name,
  ABS(o.diff_qty) AS qty,
  o.loss_value
FROM stock_opnames o
JOIN products p ON p.id = o.product_id
WHERE o.diff_qty < 0
  AND o.compensation_status = 'diganti'
  AND o.manager_confirmation = 'belum';

CREATE VIEW v_cashier_catalog AS
SELECT
  p.id AS product_id,
  p.name AS product_name,
  c.name AS category_name,
  p.photo_path,
  1 AS is_flash_sale,
  b.flash_sale_price AS price,
  SUM(b.remaining_qty) AS qty
FROM stock_batches b
JOIN products p   ON p.id = b.product_id AND p.is_active = 1
JOIN categories c ON c.id = p.category_id
WHERE b.status = 'aktif'
  AND b.is_flash_sale = 1
  AND b.remaining_qty > 0
GROUP BY p.id, p.name, c.name, p.photo_path, b.flash_sale_price
UNION ALL
SELECT
  p.id,
  p.name,
  c.name,
  p.photo_path,
  0,
  p.selling_price,
  SUM(b.remaining_qty)
FROM stock_batches b
JOIN products p   ON p.id = b.product_id AND p.is_active = 1
JOIN categories c ON c.id = p.category_id
WHERE b.status = 'aktif'
  AND b.is_flash_sale = 0
  AND b.remaining_qty > 0
GROUP BY p.id, p.name, c.name, p.photo_path, p.selling_price;

-- ==========================================
-- 5. DUMMY DATA
-- ==========================================
INSERT INTO categories (code, name, description) VALUES
('KAT-001', 'minuman', 'Air mineral, teh, dan kopi'),
('KAT-002', 'sembako', 'Kebutuhan pokok sehari-hari'),
('KAT-003', 'snack', 'Makanan ringan dan camilan');

INSERT INTO suppliers (id, code, name, phone, email, address) VALUES
(1, 'SUP-001', 'PT Indofood CBP Sukses Makmur', '021-57958822', 'order@indofoodcbp.co.id', 'Jl. Sudirman Kav. 76-78, Jakarta Selatan'),
(2, 'SUP-002', 'PT Tirta Investama', '021-29961000', 'distribusi@tirtainvestama.co.id', 'Jl. HR Rasuna Said Kav. C-5, Jakarta Selatan'),
(3, 'SUP-003', 'PT Mayora Indah Tbk', '021-80637700', 'sales@mayora.co.id', 'Jl. Tomang Raya No. 21-23, Jakarta Barat'),
(4, 'SUP-004', 'CV Sumber Pangan Sejahtera', '021-55784321', 'admin@sumberpangan.co.id', 'Jl. Raya Serpong KM 8, Tangerang'),
(5, 'SUP-005', 'UD Berkah Sembako Mandiri', '081288990011', 'berkah.sembako@gmail.com', 'Jl. Pasar Induk Tanah Tinggi No. 14, Tangerang');

SET @d = CURDATE();

INSERT INTO users (id, username, password_hash, role) VALUES
(1, 'budi_kepala', '$2y$10$6JOhydDZ7SEfRBK0Fj3Ah.ai9hPxRIP9hmlTD.nHL4IuCCgwPVpb2', 'kepala_toko'),
(2, 'sari_kasir1', '$2y$10$av.LDwRgZG8e.E0K4LdGeuePbyC7E7lJnA.oxDX04mXhXboY48kkW', 'kasir'),
(3, 'dedi_kasir2', '$2y$10$ZxIQZ3f8AVyvtC2T7HG97u5.Qepuy3ieJjUXj965aBy7sxDx4cOvm', 'kasir'),
(4, 'rina_manager', '$2y$10$ZfLiG1f.0d4T0CQYdQiYUOlOkQ8s7Ixn4YgZfSKjJ3qusQ8uomD0u', 'manager');

INSERT INTO products (id, code, name, category_id, selling_price, photo_path) VALUES
(1,  'PRD-006', 'Keripik Kentang',         (SELECT id FROM categories WHERE name='snack'),   12000, '/uploads/produk/keripik.jpg'),
(2,  'PRD-010', 'Wafer Coklat',            (SELECT id FROM categories WHERE name='snack'),    3000, '/uploads/produk/wafer.jpg'),
(3,  'PRD-003', 'Biskuit Kelapa',          (SELECT id FROM categories WHERE name='snack'),    8000, '/uploads/produk/biskuit.jpg'),
(4,  'PRD-001', 'Air Mineral 600ml',       (SELECT id FROM categories WHERE name='minuman'),  4000, '/uploads/produk/air.jpg'),
(5,  'PRD-008', 'Teh Botol',               (SELECT id FROM categories WHERE name='minuman'),  5000, '/uploads/produk/teh.jpg'),
(6,  'PRD-007', 'Kopi Sachet',             (SELECT id FROM categories WHERE name='minuman'),  2500, '/uploads/produk/kopi.jpg'),
(7,  'PRD-002', 'Beras 5kg',               (SELECT id FROM categories WHERE name='sembako'), 70000, '/uploads/produk/beras.jpg'),
(8,  'PRD-005', 'Minyak Goreng 1L',        (SELECT id FROM categories WHERE name='sembako'), 18000, '/uploads/produk/minyak.jpg'),
(9,  'PRD-009', 'Telur Ayam (butir)',      (SELECT id FROM categories WHERE name='sembako'),  2500, '/uploads/produk/telur.jpg'),
(10, 'PRD-004', 'Gula Pasir 1kg',          (SELECT id FROM categories WHERE name='sembako'), 17000, '/uploads/produk/gula.jpg');

INSERT INTO stock_batches
(id, product_id, supplier_id, batch_no, purchase_date, purchase_price_per_carton, qty, qty_per_carton,
 remaining_qty, expiry_date, status, is_flash_sale, flash_sale_price, flash_sale_at, flash_sale_by, created_by) VALUES
(1,  1, 1, 1, DATE_SUB(@d, INTERVAL 60 DAY),  96000,  5, 12, 52, DATE_ADD(@d, INTERVAL 150 DAY), 'aktif',   0, NULL, NULL, NULL, 1),
(2,  1, 1, 2, DATE_SUB(@d, INTERVAL 10 DAY), 102000,  3, 12, 36, DATE_ADD(@d, INTERVAL 170 DAY), 'aktif',   0, NULL, NULL, NULL, 1),
(3,  2, 3, 1, DATE_SUB(@d, INTERVAL 90 DAY),  24000,  2, 12,  6, DATE_SUB(@d, INTERVAL 20 DAY),  'dibuang', 0, NULL, NULL, NULL, 1),
(4,  2, 3, 2, DATE_SUB(@d, INTERVAL 45 DAY),  24000,  4, 12, 39, DATE_ADD(@d, INTERVAL 120 DAY), 'aktif',   0, NULL, NULL, NULL, 1),
(5,  3, 3, 1, DATE_SUB(@d, INTERVAL 70 DAY),  60000,  2, 10, 20, DATE_SUB(@d, INTERVAL 5 DAY),   'aktif',   0, NULL, NULL, NULL, 1),
(6,  3, 3, 2, DATE_SUB(@d, INTERVAL 30 DAY),  60000,  3, 10, 27, DATE_ADD(@d, INTERVAL 90 DAY),  'aktif',   0, NULL, NULL, NULL, 1),
(7,  4, 2, 1, DATE_SUB(@d, INTERVAL 40 DAY),  36000,  5, 24,109, DATE_ADD(@d, INTERVAL 365 DAY), 'aktif',   0, NULL, NULL, NULL, 1),
(8,  5, 2, 1, DATE_SUB(@d, INTERVAL 30 DAY),  42000,  3, 12, 30, DATE_ADD(@d, INTERVAL 25 DAY),  'aktif',   1, 3500, TIMESTAMP(DATE_SUB(@d, INTERVAL 2 DAY),'08:00:00'), 1, 1),
(9,  6, 3, 1, DATE_SUB(@d, INTERVAL 35 DAY),  18000,  4, 10, 30, DATE_ADD(@d, INTERVAL 200 DAY), 'aktif',   0, NULL, NULL, NULL, 1),
(10, 7, 4, 1, DATE_SUB(@d, INTERVAL 55 DAY),  62000, 10,  1,  5, DATE_ADD(@d, INTERVAL 300 DAY), 'aktif',   0, NULL, NULL, NULL, 1),
(11, 8, 4, 1, DATE_SUB(@d, INTERVAL 50 DAY), 192000,  3, 12, 32, DATE_ADD(@d, INTERVAL 180 DAY), 'aktif',   0, NULL, NULL, NULL, 1),
(12, 9, 5, 1, DATE_SUB(@d, INTERVAL 25 DAY),  60000,  2, 30, 40, DATE_ADD(@d, INTERVAL 12 DAY),  'aktif',   1, 2000, TIMESTAMP(DATE_SUB(@d, INTERVAL 2 DAY),'08:00:00'), 1, 1),
(13, 9, 5, 2, DATE_SUB(@d, INTERVAL 5 DAY),   66000,  3, 30, 85, DATE_ADD(@d, INTERVAL 35 DAY),  'aktif',   0, NULL, NULL, NULL, 1),
(14,10, 5, 1, DATE_SUB(@d, INTERVAL 45 DAY), 150000,  1, 10,  6, DATE_ADD(@d, INTERVAL 400 DAY), 'aktif',   0, NULL, NULL, NULL, 1);

INSERT INTO batch_discards (batch_id, discarded_qty, unit_cost, loss_value, discarded_by, discarded_at) VALUES
(3, 6, 2000, 12000, 1, TIMESTAMP(DATE_SUB(@d, INTERVAL 18 DAY),'09:00:00'));

INSERT INTO stock_opnames
(id, session_no, period_label, product_id, old_qty, new_qty, unit_price, loss_value, notes,
 compensation_status, compensation_requested_at, compensation_requested_by,
 manager_confirmation, confirmed_at, confirmed_by, created_by, created_at) VALUES
(1, CONCAT('SOP-',DATE_FORMAT(DATE_SUB(@d, INTERVAL 4 DAY),'%Y%m%d'),'-001'), DATE_FORMAT(DATE_SUB(@d, INTERVAL 4 DAY),'%Y-%m-%d'), 8,  35,  34, 16000,  16000, 'Botol bocor di rak', 'diganti', TIMESTAMP(DATE_SUB(@d, INTERVAL 3 DAY),'09:30:00'), 1,
        'dikonfirmasi', TIMESTAMP(DATE_SUB(@d, INTERVAL 3 DAY),'10:00:00'), 4, 1, TIMESTAMP(DATE_SUB(@d, INTERVAL 4 DAY),'17:30:00')),
(2, CONCAT('SOP-',DATE_FORMAT(DATE_SUB(@d, INTERVAL 1 DAY),'%Y%m%d'),'-001'), DATE_FORMAT(DATE_SUB(@d, INTERVAL 1 DAY),'%Y-%m-%d'), 7,   7,   5, 62000, 124000, 'Karung sobek', 'belum',   NULL, NULL,
        'belum', NULL, NULL, 1, TIMESTAMP(DATE_SUB(@d, INTERVAL 1 DAY),'17:00:00')),
(3, CONCAT('SOP-',DATE_FORMAT(@d,'%Y%m%d'),'-001'), DATE_FORMAT(@d,'%Y-%m-%d'), 4, 111, 109,  1500,   3000, 'Selisih hitung rak', 'diganti', TIMESTAMP(@d,'09:00:00'), 1,
        'belum', NULL, NULL, 1, TIMESTAMP(@d,'08:00:00'));

INSERT INTO stock_opname_batches (opname_id, batch_id, qty, unit_cost) VALUES
(1, 11, 1, 16000),
(2, 10, 2, 62000),
(3,  7, 2,  1500);

INSERT INTO transactions
(id, receipt_no, transaction_type, status, cashier_id, opname_id, total_amount, transacted_at, completed_at) VALUES
(1,  CONCAT('TRX-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 6 DAY),'%Y%m%d'),'-001'), 'penjualan','selesai', 2, NULL,  36000, TIMESTAMP(DATE_SUB(@d,INTERVAL 6 DAY),'10:15:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 6 DAY),'10:16:00')),
(2,  CONCAT('TRX-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 5 DAY),'%Y%m%d'),'-001'), 'penjualan','selesai', 3, NULL,  88000, TIMESTAMP(DATE_SUB(@d,INTERVAL 5 DAY),'14:30:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 5 DAY),'14:31:00')),
(3,  CONCAT('TRX-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 4 DAY),'%Y%m%d'),'-001'), 'penjualan','selesai', 2, NULL,  35000, TIMESTAMP(DATE_SUB(@d,INTERVAL 4 DAY),'09:20:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 4 DAY),'09:21:00')),
(4,  CONCAT('TRX-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 3 DAY),'%Y%m%d'),'-001'), 'penjualan','selesai', 3, NULL,  42000, TIMESTAMP(DATE_SUB(@d,INTERVAL 3 DAY),'16:45:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 3 DAY),'16:46:00')),
(5,  CONCAT('TRX-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 2 DAY),'%Y%m%d'),'-001'), 'penjualan','selesai', 2, NULL,  36000, TIMESTAMP(DATE_SUB(@d,INTERVAL 2 DAY),'11:05:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 2 DAY),'11:06:00')),
(6,  CONCAT('TRX-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 1 DAY),'%Y%m%d'),'-001'), 'penjualan','selesai', 3, NULL,  38500, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'13:10:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'13:11:00')),
(7,  CONCAT('TRX-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 1 DAY),'%Y%m%d'),'-002'), 'penjualan','selesai', 2, NULL, 200000, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'15:40:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'15:41:00')),
(8,  CONCAT('TRX-',DATE_FORMAT(@d,'%Y%m%d'),'-001'),                          'penjualan','selesai', 2, NULL,  63000, TIMESTAMP(@d,'08:30:00'), TIMESTAMP(@d,'08:31:00')),
(9,  CONCAT('TRX-',DATE_FORMAT(@d,'%Y%m%d'),'-002'),                          'penjualan','selesai', 3, NULL,  83000, TIMESTAMP(@d,'09:10:00'), TIMESTAMP(@d,'09:11:00')),
(10, CONCAT('OPN-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 4 DAY),'%Y%m%d'),'-001'), 'opname_stok',       'selesai', NULL, 1,  16000, TIMESTAMP(DATE_SUB(@d,INTERVAL 4 DAY),'17:30:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 4 DAY),'17:30:00')),
(11, CONCAT('OPG-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 3 DAY),'%Y%m%d'),'-001'), 'opname_ganti_rugi', 'selesai', NULL, 1,  16000, TIMESTAMP(DATE_SUB(@d,INTERVAL 3 DAY),'10:00:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 3 DAY),'10:00:00')),
(12, CONCAT('OPN-',DATE_FORMAT(DATE_SUB(@d,INTERVAL 1 DAY),'%Y%m%d'),'-001'), 'opname_stok',       'selesai', NULL, 2, 124000, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'17:00:00'), TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'17:00:00')),
(13, CONCAT('OPN-',DATE_FORMAT(@d,'%Y%m%d'),'-001'),                          'opname_stok',       'selesai', NULL, 3,   3000, TIMESTAMP(@d,'08:00:00'), TIMESTAMP(@d,'08:00:00'));

INSERT INTO transaction_items (id, transaction_id, product_id, is_flash_sale, qty, unit_price) VALUES
(1,  1, 1,  0,  2, 12000),
(2,  1, 4,  0,  3,  4000),
(3,  2, 7,  0,  1, 70000),
(4,  2, 8,  0,  1, 18000),
(5,  3, 2,  0,  5,  3000),
(6,  3, 5,  0,  2,  5000),
(7,  3, 6,  0,  4,  2500),
(8,  4, 9,  0, 10,  2500),
(9,  4, 10, 0,  1, 17000),
(10, 5, 3,  0,  3,  8000),
(11, 5, 1,  0,  1, 12000),
(12, 6, 9,  1,  6,  2000),
(13, 6, 5,  1,  4,  3500),
(14, 6, 9,  0,  5,  2500),
(15, 7, 7,  0,  2, 70000),
(16, 7, 4,  0,  6,  4000),
(17, 7, 1,  0,  3, 12000),
(18, 8, 6,  0,  6,  2500),
(19, 8, 2,  0,  4,  3000),
(20, 8, 8,  0,  2, 18000),
(21, 9, 10, 0,  3, 17000),
(22, 9, 9,  1,  4,  2000),
(23, 9, 1,  0,  2, 12000);

INSERT INTO transaction_item_batches (item_id, batch_id, qty, unit_cost) VALUES
(1,  1,  2,  8000),
(2,  7,  3,  1500),
(3,  10, 1, 62000),
(4,  11, 1, 16000),
(5,  4,  5,  2000),
(6,  8,  2,  3500),
(7,  9,  4,  1800),
(8,  12,10,  2000),
(9,  14, 1, 15000),
(10, 6,  3,  6000),
(11, 1,  1,  8000),
(12, 12, 6,  2000),
(13, 8,  4,  3500),
(14, 13, 5,  2200),
(15, 10, 2, 62000),
(16, 7,  6,  1500),
(17, 1,  3,  8000),
(18, 9,  6,  1800),
(19, 4,  4,  2000),
(20, 11, 2, 16000),
(21, 14, 3, 15000),
(22, 12, 4,  2000),
(23, 1,  2,  8000);

INSERT INTO payments (transaction_id, method, total_amount, amount_received, change_amount, paid_at)
SELECT t.id, p.method, t.total_amount, p.received, p.received - t.total_amount, t.completed_at
FROM transactions t
JOIN (
  SELECT 1 AS tid, 'tunai' AS method,  50000 AS received UNION ALL
  SELECT 2, 'qris',   88000 UNION ALL
  SELECT 3, 'tunai',  50000 UNION ALL
  SELECT 4, 'qris',   42000 UNION ALL
  SELECT 5, 'tunai',  50000 UNION ALL
  SELECT 6, 'tunai',  40000 UNION ALL
  SELECT 7, 'qris',  200000 UNION ALL
  SELECT 8, 'tunai', 100000 UNION ALL
  SELECT 9, 'qris',   83000
) p ON p.tid = t.id;

INSERT INTO receipts (transaction_id, file_path, generated_at)
SELECT id, CONCAT('/storage/struk/', receipt_no, '.pdf'), completed_at
FROM transactions
WHERE transaction_type = 'penjualan' AND status = 'selesai';

INSERT INTO shift_closures
(cashier_id, shift_date, cash_sales, qris_sales, transaction_count, total_sales, cash_deposited, closed_at, status, confirmed_by, confirmed_at) VALUES
(2, DATE_SUB(@d,INTERVAL 6 DAY),  36000,      0, 1,  36000,  36000, TIMESTAMP(DATE_SUB(@d,INTERVAL 6 DAY),'20:00:00'), 'dikonfirmasi', 1, TIMESTAMP(DATE_SUB(@d,INTERVAL 6 DAY),'20:15:00')),
(3, DATE_SUB(@d,INTERVAL 5 DAY),      0,  88000, 1,  88000,      0, TIMESTAMP(DATE_SUB(@d,INTERVAL 5 DAY),'20:00:00'), 'dikonfirmasi', 1, TIMESTAMP(DATE_SUB(@d,INTERVAL 5 DAY),'20:15:00')),
(2, DATE_SUB(@d,INTERVAL 4 DAY),  35000,      0, 1,  35000,  35000, TIMESTAMP(DATE_SUB(@d,INTERVAL 4 DAY),'20:00:00'), 'dikonfirmasi', 1, TIMESTAMP(DATE_SUB(@d,INTERVAL 4 DAY),'20:15:00')),
(3, DATE_SUB(@d,INTERVAL 3 DAY),      0,  42000, 1,  42000,      0, TIMESTAMP(DATE_SUB(@d,INTERVAL 3 DAY),'20:00:00'), 'dikonfirmasi', 1, TIMESTAMP(DATE_SUB(@d,INTERVAL 3 DAY),'20:15:00')),
(2, DATE_SUB(@d,INTERVAL 2 DAY),  36000,      0, 1,  36000,  36000, TIMESTAMP(DATE_SUB(@d,INTERVAL 2 DAY),'20:00:00'), 'dikonfirmasi', 1, TIMESTAMP(DATE_SUB(@d,INTERVAL 2 DAY),'20:15:00')),
(3, DATE_SUB(@d,INTERVAL 1 DAY),  38500,      0, 1,  38500,  38500, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'20:00:00'), 'dikonfirmasi', 1, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'20:15:00')),
(2, DATE_SUB(@d,INTERVAL 1 DAY),      0, 200000, 1, 200000,      0, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'20:05:00'), 'dikonfirmasi', 1, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'20:20:00')),
(3, @d,                               0,  83000, 1,  83000,      0, TIMESTAMP(@d,'10:30:00'), 'menunggu', NULL, NULL);

INSERT INTO report_exports (report_type, period, date_from, date_to, file_path, generated_by, generated_at) VALUES
('transaksi',      '7_hari',  DATE_SUB(@d,INTERVAL 6 DAY),  @d,   '/storage/laporan/transaksi_7_hari.pdf',     4, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'21:00:00')),
('stok_expired',   '30_hari', DATE_SUB(@d,INTERVAL 29 DAY), @d,   '/storage/laporan/stok_expired_30_hari.pdf', 4, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'21:05:00')),
('pembelian_stok', 'all',     NULL,                         NULL, '/storage/laporan/pembelian_stok_all.pdf',   4, TIMESTAMP(DATE_SUB(@d,INTERVAL 1 DAY),'21:10:00'));
