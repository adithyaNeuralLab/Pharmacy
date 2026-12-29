<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/stock_helpers.php';

$actor = require_authenticated($conn);
$isAdmin = (bool)$actor['is_admin'];
ensure_pharmacy_upgrade_schema($conn);
get_pharmacy_settings($conn);

$error = '';
$reasons = stock_adjustment_reasons();
// Hide stocktake_variance from manual form (created by stocktake.php)
$manualReasons = array_filter($reasons, fn ($k) => $k !== 'stocktake_variance', ARRAY_FILTER_USE_KEY);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['submit_adjustment'])) {
        $medId = (int)($_POST['med_id'] ?? 0);
        $batchId = (int)($_POST['batch_id'] ?? 0);
        $locId = (int)($_POST['location_id'] ?? 0);
        $reasonCode = trim((string)($_POST['reason_code'] ?? ''));
        $rawQty = (int)($_POST['qty'] ?? 0);
        $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500);

        if ($medId <= 0 || $rawQty <= 0 || !isset($manualReasons[$reasonCode])) {
            $error = 'Select a medicine, valid reason code, and a positive quantity.';
        } else {
            $sign = (int)$manualReasons[$reasonCode]['sign'];
            $qtyChange = $sign * $rawQty;

            // Resolve batch info & unit cost
            $batchParam = null;
            $batchNo = null;
            $unitCost = 0.0;

            if ($batchId > 0) {
                $stmtB = $conn->prepare('SELECT batch_id, batch_no, unit_cost FROM med_batches WHERE batch_id = ? AND med_id = ? LIMIT 1');
                $stmtB->bind_param('ii', $batchId, $medId);
                $stmtB->execute();
                $bRow = $stmtB->get_result()->fetch_assoc();
                $stmtB->close();
                if (!$bRow) {
                    $error = 'Selected batch does not belong to the chosen medicine.';
                } else {
                    $batchParam = (int)$bRow['batch_id'];
                    $batchNo = (string)$bRow['batch_no'];
                    $unitCost = round((float)$bRow['unit_cost'], 2);
                }
            }

            if ($error === '' && $unitCost <= 0) {
                $stmtM = $conn->prepare('SELECT med_price FROM meds WHERE med_id = ? LIMIT 1');
                $stmtM->bind_param('i', $medId);
                $stmtM->execute();
                $mRow = $stmtM->get_result()->fetch_assoc();
                $stmtM->close();
                if (!$mRow) {
                    $error = 'Selected medicine was not found.';
                } else {
                    $unitCost = round((float)$mRow['med_price'] * 0.65, 2);
                }
            }

            if ($error === '') {
                $locParam = $locId > 0 ? $locId : null;
                $valueImpact = round($qtyChange * $unitCost, 2);
                $reqRole = (string)$actor['role'];
                $reqId = (int)$actor['user_id'];
                $reqName = (string)$actor['label'];
                $notesParam = $notes !== '' ? $notes : null;

                $conn->begin_transaction();
                try {
                    $stmtIns = $conn->prepare(
                        "INSERT INTO stock_adjustments
                         (med_id, batch_id, batch_no, location_id, reason_code, qty_change, unit_cost, value_impact, notes, status, requested_by_role, requested_by_id, requested_by_name)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?, ?)"
                    );
                    $stmtIns->bind_param(
                        'iisisiddssis',
                        $medId,
                        $batchParam,
                        $batchNo,
                        $locParam,
                        $reasonCode,
                        $qtyChange,
                        $unitCost,
                        $valueImpact,
                        $notesParam,
                        $reqRole,
                        $reqId,
                        $reqName
                    );
                    $stmtIns->execute();
                    $adjId = (int)$conn->insert_id;
                    $stmtIns->close();

                    if ($isAdmin) {
                        $applied = apply_stock_adjustment_tx($conn, $adjId, $reqName);
                        $conn->commit();
                        audit_log('stock_adjustment_approved', 'stock_adjustment', (string)$adjId, [
                            'med_qty' => $applied['old_med_qty'],
                        ], [
                            'med_id' => $medId,
                            'batch_no' => $batchNo,
                            'reason_code' => $reasonCode,
                            'qty_change' => $qtyChange,
                            'value_impact' => $valueImpact,
                            'med_qty' => $applied['new_med_qty'],
                            'auto_approved' => true,
                        ], $conn);
                        $conn->close();
                        redirect_with_flash('stock-adjust.php', 'success', 'Stock adjustment #' . $adjId . ' approved and applied (' . ($qtyChange > 0 ? '+' : '') . $qtyChange . ' units).');
                    } else {
                        $conn->commit();
                        audit_log('stock_adjustment_requested', 'stock_adjustment', (string)$adjId, null, [
                            'med_id' => $medId,
                            'batch_no' => $batchNo,
                            'reason_code' => $reasonCode,
                            'qty_change' => $qtyChange,
                            'value_impact' => $valueImpact,
                            'status' => 'Pending',
                        ], $conn);
                        $conn->close();
                        redirect_with_flash('stock-adjust.php', 'success', 'Adjustment request #' . $adjId . ' submitted for Administrator approval.');
                    }
                } catch (Throwable $e) {
                    $conn->rollback();
                    $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not save stock adjustment.';
                }
            }
        }
    } elseif (isset($_POST['approve_adj']) || isset($_POST['reject_adj'])) {
        if (!$isAdmin) {
            $error = 'Only Administrators can approve or reject stock adjustment requests.';
        } else {
            $adjId = (int)($_POST['adj_id'] ?? 0);
            if ($adjId <= 0) {
                $error = 'Invalid adjustment ID.';
            } elseif (isset($_POST['approve_adj'])) {
                $conn->begin_transaction();
                try {
                    $applied = apply_stock_adjustment_tx($conn, $adjId, (string)$actor['label']);
                    $conn->commit();
                    audit_log('stock_adjustment_approved', 'stock_adjustment', (string)$adjId, [
                        'status' => 'Pending',
                        'med_qty' => $applied['old_med_qty'],
                    ], [
                        'status' => 'Approved',
                        'med_id' => $applied['med_id'],
                        'batch_no' => $applied['batch_no'],
                        'qty_change' => $applied['qty_change'],
                        'med_qty' => $applied['new_med_qty'],
                    ], $conn);
                    $conn->close();
                    redirect_with_flash('stock-adjust.php', 'success', 'Approved adjustment #' . $adjId . ' for ' . $applied['med_name'] . ' (' . ($applied['qty_change'] > 0 ? '+' : '') . $applied['qty_change'] . ' units).');
                } catch (Throwable $e) {
                    $conn->rollback();
                    $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not approve stock adjustment.';
                }
            } else {
                $stmtRej = $conn->prepare("UPDATE stock_adjustments SET status = 'Rejected', approved_by = ?, approved_at = NOW() WHERE adj_id = ? AND status = 'Pending'");
                $approver = (string)$actor['label'];
                $stmtRej->bind_param('si', $approver, $adjId);
                $stmtRej->execute();
                $affected = $stmtRej->affected_rows;
                $stmtRej->close();
                if ($affected > 0) {
                    audit_log('stock_adjustment_rejected', 'stock_adjustment', (string)$adjId, ['status' => 'Pending'], ['status' => 'Rejected', 'rejected_by' => $approver], $conn);
                    $conn->close();
                    redirect_with_flash('stock-adjust.php', 'warning', 'Stock adjustment request #' . $adjId . ' rejected.');
                } else {
                    $error = 'Adjustment #' . $adjId . ' was not found or already processed.';
                }
            }
        }
    }
}

