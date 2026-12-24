<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);

$reconDate = trim((string)($_GET['date'] ?? date('Y-m-d')));
$scope = trim((string)($_GET['scope'] ?? 'controlled'));
if (!in_array($scope, ['controlled', 'all_rx'], true)) {
    $scope = 'controlled';
}
$exportMode = trim((string)($_GET['export'] ?? ''));
$error = '';

if (!valid_iso_date($reconDate)) {
    $error = 'Please select a valid reconciliation date (YYYY-MM-DD).';
    $reconDate = date('Y-m-d');
}

$scheduleIn = $scope === 'all_rx' ? "'H','H1','X','NDPS'" : "'H1','X','NDPS'";

// 1. Load controlled medicines + live system stock and live batch ledger stock
$meds = [];
$sqlMeds = "SELECT m.med_id, m.med_name, m.category, m.location_rack, m.drug_schedule, m.requires_rx,
                   m.med_qty AS live_stock,
                   COALESCE((SELECT SUM(b.batch_qty) FROM med_batches b WHERE b.med_id = m.med_id), 0) AS batch_stock
            FROM meds m
            WHERE m.drug_schedule IN ($scheduleIn)
            ORDER BY FIELD(m.drug_schedule, 'NDPS', 'X', 'H1', 'H'), m.med_name ASC";
if ($res = $conn->query($sqlMeds)) {
    while ($r = $res->fetch_assoc()) {
        $meds[(int)$r['med_id']] = $r;
    }
}

// Helper to fetch grouped qty sums by med_id
function fetch_med_qty_map(mysqli $conn, string $sql, string $types, array $params): array
{
    $map = [];
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $map[(int)$row['med_id']] = (int)$row['qty'];
        }
        $stmt->close();
    }
    return $map;
}

// Movements ON reconciliation date D
$purOn = fetch_med_qty_map($conn, 'SELECT med_id, COALESCE(SUM(p_qty), 0) AS qty FROM purchase WHERE pur_date = ? GROUP BY med_id', 's', [$reconDate]);
$salesOn = fetch_med_qty_map(
    $conn,
    "SELECT si.med_id, COALESCE(SUM(si.sale_qty), 0) AS qty
     FROM sales_items si INNER JOIN sales s ON s.sale_id = si.sale_id
     WHERE s.status = 'Finalized' AND s.s_date = ?
     GROUP BY si.med_id",
    's',
    [$reconDate]
);
$supRetOn = fetch_med_qty_map($conn, "SELECT med_id, COALESCE(SUM(return_qty), 0) AS qty FROM returns WHERE return_type = 'Supplier' AND return_date = ? GROUP BY med_id", 's', [$reconDate]);
$custRetOn = fetch_med_qty_map($conn, "SELECT med_id, COALESCE(SUM(return_qty), 0) AS qty FROM returns WHERE return_type = 'Customer' AND return_date = ? GROUP BY med_id", 's', [$reconDate]);

// Movements STRICTLY AFTER D (> D) to reconstruct closing balance as of end-of-day D
$purAfter = fetch_med_qty_map($conn, 'SELECT med_id, COALESCE(SUM(p_qty), 0) AS qty FROM purchase WHERE pur_date > ? GROUP BY med_id', 's', [$reconDate]);
$salesAfter = fetch_med_qty_map(
    $conn,
    "SELECT si.med_id, COALESCE(SUM(si.sale_qty), 0) AS qty
     FROM sales_items si INNER JOIN sales s ON s.sale_id = si.sale_id
     WHERE s.status = 'Finalized' AND s.s_date > ?
     GROUP BY si.med_id",
    's',
    [$reconDate]
);
$supRetAfter = fetch_med_qty_map($conn, "SELECT med_id, COALESCE(SUM(return_qty), 0) AS qty FROM returns WHERE return_type = 'Supplier' AND return_date > ? GROUP BY med_id", 's', [$reconDate]);
$custRetAfter = fetch_med_qty_map($conn, "SELECT med_id, COALESCE(SUM(return_qty), 0) AS qty FROM returns WHERE return_type = 'Customer' AND return_date > ? GROUP BY med_id", 's', [$reconDate]);

