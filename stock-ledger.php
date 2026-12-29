<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/stock_helpers.php';

$actor = require_authenticated($conn);
$isAdmin = (bool)$actor['is_admin'];
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);

// Load medicines for selector
$meds = [];
if ($mRes = $conn->query('SELECT med_id, med_name, med_qty, location_rack FROM meds ORDER BY med_name ASC')) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
    }
}

$medId = (int)($_GET['med_id'] ?? 0);
if ($medId <= 0 && !empty($meds)) {
    $medId = (int)$meds[0]['med_id'];
}
$batchFilter = trim((string)($_GET['batch_no'] ?? ''));
$exportMode = trim((string)($_GET['export'] ?? ''));

// Load batches for selected medicine
$medBatches = [];
if ($medId > 0) {
    $stmtB = $conn->prepare('SELECT batch_id, batch_no, exp_date, batch_qty FROM med_batches WHERE med_id = ? ORDER BY exp_date ASC');
    if ($stmtB) {
        $stmtB->bind_param('i', $medId);
        $stmtB->execute();
        $resB = $stmtB->get_result();
        while ($br = $resB->fetch_assoc()) {
            $medBatches[] = $br;
        }
        $stmtB->close();
    }
}

$ledgerData = $medId > 0
    ? build_stock_ledger($conn, $medId, $batchFilter)
    : ['medicine' => null, 'entries' => [], 'opening_balance' => 0, 'closing_balance' => 0, 'system_qty' => 0];

// Server-side formula-safe CSV export
if ($exportMode === 'csv' && $ledgerData['medicine']) {
    $filename = 'stock-ledger-med-' . $medId . ($batchFilter !== '' ? ('-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $batchFilter)) : '') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        $writeRow = function (array $cols) use ($out): void {
            fputcsv($out, array_map('csv_safe_cell', $cols));
        };
        $writeRow(['Medicine', $ledgerData['medicine']['med_name'], 'Batch Filter', $batchFilter !== '' ? $batchFilter : 'All', 'System Stock', $ledgerData['system_qty']]);
        $writeRow([]);
        $writeRow(['Timestamp', 'Movement Type', 'Reference', 'Batch', 'Details', 'Qty Change', 'Running Balance']);
        foreach ($ledgerData['entries'] as $ev) {
            $writeRow([
                $ev['ts'],
                $ev['type'],
                $ev['ref'],
                $ev['batch_no'],
                $ev['detail'],
                ($ev['qty_delta'] > 0 ? '+' : '') . $ev['qty_delta'],
                $ev['running_balance'],
            ]);
        }
        fclose($out);
    }
    $conn->close();
    exit();
}

$csvHref = 'stock-ledger.php?export=csv&med_id=' . (int)$medId . ($batchFilter !== '' ? '&batch_no=' . rawurlencode($batchFilter) : '');
$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="' . e($csvHref) . '" class="btn btn-primary btn-sm">' . icon('download', 15) . '<span>Export CSV</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Ledger</span></button>'
    . '</div>';

