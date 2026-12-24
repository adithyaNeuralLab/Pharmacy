<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$defaultLowStock = (string)max(1, (int)($settings['low_stock_threshold'] ?? 50));

$error = '';
$form = [
    'medid' => (string)next_id($conn, 'meds', 'med_id', 101),
    'medname' => '',
    'qty' => '',
    'cat' => 'Tablet',
    'sp' => '',
    'mrp' => '',
    'hsn_code' => '',
    'gst_percent' => '12',
    'loc' => '',
    'barcode' => '',
    'min_stock' => $defaultLowStock,
    'reorder_qty' => '100',
    'composition' => '',
    'contraindications' => '',
    'drug_schedule' => 'OTC',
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
        $form['mrp'] = trim($_POST['mrp'] ?? '');
        $form['hsn_code'] = trim($_POST['hsn_code'] ?? '');
        $form['gst_percent'] = trim($_POST['gst_percent'] ?? '12');
        $form['loc'] = trim($_POST['loc'] ?? '');
        $form['barcode'] = trim($_POST['barcode'] ?? '');
        $form['min_stock'] = trim($_POST['min_stock'] ?? $defaultLowStock);
        $form['reorder_qty'] = trim($_POST['reorder_qty'] ?? '100');
        $form['composition'] = trim($_POST['composition'] ?? '');
        $form['contraindications'] = trim($_POST['contraindications'] ?? '');
        $form['drug_schedule'] = normalize_drug_schedule($_POST['drug_schedule'] ?? 'OTC');
        $autoRx = is_rx_required_schedule($form['drug_schedule']);
        $form['requires_rx'] = ($autoRx || isset($_POST['requires_rx'])) ? '1' : '0';

        $id = (int)$form['medid'];
        $qty = (int)$form['qty'];
        $price = round((float)$form['sp'], 2);
        $mrp = $form['mrp'] !== '' ? round((float)$form['mrp'], 2) : $price;
        $hsnCode = mb_substr($form['hsn_code'], 0, 20);
        $gstRaw = (float)$form['gst_percent'];
        $gstValid = in_array(round($gstRaw, 2), allowed_gst_rates(), true);
        $gstPercent = normalize_gst_rate($gstRaw);
        $minStock = max(0, (int)$form['min_stock']);
        $reorderQty = max(1, (int)$form['reorder_qty']);
        $barcodeParam = $form['barcode'] !== '' ? $form['barcode'] : null;
        $contraParam = $form['contraindications'] !== '' ? $form['contraindications'] : null;
        $drugSchedule = $form['drug_schedule'];
        $reqRx = (int)$form['requires_rx'];

        if ($id <= 0 || $form['medname'] === '' || $qty < 0 || $price < 0 || $mrp < 0 || $form['loc'] === '') {
            $error = 'Please fill in all required medicine fields with valid values.';
        } elseif (!$gstValid) {
            $error = 'GST rate must be one of 0%, 5%, 12%, 18%, or 28%.';
        } elseif ($mrp < $price) {
            $error = 'MRP cannot be lower than the unit selling price.';
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO meds (med_id, med_name, med_qty, category, med_price, mrp, hsn_code, gst_percent, location_rack, barcode, min_stock, reorder_qty, composition, contraindications, drug_schedule, requires_rx)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'isisddsdssiisssi',
                $id,
                $form['medname'],
                $qty,
                $form['cat'],
                $price,
                $mrp,
                $hsnCode,
                $gstPercent,
                $form['loc'],
                $barcodeParam,
                $minStock,
                $reorderQty,
                $form['composition'],
                $contraParam,
                $drugSchedule,
                $reqRx
            );
            if ($stmt->execute()) {
                $stmt->close();
                audit_log('medicine_create', 'medicine', (string)$id, null, [
                    'med_id' => $id,
                    'med_name' => $form['medname'],
                    'med_qty' => $qty,
                    'category' => $form['cat'],
                    'med_price' => $price,
                    'mrp' => $mrp,
                    'hsn_code' => $hsnCode,
                    'gst_percent' => $gstPercent,
                    'drug_schedule' => $drugSchedule,
                    'requires_rx' => $reqRx,
                    'location_rack' => $form['loc'],
                ], $conn);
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
render_page_start('Add New Medicine', 'admin', (string)$_SESSION['user'], 'Register a new medicine SKU, HSN/GST slab, MRP, barcode, and clinical notes', $headerBtn);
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
        <label for="sp">Selling Price / Tax-Incl. (<?= e(get_currency_symbol()) ?>) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="sp" name="sp" step="0.01" min="0" value="<?= e($form['sp']) ?>" placeholder="0.00" required>
      </div>

      <div class="form-field">
        <label for="mrp">MRP (<?= e(get_currency_symbol()) ?>)</label>
        <input type="number" id="mrp" name="mrp" step="0.01" min="0" value="<?= e($form['mrp']) ?>" placeholder="Defaults to Selling Price">
        <span class="field-hint">Maximum Retail Price (tax-inclusive).</span>
      </div>

      <div class="form-field">
        <label for="hsn_code">HSN Code</label>
        <input type="text" id="hsn_code" name="hsn_code" maxlength="20" value="<?= e($form['hsn_code']) ?>" placeholder="e.g., 30049099">
      </div>

      <div class="form-field">
        <label for="gst_percent">GST Rate (%) <span class="req" aria-hidden="true">*</span></label>
        <select id="gst_percent" name="gst_percent" required>
          <?php foreach (allowed_gst_rates() as $rate):
            $rateInt = (string)(int)$rate;
          ?>
            <option value="<?= e($rateInt) ?>"<?= abs((float)$form['gst_percent'] - $rate) < 0.001 ? ' selected' : '' ?>>
              <?= e($rateInt) ?>% (CGST <?= e(rtrim(rtrim(number_format($rate / 2, 2), '0'), '.')) ?>% + SGST <?= e(rtrim(rtrim(number_format($rate / 2, 2), '0'), '.')) ?>%)
            </option>
          <?php endforeach; ?>
        </select>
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

      <div class="form-field">
        <label for="drug_schedule">Drug Schedule <span class="req" aria-hidden="true">*</span></label>
        <select id="drug_schedule" name="drug_schedule" required>
          <?php
          $scheduleLabels = [
              'OTC' => 'OTC — Over The Counter',
              'G' => 'Schedule G — Medical Supervision',
              'H' => 'Schedule H — Prescription Required (Rx)',
              'H1' => 'Schedule H1 — Controlled Register + Rx',
              'X' => 'Schedule X — Habit-Forming / Strict Register + Rx',
              'NDPS' => 'NDPS — Narcotic / Psychotropic Register + Rx',
          ];
          foreach ($scheduleLabels as $sKey => $sLabel):
          ?>
            <option value="<?= e($sKey) ?>"<?= $form['drug_schedule'] === $sKey ? ' selected' : '' ?>><?= e($sLabel) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="field-hint">H, H1, X, and NDPS automatically enforce Valid Prescription (Rx).</span>
      </div>

      <div class="form-field span-full">
        <label for="contraindications">Contraindications &amp; Clinical Warnings</label>
        <textarea id="contraindications" name="contraindications" rows="2" placeholder="e.g., Severe hepatic impairment, hypersensitivity..."><?= e($form['contraindications']) ?></textarea>
      </div>

      <div class="form-field span-full">
        <label class="checkbox-inline" for="requires_rx">
          <input type="checkbox" id="requires_rx" name="requires_rx" value="1"<?= $form['requires_rx'] === '1' ? ' checked' : '' ?>>
          <span>Requires Valid Prescription (Rx) &mdash; auto-enabled for H / H1 / X / NDPS</span>
        </label>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Add Medicine</button>
      <a href="inventory-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<script>
  (function () {
    const sched = document.getElementById('drug_schedule');
    const rx = document.getElementById('requires_rx');
    if (!sched || !rx) return;
    const syncRx = () => {
      if (['H', 'H1', 'X', 'NDPS'].includes(sched.value)) {
        rx.checked = true;
      }
    };
    sched.addEventListener('change', syncRx);
    syncRx();
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
