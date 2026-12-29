<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$defaultExpiryDays = max(1, (int)($settings['expiry_alert_days'] ?? 180));
$expiryDays = max(1, min(1095, (int)($_GET['days'] ?? $defaultExpiryDays)));

// 1. Live Batch-Level "Return to Supplier" Suggestions (active stock expiring within N days)
$returnSuggestions = [];
$totalAtRiskValue = 0.0;
$stmtBat = $conn->prepare(
    'SELECT b.batch_id, b.med_id, b.sup_id, b.batch_no, b.mfg_date, b.exp_date, b.batch_qty, b.unit_cost,
            DATEDIFF(b.exp_date, CURDATE()) AS days_left,
            m.med_name, m.location_rack, m.med_price,
            s.sup_name
     FROM med_batches b
     INNER JOIN meds m ON m.med_id = b.med_id
     LEFT JOIN suppliers s ON s.sup_id = b.sup_id
     WHERE b.batch_qty > 0
       AND b.exp_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
     ORDER BY b.exp_date ASC, b.batch_id ASC'
);
if ($stmtBat) {
    $stmtBat->bind_param('i', $expiryDays);
    $stmtBat->execute();
    $resBat = $stmtBat->get_result();
    while ($r = $resBat->fetch_assoc()) {
        $uCost = (float)$r['unit_cost'] > 0 ? (float)$r['unit_cost'] : round((float)$r['med_price'] * 0.65, 2);
        $creditVal = round((int)$r['batch_qty'] * $uCost, 2);
        $r['est_credit'] = $creditVal;
        $totalAtRiskValue = round($totalAtRiskValue + $creditVal, 2);
        $returnSuggestions[] = $r;
    }
    $stmtBat->close();
}

// 2. Historical Purchase-Level Expiry Log
$rows = [];
$stmtExp = $conn->prepare(
    'SELECT p_id, sup_id, med_id, p_qty, p_cost, pur_date, mfg_date, exp_date
     FROM purchase
     WHERE exp_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
     ORDER BY exp_date ASC'
);
if ($stmtExp) {
    $stmtExp->bind_param('i', $expiryDays);
    $stmtExp->execute();
    $res = $stmtExp->get_result();
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $stmtExp->close();
}

$medNames = [];
if ($mRes = $conn->query('SELECT med_id, med_name FROM meds')) {
    while ($m = $mRes->fetch_assoc()) {
        $medNames[(int)$m['med_id']] = $m['med_name'];
    }
}
$supNames = [];
if ($sRes = $conn->query('SELECT sup_id, sup_name FROM suppliers')) {
    while ($s = $sRes->fetch_assoc()) {
        $supNames[(int)$s['sup_id']] = $s['sup_name'];
    }
}

$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="returns.php" class="btn btn-secondary btn-sm">' . icon('repeat', 15) . '<span>Returns &amp; Refunds</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 16) . '<span>Print Report</span></button>'
    . '</div>';
render_page_start('Expiring Stock & Supplier Return Suggestions', 'admin', (string)$_SESSION['user'], 'Batches expired or expiring within the next ' . $expiryDays . ' days with 1-click Return to Supplier', $headerBtn);
?>

<!-- Window Filter -->
<section class="card no-print" style="margin-block-end: 1.25rem;">
  <form method="get" action="expiryreport.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="exp-days">Expiry Lookahead Window (Days)</label>
      <input type="number" id="exp-days" name="days" min="1" max="1095" value="<?= (int)$expiryDays ?>">
    </div>
    <div class="form-field" style="flex-direction:row;gap:0.45rem;flex-wrap:wrap;align-items:center;">
      <button type="submit" class="btn btn-primary">Apply Window</button>
      <?php foreach ([30, 60, 90, 180] as $dOpt): ?>
        <a href="expiryreport.php?days=<?= $dOpt ?>" class="btn btn-sm <?= $expiryDays === $dOpt ? 'btn-primary' : 'btn-ghost' ?>"><?= $dOpt ?>d</a>
      <?php endforeach; ?>
    </div>
  </form>
</section>

