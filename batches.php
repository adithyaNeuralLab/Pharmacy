<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
ensure_pharmacy_upgrade_schema($conn);
$isAdmin = $auth['is_admin'];

$error = '';

if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['add_batch'])) {
        $medId = (int)($_POST['med_id'] ?? 0);
        $supId = (int)($_POST['sup_id'] ?? 0);
        $batchNo = trim($_POST['batch_no'] ?? '');
        $mfgDate = trim($_POST['mfg_date'] ?? '');
        $expDate = trim($_POST['exp_date'] ?? '');
        $qty = (int)($_POST['batch_qty'] ?? 0);
        $unitCost = (float)($_POST['unit_cost'] ?? 0);

        if ($medId <= 0 || $batchNo === '' || !valid_iso_date($mfgDate) || !valid_iso_date($expDate) || $qty <= 0 || $unitCost < 0) {
            $error = 'Please fill in all required batch fields with valid dates and positive quantity.';
        } elseif ($expDate <= $mfgDate) {
            $error = 'Expiry date must be later than manufacturing date.';
        } else {
            $supParam = $supId > 0 ? $supId : null;
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare(
                    'INSERT INTO med_batches (med_id, sup_id, batch_no, mfg_date, exp_date, batch_qty, unit_cost)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param('iisssid', $medId, $supParam, $batchNo, $mfgDate, $expDate, $qty, $unitCost);
                $stmt->execute();
                $newBatchId = (int)$conn->insert_id;
                $stmt->close();

                $upd = $conn->prepare('UPDATE meds SET med_qty = med_qty + ? WHERE med_id = ?');
                $upd->bind_param('ii', $qty, $medId);
                $upd->execute();
                $upd->close();

                // Assign initial location stock (Cold Storage for Cold Chain meds, else Main Counter)
                $locId = 1;
                $stmtSt = $conn->prepare('SELECT storage_category FROM meds WHERE med_id = ? LIMIT 1');
                if ($stmtSt) {
                    $stmtSt->bind_param('i', $medId);
                    $stmtSt->execute();
                    $stRow = $stmtSt->get_result()->fetch_assoc();
                    if ($stRow && ($stRow['storage_category'] ?? '') === 'Cold Chain') {
                        $locId = 3;
                    }
                    $stmtSt->close();
                }
                $stmtBls = $conn->prepare(
                    'INSERT INTO batch_location_stock (batch_id, location_id, qty) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)'
                );
                if ($stmtBls) {
                    $stmtBls->bind_param('iii', $newBatchId, $locId, $qty);
                    $stmtBls->execute();
                    $stmtBls->close();
                }

                $conn->commit();
                audit_log('stock_adjust', 'med_batch', $batchNo, null, [
                    'med_id' => $medId,
                    'batch_no' => $batchNo,
                    'delta' => $qty,
                    'exp_date' => $expDate,
                    'unit_cost' => $unitCost,
                    'source' => 'batch_add',
                ], $conn);
                $conn->close();
                redirect_with_flash('batches.php', 'success', 'Batch "' . $batchNo . '" added and stock updated.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not save batch. Ensure batch number "' . $batchNo . '" is unique for this medicine.';
            }
        }
    } elseif (isset($_POST['delete_batch_id'])) {
        $bid = (int)$_POST['delete_batch_id'];
        if ($bid > 0) {
            $conn->begin_transaction();
            try {
                $stmtGet = $conn->prepare('SELECT med_id, batch_no, batch_qty FROM med_batches WHERE batch_id = ? LIMIT 1 FOR UPDATE');
                $stmtGet->bind_param('i', $bid);
                $stmtGet->execute();
                $bRow = $stmtGet->get_result()->fetch_assoc();
                $stmtGet->close();

                if (!$bRow) {
                    $conn->rollback();
                    $error = 'Batch record not found.';
                } else {
                    $del = $conn->prepare('DELETE FROM med_batches WHERE batch_id = ?');
                    $del->bind_param('i', $bid);
                    $del->execute();
                    $del->close();

                    $bQty = (int)$bRow['batch_qty'];
                    $bMed = (int)$bRow['med_id'];
                    $upd = $conn->prepare('UPDATE meds SET med_qty = GREATEST(0, med_qty - ?) WHERE med_id = ?');
                    $upd->bind_param('ii', $bQty, $bMed);
                    $upd->execute();
                    $upd->close();

                    $conn->commit();
                    audit_log('stock_adjust', 'med_batch', (string)$bRow['batch_no'], [
                        'batch_id' => $bid,
                        'med_id' => $bMed,
                        'batch_no' => $bRow['batch_no'],
                        'batch_qty' => $bQty,
                    ], ['delta' => -$bQty, 'source' => 'batch_delete'], $conn);
                    $conn->close();
                    redirect_with_flash('batches.php', 'success', 'Batch "' . $bRow['batch_no'] . '" removed and stock adjusted.');
                }
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not remove batch record.';
            }
        }
    }
}

