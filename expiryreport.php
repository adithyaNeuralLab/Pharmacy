<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$res = $conn->query('CALL `EXPIRY`()');
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $res->free();
    while ($conn->more_results() && $conn->next_result()) {
    }
}

// Look up names cleanly in maps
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

$headerBtn = '<button type="button" class="btn btn-secondary btn-sm no-print" onclick="window.print()">' . icon('printer', 16) . '<span>Print Report</span></button>';
render_page_start('Expiring Stock Report', 'admin', (string)$_SESSION['user'], 'Stock batches expired or expiring within the next 6 months', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="expiry-search" placeholder="Filter by batch, supplier, or medicine..." aria-label="Filter expiring batches" data-table-filter="expiry-table">
    </search>
    <div class="toolbar-meta">
      <span data-row-count="expiry-table"><?= count($rows) ?> batch<?= count($rows) === 1 ? '' : 'es' ?></span>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="expiry-caption">
    <table class="data-table" id="expiry-table" data-sortable>
      <caption id="expiry-caption" class="visually-hidden">Stock expiring within 6 months</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="expiry-table" command="--sort" aria-description="Sortable"><span>Batch ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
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
          <tr data-empty-row><td colspan="8" class="empty-state">No batches are expiring within the next 6 months.</td></tr>
        <?php else: ?>
          <?php
          $today = date('Y-m-d');
          foreach ($rows as $row):
            $isExpired = $row['exp_date'] <= $today;
            $medLabel = $medNames[(int)$row['med_id']] ?? ('Medicine #' . $row['med_id']);
            $supLabel = $supNames[(int)$row['sup_id']] ?? ('Supplier #' . $row['sup_id']);
          ?>
            <tr>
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
