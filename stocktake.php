<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/stock_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$adminLabel = (string)$_SESSION['user'];
$adminUid = (int)($_SESSION['admin_id'] ?? 1);

$error = '';
$activeSessionId = (int)($_GET['session_id'] ?? $_POST['session_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['create_session'])) {
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 140);
        $rackFilter = mb_substr(trim((string)($_POST['rack_filter'] ?? '')), 0, 60);
        $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 255);
        if ($title === '') {
            $title = 'Physical Stocktake — ' . date('Y-m-d H:i');
        }

        $conn->begin_transaction();
        try {
            $rackParam = $rackFilter !== '' ? $rackFilter : null;
            $notesParam = $notes !== '' ? $notes : null;
            $stmtS = $conn->prepare(
                "INSERT INTO stocktake_sessions (title, rack_filter, status, created_by, notes)
                 VALUES (?, ?, 'Open', ?, ?)"
            );
            $stmtS->bind_param('ssss', $title, $rackParam, $adminLabel, $notesParam);
            $stmtS->execute();
            $newSessionId = (int)$conn->insert_id;
            $stmtS->close();

            // Snapshot batches (or medicine row if no batch exists) grouped by rack
            $whereRack = $rackFilter !== '' ? ' WHERE m.location_rack LIKE ?' : '';
            $sqlSnap = "SELECT m.med_id, m.med_qty, m.med_price, m.location_rack,
                               b.batch_id, b.batch_no, b.batch_qty, b.unit_cost
                        FROM meds m
                        LEFT JOIN med_batches b ON b.med_id = m.med_id
                        $whereRack
                        ORDER BY m.location_rack ASC, m.med_name ASC, b.exp_date ASC";
            $stmtSnap = $conn->prepare($sqlSnap);
            if ($rackFilter !== '') {
                $rkLike = '%' . $rackFilter . '%';
                $stmtSnap->bind_param('s', $rkLike);
            }
            $stmtSnap->execute();
            $resSnap = $stmtSnap->get_result();

            $stmtIns = $conn->prepare(
                'INSERT INTO stocktake_items (session_id, med_id, batch_id, batch_no, location_rack, system_qty, counted_qty, variance_qty, unit_cost, value_impact)
                 VALUES (?, ?, ?, ?, ?, ?, NULL, 0, ?, 0.00)'
            );
            $itemCount = 0;
            while ($r = $resSnap->fetch_assoc()) {
                $mid = (int)$r['med_id'];
                $bid = $r['batch_id'] !== null ? (int)$r['batch_id'] : null;
                $bno = $r['batch_no'] !== null ? (string)$r['batch_no'] : null;
                $rack = (string)($r['location_rack'] ?: 'Unassigned');
                $sysQty = $bid !== null ? (int)$r['batch_qty'] : (int)$r['med_qty'];
                $uCost = ($r['unit_cost'] !== null && (float)$r['unit_cost'] > 0)
                    ? round((float)$r['unit_cost'], 2)
                    : round((float)$r['med_price'] * 0.65, 2);

                $stmtIns->bind_param('iiissid', $newSessionId, $mid, $bid, $bno, $rack, $sysQty, $uCost);
                $stmtIns->execute();
                $itemCount++;
            }
            $stmtSnap->close();
            $stmtIns->close();

            if ($itemCount === 0) {
                throw new RuntimeException('No medicines matched the selected rack filter.');
            }

            $conn->commit();
            audit_log('stocktake_created', 'stocktake', (string)$newSessionId, null, [
                'title' => $title,
                'rack_filter' => $rackParam,
                'items_snapshotted' => $itemCount,
            ], $conn);
            $conn->close();
            redirect_with_flash('stocktake.php?session_id=' . $newSessionId, 'success', 'Created Stocktake Session #' . $newSessionId . ' with ' . $itemCount . ' shelf lines.');
        } catch (Throwable $e) {
            $conn->rollback();
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not create stocktake session.';
        }
    } elseif (isset($_POST['save_counts']) && $activeSessionId > 0) {
        $counts = is_array($_POST['counted'] ?? null) ? $_POST['counted'] : [];
        $conn->begin_transaction();
        try {
            $stmtChk = $conn->prepare("SELECT status FROM stocktake_sessions WHERE session_id = ? LIMIT 1 FOR UPDATE");
            $stmtChk->bind_param('i', $activeSessionId);
            $stmtChk->execute();
            $sRow = $stmtChk->get_result()->fetch_assoc();
            $stmtChk->close();
            if (!$sRow || $sRow['status'] !== 'Open') {
                throw new RuntimeException('This stocktake session is closed and cannot be modified.');
            }

            $stmtItems = $conn->prepare('SELECT item_id, system_qty, unit_cost FROM stocktake_items WHERE session_id = ?');
            $stmtItems->bind_param('i', $activeSessionId);
            $stmtItems->execute();
            $resI = $stmtItems->get_result();
            $rows = [];
            while ($ir = $resI->fetch_assoc()) {
                $rows[] = $ir;
            }
            $stmtItems->close();

            $stmtUpd = $conn->prepare(
                'UPDATE stocktake_items SET counted_qty = ?, variance_qty = ?, value_impact = ? WHERE item_id = ? AND session_id = ?'
            );
            $savedCount = 0;
            foreach ($rows as $ir) {
                $iid = (int)$ir['item_id'];
                $raw = trim((string)($counts[$iid] ?? ''));
                if ($raw === '') {
                    continue;
                }
                if (!ctype_digit($raw)) {
                    throw new RuntimeException('Counted quantities must be non-negative whole numbers.');
                }
                $counted = (int)$raw;
                $variance = $counted - (int)$ir['system_qty'];
                $valImpact = round($variance * (float)$ir['unit_cost'], 2);
                $stmtUpd->bind_param('iidii', $counted, $variance, $valImpact, $iid, $activeSessionId);
                $stmtUpd->execute();
                $savedCount++;
            }
            $stmtUpd->close();
            $conn->commit();
            $conn->close();
            redirect_with_flash('stocktake.php?session_id=' . $activeSessionId, 'success', 'Saved counted quantities for ' . $savedCount . ' line(s). Review variance below before posting.');
        } catch (Throwable $e) {
            $conn->rollback();
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not save counted quantities.';
        }
    } elseif (isset($_POST['post_session']) && $activeSessionId > 0) {
        $conn->begin_transaction();
        try {
            $stmtChk = $conn->prepare("SELECT session_id, title, status FROM stocktake_sessions WHERE session_id = ? LIMIT 1 FOR UPDATE");
            $stmtChk->bind_param('i', $activeSessionId);
            $stmtChk->execute();
            $sRow = $stmtChk->get_result()->fetch_assoc();
            $stmtChk->close();
            if (!$sRow || $sRow['status'] !== 'Open') {
                throw new RuntimeException('This stocktake session has already been posted or closed.');
            }

            $stmtItems = $conn->prepare(
                'SELECT item_id, med_id, batch_id, batch_no, system_qty, counted_qty, variance_qty, unit_cost, value_impact
                 FROM stocktake_items
                 WHERE session_id = ? AND counted_qty IS NOT NULL'
            );
            $stmtItems->bind_param('i', $activeSessionId);
            $stmtItems->execute();
            $resI = $stmtItems->get_result();
            $countedItems = [];
            while ($ir = $resI->fetch_assoc()) {
                $countedItems[] = $ir;
            }
            $stmtItems->close();

            if (empty($countedItems)) {
                throw new RuntimeException('Enter and save at least one counted quantity before posting adjustments.');
            }

            $postedAdjCount = 0;
            $totalValImpact = 0.0;
            $noteText = 'Posted from Stocktake Session #' . $activeSessionId . ' (' . $sRow['title'] . ')';
            $stmtInsAdj = $conn->prepare(
                "INSERT INTO stock_adjustments
                 (med_id, batch_id, batch_no, location_id, reason_code, qty_change, unit_cost, value_impact, notes, status, requested_by_role, requested_by_id, requested_by_name, session_id)
                 VALUES (?, ?, ?, NULL, 'stocktake_variance', ?, ?, ?, ?, 'Pending', 'admin', ?, ?, ?)"
            );
            $stmtLinkAdj = $conn->prepare('UPDATE stocktake_items SET adj_id = ? WHERE item_id = ?');

            foreach ($countedItems as $ci) {
                $varQty = (int)$ci['variance_qty'];
                if ($varQty === 0) {
                    continue;
                }
                $mid = (int)$ci['med_id'];
                $bid = $ci['batch_id'] !== null ? (int)$ci['batch_id'] : null;
                $bno = $ci['batch_no'];
                $uCost = (float)$ci['unit_cost'];
                $vImp = (float)$ci['value_impact'];

                $stmtInsAdj->bind_param('iisiddsisi', $mid, $bid, $bno, $varQty, $uCost, $vImp, $noteText, $adminUid, $adminLabel, $activeSessionId);
                $stmtInsAdj->execute();
                $newAdjId = (int)$conn->insert_id;

                apply_stock_adjustment_tx($conn, $newAdjId, $adminLabel);

                $iid = (int)$ci['item_id'];
                $stmtLinkAdj->bind_param('ii', $newAdjId, $iid);
                $stmtLinkAdj->execute();

                $postedAdjCount++;
                $totalValImpact = round($totalValImpact + $vImp, 2);
            }
            $stmtInsAdj->close();
            $stmtLinkAdj->close();

            $stmtDone = $conn->prepare("UPDATE stocktake_sessions SET status = 'Posted', posted_by = ?, posted_at = NOW() WHERE session_id = ?");
            $stmtDone->bind_param('si', $adminLabel, $activeSessionId);
            $stmtDone->execute();
            $stmtDone->close();

            $conn->commit();
            audit_log('stocktake_posted', 'stocktake', (string)$activeSessionId, ['status' => 'Open'], [
                'status' => 'Posted',
                'adjustments_posted' => $postedAdjCount,
                'total_value_impact' => $totalValImpact,
            ], $conn);
            $conn->close();
            redirect_with_flash('stocktake.php?session_id=' . $activeSessionId, 'success', 'Stocktake Session #' . $activeSessionId . ' posted! Applied ' . $postedAdjCount . ' variance adjustment(s).');
        } catch (Throwable $e) {
            $conn->rollback();
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not post stocktake adjustments.';
        }
    }
}