$batches = [];
$sql = 'SELECT b.batch_id, b.med_id, m.med_name, m.location_rack, m.drug_schedule, m.requires_rx, b.sup_id, s.sup_name,
               b.batch_no, b.mfg_date, b.exp_date, b.batch_qty, b.unit_cost
        FROM med_batches b
        INNER JOIN meds m ON m.med_id = b.med_id
        LEFT JOIN suppliers s ON s.sup_id = b.sup_id
        ORDER BY b.exp_date ASC, b.batch_id ASC';
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $batches[] = $r;
    }
}

$fefoNextMap = fefo_next_batches_map($conn);

$today = date('Y-m-d');
$sixMonthsOut = date('Y-m-d', strtotime('+6 months'));
$activeCount = 0;
$totalUnits = 0;
$expiringCount = 0;
$expiredCount = 0;

foreach ($batches as $b) {
    $qty = (int)$b['batch_qty'];
    if ($qty > 0) {
        $totalUnits += $qty;
        if ($b['exp_date'] <= $today) {
            $expiredCount++;
        } elseif ($b['exp_date'] <= $sixMonthsOut) {
            $expiringCount++;
            $activeCount++;
        } else {
            $activeCount++;
        }
    }
}

$medsList = [];
$supList = [];
if ($isAdmin) {
    if ($mRes = $conn->query('SELECT med_id, med_name FROM meds ORDER BY med_name ASC')) {
        while ($m = $mRes->fetch_assoc()) {
            $medsList[] = $m;
        }
    }
    if ($sRes = $conn->query('SELECT sup_id, sup_name FROM suppliers ORDER BY sup_name ASC')) {
        while ($s = $sRes->fetch_assoc()) {
            $supList[] = $s;
        }
    }
}

