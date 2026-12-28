<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
get_pharmacy_settings($conn);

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
        $price = round((float)($_POST['sp'] ?? 0), 2);
        $mrpRaw = trim($_POST['mrp'] ?? '');
        $mrp = $mrpRaw !== '' ? round((float)$mrpRaw, 2) : $price;
        $hsnCode = mb_substr(trim($_POST['hsn_code'] ?? ''), 0, 20);
        $gstRaw = (float)($_POST['gst_percent'] ?? 12);
        $gstValid = in_array(round($gstRaw, 2), allowed_gst_rates(), true);
        $gstPercent = normalize_gst_rate($gstRaw);
        $loc = trim($_POST['loc'] ?? '');
        $barcode = trim($_POST['barcode'] ?? '');
        $minStock = max(0, (int)($_POST['min_stock'] ?? 50));
        $reorderQty = max(1, (int)($_POST['reorder_qty'] ?? 100));
        $composition = trim($_POST['composition'] ?? '');
        $contraindications = trim($_POST['contraindications'] ?? '');
        $dosageForm = mb_substr(trim($_POST['dosage_form'] ?? ''), 0, 60);
        $packSize = mb_substr(trim($_POST['pack_size'] ?? ''), 0, 60);
        $manufacturer = mb_substr(trim($_POST['manufacturer'] ?? ''), 0, 120);
        $uses = trim($_POST['uses'] ?? '');
        $sideEffects = trim($_POST['side_effects'] ?? '');
        $storageConditions = mb_substr(trim($_POST['storage_conditions'] ?? 'Store below 25°C in a dry place'), 0, 200);
        $storageCategory = normalize_storage_category($_POST['storage_category'] ?? 'Room Temp');
        $pregNotes = trim($_POST['pregnancy_lactation_notes'] ?? '');
        $drugSchedule = normalize_drug_schedule($_POST['drug_schedule'] ?? 'OTC');
        $reqRx = (is_rx_required_schedule($drugSchedule) || isset($_POST['requires_rx'])) ? 1 : 0;

        $barcodeParam = $barcode !== '' ? $barcode : null;
        $contraParam = $contraindications !== '' ? $contraindications : null;
        $usesParam = $uses !== '' ? $uses : null;
        $sideEffectsParam = $sideEffects !== '' ? $sideEffects : null;
        $pregParam = $pregNotes !== '' ? $pregNotes : null;

        if ($name === '' || $qty < 0 || $cat === '' || $price < 0 || $mrp < 0 || $loc === '') {
            $error = 'All required fields must be valid and numeric values cannot be negative.';
        } elseif (!$gstValid) {
            $error = 'GST rate must be one of 0%, 5%, 12%, 18%, or 28%.';
        } elseif ($mrp < $price) {
            $error = 'MRP cannot be lower than the unit selling price.';
        } else {
            // Capture previous snapshot for audit trail & price/stock change detection
            $oldMed = null;
            $stmtOld = $conn->prepare('SELECT med_id, med_name, med_qty, category, med_price, mrp, hsn_code, gst_percent, drug_schedule, requires_rx, location_rack, min_stock, reorder_qty FROM meds WHERE med_id = ? LIMIT 1');
            if ($stmtOld) {
                $stmtOld->bind_param('i', $id);
                $stmtOld->execute();
                $oldMed = $stmtOld->get_result()->fetch_assoc();
                $stmtOld->close();
            }

            $stmt = $conn->prepare(
                'UPDATE meds
                 SET med_name = ?, med_qty = ?, category = ?, med_price = ?, mrp = ?, hsn_code = ?, gst_percent = ?, location_rack = ?,
                     barcode = ?, min_stock = ?, reorder_qty = ?, composition = ?, contraindications = ?,
                     dosage_form = ?, pack_size = ?, manufacturer = ?, uses = ?, side_effects = ?,
                     storage_conditions = ?, storage_category = ?, pregnancy_lactation_notes = ?,
                     drug_schedule = ?, requires_rx = ?
                 WHERE med_id = ?'
            );
            $stmt->bind_param(
                'sisddsdssiisssssssssssii',
                $name,
                $qty,
                $cat,
                $price,
                $mrp,
                $hsnCode,
                $gstPercent,
                $loc,
                $barcodeParam,
                $minStock,
                $reorderQty,
                $composition,
                $contraParam,
                $dosageForm,
                $packSize,
                $manufacturer,
                $usesParam,
                $sideEffectsParam,
                $storageConditions,
                $storageCategory,
                $pregParam,
                $drugSchedule,
                $reqRx,
                $id
            );
            if ($stmt->execute()) {
                $stmt->close();
                sync_med_salts($conn, $id, $composition);
                $newMedSnap = [
                    'med_id' => $id,
                    'med_name' => $name,
                    'med_qty' => $qty,
                    'category' => $cat,
                    'med_price' => $price,
                    'mrp' => $mrp,
                    'hsn_code' => $hsnCode,
                    'gst_percent' => $gstPercent,
                    'drug_schedule' => $drugSchedule,
                    'requires_rx' => $reqRx,
                    'location_rack' => $loc,
                    'min_stock' => $minStock,
                    'reorder_qty' => $reorderQty,
                ];
                audit_log('medicine_update', 'medicine', (string)$id, $oldMed, $newMedSnap, $conn);
                if ($oldMed) {
                    if (abs((float)$oldMed['med_price'] - $price) >= 0.005 || abs((float)$oldMed['mrp'] - $mrp) >= 0.005) {
                        audit_log(
                            'price_change',
                            'medicine',
                            (string)$id,
                            ['med_name' => $oldMed['med_name'], 'med_price' => (float)$oldMed['med_price'], 'mrp' => (float)$oldMed['mrp']],
                            ['med_name' => $name, 'med_price' => $price, 'mrp' => $mrp],
                            $conn
                        );
                    }
                    if ((int)$oldMed['med_qty'] !== $qty) {
                        audit_log(
                            'stock_adjust',
                            'medicine',
                            (string)$id,
                            ['med_name' => $oldMed['med_name'], 'med_qty' => (int)$oldMed['med_qty']],
                            ['med_name' => $name, 'med_qty' => $qty, 'delta' => $qty - (int)$oldMed['med_qty'], 'source' => 'inventory_edit'],
                            $conn
                        );
                    }
                }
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
    'SELECT med_id, med_name, med_qty, category, med_price, mrp, hsn_code, gst_percent, location_rack, barcode, min_stock, reorder_qty, composition, contraindications, dosage_form, pack_size, manufacturer, uses, side_effects, storage_conditions, storage_category, pregnancy_lactation_notes, drug_schedule, requires_rx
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
        <label for="sp">Selling Price / Tax-Incl. (<?= e(get_currency_symbol()) ?>) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="sp" name="sp" step="0.01" min="0" value="<?= e($_POST['sp'] ?? $med['med_price']) ?>" required>
      </div>

      <div class="form-field">
        <label for="mrp">MRP (<?= e(get_currency_symbol()) ?>)</label>
        <input type="number" id="mrp" name="mrp" step="0.01" min="0" value="<?= e($_POST['mrp'] ?? ((float)$med['mrp'] > 0 ? $med['mrp'] : $med['med_price'])) ?>">
        <span class="field-hint">Maximum Retail Price (tax-inclusive).</span>
      </div>

      <div class="form-field">
        <label for="hsn_code">HSN Code</label>
        <input type="text" id="hsn_code" name="hsn_code" maxlength="20" value="<?= e($_POST['hsn_code'] ?? ($med['hsn_code'] ?? '')) ?>" placeholder="e.g., 30049099">
      </div>

      <div class="form-field">
        <label for="gst_percent">GST Rate (%) <span class="req" aria-hidden="true">*</span></label>
        <?php $currentGst = (float)($_POST['gst_percent'] ?? ($med['gst_percent'] ?? 12)); ?>
        <select id="gst_percent" name="gst_percent" required>
          <?php foreach (allowed_gst_rates() as $rate):
            $rateInt = (string)(int)$rate;
          ?>
            <option value="<?= e($rateInt) ?>"<?= abs($currentGst - $rate) < 0.001 ? ' selected' : '' ?>>
              <?= e($rateInt) ?>% (CGST <?= e(rtrim(rtrim(number_format($rate / 2, 2), '0'), '.')) ?>% + SGST <?= e(rtrim(rtrim(number_format($rate / 2, 2), '0'), '.')) ?>%)
            </option>
          <?php endforeach; ?>
        </select>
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
        <label for="composition">Active Salt Composition</label>
        <input type="text" id="composition" name="composition" value="<?= e($_POST['composition'] ?? $med['composition']) ?>">
        <span class="field-hint">Auto-normalized into <code>salts</code> / <code>med_salts</code> for generic substitute matching.</span>
      </div>

      <div class="form-field">
        <label for="storage_category">Storage Category</label>
        <?php $curStorageCat = normalize_storage_category($_POST['storage_category'] ?? ($med['storage_category'] ?? 'Room Temp')); ?>
        <select id="storage_category" name="storage_category">
          <?php foreach (allowed_storage_categories() as $sc): ?>
            <option value="<?= e($sc) ?>"<?= $curStorageCat === $sc ? ' selected' : '' ?>><?= e($sc) ?><?= $sc === 'Cold Chain' ? ' (2°C–8°C Refrigerated)' : ' (Standard Ambient)' ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="storage_conditions">Storage Conditions</label>
        <input type="text" id="storage_conditions" name="storage_conditions" maxlength="200" value="<?= e($_POST['storage_conditions'] ?? ($med['storage_conditions'] ?? 'Store below 25°C in a dry place')) ?>">
      </div>

      <div class="form-field">
        <label for="dosage_form">Dosage Form</label>
        <input type="text" id="dosage_form" name="dosage_form" maxlength="60" value="<?= e($_POST['dosage_form'] ?? ($med['dosage_form'] ?? '')) ?>">
      </div>

      <div class="form-field">
        <label for="pack_size">Pack Size</label>
        <input type="text" id="pack_size" name="pack_size" maxlength="60" value="<?= e($_POST['pack_size'] ?? ($med['pack_size'] ?? '')) ?>">
      </div>

      <div class="form-field">
        <label for="manufacturer">Manufacturer</label>
        <input type="text" id="manufacturer" name="manufacturer" maxlength="120" value="<?= e($_POST['manufacturer'] ?? ($med['manufacturer'] ?? '')) ?>">
      </div>

      <div class="form-field">
        <label for="drug_schedule">Drug Schedule <span class="req" aria-hidden="true">*</span></label>
        <?php $currentSched = normalize_drug_schedule($_POST['drug_schedule'] ?? ($med['drug_schedule'] ?? 'OTC')); ?>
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
            <option value="<?= e($sKey) ?>"<?= $currentSched === $sKey ? ' selected' : '' ?>><?= e($sLabel) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="field-hint">H, H1, X, and NDPS automatically enforce Valid Prescription (Rx).</span>
      </div>

      <div class="form-field span-full">
        <label for="uses">Therapeutic Uses / Indications</label>
        <textarea id="uses" name="uses" rows="2"><?= e($_POST['uses'] ?? ($med['uses'] ?? '')) ?></textarea>
      </div>

      <div class="form-field span-full">
        <label for="side_effects">Side Effects</label>
        <textarea id="side_effects" name="side_effects" rows="2"><?= e($_POST['side_effects'] ?? ($med['side_effects'] ?? '')) ?></textarea>
      </div>

      <div class="form-field span-full">
        <label for="pregnancy_lactation_notes">Pregnancy &amp; Lactation Notes</label>
        <textarea id="pregnancy_lactation_notes" name="pregnancy_lactation_notes" rows="2"><?= e($_POST['pregnancy_lactation_notes'] ?? ($med['pregnancy_lactation_notes'] ?? '')) ?></textarea>
      </div>

      <div class="form-field span-full">
        <label for="contraindications">Contraindications &amp; Clinical Warnings</label>
        <textarea id="contraindications" name="contraindications" rows="2"><?= e($_POST['contraindications'] ?? ($med['contraindications'] ?? '')) ?></textarea>
      </div>

      <div class="form-field span-full">
        <?php $rxChecked = $_SERVER['REQUEST_METHOD'] === 'POST' ? (isset($_POST['requires_rx']) || is_rx_required_schedule($currentSched)) : ((int)$med['requires_rx'] === 1 || is_rx_required_schedule($currentSched)); ?>
        <label class="checkbox-inline" for="requires_rx">
          <input type="checkbox" id="requires_rx" name="requires_rx" value="1"<?= $rxChecked ? ' checked' : '' ?>>
          <span>Requires Valid Prescription (Rx) &mdash; auto-enabled for H / H1 / X / NDPS</span>
        </label>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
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