// Load recent sessions
$sessions = [];
if ($sRes = $conn->query('SELECT * FROM stocktake_sessions ORDER BY session_id DESC LIMIT 20')) {
    while ($sr = $sRes->fetch_assoc()) {
        $sessions[] = $sr;
    }
}
if ($activeSessionId <= 0 && !empty($sessions)) {
    $activeSessionId = (int)$sessions[0]['session_id'];
}

$activeSession = null;
$groupedByRack = [];
$summary = ['total_lines' => 0, 'counted_lines' => 0, 'variance_lines' => 0, 'net_units' => 0, 'net_value' => 0.0];

if ($activeSessionId > 0) {
    foreach ($sessions as $s) {
        if ((int)$s['session_id'] === $activeSessionId) {
            $activeSession = $s;
            break;
        }
    }
    if ($activeSession) {
        $stmtItems = $conn->prepare(
            'SELECT si.*, m.med_name, m.barcode, m.category
             FROM stocktake_items si
             INNER JOIN meds m ON m.med_id = si.med_id
             WHERE si.session_id = ?
             ORDER BY si.location_rack ASC, m.med_name ASC, si.batch_no ASC'
        );
        $stmtItems->bind_param('i', $activeSessionId);
        $stmtItems->execute();
        $resI = $stmtItems->get_result();
        while ($ir = $resI->fetch_assoc()) {
            $rack = (string)($ir['location_rack'] ?: 'Unassigned');
            $groupedByRack[$rack][] = $ir;
            $summary['total_lines']++;
            if ($ir['counted_qty'] !== null) {
                $summary['counted_lines']++;
                $vq = (int)$ir['variance_qty'];
                if ($vq !== 0) {
                    $summary['variance_lines']++;
                    $summary['net_units'] += $vq;
                    $summary['net_value'] = round($summary['net_value'] + (float)$ir['value_impact'], 2);
                }
            }
        }
        $stmtItems->close();
    }
}

