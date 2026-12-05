<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$sql = 'SELECT p.p_id, p.sup_id, s.sup_name, p.med_id, m.med_name, p.p_qty, p.p_cost, p.pur_date, p.mfg_date, p.exp_date
        FROM purchase p
        LEFT JOIN suppliers s ON s.sup_id = p.sup_id
        LEFT JOIN meds m ON m.med_id = p.med_id
        ORDER BY p.pur_date DESC, p.p_id DESC';
$res = $conn->query($sql);
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<a href="purchase-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Purchase</span></a>';
render_page_start('Stock Purchases', 'admin', (string)$_SESSION['user'], 'Track incoming stock batches, costs, manufacturing, and expiry dates', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="purchase-search" placeholder="Filter by purchase ID, supplier, or medicine..." aria-label="Filter purchases" data-table-filter="purchase-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="purchase-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="purchase-table" data-export-name="stock-purchases.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="purchase-caption">
    <table class="data-table" id="purchase-table" data-sortable>
      <caption id="purchase-caption" class="visually-hidden">Stock purchase batches</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Purchase ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Medicine</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Qty</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Cost</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Purchased</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Mfg Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="purchase-table" command="--sort" aria-description="Sortable"><span>Expiry</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="9" class="empty-state">No purchases recorded yet. <a href="purchase-add.php">Record a purchase</a>.</td></tr>
        <?php else: ?>
          <?php
          $sixMonthsOut = date('Y-m-d', strtotime('+6 months'));
          $today = date('Y-m-d');
          foreach ($rows as $row):
            $exp = $row['exp_date'];
            $expClass = $exp <= $today ? 'badge-danger' : ($exp <= $sixMonthsOut ? 'badge-warning' : 'badge-success');
          ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['p_id'] ?>">#<?= (int)$row['p_id'] ?></td>
              <td><?= e($row['sup_name'] ?: ('Supplier #' . $row['sup_id'])) ?></td>
              <td><strong><?= e($row['med_name'] ?: ('Med #' . $row['med_id'])) ?></strong></td>
              <td class="num" data-value="<?= (int)$row['p_qty'] ?>"><?= (int)$row['p_qty'] ?></td>
              <td class="num" data-value="<?= (float)$row['p_cost'] ?>"><?= e(format_currency($row['p_cost'])) ?></td>
              <td class="num"><?= e($row['pur_date']) ?></td>
              <td class="num"><?= e($row['mfg_date']) ?></td>
              <td class="num"><span class="badge <?= $expClass ?>"><?= e($exp) ?></span></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft"
                     href="purchase-update.php?pid=<?= (int)$row['p_id'] ?>&sid=<?= (int)$row['sup_id'] ?>&mid=<?= (int)$row['med_id'] ?>"
                     aria-label="Edit purchase #<?= (int)$row['p_id'] ?>">
                    <?= icon('edit', 14) ?><span>Edit</span>
                  </a>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="purchase-delete.php"
                          data-delete-label="Purchase #<?= (int)$row['p_id'] ?> (<?= e($row['med_name'] ?: 'Medicine') ?>)"
                          data-delete-params="<?= e(json_encode(['pid' => (int)$row['p_id'], 'sid' => (int)$row['sup_id'], 'mid' => (int)$row['med_id']])) ?>"
                          aria-label="Delete purchase #<?= (int)$row['p_id'] ?>">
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
