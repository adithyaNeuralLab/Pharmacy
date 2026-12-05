<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$error = '';
$form = [
    'medid' => (string)next_id($conn, 'meds', 'med_id', 101),
    'medname' => '',
    'qty' => '',
    'cat' => 'Tablet',
    'sp' => '',
    'loc' => '',
    'barcode' => '',
    'min_stock' => '50',
    'reorder_qty' => '100',
    'composition' => '',
    'contraindications' => '',
    'requires_rx' => '0',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please refresh and try again.';
    } else {
        $form['medid'] = trim($_POST['medid'] ?? '');
        $form['medname'] = trim($_POST['medname'] ?? '');
        $form['qty'] = trim($_POST['qty'] ?? '');
        $form['cat'] = trim($_POST['cat'] ?? 'Tablet');
        $form['sp'] = trim($_POST['sp'] ?? '');
        $form['loc'] = trim($_POST['loc'] ?? '');
        $form['barcode'] = trim($_POST['barcode'] ?? '');
        $form['min_stock'] = trim($_POST['min_stock'] ?? '50');
        $form['reorder_qty'] = trim($_POST['reorder_qty'] ?? '100');
        $form['composition'] = trim($_POST['composition'] ?? '');
        $form['contraindications'] = trim($_POST['contraindications'] ?? '');
        $form['requires_rx'] = isset($_POST['requires_rx']) ? '1' : '0';

        $id = (int)$form['medid'];
        $qty = (int)$form['qty'];
        $price = (float)$form['sp'];
        $minStock = max(0, (int)$form['min_stock']);
        $reorderQty = max(1, (int)$form['reorder_qty']);
        $barcodeParam = $form['barcode'] !== '' ? $form['barcode'] : null;
        $contraParam = $form['contraindications'] !== '' ? $form['contraindications'] : null;
        $reqRx = (int)$form['requires_rx'];

        if ($id <= 0 || $form['medname'] === '' || $qty < 0 || $price < 0 || $form['loc'] === '') {
            $error = 'Please fill in all required medicine fields with valid values.';
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO meds (med_id, med_name, med_qty, category, med_price, location_rack, barcode, min_stock, reorder_qty, composition, contraindications, requires_rx)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'isisdssiissi',
                $id,
                $form['medname'],
                $qty,
                $form['cat'],
                $price,
                $form['loc'],
                $barcodeParam,
                $minStock,
                $reorderQty,
                $form['composition'],
                $contraParam,
                $reqRx
            );
            if ($stmt->execute()) {
                $stmt->close();
                $conn->close();
                redirect_with_flash('inventory-view.php', 'success', 'Medicine "' . $form['medname'] . '" added to inventory.');
            } else {
                $error = 'Unable to add medicine. Ensure Medicine ID #' . $id . ' and Barcode are unique.';
                $stmt->close();
            }
        }
    }
}

$headerBtn = '<a href="inventory-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Inventory</span></a>';
render_page_start('Add New Medicine', 'admin', (string)$_SESSION['user'], 'Register a new medicine SKU, barcode, reorder thresholds, and clinical notes', $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="inventory-add.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="medid">Medicine ID <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="medid" name="medid" min="1" value="<?= e($form['medid']) ?>" required>
        <span class="field-hint">Auto-suggested next available ID.</span>
      </div>

      <div class="form-field">
        <label for="medname">Medicine Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="medname" name="medname" value="<?= e($form['medname']) ?>" placeholder="e.g., Paracetamol 500mg" required autofocus>
      </div>

      <div class="form-field">
        <label for="barcode">Barcode (EAN / UPC)</label>
        <div class="scan-bar">
          <div class="search-box">
            <span class="search-icon"><?= icon('scan', 16) ?></span>
            <input type="text" id="barcode" name="barcode" value="<?= e($form['barcode']) ?>" placeholder="Scan or generate barcode" data-barcode-input autocomplete="off">
          </div>
          <button type="button" class="btn btn-secondary btn-sm" data-barcode-scan-btn="barcode" title="Scan with camera"><?= icon('camera', 15) ?><span>Scan</span></button>
          <button type="button" class="btn btn-ghost btn-sm" data-generate-barcode="barcode">Generate</button>
        </div>
      </div>

      <div class="form-field">
        <label for="cat">Category <span class="req" aria-hidden="true">*</span></label>
        <select id="cat" name="cat" required>
          <?php foreach (['Tablet', 'Capsule', 'Syrup', 'Injection', 'Ointment', 'Drops', 'Other'] as $catOption): ?>
            <option value="<?= e($catOption) ?>"<?= $form['cat'] === $catOption ? ' selected' : '' ?>><?= e($catOption) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="qty">Initial Quantity <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="qty" name="qty" min="0" value="<?= e($form['qty']) ?>" placeholder="0" required>
      </div>

      <div class="form-field">
        <label for="sp">Unit Price (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="sp" name="sp" step="0.01" min="0" value="<?= e($form['sp']) ?>" placeholder="0.00" required>
      </div>

      <div class="form-field">
        <label for="loc">Rack Location <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="loc" name="loc" value="<?= e($form['loc']) ?>" placeholder="e.g., Rack A-1" required>
      </div>

      <div class="form-field">
        <label for="min_stock">Minimum Stock Alert <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="min_stock" name="min_stock" min="0" value="<?= e($form['min_stock']) ?>" required>
      </div>

      <div class="form-field">
        <label for="reorder_qty">Suggested Reorder Qty <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="reorder_qty" name="reorder_qty" min="1" value="<?= e($form['reorder_qty']) ?>" required>
      </div>

      <div class="form-field">
        <label for="composition">Active Composition</label>
        <input type="text" id="composition" name="composition" value="<?= e($form['composition']) ?>" placeholder="e.g., Acetaminophen 500mg">
      </div>

      <div class="form-field span-full">
        <label for="contraindications">Contraindications &amp; Clinical Warnings</label>
        <textarea id="contraindications" name="contraindications" rows="2" placeholder="e.g., Severe hepatic impairment, hypersensitivity..."><?= e($form['contraindications']) ?></textarea>
      </div>

      <div class="form-field span-full">
        <label class="checkbox-inline" for="requires_rx">
          <input type="checkbox" id="requires_rx" name="requires_rx" value="1"<?= $form['requires_rx'] === '1' ? ' checked' : '' ?>>
          <span>Requires Valid Prescription (Rx)</span>
        </label>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Add Medicine</button>
      <a href="inventory-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