$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="stock-adjust.php" class="btn btn-secondary btn-sm">' . icon('edit', 15) . '<span>Stock Adjustments</span></a>'
    . '<button type="button" class="btn btn-primary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Count Sheet</span></button>'
    . '</div>';

render_page_start(
    'Stocktake & Physical Count',
    'admin',
    $adminLabel,
    'Create physical count sessions, print rack-grouped sheets, enter barcode-scanned counts, and post variance adjustments',
    $headerActions
);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error no-print" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <!-- Create New Count Session + Switch Existing Sessions -->
  <div class="dashboard-split no-print">
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">New Physical Count Session</h2>
      </div>
      <form method="post" action="stocktake.php" class="form-grid" style="align-items:end;">
        <?= csrf_field() ?>
        <div class="form-field">
          <label for="st-title">Session Title</label>
          <input type="text" id="st-title" name="title" maxlength="140" placeholder="e.g., Monthly Full Count — <?= e(date('M Y')) ?>">
        </div>
        <div class="form-field">
          <label for="st-rack">Rack Filter (Optional)</label>
          <input type="text" id="st-rack" name="rack_filter" maxlength="60" placeholder="Leave blank for all racks (e.g., Rack A)">
        </div>
        <div class="form-field span-full">
          <button type="submit" name="create_session" value="1" class="btn btn-primary"><?= icon('plus', 16) ?><span>Create Count Session</span></button>
        </div>
      </form>
    </section>

    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Count Sessions (<?= count($sessions) ?>)</h2>
      </div>
      <?php if (empty($sessions)): ?>
        <p class="empty-state">No stocktake sessions created yet.</p>
      <?php else: ?>
        <div class="alerts-widget-list" style="max-block-size:210px;overflow-y:auto;">
          <?php foreach ($sessions as $s):
            $isCur = (int)$s['session_id'] === $activeSessionId;
            $stCls = $s['status'] === 'Posted' ? 'badge-success' : 'badge-warning';
          ?>
            <div class="alerts-widget-item<?= $isCur ? ' is-unread' : '' ?>">
              <div>
                <strong>#<?= (int)$s['session_id'] ?> &mdash; <?= e($s['title']) ?></strong>
                <div class="field-hint"><?= e(substr((string)$s['created_at'], 0, 16)) ?><?= !empty($s['rack_filter']) ? ' &bull; Rack: ' . e($s['rack_filter']) : ' &bull; All Racks' ?></div>
              </div>
              <div style="display:flex;align-items:center;gap:0.45rem;">
                <span class="badge <?= e($stCls) ?>"><?= e($s['status']) ?></span>
                <a href="stocktake.php?session_id=<?= (int)$s['session_id'] ?>" class="btn btn-sm btn-secondary">Open</a>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <?php if ($activeSession):
    $isOpen = ($activeSession['status'] === 'Open');
  ?>
    <!-- Printable Header -->
    <div class="statutory-register-header print-only" style="display:none;">
      <div>
        <h2 style="margin:0;"><?= e($settings['pharmacy_name']) ?> &mdash; Physical Stocktake Sheet</h2>
        <p class="field-hint" style="margin:0.2rem 0 0;">
          Session #<?= (int)$activeSession['session_id'] ?>: <?= e($activeSession['title']) ?> &bull; Generated <?= e(date('d M Y H:i')) ?>
        </p>
      </div>
    </div>

    <section class="kpi-grid no-print" aria-label="Stocktake variance summary">
      <article class="kpi-card">
        <div>
          <div class="kpi-label">Count Progress</div>
          <div class="kpi-value"><?= (int)$summary['counted_lines'] ?> / <?= (int)$summary['total_lines'] ?></div>
          <div class="kpi-sub">Lines counted in Session #<?= (int)$activeSession['session_id'] ?></div>
        </div>
        <span class="kpi-icon"><?= icon('clipboard-check', 22) ?></span>
      </article>
      <article class="kpi-card">
        <div>
          <div class="kpi-label">Variance Lines</div>
          <div class="kpi-value"><?= (int)$summary['variance_lines'] ?></div>
          <div class="kpi-sub">Net units: <?= $summary['net_units'] > 0 ? '+' : '' ?><?= (int)$summary['net_units'] ?></div>
        </div>
        <span class="kpi-icon is-warning"><?= icon('alert', 22) ?></span>
      </article>
      <article class="kpi-card">
        <div>
          <div class="kpi-label">Value Impact</div>
          <div class="kpi-value" style="color: <?= $summary['net_value'] < 0 ? 'var(--danger)' : 'var(--success)' ?>;">
            <?= e(format_currency($summary['net_value'])) ?>
          </div>
          <div class="kpi-sub">At batch unit cost</div>
        </div>
        <span class="kpi-icon is-info"><?= icon('chart', 22) ?></span>
      </article>
    </section>

    <section class="card">
      <div class="card-header">
        <div>
          <h2 class="card-title">Session #<?= (int)$activeSession['session_id'] ?>: <?= e($activeSession['title']) ?></h2>
          <p class="card-subtitle">Grouped by rack location for physical counting. Status: <strong><?= e($activeSession['status']) ?></strong></p>
        </div>
        <?php if ($isOpen): ?>
          <form method="post" action="stocktake.php?session_id=<?= (int)$activeSessionId ?>" class="no-print" style="display:inline;">
            <?= csrf_field() ?>
            <input type="hidden" name="session_id" value="<?= (int)$activeSessionId ?>">
            <button type="submit" name="post_session" value="1" class="btn btn-primary btn-sm">
              <?= icon('check', 15) ?><span>Post Adjustments (1-Click)</span>
            </button>
          </form>
        <?php endif; ?>
      </div>

      <?php if ($isOpen): ?>
        <div class="scan-bar no-print" style="margin-block-end: 1rem;">
          <div class="search-box">
            <span class="search-icon"><?= icon('scan', 16) ?></span>
            <input type="search" id="stocktake-scan-input" placeholder="Scan barcode or type medicine name to jump to row..." data-barcode-input autocomplete="off">
          </div>
          <button type="button" class="btn btn-secondary btn-sm" data-barcode-scan-btn="stocktake-scan-input">
            <?= icon('camera', 15) ?><span>Camera Scan</span>
          </button>
          <label class="checkbox-inline" style="min-block-size:36px;font-size:0.84rem;">
            <input type="checkbox" id="stocktake-auto-inc">
            <span>Scan increments count (+1)</span>
          </label>
        </div>
      <?php endif; ?>

      <form method="post" action="stocktake.php?session_id=<?= (int)$activeSessionId ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="session_id" value="<?= (int)$activeSessionId ?>">

        <?php foreach ($groupedByRack as $rackName => $rackItems): ?>
          <h3 style="margin: 1rem 0 0.5rem; font-size: 0.95rem; color: var(--accent-text);">
            Rack: <?= e($rackName) ?> (<?= count($rackItems) ?> line<?= count($rackItems) === 1 ? '' : 's' ?>)
          </h3>
          <div class="table-wrapper" tabindex="0" style="margin-block-end: 0.9rem;">
            <table class="data-table">
              <thead>
                <tr>
                  <th scope="col">Medicine &amp; Barcode</th>
                  <th scope="col">Batch</th>
                  <th scope="col">System Qty</th>
                  <th scope="col">Counted Qty</th>
                  <th scope="col">Variance</th>
                  <th scope="col">Value Impact</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($rackItems as $it):
                  $vq = (int)$it['variance_qty'];
                  $hasCount = ($it['counted_qty'] !== null);
                ?>
                  <tr data-st-barcode="<?= e(strtolower((string)($it['barcode'] ?? ''))) ?>"
                      data-st-name="<?= e(strtolower((string)$it['med_name'])) ?>">
                    <td>
                      <strong><?= e($it['med_name']) ?></strong>
                      <?php if (!empty($it['barcode'])): ?><div class="field-hint"><code><?= e($it['barcode']) ?></code></div><?php endif; ?>
                    </td>
                    <td><code><?= e($it['batch_no'] ?: 'General') ?></code></td>
                    <td class="num"><?= (int)$it['system_qty'] ?></td>
                    <td class="num">
                      <?php if ($isOpen): ?>
                        <input type="number"
                               class="stocktake-qty-input no-print"
                               name="counted[<?= (int)$it['item_id'] ?>]"
                               min="0"
                               value="<?= $hasCount ? (int)$it['counted_qty'] : '' ?>"
                               placeholder="Count"
                               style="max-inline-size: 110px; min-block-size: 36px;">
                        <span class="print-only" style="display:none;">________</span>
                      <?php else: ?>
                        <strong><?= $hasCount ? (int)$it['counted_qty'] : '—' ?></strong>
                      <?php endif; ?>
                    </td>
                    <td class="num">
                      <?php if (!$hasCount): ?>
                        <span class="field-hint">—</span>
                      <?php elseif ($vq === 0): ?>
                        <span class="badge badge-success">0</span>
                      <?php else: ?>
                        <span class="badge <?= $vq < 0 ? 'badge-danger' : 'badge-info' ?>"><?= $vq > 0 ? '+' : '' ?><?= $vq ?></span>
                      <?php endif; ?>
                    </td>
                    <td class="num">
                      <?= $hasCount ? e(format_currency($it['value_impact'])) : '—' ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endforeach; ?>

        <?php if ($isOpen): ?>
          <div class="form-actions no-print">
            <button type="submit" name="save_counts" value="1" class="btn btn-secondary">
              <?= icon('check', 16) ?><span>Save Counted Quantities</span>
            </button>
          </div>
        <?php endif; ?>
      </form>
    </section>
  <?php endif; ?>