// Load dropdown data
$meds = [];
if ($mRes = $conn->query('SELECT med_id, med_name, med_qty, location_rack FROM meds ORDER BY med_name ASC')) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
    }
}
$batchesByMed = [];
if ($bRes = $conn->query('SELECT batch_id, med_id, batch_no, exp_date, batch_qty, unit_cost FROM med_batches ORDER BY exp_date ASC')) {
    while ($b = $bRes->fetch_assoc()) {
        $batchesByMed[(int)$b['med_id']][] = $b;
    }
}
$locations = [];
if ($lRes = $conn->query('SELECT location_id, name, code FROM locations ORDER BY is_default DESC, name ASC')) {
    while ($l = $lRes->fetch_assoc()) {
        $locations[] = $l;
    }
}

// Fetch adjustment records (Pharmacist sees their own requests + approved pharmacy history; Admin sees all)
$adjustments = [];
$pendingList = [];
$sqlAdj = "SELECT sa.*, m.med_name, l.name AS location_name
           FROM stock_adjustments sa
           LEFT JOIN meds m ON m.med_id = sa.med_id
           LEFT JOIN locations l ON l.location_id = sa.location_id
           ORDER BY FIELD(sa.status, 'Pending', 'Approved', 'Rejected'), sa.adj_id DESC
           LIMIT 200";