// Latest statutory controlled_register balance strictly BEFORE D (independent prior-day closing anchor)
$priorRegMap = [];
$stmtPrior = $conn->prepare(
    'SELECT cr.med_id, cr.balance_after, cr.entry_date
     FROM controlled_register cr
     INNER JOIN (
       SELECT med_id, MAX(reg_id) AS max_reg_id
       FROM controlled_register
       WHERE entry_date < ?
       GROUP BY med_id
     ) latest ON latest.max_reg_id = cr.reg_id'
);
if ($stmtPrior) {
    $stmtPrior->bind_param('s', $reconDate);
    $stmtPrior->execute();
    $resPrior = $stmtPrior->get_result();
    while ($pRow = $resPrior->fetch_assoc()) {
        $priorRegMap[(int)$pRow['med_id']] = [
            'balance_after' => (int)$pRow['balance_after'],
            'entry_date' => (string)$pRow['entry_date'],
        ];
    }
    $stmtPrior->close();
}

$reconRows = [];
$matchedCount = 0;
$mismatchCount = 0;
$totalSalesDay = 0;
$totalPurchasesDay = 0;

foreach ($meds as $mid => $m) {
    $liveStock = (int)$m['live_stock'];
    $batchStock = (int)$m['batch_stock'];

    $pOn = $purOn[$mid] ?? 0;
    $sOn = $salesOn[$mid] ?? 0;
    $srOn = $supRetOn[$mid] ?? 0;
    $crOn = $custRetOn[$mid] ?? 0;
    $netRetOn = $srOn - $crOn; // positive reduces stock (supplier returns out), negative adds stock (customer restocks)

    $pAft = $purAfter[$mid] ?? 0;
    $sAft = $salesAfter[$mid] ?? 0;
    $netRetAft = ($supRetAfter[$mid] ?? 0) - ($custRetAfter[$mid] ?? 0);

    // System closing stock as of end of $reconDate (equals liveStock when $reconDate === today)
    $actualClosing = $liveStock - $pAft + $sAft + $netRetAft;
    $batchClosing = $batchStock - $pAft + $sAft + $netRetAft;

    // Independent opening stock calculation:
    // 1. Prefer prior-day statutory register balance (if present), else batch ledger opening so manual edits to meds.med_qty trigger a real variance!
    $openingSource = 'Batch Ledger';
    if (isset($priorRegMap[$mid])) {
        $priorDate = $priorRegMap[$mid]['entry_date'];
        $priorBal = $priorRegMap[$mid]['balance_after'];
        // Adjust for purchases/returns strictly between priorDate and reconDate
        $stmtGapP = $conn->prepare('SELECT COALESCE(SUM(p_qty), 0) AS q FROM purchase WHERE med_id = ? AND pur_date > ? AND pur_date < ?');
        $stmtGapP->bind_param('iss', $mid, $priorDate, $reconDate);
        $stmtGapP->execute();
        $gapPur = (int)($stmtGapP->get_result()->fetch_assoc()['q'] ?? 0);
        $stmtGapP->close();

        $stmtGapS = $conn->prepare("SELECT COALESCE(SUM(si.sale_qty), 0) AS q FROM sales_items si INNER JOIN sales s ON s.sale_id = si.sale_id WHERE si.med_id = ? AND s.status = 'Finalized' AND s.s_date > ? AND s.s_date < ?");
        $stmtGapS->bind_param('iss', $mid, $priorDate, $reconDate);
        $stmtGapS->execute();
        $gapSal = (int)($stmtGapS->get_result()->fetch_assoc()['q'] ?? 0);
        $stmtGapS->close();

        $stmtGapR = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN return_type = 'Supplier' THEN return_qty ELSE -return_qty END), 0) AS q FROM returns WHERE med_id = ? AND return_date > ? AND return_date < ?");
        $stmtGapR->bind_param('iss', $mid, $priorDate, $reconDate);
        $stmtGapR->execute();
        $gapRet = (int)($stmtGapR->get_result()->fetch_assoc()['q'] ?? 0);
        $stmtGapR->close();

        $openingStock = $priorBal + $gapPur - $gapSal - $gapRet;
        $openingSource = 'Prior Register (' . $priorDate . ')';
    } else {
        $openingStock = $batchClosing - $pOn + $sOn + $netRetOn;
    }

    // Core formula: Opening + Purchases - Sales - Returns = Expected Closing
    $expectedClosing = $openingStock + $pOn - $sOn - $netRetOn;
    $variance = $actualClosing - $expectedClosing;
    $isMismatch = ($variance !== 0) || ($actualClosing !== $batchClosing);

    if ($isMismatch) {
        $mismatchCount++;
    } else {
        $matchedCount++;
    }
    $totalSalesDay += $sOn;
    $totalPurchasesDay += $pOn;

    $reconRows[] = [
        'med_id' => $mid,
        'med_name' => $m['med_name'],
        'location_rack' => $m['location_rack'],
        'drug_schedule' => $m['drug_schedule'],
        'requires_rx' => (int)$m['requires_rx'],
        'opening' => $openingStock,
        'opening_source' => $openingSource,
        'purchases' => $pOn,
        'sales' => $sOn,
        'returns' => $netRetOn,
        'supplier_returns' => $srOn,
        'customer_returns' => $crOn,
        'expected_closing' => $expectedClosing,
        'actual_closing' => $actualClosing,
        'batch_closing' => $batchClosing,
        'variance' => $variance,
        'is_mismatch' => $isMismatch,
    ];
}

