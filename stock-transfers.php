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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['add_location'])) {
        if (!$isAdmin) {
            $error = 'Only Administrators can add new storage locations.';
        } else {
            $locName = mb_substr(trim((string)($_POST['loc_name'] ?? '')), 0, 80);
            $locCode = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim((string)($_POST['loc_code'] ?? ''))) ?? '');
            $locType = trim((string)($_POST['loc_type'] ?? 'Branch'));
            $locDesc = mb_substr(trim((string)($_POST['loc_desc'] ?? '')), 0, 200);
            if (!in_array($locType, ['Counter', 'BackStore', 'ColdStorage', 'Branch'], true)) {
                $locType = 'Branch';
            }
            if ($locName === '' || $locCode === '') {
                $error = 'Location name and code are required.';
            } else {
                $stmtL = $conn->prepare('INSERT INTO locations (name, code, location_type, description) VALUES (?, ?, ?, ?)');
                $descParam = $locDesc !== '' ? $locDesc : null;
                $stmtL->bind_param('ssss', $locName, $locCode, $locType, $descParam);
                try {
                    if ($stmtL->execute()) {
                        $newLocId = (int)$conn->insert_id;
                        $stmtL->close();
                        audit_log('location_create', 'location', (string)$newLocId, null, [
                            'name' => $locName,
                            'code' => $locCode,
                            'location_type' => $locType,
                        ], $conn);
                        $conn->close();
                        redirect_with_flash('stock-transfers.php', 'success', 'Location "' . $locName . '" (' . $locCode . ') created.');
                    } else {
                        $stmtL->close();
                        $error = 'Location name and code must be unique.';
                    }
                } catch (Throwable $e) {
                    $stmtL->close();
                    $error = 'Location name and code must be unique.';
                }
            }
        }
    } elseif (isset($_POST['create_transfer'])) {
        $batchId = (int)($_POST['batch_id'] ?? 0);
        $fromLocId = (int)($_POST['from_location_id'] ?? 0);
        $toLocId = (int)($_POST['to_location_id'] ?? 0);
        $qty = (int)($_POST['qty'] ?? 0);
        $notes = trim((string)($_POST['notes'] ?? ''));

        $conn->begin_transaction();
        try {
            $tr = execute_stock_transfer_tx($conn, $batchId, $fromLocId, $toLocId, $qty, $notes, $actor);
            $conn->commit();
            audit_log('stock_transfer', 'stock_transfer', (string)$tr['transfer_id'], null, $tr, $conn);
            $conn->close();
            redirect_with_flash('stock-transfers.php', 'success', 'Transfer ' . $tr['transfer_no'] . ' completed: moved ' . $tr['qty'] . ' unit(s) of ' . $tr['med_name'] . ' [' . $tr['batch_no'] . '] (total stock unchanged).');
        } catch (Throwable $e) {
            $conn->rollback();
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not complete stock transfer.';
        }
    }
}

// Fetch locations
$locations = [];
if ($lRes = $conn->query('SELECT * FROM locations ORDER BY is_default DESC, location_id ASC')) {
    while ($l = $lRes->fetch_assoc()) {
        $locations[] = $l;
    }
}

// Fetch per-location batch stock
$locStockRows = [];
$sqlLs = 'SELECT bls.batch_id, bls.location_id, bls.qty,
                 l.name AS location_name, l.code AS location_code, l.location_type,
                 b.med_id, b.batch_no, b.exp_date, b.batch_qty,
                 m.med_name, m.storage_category
          FROM batch_location_stock bls
          INNER JOIN locations l ON l.location_id = bls.location_id
          INNER JOIN med_batches b ON b.batch_id = bls.batch_id
          INNER JOIN meds m ON m.med_id = b.med_id
          WHERE bls.qty > 0
          ORDER BY m.med_name ASC, b.exp_date ASC, l.location_id ASC';
if ($lsRes = $conn->query($sqlLs)) {
    while ($r = $lsRes->fetch_assoc()) {
        $locStockRows[] = $r;
    }
}

// Fetch recent transfer documents
$transfers = [];
$sqlTr = 'SELECT st.transfer_id, st.transfer_no, st.notes, st.created_by_name, st.created_at,
                 lf.name AS from_name, lt.name AS to_name,
                 sti.med_id, sti.batch_no, sti.qty, m.med_name
          FROM stock_transfers st
          INNER JOIN locations lf ON lf.location_id = st.from_location_id
          INNER JOIN locations lt ON lt.location_id = st.to_location_id
          INNER JOIN stock_transfer_items sti ON sti.transfer_id = st.transfer_id
          LEFT JOIN meds m ON m.med_id = sti.med_id
          ORDER BY st.transfer_id DESC
          LIMIT 100';
