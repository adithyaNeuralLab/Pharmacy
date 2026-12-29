<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/supplier_helpers.php';

require_admin();
ensure_supplier_finance_schema($conn);

$rows = [];
$res = $conn->query('SELECT sup_id, sup_name, sup_add, sup_phno, sup_mail FROM suppliers ORDER BY sup_id ASC');
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $res->free();
}

$ratings = compute_supplier_ratings($conn);

$headerBtn = '<a href="grn.php" class="btn btn-secondary btn-sm">' . icon('package', 15) . '<span>GRN &amp; Bills</span></a> '
    . '<a href="supplier-payments.php" class="btn btn-secondary btn-sm">' . icon('receipt', 15) . '<span>Payments</span></a> '
    . '<a href="purchase-price-history.php" class="btn btn-secondary btn-sm">' . icon('chart', 15) . '<span>Price Intel</span></a> '
    . '<a href="supplier-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Supplier</span></a>';
render_page_start('Suppliers', 'admin', (string)$_SESSION['user'], 'Manage pharmaceutical distributors, objective performance ratings, and payables', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="supplier-search" placeholder="Filter suppliers by name, address, phone, or email..." aria-label="Filter suppliers" data-table-filter="suppliers-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="suppliers-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="suppliers-table" data-export-name="suppliers.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="suppliers-caption">
    <table class="data-table" id="suppliers-table" data-sortable>
      <caption id="suppliers-caption" class="visually-hidden">Suppliers directory with performance ratings and payables</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Company Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Contact</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Rating</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number" class="num"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Outstanding</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="6" class="empty-state">No suppliers registered yet. <a href="supplier-add.php">Add a supplier</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $sid = (int)$row['sup_id'];
            $rt = $ratings[$sid] ?? [
                'overall_stars' => 5.0,
                'on_time_pct' => 100.0,
                'rejection_pct' => 0.0,
                'price_score_pct' => 100.0,
                'outstanding' => 0.0,
            ];
            $stars = (float)$rt['overall_stars'];
            $starBadge = $stars >= 4.2 ? 'badge-success' : ($stars >= 3.0 ? 'badge-warning' : 'badge-danger');
            $outAmt = (float)$rt['outstanding'];
          ?>
            <tr>
              <td class="num" data-value="<?= $sid ?>">#<?= $sid ?></td>
              <td>
                <strong><?= e($row['sup_name']) ?></strong>
                <div class="text-muted" style="font-size:.82rem;"><?= e($row['sup_add']) ?></div>
              </td>
              <td>
                <div class="num"><?= e($row['sup_phno']) ?></div>
                <div class="text-muted" style="font-size:.82rem;"><?= e($row['sup_mail']) ?></div>
              </td>
              <td data-value="<?= number_format($stars, 1, '.', '') ?>">
                <span class="badge <?= $starBadge ?>" title="Weighted: 40% Delivery On-Time, 30% Non-Rejection Quality, 30% Price Competitiveness">
                  &#9733; <?= e(number_format($stars, 1)) ?> / 5.0
                </span>
                <div class="text-muted" style="font-size:.76rem;margin-top:.2rem;">
                  On-time <?= e(number_format((float)$rt['on_time_pct'], 0)) ?>% &bull;
                  Rej <?= e(number_format((float)$rt['rejection_pct'], 1)) ?>% &bull;
                  Price <?= e(number_format((float)$rt['price_score_pct'], 0)) ?>%
                </div>
              </td>
              <td class="num" data-value="<?= number_format($outAmt, 2, '.', '') ?>">
                <a href="supplier-ledger.php?sup_id=<?= $sid ?>">
                  <?php if ($outAmt > 0.005): ?>
                    <strong style="color:var(--warning);"><?= format_currency($outAmt) ?></strong>
                  <?php else: ?>
                    <span class="text-muted"><?= format_currency(0.0) ?></span>
                  <?php endif; ?>
                </a>
              </td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-secondary" href="supplier-ledger.php?sup_id=<?= $sid ?>" aria-label="Ledger for <?= e($row['sup_name']) ?>">
                    <?= icon('history', 14) ?><span>Ledger</span>
                  </a>
                  <a class="btn btn-sm btn-primary" href="supplier-payments.php?sup_id=<?= $sid ?>" aria-label="Pay <?= e($row['sup_name']) ?>">
                    <?= icon('receipt', 14) ?><span>Pay</span>
                  </a>
                  <a class="btn btn-sm btn-success-soft" href="supplier-update.php?id=<?= $sid ?>" aria-label="Edit <?= e($row['sup_name']) ?>">
                    <?= icon('edit', 14) ?><span>Edit</span>
                  </a>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="supplier-delete.php"
                          data-delete-label="<?= e($row['sup_name']) ?>"
                          data-delete-params="<?= e(json_encode(['id' => $sid])) ?>"
                          aria-label="Delete <?= e($row['sup_name']) ?>">
                    <?= icon('trash', 14) ?><span>Delete</span>
                  </button>
                </div>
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