if ($exportMode === 'csv' && $error === '') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="controlled-reconciliation-' . $reconDate . '.csv"');
    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        $write = function (array $cols) use ($out): void {
            fputcsv($out, array_map('csv_safe_cell', $cols));
        };
        $write(['Pharmacy', $settings['pharmacy_name'], 'Reconciliation Date', $reconDate, 'Scope', $scope]);
        $write([]);
        $write(['Med ID', 'Medicine', 'Schedule', 'Opening Stock', 'Purchases (+)', 'Sales (-)', 'Net Returns (-)', 'Expected Closing', 'Actual System Stock', 'Batch Ledger Stock', 'Variance', 'Status']);
        foreach ($reconRows as $rr) {
            $write([
                $rr['med_id'],
                $rr['med_name'],
                $rr['drug_schedule'],
                $rr['opening'],
                $rr['purchases'],
                $rr['sales'],
                $rr['returns'],
                $rr['expected_closing'],
                $rr['actual_closing'],
                $rr['batch_closing'],
                $rr['variance'],
                $rr['is_mismatch'] ? 'MISMATCH' : 'MATCHED',
            ]);
        }
        fclose($out);
    }
    $conn->close();
    exit();
}

$csvHref = 'controlled-reconciliation.php?export=csv&date=' . rawurlencode($reconDate) . '&scope=' . rawurlencode($scope);
$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="h1-register.php" class="btn btn-secondary btn-sm">' . icon('file-text', 15) . '<span>H1 Register</span></a>'
    . '<a href="' . e($csvHref) . '" class="btn btn-primary btn-sm">' . icon('download', 15) . '<span>Export CSV</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Sheet</span></button>'
    . '</div>';
render_page_start('Controlled-Drug Daily Reconciliation', $auth['role'], $auth['label'], 'Opening Stock + Purchases − Sales − Returns = Closing Stock verification with mismatch alerts', $headerBtn);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="get" action="controlled-reconciliation.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="recon-date">Reconciliation Date</label>
      <input type="date" id="recon-date" name="date" value="<?= e($reconDate) ?>" required>
    </div>
    <div class="form-field">
      <label for="recon-scope">Schedule Scope</label>
      <select id="recon-scope" name="scope">
        <option value="controlled"<?= $scope === 'controlled' ? ' selected' : '' ?>>Controlled Register Drugs (H1 / X / NDPS)</option>
        <option value="all_rx"<?= $scope === 'all_rx' ? ' selected' : '' ?>>All Prescription Schedules (H / H1 / X / NDPS)</option>
      </select>
    </div>
    <div class="form-field" style="flex-direction: row; gap: 0.5rem; flex-wrap: wrap;">
      <button type="submit" class="btn btn-primary">Run Reconciliation</button>
      <a class="btn btn-ghost btn-sm" href="controlled-reconciliation.php?date=<?= e(date('Y-m-d')) ?>&scope=<?= e($scope) ?>">Today</a>
      <a class="btn btn-ghost btn-sm" href="controlled-reconciliation.php?date=<?= e(date('Y-m-d', strtotime('-1 day'))) ?>&scope=<?= e($scope) ?>">Yesterday</a>
    </div>
  </form>
</section>

