<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/supplier_helpers.php';

require_admin();
ensure_supplier_finance_schema($conn);

$threshold = isset($_GET['threshold']) ? (float)$_GET['threshold'] : 10.0;
if ($threshold < 1.0) {
    $threshold = 1.0;
} elseif ($threshold > 100.0) {
    $threshold = 100.0;
}

$intel = compute_purchase_price_intelligence($conn, $threshold);
$bestSuppliers = $intel['best_suppliers'];
$priceAlerts = $intel['price_alerts'];
$history = $intel['history'];

$multiSupCount = 0;
foreach ($bestSuppliers as $bs) {
    if ((int)$bs['supplier_count'] > 1) {
        $multiSupCount++;
    }
}

$headerActions = '<a href="grn.php" class="btn btn-primary btn-sm">' . icon('package', 15) . '<span>Receive GRN</span></a> '
    . '<a href="supplier-view.php" class="btn btn-secondary btn-sm">' . icon('truck', 15) . '<span>Supplier Ratings</span></a>';

render_page_start('Purchase Price Intelligence', 'admin', (string)$_SESSION['user'], 'Purchase price history per medicine & supplier, best-supplier comparison, and price-increase alerts', $headerActions);
?>

<div class="stats-grid" style="margin-bottom:1.25rem;">
  <div class="stat-card">
    <div class="stat-label">Medicines Priced</div>
    <div class="stat-value"><?= count($bestSuppliers) ?></div>
    <div class="stat-sub"><?= $multiSupCount ?> compared across multiple suppliers</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Price-Increase Alerts (&gt;<?= e(rtrim(rtrim(number_format($threshold, 1, '.', ''), '0'), '.')) ?>%)</div>
    <div class="stat-value" style="color:<?= !empty($priceAlerts) ? 'var(--danger)' : 'var(--success)' ?>;"><?= count($priceAlerts) ?></div>
    <div class="stat-sub">Rate jumps detected</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Historical Purchase Lines</div>
    <div class="stat-value"><?= count($history) ?></div>
    <div class="stat-sub">GRNs &amp; direct purchases</div>
  </div>
</div>