render_page_start(
    'Stock Ledger',
    $actor['role'],
    $actor['label'],
    'Chronological movement ledger (purchases, sales, returns, adjustments, transfers) with running balance',
    $headerActions
);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <form method="get" action="stock-ledger.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="med_id">Select Medicine</label>
      <select id="med_id" name="med_id" required>
        <?php foreach ($meds as $m): ?>
          <option value="<?= (int)$m['med_id'] ?>"<?= (int)$m['med_id'] === $medId ? ' selected' : '' ?>>
            #<?= (int)$m['med_id'] ?> &mdash; <?= e($m['med_name']) ?> (System: <?= (int)$m['med_qty'] ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-field">
      <label for="batch_no">Batch Filter (Optional)</label>
      <select id="batch_no" name="batch_no">
        <option value="">All Batches (Full Medicine Ledger)</option>
        <?php foreach ($medBatches as $b): ?>
          <option value="<?= e($b['batch_no']) ?>"<?= $batchFilter === (string)$b['batch_no'] ? ' selected' : '' ?>>
            <?= e($b['batch_no']) ?> &mdash; Qty: <?= (int)$b['batch_qty'] ?> (Exp: <?= e($b['exp_date']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-field">
      <button type="submit" class="btn btn-primary"><?= icon('search', 16) ?><span>Load Ledger</span></button>
    </div>
  </form>
</section>

<?php if ($ledgerData['medicine']):
  $mInfo = $ledgerData['medicine'];
  $balanced = ((int)$ledgerData['closing_balance'] === (int)$ledgerData['system_qty']);
?>
  <section class="kpi-grid" aria-label="Stock ledger balance summary" style="margin-block-end: 1.25rem;">
    <article class="kpi-card">
      <div>
        <div class="kpi-label">Opening / Baseline Stock</div>
        <div class="kpi-value"><?= (int)$ledgerData['opening_balance'] ?></div>
        <div class="kpi-sub"><?= e($mInfo['med_name']) ?></div>
      </div>
      <span class="kpi-icon"><?= icon('layers', 22) ?></span>
    </article>
    <article class="kpi-card">
      <div>
        <div class="kpi-label">Ledger Closing Balance</div>
        <div class="kpi-value"><?= (int)$ledgerData['closing_balance'] ?></div>
        <div class="kpi-sub"><?= count($ledgerData['entries']) ?> ledger entries</div>
      </div>
      <span class="kpi-icon is-info"><?= icon('history', 22) ?></span>
    </article>
    <article class="kpi-card">
      <div>
        <div class="kpi-label">Current System Stock</div>
        <div class="kpi-value"><?= (int)$ledgerData['system_qty'] ?></div>
        <div class="kpi-sub">
          <span class="badge <?= $balanced ? 'badge-success' : 'badge-danger' ?>">
            <?= $balanced ? 'Reconciled (Exact Match)' : 'Variance Detected' ?>
          </span>
        </div>
      </div>
      <span class="kpi-icon"><?= icon('check', 22) ?></span>
    </article>
  </section>

  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Chronological Movements &mdash; <?= e($mInfo['med_name']) ?></h2>
        <p class="card-subtitle">
          Rack: <?= e($mInfo['location_rack']) ?> &bull;
          <?= $batchFilter !== '' ? ('Filtered to Batch ' . e($batchFilter)) : 'All Batches Combined' ?>
        </p>
      </div>
      <a href="med-view.php?id=<?= (int)$mInfo['med_id'] ?>" class="btn btn-ghost btn-sm no-print">Medicine Profile</a>
    </div>

    <div class="table-wrapper" tabindex="0" role="region" aria-label="Stock ledger entries">
      <table class="data-table" id="stock-ledger-table">
        <thead>
          <tr>
            <th scope="col">Date / Time</th>
            <th scope="col">Type</th>
            <th scope="col">Reference</th>
            <th scope="col">Batch</th>
            <th scope="col">Details</th>
            <th scope="col">In / Out</th>
            <th scope="col">Running Balance</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ledgerData['entries'] as $ev):
            $delta = (int)$ev['qty_delta'];
          ?>
            <tr>
              <td class="num"><?= e($ev['ts']) ?></td>
              <td><span class="badge <?= e($ev['badge']) ?>"><?= e($ev['type']) ?></span></td>
              <td><strong><?= e($ev['ref']) ?></strong></td>
              <td><code><?= e($ev['batch_no']) ?></code></td>
              <td><?= e($ev['detail']) ?></td>
              <td class="num">
                <?php if ($ev['type'] === 'Transfer'): ?>
                  <span class="field-hint">0 (<?= (int)($ev['transfer_qty'] ?? 0) ?> moved)</span>
                <?php elseif ($delta > 0): ?>
                  <span class="badge badge-success">+<?= $delta ?></span>
                <?php elseif ($delta < 0): ?>
                  <span class="badge badge-danger"><?= $delta ?></span>
                <?php else: ?>
                  <span class="field-hint">0</span>
                <?php endif; ?>
              </td>
              <td class="num"><strong><?= (int)$ev['running_balance'] ?></strong></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