render_page_start(
    'Batch Inventory & FEFO',
    $auth['role'],
    $auth['label'],
    'Track batch numbers, manufacturing & expiry dates, and First Expiry First Out (FEFO) dispensing order'
);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="kpi-grid" aria-label="Batch inventory summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Active Batches</div>
      <div class="kpi-value"><?= $activeCount ?></div>
      <div class="kpi-sub"><?= number_format($totalUnits) ?> units across batches</div>
    </div>
    <span class="kpi-icon"><?= icon('layers', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Expiring &le; 6 Months</div>
      <div class="kpi-value"><?= $expiringCount ?></div>
      <div class="kpi-sub">Prioritized first by FEFO</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('clock', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Expired Batches</div>
      <div class="kpi-value"><?= $expiredCount ?></div>
      <div class="kpi-sub">Blocked from FEFO dispensing</div>
    </div>
    <span class="kpi-icon is-danger"><?= icon('alert', 22) ?></span>
  </div>
</section>

<?php if ($isAdmin): ?>
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Register New Stock Batch</h2>
    <span class="field-hint">Automatically increments medicine stock</span>
  </div>
  <form method="post" action="batches.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="batch-med">Medicine <span class="req" aria-hidden="true">*</span></label>
        <select id="batch-med" name="med_id" required>
          <option value="">Select medicine...</option>
          <?php foreach ($medsList as $m): ?>
            <option value="<?= (int)$m['med_id'] ?>"><?= e($m['med_name']) ?> (#<?= (int)$m['med_id'] ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="batch-sup">Supplier</label>
        <select id="batch-sup" name="sup_id">
          <option value="">Optional...</option>
          <?php foreach ($supList as $s): ?>
            <option value="<?= (int)$s['sup_id'] ?>"><?= e($s['sup_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="batch-no">Batch Number <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="batch-no" name="batch_no" placeholder="e.g., BCH-2026-01" required>
      </div>
      <div class="form-field">
        <label for="batch-qty">Batch Quantity <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="batch-qty" name="batch_qty" min="1" required>
      </div>
      <div class="form-field">
        <label for="batch-cost">Unit Cost (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="batch-cost" name="unit_cost" step="0.01" min="0" value="0.00" required>
      </div>
      <div class="form-field">
        <label for="batch-mfg">Mfg Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="batch-mfg" name="mfg_date" value="<?= e($today) ?>" required>
      </div>
      <div class="form-field">
        <label for="batch-exp">Expiry Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="batch-exp" name="exp_date" required>
      </div>
    </div>
    <div class="form-actions">
      <button type="submit" name="add_batch" value="1" class="btn btn-primary"><?= icon('plus', 16) ?><span>Add Batch</span></button>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="batch-search" placeholder="Filter by batch no, medicine, supplier, or rack..." aria-label="Filter batches" data-table-filter="batches-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="filter-chips" data-filter-group="batches-table" role="group" aria-label="Filter batches by status">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="active" aria-pressed="false">Active</button>
      <button type="button" class="chip-btn" data-filter-value="expiring" aria-pressed="false">Expiring &le;6m</button>
      <button type="button" class="chip-btn" data-filter-value="expired" aria-pressed="false">Expired</button>
      <button type="button" class="chip-btn" data-filter-value="empty" aria-pressed="false">Depleted</button>
    </div>
    <div class="toolbar-meta">
      <span data-row-count="batches-table"><?= count($batches) ?> batch<?= count($batches) === 1 ? '' : 'es' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="batches-table" data-export-name="batch-inventory-fefo.csv"<?= $isAdmin ? ' data-export-skip-last' : '' ?>>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="batches-caption">
    <table class="data-table" id="batches-table" data-sortable>
      <caption id="batches-caption" class="visually-hidden">Batch-wise medicine inventory sorted by FEFO</caption>
      <thead>
        <tr>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="batches-table" command="--sort" aria-description="Sortable"><span>Batch No</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="batches-table" command="--sort" aria-description="Sortable"><span>Medicine</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="batches-table" command="--sort" aria-description="Sortable"><span>Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="batches-table" command="--sort" aria-description="Sortable"><span>Mfg Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="batches-table" command="--sort" aria-description="Sortable"><span>Expiry Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="batches-table" command="--sort" aria-description="Sortable"><span>Batch Qty</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">FEFO Status</th>
          <?php if ($isAdmin): ?>
            <th scope="col">Action</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($batches)): ?>
          <tr data-empty-row><td colspan="<?= $isAdmin ? 8 : 7 ?>" class="empty-state">No batches recorded yet.</td></tr>
        <?php else: ?>
          <?php foreach ($batches as $b):
            $qty = (int)$b['batch_qty'];
            $isExpired = $b['exp_date'] <= $today;
            $isExpiring = !$isExpired && $b['exp_date'] <= $sixMonthsOut;
            $statusKey = $qty <= 0 ? 'empty' : ($isExpired ? 'expired' : ($isExpiring ? 'expiring' : 'active'));
            $isFefoNext = isset($fefoNextMap[(int)$b['med_id']]) && $fefoNextMap[(int)$b['med_id']]['batch_no'] === $b['batch_no'];
          ?>
            <tr data-status="<?= $statusKey ?>">
              <td><code><?= e($b['batch_no']) ?></code></td>
              <td>
                <strong><?= e($b['med_name']) ?></strong>
                <?= drug_schedule_badge_html((string)($b['drug_schedule'] ?? 'OTC'), (int)($b['requires_rx'] ?? 0) === 1) ?>
                <div class="field-hint"><?= e($b['location_rack']) ?></div>
              </td>
              <td><?= e($b['sup_name'] ?: 'Direct / Opening') ?></td>
              <td class="num"><?= e($b['mfg_date']) ?></td>
              <td class="num">
                <span class="badge <?= $isExpired ? 'badge-danger' : ($isExpiring ? 'badge-warning' : 'badge-success') ?>">
                  <?= e($b['exp_date']) ?>
                </span>
              </td>
              <td class="num" data-value="<?= $qty ?>"><strong><?= $qty ?></strong> units</td>
              <td>
                <?php if ($qty <= 0): ?>
                  <span class="badge badge-neutral">Depleted</span>
                <?php elseif ($isExpired): ?>
                  <span class="badge badge-danger">Expired</span>
                <?php elseif ($isFefoNext): ?>
                  <span class="badge badge-info">FEFO Next</span>
                <?php else: ?>
                  <span class="badge badge-neutral">Queued</span>
                <?php endif; ?>
              </td>
              <?php if ($isAdmin): ?>
                <td>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="batches.php"
                          data-delete-label="Batch <?= e($b['batch_no']) ?> (<?= e($b['med_name']) ?>)"
                          data-delete-params="<?= e(json_encode(['delete_batch_id' => (int)$b['batch_id']])) ?>">
                    <?= icon('trash', 14) ?><span>Delete</span>
                  </button>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