</div>

<script>
  (function () {
    const scanInput = document.getElementById('stocktake-scan-input');
    const autoInc = document.getElementById('stocktake-auto-inc');
    if (!scanInput) return;

    const findAndFocus = (rawTerm) => {
      const term = String(rawTerm || '').trim().toLowerCase();
      if (!term) return;
      const rows = [...document.querySelectorAll('tr[data-st-barcode]')];
      const hit = rows.find((r) => r.dataset.stBarcode === term)
        || rows.find((r) => (r.dataset.stName || '').includes(term));
      if (!hit) return;

      const qtyEl = hit.querySelector('.stocktake-qty-input');
      if (!qtyEl) return;
      hit.scrollIntoView({ behavior: 'smooth', block: 'center' });
      if (autoInc && autoInc.checked && hit.dataset.stBarcode === term) {
        const cur = parseInt(qtyEl.value || '0', 10) || 0;
        qtyEl.value = String(cur + 1);
        scanInput.value = '';
        scanInput.focus();
      } else {
        qtyEl.focus();
        qtyEl.select();
      }
    };

    scanInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        findAndFocus(scanInput.value);
      }
    });
    scanInput.addEventListener('barcode:detected', (e) => {
      findAndFocus(e.detail?.code || scanInput.value);
    });
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
