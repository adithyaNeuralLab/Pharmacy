<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$res = $conn->query('CALL `STOCK`()');
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $res->free();
    while ($conn->more_results() && $conn->next_result()) {
    }
}

$headerBtn = '<button type="button" class="btn btn-secondary btn-sm no-print" data-print-page>' . icon('printer', 16) . '<span>Print Report</span></button>';
render_page_start('Low Stock Alerts', 'admin', (string)$_SESSION['user'], 'Medicines with fewer than 50 units remaining in stock', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="stock-search" placeholder="Filter low stock items..." aria-label="Filter low stock medicines" data-table-filter="stock-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="stock-table"><?= count($rows) ?> alert<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="stock-table" data-export-name="low-stock-report.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="stock-caption">
    <table class="data-table" id="stock-table" data-sortable>
      <caption id="stock-caption" class="visually-hidden">Medicines low on stock (less than 50 units)</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="stock-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="stock-table" command="--sort" aria-description="Sortable"><span>Medicine Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="stock-table" command="--sort" aria-description="Sortable"><span>Qty Left</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="stock-table" command="--sort" aria-description="Sortable"><span>Category</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="stock-table" command="--sort" aria-description="Sortable"><span>Unit Price</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" class="no-print">Restock</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="6" class="empty-state">All medicines have healthy stock levels (50+ units).</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $qty = (int)$row['med_qty'];
          ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['med_id'] ?>">#<?= (int)$row['med_id'] ?></td>
              <td><strong><?= e($row['med_name']) ?></strong></td>
              <td class="num" data-value="<?= $qty ?>"><span class="badge <?= $qty <= 10 ? 'badge-danger' : 'badge-warning' ?>"><?= $qty ?> units</span></td>
              <td><?= e($row['category']) ?></td>
              <td class="num" data-value="<?= (float)$row['med_price'] ?>"><?= e(format_currency($row['med_price'])) ?></td>
              <td class="no-print"><a href="purchase-add.php?mid=<?= (int)$row['med_id'] ?>" class="btn btn-sm btn-primary">Record Purchase</a></td>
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
