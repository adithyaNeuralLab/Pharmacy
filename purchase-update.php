<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

$error = '';
$pid = (int)($_GET['pid'] ?? $_POST['pid'] ?? 0);
$sid = (int)($_GET['sid'] ?? $_POST['sid'] ?? 0);
$mid = (int)($_GET['mid'] ?? $_POST['mid'] ?? 0);

if ($pid <= 0 || $sid <= 0 || $mid <= 0) {
    redirect_with_flash('purchase-view.php', 'error', 'Invalid purchase reference.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $qty = (int)($_POST['pqty'] ?? 0);
        $cost = (float)($_POST['pcost'] ?? 0);
        $pdate = trim($_POST['pdate'] ?? '');
        $mdate = trim($_POST['mdate'] ?? '');
        $edate = trim($_POST['edate'] ?? '');

        if ($qty <= 0 || $cost < 0 || $pdate === '' || $mdate === '' || $edate === '') {
            $error = 'All fields are required with positive quantity and valid cost.';
        } elseif ($edate <= $mdate) {
            $error = 'Expiry date must be later than manufacturing date.';
        } else {
            $oldPur = null;
            $stmtOld = $conn->prepare('SELECT p_qty, p_cost, pur_date, mfg_date, exp_date FROM purchase WHERE p_id = ? AND sup_id = ? AND med_id = ? LIMIT 1');
            if ($stmtOld) {
                $stmtOld->bind_param('iii', $pid, $sid, $mid);
                $stmtOld->execute();
                $oldPur = $stmtOld->get_result()->fetch_assoc();
                $stmtOld->close();
            }
            $stmt = $conn->prepare('UPDATE purchase SET p_cost = ?, p_qty = ?, pur_date = ?, mfg_date = ?, exp_date = ? WHERE p_id = ? AND sup_id = ? AND med_id = ?');
            $stmt->bind_param('disssiii', $cost, $qty, $pdate, $mdate, $edate, $pid, $sid, $mid);
            if ($stmt->execute()) {
                $stmt->close();
                audit_log('stock_adjust', 'purchase', (string)$pid, $oldPur, [
                    'p_qty' => $qty,
                    'p_cost' => $cost,
                    'pur_date' => $pdate,
                    'mfg_date' => $mdate,
                    'exp_date' => $edate,
                    'delta' => $oldPur ? ($qty - (int)$oldPur['p_qty']) : 0,
                    'source' => 'purchase_update',
                ], $conn);
                $conn->close();
                redirect_with_flash('purchase-view.php', 'success', 'Purchase #' . $pid . ' updated successfully.');
            } else {
                $error = 'Unable to update purchase record.';
                $stmt->close();
            }
        }
    }
}

$stmt = $conn->prepare('SELECT p_id, sup_id, med_id, p_qty, p_cost, pur_date, mfg_date, exp_date FROM purchase WHERE p_id = ? AND sup_id = ? AND med_id = ? LIMIT 1');
$stmt->bind_param('iii', $pid, $sid, $mid);
$stmt->execute();
$pur = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pur) {
    $conn->close();
    redirect_with_flash('purchase-view.php', 'error', 'Purchase record not found.');
}

$headerBtn = '<a href="purchase-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Purchases</span></a>';
render_page_start('Update Purchase', 'admin', (string)$_SESSION['user'], 'Edit purchase batch #' . $pid, $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="purchase-update.php?pid=<?= $pid ?>&sid=<?= $sid ?>&mid=<?= $mid ?>" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="pid">Purchase ID</label>
        <input type="number" id="pid" name="pid" value="<?= (int)$pur['p_id'] ?>" readonly>
      </div>

      <div class="form-field">
        <label for="sid">Supplier ID</label>
        <input type="number" id="sid" name="sid" value="<?= (int)$pur['sup_id'] ?>" readonly>
      </div>

      <div class="form-field">
        <label for="mid">Medicine ID</label>
        <input type="number" id="mid" name="mid" value="<?= (int)$pur['med_id'] ?>" readonly>
      </div>

      <div class="form-field">
        <label for="pqty">Purchase Quantity <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="pqty" name="pqty" min="1" value="<?= e($_POST['pqty'] ?? $pur['p_qty']) ?>" required>
      </div>

      <div class="form-field">
        <label for="pcost">Purchase Cost (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="pcost" name="pcost" step="0.01" min="0" value="<?= e($_POST['pcost'] ?? $pur['p_cost']) ?>" required>
      </div>

      <div class="form-field">
        <label for="pdate">Date of Purchase <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="pdate" name="pdate" value="<?= e($_POST['pdate'] ?? $pur['pur_date']) ?>" required>
      </div>

      <div class="form-field">
        <label for="mdate">Manufacturing Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="mdate" name="mdate" value="<?= e($_POST['mdate'] ?? $pur['mfg_date']) ?>" required>
      </div>

      <div class="form-field">
        <label for="edate">Expiry Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="edate" name="edate" value="<?= e($_POST['edate'] ?? $pur['exp_date']) ?>" required>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
      <a href="purchase-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
