<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

$suppliers = [];
$sRes = $conn->query('SELECT sup_id, sup_name FROM suppliers ORDER BY sup_name ASC');
if ($sRes) {
    while ($r = $sRes->fetch_assoc()) {
        $suppliers[] = $r;
    }
}

$meds = [];
$mRes = $conn->query('SELECT med_id, med_name, med_qty FROM meds ORDER BY med_name ASC');
if ($mRes) {
    while ($r = $mRes->fetch_assoc()) {
        $meds[] = $r;
    }
}

$error = '';
$preselectMid = (int)($_GET['mid'] ?? 0);
$form = [
    'pid' => (string)next_id($conn, 'purchase', 'p_id', 301),
    'sid' => '',
    'mid' => $preselectMid > 0 ? (string)$preselectMid : '',
    'batch_no' => '',
    'pqty' => '',
    'pcost' => '',
    'pdate' => date('Y-m-d'),
    'mdate' => '',
    'edate' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        foreach ($form as $k => $_) {
            $form[$k] = trim($_POST[$k] ?? '');
        }
        $pid = (int)$form['pid'];
        $sid = (int)$form['sid'];
        $mid = (int)$form['mid'];
        $qty = (int)$form['pqty'];
        $cost = (float)$form['pcost'];
        $batchNo = $form['batch_no'] !== '' ? $form['batch_no'] : ('BCH-' . $mid . '-' . $pid);

        if ($pid <= 0 || $sid <= 0 || $mid <= 0 || $qty <= 0 || $cost < 0 || $form['pdate'] === '' || $form['mdate'] === '' || $form['edate'] === '') {
            $error = 'Please fill in all purchase details with valid values.';
        } elseif ($form['edate'] <= $form['mdate']) {
            $error = 'Expiry date must be later than manufacturing date.';
        } else {
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare('INSERT INTO purchase (p_id, sup_id, med_id, p_qty, p_cost, pur_date, mfg_date, exp_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->bind_param('iiiidsss', $pid, $sid, $mid, $qty, $cost, $form['pdate'], $form['mdate'], $form['edate']);
                $stmt->execute();
                $stmt->close();

                $unitCost = $qty > 0 ? round($cost / $qty, 2) : 0.00;
                $stmtBatch = $conn->prepare(
                    'INSERT INTO med_batches (med_id, sup_id, batch_no, mfg_date, exp_date, batch_qty, unit_cost)
                     VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE batch_qty = batch_qty + VALUES(batch_qty), exp_date = VALUES(exp_date), mfg_date = VALUES(mfg_date)'
                );
                $stmtBatch->bind_param('iisssid', $mid, $sid, $batchNo, $form['mdate'], $form['edate'], $qty, $unitCost);
                $stmtBatch->execute();
                $stmtBatch->close();

                $conn->commit();
                audit_log('stock_adjust', 'purchase', (string)$pid, null, [
                    'p_id' => $pid,
                    'sup_id' => $sid,
                    'med_id' => $mid,
                    'batch_no' => $batchNo,
                    'delta' => $qty,
                    'p_cost' => $cost,
                    'source' => 'purchase_add',
                ], $conn);
                $conn->close();
                redirect_with_flash('purchase-view.php', 'success', 'Purchase #' . $pid . ' (Batch ' . $batchNo . ') recorded and inventory stock updated.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Unable to record purchase. Check that this Purchase/Supplier/Medicine combination does not already exist.';
            }
        }
    }
}

$headerBtn = '<a href="purchase-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Purchases</span></a>';
render_page_start('Add New Purchase', 'admin', (string)$_SESSION['user'], 'Log incoming stock from a supplier (automatically increments medicine quantity)', $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="purchase-add.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="pid">Purchase ID <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="pid" name="pid" min="1" value="<?= e($form['pid']) ?>" required>
      </div>

      <div class="form-field">
        <label for="sid">Supplier <span class="req" aria-hidden="true">*</span></label>
        <select id="sid" name="sid" required>
          <option value="">Select supplier...</option>
          <?php foreach ($suppliers as $sup): ?>
            <option value="<?= (int)$sup['sup_id'] ?>"<?= (string)$sup['sup_id'] === $form['sid'] ? ' selected' : '' ?>>
              <?= e($sup['sup_name']) ?> (#<?= (int)$sup['sup_id'] ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="mid">Medicine <span class="req" aria-hidden="true">*</span></label>
        <select id="mid" name="mid" required>
          <option value="">Select medicine...</option>
          <?php foreach ($meds as $med): ?>
            <option value="<?= (int)$med['med_id'] ?>"<?= (string)$med['med_id'] === $form['mid'] ? ' selected' : '' ?>>
              <?= e($med['med_name']) ?> (#<?= (int)$med['med_id'] ?> &bull; <?= (int)$med['med_qty'] ?> in stock)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="batch_no">Batch Number</label>
        <input type="text" id="batch_no" name="batch_no" value="<?= e($form['batch_no']) ?>" placeholder="Auto-generated if blank">
      </div>

      <div class="form-field">
        <label for="pqty">Purchase Quantity <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="pqty" name="pqty" min="1" value="<?= e($form['pqty']) ?>" placeholder="e.g., 100" required>
      </div>

      <div class="form-field">
        <label for="pcost">Total Purchase Cost (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="pcost" name="pcost" step="0.01" min="0" value="<?= e($form['pcost']) ?>" placeholder="0.00" required>
      </div>

      <div class="form-field">
        <label for="pdate">Date of Purchase <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="pdate" name="pdate" value="<?= e($form['pdate']) ?>" required>
      </div>

      <div class="form-field">
        <label for="mdate">Manufacturing Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="mdate" name="mdate" value="<?= e($form['mdate']) ?>" required>
      </div>

      <div class="form-field">
        <label for="edate">Expiry Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="edate" name="edate" value="<?= e($form['edate']) ?>" required>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Record Purchase</button>
      <a href="purchase-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