if ($aRes = $conn->query($sqlAdj)) {
    while ($r = $aRes->fetch_assoc()) {
        $adjustments[] = $r;
        if ($r['status'] === 'Pending') {
            $pendingList[] = $r;
        }
    }
}

$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;">'
    . '<a href="stock-ledger.php" class="btn btn-secondary btn-sm">' . icon('history', 15) . '<span>Stock Ledger</span></a>'
    . ($isAdmin ? '<a href="stocktake.php" class="btn btn-primary btn-sm">' . icon('clipboard-check', 15) . '<span>Physical Stocktake</span></a>' : '')
    . '</div>';

render_page_start(
    'Stock Adjustments',
    $actor['role'],
    $actor['label'],
    'Record damage, theft, expired write-offs, free samples, or found stock with batch tracking and approval workflow',
    $headerActions
);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <?php if ($isAdmin && !empty($pendingList)): ?>
    <section class="card" aria-label="Pending stock adjustment approvals">
      <div class="card-header">
        <div>
          <h2 class="card-title">Pending Pharmacist Approval Queue (<?= count($pendingList) ?>)</h2>
          <p class="card-subtitle">Approving immediately updates <code>med_batches</code>, <code>batch_location_stock</code>, and <code>meds.med_qty</code>.</p>
        </div>
        <span class="badge badge-warning">Action Required</span>
      </div>
      <div class="table-wrapper" tabindex="0">
        <table class="data-table">
          <thead>
            <tr>
              <th scope="col">ID</th>
              <th scope="col">Medicine &amp; Batch</th>
              <th scope="col">Reason</th>
              <th scope="col">Qty Change</th>
              <th scope="col">Value Impact</th>
              <th scope="col">Requested By</th>
              <th scope="col">Decision</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pendingList as $pa): ?>
              <tr>
                <td class="num">#<?= (int)$pa['adj_id'] ?></td>
                <td>
                  <strong><?= e($pa['med_name'] ?: ('Med #' . $pa['med_id'])) ?></strong>
                  <?php if (!empty($pa['batch_no'])): ?><div class="field-hint">Batch: <code><?= e($pa['batch_no']) ?></code></div><?php endif; ?>
                </td>
                <td><span class="badge <?= e(stock_adjustment_reason_badge((string)$pa['reason_code'])) ?>"><?= e(stock_adjustment_reason_label((string)$pa['reason_code'])) ?></span></td>
                <td class="num"><strong><?= (int)$pa['qty_change'] > 0 ? '+' : '' ?><?= (int)$pa['qty_change'] ?></strong></td>
                <td class="num"><?= e(format_currency($pa['value_impact'])) ?></td>
                <td>
                  <?= e($pa['requested_by_name']) ?>
                  <?php if (!empty($pa['notes'])): ?><div class="field-hint"><?= e($pa['notes']) ?></div><?php endif; ?>
                </td>
                <td>
                  <div class="table-actions">
                    <form method="post" action="stock-adjust.php" style="display:inline;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="adj_id" value="<?= (int)$pa['adj_id'] ?>">
                      <button type="submit" name="approve_adj" value="1" class="btn btn-sm btn-primary"><?= icon('check', 14) ?><span>Approve</span></button>
                    </form>
                    <form method="post" action="stock-adjust.php" style="display:inline;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="adj_id" value="<?= (int)$pa['adj_id'] ?>">
                      <button type="submit" name="reject_adj" value="1" class="btn btn-sm btn-danger-soft">Reject</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>

  <!-- Create New Adjustment / Request Form -->
  <section class="card form-card" style="max-inline-size: 980px;">
    <div class="card-header">
      <div>
        <h2 class="card-title"><?= $isAdmin ? 'Record Stock Adjustment' : 'Request Stock Adjustment' ?></h2>
        <p class="card-subtitle">
          <?= $isAdmin
              ? 'Administrator adjustments are applied immediately and logged in the Audit Trail.'
              : 'Pharmacist requests are queued as Pending until approved by an Administrator.' ?>
        </p>
      </div>
      <span class="badge <?= $isAdmin ? 'badge-success' : 'badge-info' ?>"><?= $isAdmin ? 'Direct Approval' : 'Approval Workflow' ?></span>
    </div>

    <form method="post" action="stock-adjust.php" data-validate>
      <?= csrf_field() ?>
      <div class="form-grid">
        <div class="form-field">
          <label for="adj-med">Medicine <span class="req" aria-hidden="true">*</span></label>
          <select id="adj-med" name="med_id" required>
            <option value="">Select medicine...</option>
            <?php foreach ($meds as $m): ?>
              <option value="<?= (int)$m['med_id'] ?>">
                #<?= (int)$m['med_id'] ?> &mdash; <?= e($m['med_name']) ?> (Stock: <?= (int)$m['med_qty'] ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-field">
          <label for="adj-batch">Batch (Recommended)</label>
          <select id="adj-batch" name="batch_id">
            <option value="0">General / No specific batch</option>
          </select>
          <span class="field-hint">Select a batch so <code>med_batches</code> and location stock stay synchronized.</span>
        </div>

        <div class="form-field">
          <label for="adj-loc">Location</label>
          <select id="adj-loc" name="location_id">
            <option value="0">Auto (Default for medicine)</option>
            <?php foreach ($locations as $loc): ?>
              <option value="<?= (int)$loc['location_id'] ?>"><?= e($loc['name']) ?> (<?= e($loc['code']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-field">
          <label for="adj-reason">Reason Code <span class="req" aria-hidden="true">*</span></label>
          <select id="adj-reason" name="reason_code" required>
            <?php foreach ($manualReasons as $rKey => $rMeta): ?>
              <option value="<?= e($rKey) ?>"><?= e($rMeta['label']) ?> (<?= $rMeta['sign'] > 0 ? '+Add' : '−Deduct' ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-field">
          <label for="adj-qty">Quantity (Units) <span class="req" aria-hidden="true">*</span></label>
          <input type="number" id="adj-qty" name="qty" min="1" required placeholder="e.g., 5">
        </div>

        <div class="form-field span-full">
          <label for="adj-notes">Remarks / Documentation</label>
          <textarea id="adj-notes" name="notes" rows="2" maxlength="500" placeholder="Reason details, supervisor note, or damage report reference..."></textarea>
        </div>
      </div>

      <div class="form-actions">
        <button type="submit" name="submit_adjustment" value="1" class="btn btn-primary">
          <?= icon('check', 16) ?><span><?= $isAdmin ? 'Submit & Apply Adjustment' : 'Submit Request for Approval' ?></span>
        </button>
      </div>
    </form>
  </section>

  <!-- Adjustment History -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Stock Adjustment Log (<?= count($adjustments) ?>)</h2>
        <p class="card-subtitle">Complete audit history of pending, approved, and rejected stock adjustments.</p>
      </div>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="adj-history-table" data-export-name="stock-adjustments.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>

    <div class="table-toolbar">
      <search class="search-box">
        <span class="search-icon"><?= icon('search', 16) ?></span>
        <input type="search" placeholder="Filter by medicine, batch, reason, or staff..." data-table-filter="adj-history-table" aria-label="Filter stock adjustments">
      </search>
      <div class="toolbar-meta">
        <span data-row-count="adj-history-table"><?= count($adjustments) ?> records</span>
      </div>
    </div>

    <div class="table-wrapper" tabindex="0" role="region" aria-label="Stock adjustment history">
      <table class="data-table" id="adj-history-table" data-sortable>
        <thead>
          <tr>
            <th scope="col" data-type="number">ID</th>
            <th scope="col" data-type="text">Date</th>
            <th scope="col" data-type="text">Medicine &amp; Batch</th>
            <th scope="col" data-type="text">Reason</th>
            <th scope="col" data-type="number">Qty Change</th>
            <th scope="col" data-type="number">Value Impact</th>
            <th scope="col" data-type="text">Status</th>
            <th scope="col" data-type="text">Requested / Approved By</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($adjustments)): ?>
            <tr data-empty-row><td colspan="8" class="empty-state">No stock adjustments recorded yet.</td></tr>
          <?php else: ?>
            <?php foreach ($adjustments as $adj):
              $stCls = $adj['status'] === 'Approved' ? 'badge-success' : ($adj['status'] === 'Rejected' ? 'badge-danger' : 'badge-warning');
            ?>
              <tr>
                <td class="num" data-value="<?= (int)$adj['adj_id'] ?>">#<?= (int)$adj['adj_id'] ?></td>
                <td><?= e(substr((string)$adj['created_at'], 0, 16)) ?></td>
                <td>
                  <a href="stock-ledger.php?med_id=<?= (int)$adj['med_id'] ?>"><strong><?= e($adj['med_name'] ?: ('Med #' . $adj['med_id'])) ?></strong></a>
                  <?php if (!empty($adj['batch_no'])): ?><div class="field-hint">Batch: <code><?= e($adj['batch_no']) ?></code></div><?php endif; ?>
                  <?php if (!empty($adj['location_name'])): ?><div class="field-hint">Loc: <?= e($adj['location_name']) ?></div><?php endif; ?>
                </td>
                <td><span class="badge <?= e(stock_adjustment_reason_badge((string)$adj['reason_code'])) ?>"><?= e(stock_adjustment_reason_label((string)$adj['reason_code'])) ?></span></td>
                <td class="num" data-value="<?= (int)$adj['qty_change'] ?>">
                  <strong><?= (int)$adj['qty_change'] > 0 ? '+' : '' ?><?= (int)$adj['qty_change'] ?></strong>
                </td>
                <td class="num" data-value="<?= (float)$adj['value_impact'] ?>"><?= e(format_currency($adj['value_impact'])) ?></td>
                <td><span class="badge <?= e($stCls) ?>"><?= e($adj['status']) ?></span></td>
                <td>
                  <div>Req: <?= e($adj['requested_by_name']) ?> (<?= e($adj['requested_by_role']) ?>)</div>
                  <?php if (!empty($adj['approved_by'])): ?>
                    <div class="field-hint"><?= $adj['status'] === 'Rejected' ? 'Rej' : 'App' ?>: <?= e($adj['approved_by']) ?></div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<script>
  (function () {
    const batchesMap = <?= json_encode($batchesByMed, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const medSel = document.getElementById('adj-med');
    const batchSel = document.getElementById('adj-batch');
    if (!medSel || !batchSel) return;

    const refreshBatches = () => {
      const mid = medSel.value;
      batchSel.textContent = '';
      const defOpt = document.createElement('option');
      defOpt.value = '0';
      defOpt.textContent = 'General / No specific batch';
      batchSel.appendChild(defOpt);

      const list = batchesMap[mid] || [];
      list.forEach((b) => {
        const opt = document.createElement('option');
        opt.value = String(b.batch_id);
        opt.textContent = `${b.batch_no} — Qty: ${b.batch_qty} (Exp: ${b.exp_date})`;
        batchSel.appendChild(opt);
      });
    };

    medSel.addEventListener('change', refreshBatches);
    refreshBatches();
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
