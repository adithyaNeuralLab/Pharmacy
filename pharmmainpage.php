<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_pharmacist();
$ename = get_pharmacist_name($conn);
$eid = (int)$_SESSION['user'];

$medCount = (int)($conn->query('SELECT COUNT(*) AS c FROM meds')->fetch_assoc()['c'] ?? 0);
$lowStockCount = (int)($conn->query('SELECT COUNT(*) AS c FROM meds WHERE med_qty < 50')->fetch_assoc()['c'] ?? 0);
$customerCount = (int)($conn->query('SELECT COUNT(*) AS c FROM customer')->fetch_assoc()['c'] ?? 0);

$stmtSales = $conn->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amt), 0) AS rev FROM sales WHERE e_id = ?');
$stmtSales->bind_param('i', $eid);
$stmtSales->execute();
$myStats = $stmtSales->get_result()->fetch_assoc();
$stmtSales->close();

$recentMeds = [];
if ($res = $conn->query('SELECT med_id, med_name, med_qty, category, med_price, location_rack FROM meds ORDER BY med_qty ASC LIMIT 6')) {
    while ($r = $res->fetch_assoc()) {
        $recentMeds[] = $r;
    }
}

$headerBtn = '<a href="pharm-pos1.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>New Sale</span></a>';
render_page_start('Pharmacist Dashboard', 'pharmacist', $ename, 'Dispensing counter, quick medicine lookup, and customer billing', $headerBtn);
?>

<section class="kpi-grid" aria-label="Counter summary">
  <a href="pharm-inventory.php" class="kpi-card">
    <div>
      <div class="kpi-label">Available Medicines</div>
      <div class="kpi-value"><?= $medCount ?></div>
      <div class="kpi-sub"><?= $lowStockCount ?> low on stock</div>
    </div>
    <span class="kpi-icon"><?= icon('pill', 22) ?></span>
  </a>

  <a href="pharm-customer-view.php" class="kpi-card">
    <div>
      <div class="kpi-label">Registered Customers</div>
      <div class="kpi-value"><?= $customerCount ?></div>
      <div class="kpi-sub">Ready for counter billing</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('user-check', 22) ?></span>
  </a>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Your Processed Sales</div>
      <div class="kpi-value"><?= (int)($myStats['cnt'] ?? 0) ?></div>
      <div class="kpi-sub"><?= e(format_currency($myStats['rev'] ?? 0)) ?> total billed</div>
    </div>
    <span class="kpi-icon"><?= icon('receipt', 22) ?></span>
  </div>
</section>

<section class="quick-actions-grid" aria-label="Quick actions">
  <a href="pharm-pos1.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('cart', 22) ?></span>
    <span class="action-tile-body">
      <strong>Start New Sale</strong>
      <span>Dispense medicines &amp; print bill</span>
    </span>
  </a>

  <a href="pharm-inventory.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('search', 22) ?></span>
    <span class="action-tile-body">
      <strong>Search Inventory</strong>
      <span>Check rack location &amp; pricing</span>
    </span>
  </a>

  <a href="pharm-customer.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('plus', 22) ?></span>
    <span class="action-tile-body">
      <strong>Add Customer</strong>
      <span>Register a walk-in patient</span>
    </span>
  </a>
</section>

<section class="card">
  <div class="card-header">
    <h2 class="card-title">Stock Availability Snapshot</h2>
    <a href="pharm-inventory.php" class="btn btn-ghost btn-sm">Full Inventory</a>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="Medicine stock snapshot">
    <table class="data-table">
      <thead>
        <tr>
          <th scope="col">Medicine</th>
          <th scope="col">Category</th>
          <th scope="col">Rack Location</th>
          <th scope="col">Price</th>
          <th scope="col">Stock</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($recentMeds)): ?>
          <tr><td colspan="5" class="empty-state">No medicines found in inventory.</td></tr>
        <?php else: ?>
          <?php foreach ($recentMeds as $m):
            $qty = (int)$m['med_qty'];
            $badgeClass = $qty <= 0 ? 'badge-danger' : ($qty < 50 ? 'badge-warning' : 'badge-success');
          ?>
            <tr>
              <td><strong><?= e($m['med_name']) ?></strong></td>
              <td><?= e($m['category']) ?></td>
              <td><span class="badge badge-neutral"><?= e($m['location_rack']) ?></span></td>
              <td class="num"><?= e(format_currency($m['med_price'])) ?></td>
              <td class="num"><span class="badge <?= $badgeClass ?>"><?= $qty ?> units</span></td>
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