if ($tRes = $conn->query($sqlTr)) {
    while ($tr = $tRes->fetch_assoc()) {
        $transfers[] = $tr;
    }
}

$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="stock-ledger.php" class="btn btn-secondary btn-sm">' . icon('history', 15) . '<span>Stock Ledger</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Sheet</span></button>'
    . '</div>';

render_page_start(
    'Multi-Location Stock & Transfers',
    $actor['role'],
    $actor['label'],
    'Track batch stock across Main Counter, Back Store, Cold Storage, and Branches with zero-drift stock transfers',
    $headerActions
);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error no-print" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <div class="dashboard-split no-print">
    <!-- Transfer Document Form -->
    <section class="card">
      <div class="card-header">
        <div>
          <h2 class="card-title">Create Stock Transfer Document</h2>
          <p class="card-subtitle">Moves units between locations without changing total pharmacy inventory.</p>
        </div>
      </div>

      <form method="post" action="stock-transfers.php" data-validate>
        <?= csrf_field() ?>
        <div class="form-grid">
          <div class="form-field span-full">
            <label for="tr-source-stock">Source Batch &amp; Location <span class="req" aria-hidden="true">*</span></label>
            <select id="tr-source-stock" required>
              <option value="">Choose batch &amp; source location...</option>
              <?php foreach ($locStockRows as $row): ?>
                <option value="<?= (int)$row['batch_id'] ?>|<?= (int)$row['location_id'] ?>|<?= (int)$row['qty'] ?>">
                  <?= e($row['med_name']) ?> [<?= e($row['batch_no']) ?>] &mdash; <?= e($row['location_name']) ?> (<?= (int)$row['qty'] ?> avail)
                </option>
              <?php endforeach; ?>
            </select>
            <input type="hidden" id="tr-batch-id" name="batch_id" value="">
            <input type="hidden" id="tr-from-loc" name="from_location_id" value="">
          </div>

          <div class="form-field">
            <label for="tr-to-loc">Destination Location <span class="req" aria-hidden="true">*</span></label>
            <select id="tr-to-loc" name="to_location_id" required>
              <option value="">Select destination...</option>
              <?php foreach ($locations as $loc): ?>
                <option value="<?= (int)$loc['location_id'] ?>"><?= e($loc['name']) ?> (<?= e($loc['code']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-field">
            <label for="tr-qty">Transfer Quantity <span class="req" aria-hidden="true">*</span></label>
            <input type="number" id="tr-qty" name="qty" min="1" required placeholder="Units to move">
          </div>

          <div class="form-field span-full">
            <label for="tr-notes">Transfer Notes / Challan Reference</label>
            <input type="text" id="tr-notes" name="notes" maxlength="255" placeholder="e.g., Restocking front counter for evening shift">
          </div>
        </div>

        <div class="form-actions">
          <button type="submit" name="create_transfer" value="1" class="btn btn-primary">
            <?= icon('repeat', 16) ?><span>Execute Stock Transfer</span>
          </button>
        </div>
      </form>
    </section>

    <!-- Locations Directory (+ Add Location for Admin) -->
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Storage Locations (<?= count($locations) ?>)</h2>
      </div>
      <div class="alerts-widget-list" style="margin-block-end: 1rem;">
        <?php foreach ($locations as $loc): ?>
          <div class="alerts-widget-item">
            <div>
              <strong><?= e($loc['name']) ?></strong>
              <span class="badge badge-neutral"><?= e($loc['code']) ?></span>
              <span class="badge badge-info"><?= e($loc['location_type']) ?></span>
              <?php if (!empty($loc['description'])): ?><div class="field-hint"><?= e($loc['description']) ?></div><?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <?php if ($isAdmin): ?>
        <form method="post" action="stock-transfers.php" class="form-grid" style="align-items:end;">
          <?= csrf_field() ?>
          <div class="form-field">
            <label for="loc-name">New Location Name</label>
            <input type="text" id="loc-name" name="loc_name" maxlength="80" placeholder="e.g., Branch 2 — Mangalore" required>
          </div>
          <div class="form-field">
            <label for="loc-code">Code</label>
            <input type="text" id="loc-code" name="loc_code" maxlength="20" placeholder="e.g., BR2" required>
          </div>
          <div class="form-field">
            <label for="loc-type">Type</label>
            <select id="loc-type" name="loc_type">
              <option value="Branch">Branch</option>
              <option value="Counter">Counter</option>
              <option value="BackStore">Back Store</option>
              <option value="ColdStorage">Cold Storage</option>
            </select>
          </div>
          <div class="form-field">
            <button type="submit" name="add_location" value="1" class="btn btn-secondary"><?= icon('plus', 15) ?><span>Add Location</span></button>
          </div>
        </form>
      <?php endif; ?>
    </section>
  </div>

  <!-- Batch Stock By Location -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Batch Stock by Location</h2>
        <p class="card-subtitle">Live distribution of every active batch across storage locations.</p>
      </div>
    </div>
    <div class="table-toolbar no-print">
      <search class="search-box">
        <span class="search-icon"><?= icon('search', 16) ?></span>
        <input type="search" placeholder="Filter by medicine, batch, or location..." data-table-filter="loc-stock-table" aria-label="Filter location stock">
      </search>
      <div class="toolbar-meta">
        <span data-row-count="loc-stock-table"><?= count($locStockRows) ?> records</span>
      </div>
    </div>
    <div class="table-wrapper" tabindex="0">
      <table class="data-table" id="loc-stock-table" data-sortable>
        <thead>
          <tr>
            <th scope="col" data-type="text">Medicine</th>
            <th scope="col" data-type="text">Batch &amp; Expiry</th>
            <th scope="col" data-type="text">Location</th>
            <th scope="col" data-type="number">Location Qty</th>
            <th scope="col" data-type="number">Total Batch Qty</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($locStockRows)): ?>
            <tr data-empty-row><td colspan="5" class="empty-state">No location stock records yet.</td></tr>
          <?php else: ?>
            <?php foreach ($locStockRows as $ls): ?>
              <tr>
                <td>
                  <a href="med-view.php?id=<?= (int)$ls['med_id'] ?>"><strong><?= e($ls['med_name']) ?></strong></a>
                  <?= storage_category_badge_html((string)($ls['storage_category'] ?? 'Room Temp')) ?>
                </td>
                <td><code><?= e($ls['batch_no']) ?></code> <span class="field-hint">Exp <?= e($ls['exp_date']) ?></span></td>
                <td><strong><?= e($ls['location_name']) ?></strong> <span class="badge badge-neutral"><?= e($ls['location_code']) ?></span></td>
                <td class="num" data-value="<?= (int)$ls['qty'] ?>"><span class="badge badge-success"><?= (int)$ls['qty'] ?> units</span></td>
                <td class="num" data-value="<?= (int)$ls['batch_qty'] ?>"><?= (int)$ls['batch_qty'] ?> units</td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Transfer Documents Register -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Stock Transfer Documents (<?= count($transfers) ?>)</h2>
        <p class="card-subtitle">Audited record of all inter-location stock movements.</p>
      </div>
    </div>
    <div class="table-wrapper" tabindex="0">
      <table class="data-table" id="transfers-history-table" data-sortable>
        <thead>
          <tr>
            <th scope="col">Transfer No.</th>
            <th scope="col">Date / Time</th>
            <th scope="col">Medicine &amp; Batch</th>
            <th scope="col">Route</th>
            <th scope="col">Qty Moved</th>
            <th scope="col">By / Notes</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($transfers)): ?>
            <tr><td colspan="6" class="empty-state">No stock transfers recorded yet.</td></tr>
          <?php else: ?>
            <?php foreach ($transfers as $t): ?>
              <tr>
                <td><code><?= e($t['transfer_no']) ?></code></td>
                <td class="num"><?= e(substr((string)$t['created_at'], 0, 16)) ?></td>
                <td>
                  <a href="stock-ledger.php?med_id=<?= (int)$t['med_id'] ?>"><strong><?= e($t['med_name']) ?></strong></a>
                  <div class="field-hint">Batch: <code><?= e($t['batch_no'] ?: '—') ?></code></div>
                </td>
                <td><strong><?= e($t['from_name']) ?></strong> &rarr; <strong><?= e($t['to_name']) ?></strong></td>
                <td class="num"><span class="badge badge-info"><?= (int)$t['qty'] ?> units</span></td>
                <td>
                  <div><?= e($t['created_by_name']) ?></div>
                  <?php if (!empty($t['notes'])): ?><div class="field-hint"><?= e($t['notes']) ?></div><?php endif; ?>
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
    const srcSel = document.getElementById('tr-source-stock');
    const batchIn = document.getElementById('tr-batch-id');
    const fromIn = document.getElementById('tr-from-loc');
    const qtyIn = document.getElementById('tr-qty');
    if (!srcSel || !batchIn || !fromIn) return;

    srcSel.addEventListener('change', () => {
      const parts = (srcSel.value || '').split('|');
      batchIn.value = parts[0] || '';
      fromIn.value = parts[1] || '';
      if (qtyIn && parts[2]) {
        qtyIn.max = parts[2];
        if (!qtyIn.value || parseInt(qtyIn.value, 10) > parseInt(parts[2], 10)) {
          qtyIn.value = '1';
        }
      }
    });
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
