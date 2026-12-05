<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$error = '';
$id = (int)($_GET['id'] ?? $_POST['medid'] ?? 0);

if ($id <= 0) {
    redirect_with_flash('inventory-view.php', 'error', 'Invalid medicine ID specified.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $name = trim($_POST['medname'] ?? '');
        $qty = (int)($_POST['qty'] ?? 0);
        $cat = trim($_POST['cat'] ?? '');
        $price = (float)($_POST['sp'] ?? 0);
        $loc = trim($_POST['loc'] ?? '');
        $barcode = trim($_POST['barcode'] ?? '');
        $minStock = max(0, (int)($_POST['min_stock'] ?? 50));
        $reorderQty = max(1, (int)($_POST['reorder_qty'] ?? 100));
        $composition = trim($_POST['composition'] ?? '');
        $contraindications = trim($_POST['contraindications'] ?? '');
        $reqRx = isset($_POST['requires_rx']) ? 1 : 0;

        $barcodeParam = $barcode !== '' ? $barcode : null;
        $contraParam = $contraindications !== '' ? $contraindications : null;

        if ($name === '' || $qty < 0 || $cat === '' || $price < 0 || $loc === '') {
            $error = 'All required fields must be valid and numeric values cannot be negative.';
        } else {
            $stmt = $conn->prepare(
                'UPDATE meds
                 SET med_name = ?, med_qty = ?, category = ?, med_price = ?, location_rack = ?,
                     barcode = ?, min_stock = ?, reorder_qty = ?, composition = ?, contraindications = ?, requires_rx = ?
                 WHERE med_id = ?'
            );
            $stmt->bind_param(
                'sisdssiissii',
                $name,
                $qty,
                $cat,
                $price,
                $loc,
                $barcodeParam,
                $minStock,
                $reorderQty,
                $composition,
                $contraParam,
                $reqRx,
                $id
            );
            if ($stmt->execute()) {
                $stmt->close();
                $conn->close();
                redirect_with_flash('inventory-view.php', 'success', 'Medicine "' . $name . '" updated successfully.');
            } else {
                $error = 'Unable to update medicine details. Ensure barcode is unique.';
                $stmt->close();
            }
        }
    }
}

$stmt = $conn->prepare(
    'SELECT med_id, med_name, med_qty, category, med_price, location_rack, barcode, min_stock, reorder_qty, composition, contraindications, requires_rx
     FROM meds WHERE med_id = ? LIMIT 1'
);
$stmt->bind_param('i', $id);
$stmt->execute();
$med = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$med) {
    $conn->close();
    redirect_with_flash('inventory-view.php', 'error', 'Medicine record not found.');
}

$headerBtn = '<a href="inventory-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Inventory</span></a>';
render_page_start('Update Medicine', 'admin', (string)$_SESSION['user'], 'Edit medicine details for #' . (int)$med['med_id'], $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="inventory-update.php?id=<?= (int)$med['med_id'] ?>" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="medid">Medicine ID</label>
        <input type="number" id="medid" name="medid" value="<?= (int)$med['med_id'] ?>" readonly>
      </div>

      <div class="form-field">
        <label for="medname">Medicine Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="medname" name="medname" value="<?= e($_POST['medname'] ?? $med['med_name']) ?>" required>
      </div>

      <div class="form-field">
        <label for="barcode">Barcode (EAN / UPC)</label>
        <div class="scan-bar">
          <div class="search-box">
            <span class="search-icon"><?= icon('scan', 16) ?></span>
            <input type="text" id="barcode" name="barcode" value="<?= e($_POST['barcode'] ?? ($med['barcode'] ?? '')) ?>" placeholder="Scan or generate barcode" data-barcode-input autocomplete="off">
          </div>
          <button type="button" class="btn btn-secondary btn-sm" data-barcode-scan-btn="barcode" title="Scan with camera"><?= icon('camera', 15) ?><span>Scan</span></button>
          <button type="button" class="btn btn-ghost btn-sm" data-generate-barcode="barcode">Generate</button>
        </div>
      </div>

      <div class="form-field">
        <label for="cat">Category <span class="req" aria-hidden="true">*</span></label>
        <?php $currentCat = $_POST['cat'] ?? $med['category']; ?>
        <select id="cat" name="cat" required>
          <?php
          $categories = ['Tablet', 'Capsule', 'Syrup', 'Injection', 'Ointment', 'Drops', 'Other'];
          if (!in_array($currentCat, $categories, true) && $currentCat !== '') {
              $categories[] = $currentCat;
          }
          foreach ($categories as $catOption):
          ?>
            <option value="<?= e($catOption) ?>"<?= $currentCat === $catOption ? ' selected' : '' ?>><?= e($catOption) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="qty">Quantity <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="qty" name="qty" min="0" value="<?= e($_POST['qty'] ?? $med['med_qty']) ?>" required>
      </div>

      <div class="form-field">
        <label for="sp">Unit Price (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="sp" name="sp" step="0.01" min="0" value="<?= e($_POST['sp'] ?? $med['med_price']) ?>" required>
      </div>

      <div class="form-field">
        <label for="loc">Rack Location <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="loc" name="loc" value="<?= e($_POST['loc'] ?? $med['location_rack']) ?>" required>
      </div>

      <div class="form-field">
        <label for="min_stock">Minimum Stock Alert <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="min_stock" name="min_stock" min="0" value="<?= e($_POST['min_stock'] ?? $med['min_stock']) ?>" required>
      </div>

      <div class="form-field">
        <label for="reorder_qty">Suggested Reorder Qty <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="reorder_qty" name="reorder_qty" min="1" value="<?= e($_POST['reorder_qty'] ?? $med['reorder_qty']) ?>" required>
      </div>

      <div class="form-field">
        <label for="composition">Active Composition</label>
        <input type="text" id="composition" name="composition" value="<?= e($_POST['composition'] ?? $med['composition']) ?>">
      </div>

      <div class="form-field span-full">
        <label for="contraindications">Contraindications &amp; Clinical Warnings</label>
        <textarea id="contraindications" name="contraindications" rows="2"><?= e($_POST['contraindications'] ?? ($med['contraindications'] ?? '')) ?></textarea>
      </div>

      <div class="form-field span-full">
        <?php $rxChecked = $_SERVER['REQUEST_METHOD'] === 'POST' ? isset($_POST['requires_rx']) : ((int)$med['requires_rx'] === 1); ?>
        <label class="checkbox-inline" for="requires_rx">
          <input type="checkbox" id="requires_rx" name="requires_rx" value="1"<?= $rxChecked ? ' checked' : '' ?>>
          <span>Requires Valid Prescription (Rx)</span>
        </label>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
      <a href="inventory-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