<section class="card" style="margin-bottom:1.25rem;">
  <div class="card-header">
    <div>
      <h2>Price-Increase Alerts (&gt;<?= e(rtrim(rtrim(number_format($threshold, 1, '.', ''), '0'), '.')) ?>%)</h2>
      <p class="card-subtitle">Automatically flags any medicine whose latest supplier purchase rate increased above the configured threshold.</p>
    </div>
    <form method="get" action="purchase-price-history.php" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;">
      <label for="threshold" style="font-size:.875rem;font-weight:600;">Alert Threshold (%):</label>
      <input type="number" id="threshold" name="threshold" value="<?= e(number_format($threshold, 1, '.', '')) ?>" min="1" max="100" step="0.5" style="width:90px;">
      <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
    </form>
  </div>

  <?php if (empty($priceAlerts)): ?>
    <div class="alert alert-success" style="margin:0;">
      <span>No supplier price jumps exceeded <strong><?= e(number_format($threshold, 1)) ?>%</strong> across recorded purchase history.</span>
    </div>
  <?php else: ?>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Price increase alerts">
      <table class="data-table">
        <thead>
          <tr>
            <th>Medicine</th>
            <th>Supplier</th>
            <th class="num">Previous Rate</th>
            <th class="num">New Rate</th>
            <th class="num">Increase %</th>
            <th>Source</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($priceAlerts as $al): ?>
            <tr>
              <td><a href="med-view.php?id=<?= (int)$al['med_id'] ?>"><strong><?= e($al['med_name']) ?></strong></a></td>
              <td><a href="supplier-ledger.php?sup_id=<?= (int)$al['sup_id'] ?>"><?= e($al['sup_name']) ?></a></td>
              <td class="num"><?= format_currency((float)$al['old_rate']) ?> <small class="text-muted">(<?= e($al['prev_date']) ?>)</small></td>
              <td class="num"><strong><?= format_currency((float)$al['new_rate']) ?></strong> <small class="text-muted">(<?= e($al['new_date']) ?>)</small></td>
              <td class="num"><span class="badge badge-danger">+<?= e(number_format((float)$al['increase_pct'], 1)) ?>%</span></td>
              <td><?= e($al['source_ref']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="card" style="margin-bottom:1.25rem;">
  <div class="card-header">
    <div>
      <h2>Best Supplier Comparison</h2>
      <p class="card-subtitle">Compares latest effective unit cost (including free scheme quantities) across suppliers per medicine.</p>
    </div>
  </div>

  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="best-sup-search" placeholder="Filter medicines or suppliers..." aria-label="Filter best supplier comparison" data-table-filter="best-supplier-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="best-supplier-table"><?= count($bestSuppliers) ?> medicine<?= count($bestSuppliers) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="best-supplier-table" data-export-name="best-supplier-comparison.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Best supplier comparison">
    <table class="data-table" id="best-supplier-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="best-supplier-table" command="--sort"><span>Medicine</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="best-supplier-table" command="--sort"><span>Best Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number" class="num"><button type="button" class="sort-btn" commandfor="best-supplier-table" command="--sort"><span>Best Effective Cost</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number" class="num">Highest Cost</th>
          <th scope="col" data-type="number" class="num"><button type="button" class="sort-btn" commandfor="best-supplier-table" command="--sort"><span>Savings Spread</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">All Supplier Quotes (Latest)</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($bestSuppliers)): ?>
          <tr data-empty-row><td colspan="6" class="empty-state">No purchase price data available yet. Record a GRN or purchase to compare suppliers.</td></tr>
        <?php else: ?>
          <?php foreach ($bestSuppliers as $bs): ?>
            <tr>
              <td><a href="med-view.php?id=<?= (int)$bs['med_id'] ?>"><strong><?= e($bs['med_name']) ?></strong></a></td>
              <td>
                <span class="badge badge-success"><?= e($bs['best_sup_name']) ?></span>
              </td>
              <td class="num" data-value="<?= number_format((float)$bs['best_rate'], 2, '.', '') ?>"><strong><?= format_currency((float)$bs['best_rate']) ?></strong></td>
              <td class="num" data-value="<?= number_format((float)$bs['highest_rate'], 2, '.', '') ?>"><?= format_currency((float)$bs['highest_rate']) ?></td>
              <td class="num" data-value="<?= number_format((float)$bs['savings_pct'], 1, '.', '') ?>">
                <?php if ((float)$bs['savings_pct'] > 0): ?>
                  <span class="badge badge-info">Save <?= e(number_format((float)$bs['savings_pct'], 1)) ?>%</span>
                <?php else: ?>
                  <span class="text-muted">Single Quote</span>
                <?php endif; ?>
              </td>
              <td>
                <?php
                $quoteParts = [];
                foreach ($bs['offers'] as $of) {
                    $quoteParts[] = e($of['sup_name']) . ': ' . format_currency((float)$of['effective_cost']) . ' (' . e($of['tx_date']) . ')';
                }
                echo implode(' &nbsp;&bull;&nbsp; ', $quoteParts);
                ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<section class="card">
  <div class="card-header">
    <div>
      <h2>Chronological Purchase Price History</h2>
      <p class="card-subtitle">Complete audit of supplier purchase rates and scheme-adjusted effective unit costs.</p>
    </div>
  </div>

  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="price-hist-search" placeholder="Filter by medicine, supplier, date, or GRN..." aria-label="Filter purchase price history" data-table-filter="price-history-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="price-history-table"><?= count($history) ?> record<?= count($history) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="price-history-table" data-export-name="purchase-price-history.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Purchase price history">
    <table class="data-table" id="price-history-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="price-history-table" command="--sort"><span>Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="price-history-table" command="--sort"><span>Medicine</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="price-history-table" command="--sort"><span>Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number" class="num"><button type="button" class="sort-btn" commandfor="price-history-table" command="--sort"><span>Purchase Rate</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number" class="num"><button type="button" class="sort-btn" commandfor="price-history-table" command="--sort"><span>Effective Cost</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number" class="num">Qty</th>
          <th scope="col">Reference</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($history)): ?>
          <tr data-empty-row><td colspan="7" class="empty-state">No purchase price history recorded yet.</td></tr>
        <?php else: ?>
          <?php foreach ($history as $h): ?>
            <tr>
              <td><?= e($h['tx_date']) ?></td>
              <td><a href="med-view.php?id=<?= (int)$h['med_id'] ?>"><strong><?= e($h['med_name']) ?></strong></a></td>
              <td><a href="supplier-ledger.php?sup_id=<?= (int)$h['sup_id'] ?>"><?= e($h['sup_name']) ?></a></td>
              <td class="num" data-value="<?= number_format((float)$h['unit_rate'], 2, '.', '') ?>"><?= format_currency((float)$h['unit_rate']) ?></td>
              <td class="num" data-value="<?= number_format((float)$h['effective_cost'], 2, '.', '') ?>"><strong><?= format_currency((float)$h['effective_cost']) ?></strong></td>
              <td class="num" data-value="<?= (int)$h['qty'] ?>"><?= (int)$h['qty'] ?></td>
              <td><?= e($h['source_ref']) ?></td>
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
