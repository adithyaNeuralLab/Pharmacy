<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
$isAdmin = $auth['is_admin'];

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['add_return'])) {
        $returnType = ($_POST['return_type'] ?? 'Customer') === 'Supplier' ? 'Supplier' : 'Customer';
        if (!$isAdmin && $returnType === 'Supplier') {
            $error = 'Only Administrators can process Supplier returns.';
        } else {
            $medId = (int)($_POST['med_id'] ?? 0);
            $saleId = (int)($_POST['sale_id'] ?? 0);
            $supId = (int)($_POST['sup_id'] ?? 0);
            $batchNo = trim($_POST['batch_no'] ?? '');
            $qty = (int)($_POST['return_qty'] ?? 0);
            $refundAmt = (float)($_POST['refund_amount'] ?? 0);
            $reason = trim($_POST['reason'] ?? '');
            $restock = isset($_POST['restock_units']);
            $status = $returnType === 'Supplier' ? 'Pending' : 'Refunded';
            $today = date('Y-m-d');

            if ($medId <= 0 || $qty <= 0 || $refundAmt < 0 || $reason === '') {
                $error = 'Select a medicine and provide valid quantity, refund amount, and reason.';
            } else {
                $saleParam = ($returnType === 'Customer' && $saleId > 0) ? $saleId : null;
                $supParam = ($returnType === 'Supplier' && $supId > 0) ? $supId : null;
                $batchParam = $batchNo !== '' ? $batchNo : null;
                $procBy = $auth['label'];

                $conn->begin_transaction();
                try {
                    $stmtMedLock = $conn->prepare('SELECT med_qty FROM meds WHERE med_id = ? LIMIT 1 FOR UPDATE');
                    $stmtMedLock->bind_param('i', $medId);
                    $stmtMedLock->execute();
                    $medLock = $stmtMedLock->get_result()->fetch_assoc();
                    $stmtMedLock->close();

                    if (!$medLock) {
                        throw new RuntimeException('Selected medicine was not found.');
                    }
                    if ($returnType === 'Supplier' && $qty > (int)$medLock['med_qty']) {
                        throw new RuntimeException('Return quantity exceeds available medicine stock (' . (int)$medLock['med_qty'] . ').');
                    }
                    if ($saleParam !== null) {
                        $stmtSaleCheck = $conn->prepare('SELECT sale_id FROM sales WHERE sale_id = ? LIMIT 1');
                        $stmtSaleCheck->bind_param('i', $saleParam);
                        $stmtSaleCheck->execute();
                        $saleExists = $stmtSaleCheck->get_result()->fetch_assoc();
                        $stmtSaleCheck->close();
                        if (!$saleExists) {
                            throw new RuntimeException('Referenced Sale #' . $saleParam . ' does not exist.');
                        }
                    }

                    $stmt = $conn->prepare(
                        'INSERT INTO returns (return_type, sale_id, sup_id, med_id, batch_no, return_qty, refund_amount, reason, refund_status, return_date, processed_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->bind_param(
                        'siiisidssss',
                        $returnType,
                        $saleParam,
                        $supParam,
                        $medId,
                        $batchParam,
                        $qty,
                        $refundAmt,
                        $reason,
                        $status,
                        $today,
                        $procBy
                    );
                    $stmt->execute();
                    $newReturnId = (int)$conn->insert_id;
                    $stmt->close();

                    if ($returnType === 'Customer' && $restock) {
                        $upd = $conn->prepare('UPDATE meds SET med_qty = med_qty + ? WHERE med_id = ?');
                        $upd->bind_param('ii', $qty, $medId);
                        $upd->execute();
                        $upd->close();
                        fefo_restore_stock($conn, $medId, $qty, $batchParam);
                    } elseif ($returnType === 'Supplier') {
                        $upd = $conn->prepare('UPDATE meds SET med_qty = GREATEST(0, med_qty - ?) WHERE med_id = ?');
                        $upd->bind_param('ii', $qty, $medId);
                        $upd->execute();
                        $upd->close();
                        if ($batchParam !== null) {
                            $updB = $conn->prepare('UPDATE med_batches SET batch_qty = GREATEST(0, batch_qty - ?) WHERE med_id = ? AND batch_no = ?');
                            $updB->bind_param('iis', $qty, $medId, $batchParam);
                            $updB->execute();
                            $updB->close();
                        }
                    }

                    $conn->commit();
                    audit_log('return_create', 'return', (string)$newReturnId, null, [
                        'return_type' => $returnType,
                        'sale_id' => $saleParam,
                        'sup_id' => $supParam,
                        'med_id' => $medId,
                        'batch_no' => $batchParam,
                        'return_qty' => $qty,
                        'refund_amount' => $refundAmt,
                        'restock' => $restock,
                        'refund_status' => $status,
                    ], $conn);
                    $conn->close();
                    redirect_with_flash('returns.php', 'success', $returnType . ' return recorded successfully.');
                } catch (Throwable $e) {
                    $conn->rollback();
                    $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not record return. Verify sale/supplier/medicine references.';
                }
            }
        }
    } elseif ($isAdmin && isset($_POST['mark_status'])) {
        $retId = (int)($_POST['return_id'] ?? 0);
        $newStatus = $_POST['mark_status'];
        if ($retId > 0 && in_array($newStatus, ['Refunded', 'Credited'], true)) {
            $oldStatus = 'Pending';
            $stmtOld = $conn->prepare('SELECT refund_status FROM returns WHERE return_id = ? LIMIT 1');
            if ($stmtOld) {
                $stmtOld->bind_param('i', $retId);
                $stmtOld->execute();
                if ($rOld = $stmtOld->get_result()->fetch_assoc()) {
                    $oldStatus = (string)$rOld['refund_status'];
                }
                $stmtOld->close();
            }
            $stmt = $conn->prepare('UPDATE returns SET refund_status = ? WHERE return_id = ?');
            $stmt->bind_param('si', $newStatus, $retId);
            $stmt->execute();
            $stmt->close();
            audit_log('return_status_change', 'return', (string)$retId, ['refund_status' => $oldStatus], ['refund_status' => $newStatus], $conn);
            $conn->close();
            redirect_with_flash('returns.php', 'success', 'Return #' . $retId . ' marked as ' . $newStatus . '.');
        }
    }
}

