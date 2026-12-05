<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$sql = 'SELECT si.sale_id, si.med_id, m.med_name, si.sale_qty, si.tot_price
        FROM sales_items si
        LEFT JOIN meds m ON m.med_id = si.med_id
        ORDER BY si.sale_id DESC, si.med_id ASC';
$res = $conn->query($sql);
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

render_page_start('Sold Products History', 'admin', (string)$_SESSION['user'], 'Line-item breakdown of all dispensed medicines');
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="sold-items-search" placeholder="Filter by sale ID, medicine ID, or name..." aria-label="Filter sold products" data-table-filter="sold-items-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="sold-items-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="sold-items-table" data-export-name="sold-items.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="sold-items-caption">
    <table class="data-table" id="sold-items-table" data-sortable>
      <caption id="sold-items-caption" class="visually-hidden">Sold products details</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="sold-items-table" command="--sort" aria-description="Sortable"><span>Sale ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="sold-items-table" command="--sort" aria-description="Sortable"><span>Med ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="sold-items-table" command="--sort" aria-description="Sortable"><span>Medicine Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="sold-items-table" command="--sort" aria-description="Sortable"><span>Quantity Sold</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="sold-items-table" command="--sort" aria-description="Sortable"><span>Line Total</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="5" class="empty-state">No sold items recorded yet.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['sale_id'] ?>"><a href="pos2.php?sid=<?= (int)$row['sale_id'] ?>">#<?= (int)$row['sale_id'] ?></a></td>
              <td class="num" data-value="<?= (int)$row['med_id'] ?>">#<?= (int)$row['med_id'] ?></td>
              <td><strong><?= e($row['med_name'] ?: ('Medicine #' . $row['med_id'])) ?></strong></td>
              <td class="num" data-value="<?= (int)$row['sale_qty'] ?>"><?= (int)$row['sale_qty'] ?></td>
              <td class="num" data-value="<?= (float)$row['tot_price'] ?>"><strong><?= e(format_currency($row['tot_price'])) ?></strong></td>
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
