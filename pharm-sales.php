<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_pharmacist();
$ename = get_pharmacist_name($conn);
$eid = (int)$_SESSION['user'];

$rows = [];
$totalRev = 0.0;
$stmt = $conn->prepare(
    "SELECT s.sale_id, s.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name,
            s.s_date, s.s_time, s.total_amt
     FROM sales s
     LEFT JOIN customer c ON c.c_id = s.c_id
     WHERE s.e_id = ?
     ORDER BY s.sale_id DESC"
);
$stmt->bind_param('i', $eid);
$stmt->execute();
$res = $stmt->get_result();
while ($r = $res->fetch_assoc()) {
    $rows[] = $r;
    $totalRev += (float)$r['total_amt'];
}
$stmt->close();

$headerBtn = '<a href="pharm-pos1.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>New Sale</span></a>';
render_page_start('My Sales History', 'pharmacist', $ename, 'Invoices you processed at the dispensing counter', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="pharm-sales-search" placeholder="Filter by invoice ID, customer, or date..." aria-label="Filter your sales invoices" data-table-filter="pharm-sales-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span class="badge badge-info">Total Billed: <?= e(format_currency($totalRev)) ?></span>
      <span data-row-count="pharm-sales-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="pharm-sales-table" data-export-name="my-sales-history.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="pharm-sales-caption">
    <table class="data-table" id="pharm-sales-table" data-sortable>
      <caption id="pharm-sales-caption" class="visually-hidden">Pharmacist processed sales invoices</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="pharm-sales-table" command="--sort" aria-description="Sortable"><span>Sale ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-sales-table" command="--sort" aria-description="Sortable"><span>Customer</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-sales-table" command="--sort" aria-description="Sortable"><span>Date &amp; Time</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="pharm-sales-table" command="--sort" aria-description="Sortable"><span>Total Amount</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Receipt</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="5" class="empty-state">You have not processed any sales yet. <a href="pharm-pos1.php">Start a new sale</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['sale_id'] ?>"><strong>#<?= (int)$row['sale_id'] ?></strong></td>
              <td><?= e($row['customer_name'] ?: ('Customer #' . $row['c_id'])) ?></td>
              <td class="num"><?= e($row['s_date'] . ' ' . $row['s_time']) ?></td>
              <td class="num" data-value="<?= (float)$row['total_amt'] ?>"><strong><?= e(format_currency($row['total_amt'])) ?></strong></td>
              <td>
                <a class="btn btn-sm btn-secondary" href="pharm-pos2.php?sid=<?= (int)$row['sale_id'] ?>">
                  <?= icon('receipt', 14) ?><span>Open Receipt</span>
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