$rows = [];
$sql = 'SELECT r.*, m.med_name, s.sup_name
        FROM returns r
        LEFT JOIN meds m ON m.med_id = r.med_id
        LEFT JOIN suppliers s ON s.sup_id = r.sup_id
        ORDER BY r.return_id DESC';
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$custRefunds = 0.0;
$supCredits = 0.0;
$pendingCount = 0;
foreach ($rows as $r) {
    if ($r['return_type'] === 'Customer') $custRefunds += (float)$r['refund_amount'];
    else $supCredits += (float)$r['refund_amount'];
    if ($r['refund_status'] === 'Pending') $pendingCount++;
}

$meds = [];
if ($mRes = $conn->query('SELECT med_id, med_name, med_price FROM meds ORDER BY med_name ASC')) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
    }
}

$suppliers = [];
if ($isAdmin && ($sRes = $conn->query('SELECT sup_id, sup_name FROM suppliers ORDER BY sup_name ASC'))) {
    while ($s = $sRes->fetch_assoc()) {
        $suppliers[] = $s;
    }
}

render_page_start('Returns & Refunds', $auth['role'], $auth['label'], 'Process customer refunds, supplier returns, and inventory restocks');
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="kpi-grid" aria-label="Returns summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total Returns</div>
      <div class="kpi-value"><?= count($rows) ?></div>
      <div class="kpi-sub"><?= $pendingCount ?> pending settlement</div>
    </div>
    <span class="kpi-icon"><?= icon('repeat', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Customer Refunds</div>
      <div class="kpi-value"><?= e(format_currency($custRefunds)) ?></div>
      <div class="kpi-sub">Counter return payouts</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('receipt', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Supplier Credits</div>
      <div class="kpi-value"><?= e(format_currency($supCredits)) ?></div>
      <div class="kpi-sub">Damaged / expired returns</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('truck', 22) ?></span>
  </div>
</section>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Log Medicine Return / Refund</h2>
  </div>
  <form method="post" action="returns.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="ret-type">Return Type <span class="req" aria-hidden="true">*</span></label>
        <select id="ret-type" name="return_type" required>
          <option value="Customer">Customer Return</option>
          <?php if ($isAdmin): ?>
            <option value="Supplier">Supplier Return</option>
          <?php endif; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="ret-med">Medicine <span class="req" aria-hidden="true">*</span></label>
        <select id="ret-med" name="med_id" required>
          <option value="">Select medicine...</option>
          <?php foreach ($meds as $m): ?>
            <option value="<?= (int)$m['med_id'] ?>" data-price="<?= e($m['med_price']) ?>"><?= e($m['med_name']) ?> (<?= e(format_currency($m['med_price'])) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="ret-qty">Quantity <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="ret-qty" name="return_qty" min="1" value="1" required>
      </div>
      <div class="form-field">
        <label for="ret-amt">Refund / Credit Amount (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="ret-amt" name="refund_amount" step="0.01" min="0" value="0.00" required>
      </div>
      <div class="form-field">
        <label for="ret-sale">Invoice ID (Customer)</label>
        <input type="number" id="ret-sale" name="sale_id" min="1" placeholder="Optional Sale #">
      </div>
      <?php if ($isAdmin): ?>
      <div class="form-field">
        <label for="ret-sup">Supplier (Supplier Return)</label>
        <select id="ret-sup" name="sup_id">
          <option value="">Optional...</option>
          <?php foreach ($suppliers as $s): ?>
            <option value="<?= (int)$s['sup_id'] ?>"><?= e($s['sup_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
      <div class="form-field">
        <label for="ret-batch">Batch Number</label>
        <input type="text" id="ret-batch" name="batch_no" placeholder="e.g., BCH-101A">
      </div>
      <div class="form-field">
        <label for="ret-reason">Reason <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="ret-reason" name="reason" placeholder="e.g., Unopened strip, near-expiry damage..." required>
      </div>
      <div class="form-field span-full">
        <label class="checkbox-inline" for="restock_units">
          <input type="checkbox" id="restock_units" name="restock_units" value="1" checked>
          <span>Restock undamaged units back into sellable inventory (Customer returns)</span>
        </label>
      </div>
    </div>
    <div class="form-actions">
      <button type="submit" name="add_return" value="1" class="btn btn-primary"><?= icon('repeat', 16) ?><span>Record Return</span></button>
    </div>
  </form>
</section>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="returns-search" placeholder="Filter by medicine, batch, reason, or ID..." aria-label="Filter returns" data-table-filter="returns-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="filter-chips" data-filter-group="returns-table" role="group" aria-label="Filter returns by type">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="customer" aria-pressed="false">Customer</button>
      <button type="button" class="chip-btn" data-filter-value="supplier" aria-pressed="false">Supplier</button>
    </div>
    <div class="toolbar-meta">
      <span data-row-count="returns-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="returns-table" data-export-name="returns-refunds.csv"<?= $isAdmin ? ' data-export-skip-last' : '' ?>>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="returns-caption">
    <table class="data-table" id="returns-table" data-sortable>
      <caption id="returns-caption" class="visually-hidden">Medicine returns and refunds log</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="returns-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="returns-table" command="--sort" aria-description="Sortable"><span>Type</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="returns-table" command="--sort" aria-description="Sortable"><span>Medicine</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="returns-table" command="--sort" aria-description="Sortable"><span>Qty</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="returns-table" command="--sort" aria-description="Sortable"><span>Amount</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="returns-table" command="--sort" aria-description="Sortable"><span>Status</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="returns-table" command="--sort" aria-description="Sortable"><span>Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <?php if ($isAdmin): ?>
            <th scope="col">Action</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="<?= $isAdmin ? 8 : 7 ?>" class="empty-state">No returns recorded yet.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $r):
            $st = $r['refund_status'];
            $stClass = $st === 'Refunded' || $st === 'Credited' ? 'badge-success' : 'badge-warning';
          ?>
            <tr data-status="<?= e(strtolower($r['return_type'])) ?>">
              <td class="num" data-value="<?= (int)$r['return_id'] ?>">#<?= (int)$r['return_id'] ?></td>
              <td>
                <span class="badge <?= $r['return_type'] === 'Customer' ? 'badge-info' : 'badge-neutral' ?>"><?= e($r['return_type']) ?></span>
                <?php if (!empty($r['sale_id'])): ?>
                  <div class="field-hint">Sale #<?= (int)$r['sale_id'] ?></div>
                <?php elseif (!empty($r['sup_name'])): ?>
                  <div class="field-hint"><?= e($r['sup_name']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <strong><?= e($r['med_name'] ?: ('Med #' . $r['med_id'])) ?></strong>
                <div class="field-hint"><?= e($r['reason']) ?><?= !empty($r['batch_no']) ? ' &bull; ' . e($r['batch_no']) : '' ?></div>
              </td>
              <td class="num" data-value="<?= (int)$r['return_qty'] ?>"><?= (int)$r['return_qty'] ?></td>
              <td class="num" data-value="<?= (float)$r['refund_amount'] ?>"><strong><?= e(format_currency($r['refund_amount'])) ?></strong></td>
              <td><span class="badge <?= $stClass ?>"><?= e($st) ?></span></td>
              <td class="num"><?= e($r['return_date']) ?></td>
              <?php if ($isAdmin): ?>
                <td>
                  <?php if ($st === 'Pending'): ?>
                    <form method="post" action="returns.php" style="display:inline;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="return_id" value="<?= (int)$r['return_id'] ?>">
                      <button type="submit" name="mark_status" value="<?= $r['return_type'] === 'Supplier' ? 'Credited' : 'Refunded' ?>" class="btn btn-sm btn-success-soft">
                        <?= icon('check', 14) ?><span><?= $r['return_type'] === 'Supplier' ? 'Mark Credited' : 'Mark Refunded' ?></span>
                      </button>
                    </form>
                  <?php else: ?>
                    <span class="field-hint">Settled</span>
                  <?php endif; ?>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<script>
  (function () {
    const medSel = document.getElementById('ret-med');
    const qtyEl = document.getElementById('ret-qty');
    const amtEl = document.getElementById('ret-amt');
    if (!medSel || !qtyEl || !amtEl) return;
    const syncAmt = () => {
      const opt = medSel.options[medSel.selectedIndex];
      const price = opt && opt.value ? parseFloat(opt.dataset.price || '0') : 0;
      const qty = Math.max(1, parseInt(qtyEl.value || '1', 10) || 1);
      amtEl.value = (price * qty).toFixed(2);
    };
    medSel.addEventListener('change', syncAmt);
    qtyEl.addEventListener('input', syncAmt);
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