<!-- Return-to-Supplier Suggestions (Live med_batches with qty > 0) -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Return to Supplier Suggestions (<?= count($returnSuggestions) ?> batch<?= count($returnSuggestions) === 1 ? '' : 'es' ?>)</h2>
      <p class="card-subtitle">Active shelf batches expiring within <?= (int)$expiryDays ?> days. Estimated credit value: <strong><?= e(format_currency($totalAtRiskValue)) ?></strong>.</p>
    </div>
    <span class="badge badge-warning">1-Click Supplier Return</span>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Return to supplier suggestions">
    <table class="data-table" id="return-supplier-table" data-sortable>
      <thead>
        <tr>
          <th scope="col">Medicine &amp; Batch</th>
          <th scope="col">Supplier</th>
          <th scope="col">Expiry Date</th>
          <th scope="col">Qty on Shelf</th>
          <th scope="col">Est. Credit Value</th>
          <th scope="col" class="no-print">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($returnSuggestions)): ?>
          <tr><td colspan="6" class="empty-state">No active shelf batches are expiring within <?= (int)$expiryDays ?> days.</td></tr>
        <?php else:
          $today = date('Y-m-d');
          foreach ($returnSuggestions as $bs):
            $isExp = ($bs['exp_date'] <= $today);
            $dLeft = (int)$bs['days_left'];
            $reasonMsg = $isExp
                ? ('Expired batch ' . $bs['batch_no'] . ' (expired ' . $bs['exp_date'] . ') returned to supplier')
                : ('Near-expiry batch ' . $bs['batch_no'] . ' (expires ' . $bs['exp_date'] . ', ' . $dLeft . 'd left) returned to supplier');
        ?>
          <tr>
            <td>
              <a href="med-view.php?id=<?= (int)$bs['med_id'] ?>"><strong><?= e($bs['med_name']) ?></strong></a>
              <div class="field-hint">Batch: <code><?= e($bs['batch_no']) ?></code> &bull; Rack: <?= e($bs['location_rack']) ?></div>
            </td>
            <td><?= e($bs['sup_name'] ?: 'Unspecified Supplier') ?></td>
            <td>
              <span class="badge <?= $isExp ? 'badge-danger' : 'badge-warning' ?>">
                <?= e($bs['exp_date']) ?> (<?= $isExp ? 'Expired' : ($dLeft . 'd left') ?>)
              </span>
            </td>
            <td class="num"><strong><?= (int)$bs['batch_qty'] ?></strong> units</td>
            <td class="num"><strong><?= e(format_currency($bs['est_credit'])) ?></strong></td>
            <td class="no-print">
              <form method="post" action="returns.php" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="return_type" value="Supplier">
                <input type="hidden" name="med_id" value="<?= (int)$bs['med_id'] ?>">
                <input type="hidden" name="sup_id" value="<?= (int)($bs['sup_id'] ?? 0) ?>">
                <input type="hidden" name="batch_no" value="<?= e($bs['batch_no']) ?>">
                <input type="hidden" name="return_qty" value="<?= (int)$bs['batch_qty'] ?>">
                <input type="hidden" name="refund_amount" value="<?= e(number_format((float)$bs['est_credit'], 2, '.', '')) ?>">
                <input type="hidden" name="reason" value="<?= e($reasonMsg) ?>">
                <button type="submit" name="add_return" value="1" class="btn btn-sm btn-primary">
                  <?= icon('repeat', 14) ?><span>Return to Supplier</span>
                </button>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Purchase Expiry History -->
<section class="card">
  <div class="card-header">
    <h2 class="card-title">Purchase Register — Expiring Batches</h2>
  </div>
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="expiry-search" placeholder="Filter by batch, supplier, or medicine..." aria-label="Filter expiring batches" data-table-filter="expiry-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="filter-chips" data-filter-group="expiry-table" role="group" aria-label="Filter by expiry status">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="expired" aria-pressed="false">Expired</button>
      <button type="button" class="chip-btn" data-filter-value="soon" aria-pressed="false">Expiring Soon</button>
    </div>
    <div class="toolbar-meta">
      <span data-row-count="expiry-table"><?= count($rows) ?> batch<?= count($rows) === 1 ? '' : 'es' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="expiry-table" data-export-name="expiry-report.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="expiry-caption">
    <table class="data-table" id="expiry-table" data-sortable>
      <caption id="expiry-caption" class="visually-hidden">Stock expiring within <?= (int)$expiryDays ?> days</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Purchase ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Medicine</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Qty</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Cost</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Purchased</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Mfg Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Expiry Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="8" class="empty-state">No purchase batches are expiring within <?= (int)$expiryDays ?> days.</td></tr>
        <?php else: ?>
          <?php
          $today = date('Y-m-d');
          foreach ($rows as $row):
            $isExpired = $row['exp_date'] <= $today;
            $medLabel = $medNames[(int)$row['med_id']] ?? ('Medicine #' . $row['med_id']);
            $supLabel = $supNames[(int)$row['sup_id']] ?? ('Supplier #' . $row['sup_id']);
          ?>
            <tr data-status="<?= $isExpired ? 'expired' : 'soon' ?>">
              <td class="num" data-value="<?= (int)$row['p_id'] ?>">#<?= (int)$row['p_id'] ?></td>
              <td><?= e($supLabel) ?></td>
              <td><strong><?= e($medLabel) ?></strong></td>
              <td class="num" data-value="<?= (int)$row['p_qty'] ?>"><?= (int)$row['p_qty'] ?></td>
              <td class="num" data-value="<?= (float)$row['p_cost'] ?>"><?= e(format_currency($row['p_cost'])) ?></td>
              <td class="num"><?= e($row['pur_date']) ?></td>
              <td class="num"><?= e($row['mfg_date']) ?></td>
              <td class="num">
                <span class="badge <?= $isExpired ? 'badge-danger' : 'badge-warning' ?>">
                  <?= e($row['exp_date']) ?> (<?= $isExpired ? 'Expired' : 'Expiring Soon' ?>)
                </span>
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