<section class="kpi-grid" aria-label="Reconciliation summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Controlled SKUs Checked</div>
      <div class="kpi-value"><?= count($reconRows) ?></div>
      <div class="kpi-sub">For <?= e($reconDate) ?></div>
    </div>
    <span class="kpi-icon"><?= icon('pill', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Day Movements</div>
      <div class="kpi-value">+<?= $totalPurchasesDay ?> / &minus;<?= $totalSalesDay ?></div>
      <div class="kpi-sub">Purchased / Dispensed units</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('layers', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Matched SKUs</div>
      <div class="kpi-value"><?= $matchedCount ?></div>
      <div class="kpi-sub">Zero variance</div>
    </div>
    <span class="kpi-icon"><?= icon('check', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Stock Mismatches</div>
      <div class="kpi-value" style="color: <?= $mismatchCount > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= $mismatchCount ?></div>
      <div class="kpi-sub"><?= $mismatchCount > 0 ? 'Investigate variance immediately' : 'All balances reconciled' ?></div>
    </div>
    <span class="kpi-icon <?= $mismatchCount > 0 ? 'is-danger' : '' ?>"><?= icon('alert', 22) ?></span>
  </div>
</section>

<section class="card">
  <div class="table-toolbar no-print">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="recon-search" placeholder="Filter controlled drugs..." aria-label="Filter reconciliation table" data-table-filter="recon-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="filter-chips" data-filter-group="recon-table" role="group" aria-label="Filter by reconciliation status">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="mismatch" aria-pressed="false">Mismatches (<?= $mismatchCount ?>)</button>
      <button type="button" class="chip-btn" data-filter-value="matched" aria-pressed="false">Matched</button>
    </div>
    <div class="toolbar-meta">
      <span data-row-count="recon-table"><?= count($reconRows) ?> record<?= count($reconRows) === 1 ? '' : 's' ?></span>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Daily controlled drug stock reconciliation">
    <table class="data-table" id="recon-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>Controlled Drug</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>Opening</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>+ Purchases</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>&minus; Sales</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>&minus; Returns</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>= Expected Closing</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>Actual Closing</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="recon-table" command="--sort" aria-description="Sortable"><span>Batch Total</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Status / Variance</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($reconRows)): ?>
          <tr data-empty-row><td colspan="9" class="empty-state">No controlled medicines configured in inventory.</td></tr>
        <?php else: ?>
          <?php foreach ($reconRows as $rr): ?>
            <tr data-status="<?= $rr['is_mismatch'] ? 'mismatch' : 'matched' ?>"<?= $rr['is_mismatch'] ? ' class="recon-mismatch-row"' : '' ?>>
              <td>
                <strong><?= e($rr['med_name']) ?></strong>
                <?= drug_schedule_badge_html((string)$rr['drug_schedule'], (int)$rr['requires_rx'] === 1) ?>
                <div class="field-hint"><?= e($rr['location_rack']) ?> &bull; Base: <?= e($rr['opening_source']) ?></div>
              </td>
              <td class="num" data-value="<?= $rr['opening'] ?>"><?= $rr['opening'] ?></td>
              <td class="num" data-value="<?= $rr['purchases'] ?>">+<?= $rr['purchases'] ?></td>
              <td class="num" data-value="<?= $rr['sales'] ?>">&minus;<?= $rr['sales'] ?></td>
              <td class="num" data-value="<?= $rr['returns'] ?>">
                <?= $rr['returns'] >= 0 ? ('&minus;' . $rr['returns']) : ('+' . abs($rr['returns'])) ?>
                <?php if ($rr['supplier_returns'] > 0 || $rr['customer_returns'] > 0): ?>
                  <div class="field-hint">Sup:<?= $rr['supplier_returns'] ?> / Cust:<?= $rr['customer_returns'] ?></div>
                <?php endif; ?>
              </td>
              <td class="num" data-value="<?= $rr['expected_closing'] ?>"><strong><?= $rr['expected_closing'] ?></strong></td>
              <td class="num" data-value="<?= $rr['actual_closing'] ?>"><strong><?= $rr['actual_closing'] ?></strong></td>
              <td class="num" data-value="<?= $rr['batch_closing'] ?>"><?= $rr['batch_closing'] ?></td>
              <td>
                <?php if ($rr['is_mismatch']): ?>
                  <span class="badge badge-danger">
                    Mismatch (<?= ($rr['variance'] >= 0 ? '+' : '') . $rr['variance'] ?>)
                  </span>
                <?php else: ?>
                  <span class="badge badge-success">Matched</span>
                <?php endif; ?>
              </td>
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
