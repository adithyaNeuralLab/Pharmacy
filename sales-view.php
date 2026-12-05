<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$sql = "SELECT s.sale_id, s.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name,
               s.s_date, s.s_time, s.total_amt, s.e_id, CONCAT(e.e_fname, ' ', e.e_lname) AS emp_name
        FROM sales s
        LEFT JOIN customer c ON c.c_id = s.c_id
        LEFT JOIN employee e ON e.e_id = s.e_id
        ORDER BY s.sale_id DESC";
$res = $conn->query($sql);
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<a href="pos1.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>New Sale</span></a>';
render_page_start('Sales Invoices', 'admin', (string)$_SESSION['user'], 'Complete invoice history across all point-of-sale transactions', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="sales-search" placeholder="Filter by invoice ID, customer, employee, or date..." aria-label="Filter sales invoices" data-table-filter="sales-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="sales-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="sales-table" data-export-name="sales-invoices.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="sales-caption">
    <table class="data-table" id="sales-table" data-sortable>
      <caption id="sales-caption" class="visually-hidden">Sales invoices</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="sales-table" command="--sort" aria-description="Sortable"><span>Sale ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="sales-table" command="--sort" aria-description="Sortable"><span>Customer</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="sales-table" command="--sort" aria-description="Sortable"><span>Date &amp; Time</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="sales-table" command="--sort" aria-description="Sortable"><span>Total Amount</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="sales-table" command="--sort" aria-description="Sortable"><span>Handled By</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Invoice</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="6" class="empty-state">No sales invoices found. <a href="pos1.php">Create a new sale</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['sale_id'] ?>"><strong>#<?= (int)$row['sale_id'] ?></strong></td>
              <td><?= e($row['customer_name'] ?: ('Customer #' . $row['c_id'])) ?> <span class="field-hint">(#<?= (int)$row['c_id'] ?>)</span></td>
              <td class="num"><?= e($row['s_date'] . ' ' . $row['s_time']) ?></td>
              <td class="num" data-value="<?= (float)$row['total_amt'] ?>"><strong><?= e(format_currency($row['total_amt'])) ?></strong></td>
              <td><?= e($row['emp_name'] ?: ('Staff #' . $row['e_id'])) ?></td>
              <td>
                <a class="btn btn-sm btn-secondary" href="pos2.php?sid=<?= (int)$row['sale_id'] ?>">
                  <?= icon('receipt', 14) ?><span>Open Invoice</span>
                </a>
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
