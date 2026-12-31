<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/customer_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$expiryDays = max(1, (int)($settings['expiry_alert_days'] ?? 180));

// Dashboard KPIs
$medCount = (int)($conn->query('SELECT COUNT(*) AS c FROM meds')->fetch_assoc()['c'] ?? 0);
$totalUnits = (int)($conn->query('SELECT COALESCE(SUM(med_qty), 0) AS s FROM meds')->fetch_assoc()['s'] ?? 0);
$lowStockCount = (int)($conn->query('SELECT COUNT(*) AS c FROM meds WHERE med_qty < min_stock')->fetch_assoc()['c'] ?? 0);
$expiringCount = 0;
$stmtExpCnt = $conn->prepare('SELECT COUNT(*) AS c FROM purchase WHERE exp_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)');
if ($stmtExpCnt) {
    $stmtExpCnt->bind_param('i', $expiryDays);
    $stmtExpCnt->execute();
    $expiringCount = (int)($stmtExpCnt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmtExpCnt->close();
}
$totalRevenue = (float)($conn->query('SELECT COALESCE(SUM(total_amt), 0) AS s FROM sales')->fetch_assoc()['s'] ?? 0);
$customerCount = (int)($conn->query('SELECT COUNT(*) AS c FROM customer')->fetch_assoc()['c'] ?? 0);

// 7-day sales revenue series
$salesByDay = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $salesByDay[$d] = 0.0;
}
$res7 = $conn->query(
    "SELECT s_date, COALESCE(SUM(total_amt), 0) AS amt
     FROM sales
     WHERE s_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
     GROUP BY s_date"
);
if ($res7) {
    while ($r = $res7->fetch_assoc()) {
        if (isset($salesByDay[$r['s_date']])) {
            $salesByDay[$r['s_date']] = (float)$r['amt'];
        }
    }
}
$maxDayAmt = max(array_merge([1.0], array_values($salesByDay)));

// Inventory breakdown by category
$categoryStats = [];
$resCat = $conn->query(
    'SELECT category, COUNT(*) AS skus, COALESCE(SUM(med_qty), 0) AS units
     FROM meds
     GROUP BY category
     ORDER BY units DESC
     LIMIT 5'
);
if ($resCat) {
    while ($r = $resCat->fetch_assoc()) {
        $categoryStats[] = $r;
    }
}
$maxCatUnits = 1;
foreach ($categoryStats as $cs) {
    if ((int)$cs['units'] > $maxCatUnits) {
        $maxCatUnits = (int)$cs['units'];
    }
}

// Low stock preview
$lowStockRows = [];
$resLow = $conn->query('SELECT med_id, med_name, med_qty, category, location_rack FROM meds WHERE med_qty < min_stock ORDER BY med_qty ASC LIMIT 5');
if ($resLow) {
    while ($r = $resLow->fetch_assoc()) {
        $lowStockRows[] = $r;
    }
}

// Recent sales preview
$recentSales = [];
$resSales = $conn->query(
    "SELECT s.sale_id, s.s_date, s.s_time, s.total_amt, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name
     FROM sales s
     LEFT JOIN customer c ON c.c_id = s.c_id
     ORDER BY s.sale_id DESC
     LIMIT 5"
);
if ($resSales) {
    while ($r = $resSales->fetch_assoc()) {
        $recentSales[] = $r;
    }
}

$adminUid = (int)($_SESSION['admin_id'] ?? 1);
$dashboardAlerts = fetch_user_notifications($conn, 'admin', $adminUid, 6, false);
$dashboardUnreadAlerts = count_unread_notifications($conn, 'admin', $adminUid);
$celebrationOffers = ensure_celebration_coupons($conn, 7);
$refillsDueWeek = get_refills_due_window($conn, 7);
$pharmName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');

$headerBtn = '<a href="pos1.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>New Sale</span></a>';
render_page_start('Admin Dashboard', 'admin', (string)$_SESSION['user'], 'Overview of inventory health, sales activity, and alerts', $headerBtn);
?>

<section class="kpi-grid" aria-label="Key metrics">
  <a href="inventory-view.php" class="kpi-card">
    <div>
      <div class="kpi-label">Total Medicines</div>
      <div class="kpi-value"><?= $medCount ?></div>
      <div class="kpi-sub"><?= number_format($totalUnits) ?> units in stock</div>
    </div>
    <span class="kpi-icon"><?= icon('pill', 22) ?></span>
  </a>

  <a href="sales-view.php" class="kpi-card">
    <div>
      <div class="kpi-label">Total Sales Revenue</div>
      <div class="kpi-value"><?= e(format_currency($totalRevenue)) ?></div>
      <div class="kpi-sub"><?= $customerCount ?> registered customers</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('chart', 22) ?></span>
  </a>

  <a href="stockreport.php" class="kpi-card">
    <div>
      <div class="kpi-label">Low Stock Alerts</div>
      <div class="kpi-value"><?= $lowStockCount ?></div>
      <div class="kpi-sub">Medicines below minimum stock</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('alert', 22) ?></span>
  </a>

  <a href="expiryreport.php" class="kpi-card">
    <div>
      <div class="kpi-label">Expiring Soon</div>
      <div class="kpi-value"><?= $expiringCount ?></div>
      <div class="kpi-sub">Batches within <?= (int)$expiryDays ?> days</div>
    </div>
    <span class="kpi-icon is-danger"><?= icon('clock', 22) ?></span>
  </a>
</section>

<section class="quick-actions-grid" aria-label="Quick actions">
  <a href="pos1.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('cart', 22) ?></span>
    <span class="action-tile-body">
      <strong>Point of Sale</strong>
      <span>Barcode &amp; FEFO checkout</span>
    </span>
  </a>
  <a href="reorder-suggestions.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('sparkles', 22) ?></span>
    <span class="action-tile-body">
      <strong>Reorder Suggestions</strong>
      <span>Auto-generate supplier POs</span>
    </span>
  </a>
  <a href="prescriptions.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('file-text', 22) ?></span>
    <span class="action-tile-body">
      <strong>Digital Prescriptions</strong>
      <span>Upload, verify &amp; dispense</span>
    </span>
  </a>
  <a href="drug-interactions.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('shield-alert', 22) ?></span>
    <span class="action-tile-body">
      <strong>Interaction Checker</strong>
      <span>Screen drug combinations</span>
    </span>
  </a>
</section>

<section class="card" aria-label="Alerts widget" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div style="display:flex;align-items:center;gap:0.55rem;flex-wrap:wrap;">
      <h2 class="card-title"><?= icon('bell', 18) ?> Alerts</h2>
      <?php if ($dashboardUnreadAlerts > 0): ?>
        <span class="badge badge-danger"><?= (int)$dashboardUnreadAlerts ?> unread</span>
      <?php else: ?>
        <span class="badge badge-success">All caught up</span>
      <?php endif; ?>
    </div>
    <a href="notification-preferences.php" class="btn btn-ghost btn-sm">Preferences &amp; All Alerts</a>
  </div>

  <?php if (empty($dashboardAlerts)): ?>
    <p class="empty-state" style="padding:1.25rem 1rem;">No active alerts right now. Scheduled alerts from <code>cron/daily_alerts.php</code> will appear here.</p>
  <?php else: ?>
    <div class="alerts-widget-list">
      <?php foreach ($dashboardAlerts as $al):
        $isUnread = ((int)$al['is_read'] === 0);
      ?>
        <div class="alerts-widget-item<?= $isUnread ? ' is-unread' : '' ?>">
          <div style="min-inline-size:0;flex:1;">
            <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;margin-block-end:0.2rem;">
              <span class="badge <?= e(notification_type_badge_class((string)$al['type'])) ?>"><?= e(notification_type_label((string)$al['type'])) ?></span>
              <span class="field-hint"><?= e(substr((string)$al['created_at'], 0, 16)) ?></span>
            </div>
            <strong><?= e($al['title']) ?></strong>
            <div class="field-hint"><?= e($al['message']) ?></div>
          </div>
          <?php if (!empty($al['link'])): ?>
            <a href="<?= e($al['link']) ?>" class="btn btn-sm btn-secondary">Open</a>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="card" aria-label="Birthday and Anniversary Offers" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div style="display:flex;align-items:center;gap:0.55rem;flex-wrap:wrap;">
      <h2 class="card-title"><?= icon('sparkles', 18) ?> Birthday &amp; Anniversary Offers (Next 7 Days)</h2>
      <span class="badge badge-info"><?= count($celebrationOffers) ?> offer<?= count($celebrationOffers) === 1 ? '' : 's' ?></span>
      <?php if (!empty($refillsDueWeek)): ?>
        <a href="refills.php" class="badge badge-warning" style="text-decoration:none;"><?= count($refillsDueWeek) ?> refill<?= count($refillsDueWeek) === 1 ? '' : 's' ?> due this week</a>
      <?php endif; ?>
    </div>
    <div style="display:flex;gap:0.45rem;flex-wrap:wrap;">
      <a href="promotions.php" class="btn btn-ghost btn-sm">All Coupons</a>
      <a href="customer-khata.php" class="btn btn-ghost btn-sm">Customer Khata</a>
    </div>
  </div>
  <?php if (empty($celebrationOffers)): ?>
    <p class="empty-state" style="padding:1rem;">No customer birthdays or anniversaries in the next 7 days. Auto-generated one-time coupons will appear here automatically.</p>
  <?php else: ?>
    <div class="table-wrapper">
      <table class="data-table compact-table">
        <thead>
          <tr><th>Customer</th><th>Occasion</th><th>One-Time Coupon</th><th>Offer</th><th>Share</th></tr>
        </thead>
        <tbody>
          <?php foreach ($celebrationOffers as $co):
            $wish = 'Happy ' . $co['occasion'] . ', ' . $co['customer_name'] . '! Enjoy ' . (int)$co['discount_pct'] . '% OFF at ' . $pharmName . ' with your personal one-time coupon: ' . $co['code'] . ' (valid until ' . $co['valid_to'] . ').';
          ?>
            <tr>
              <td><strong><?= e($co['customer_name']) ?></strong></td>
              <td><span class="badge <?= $co['occasion_type'] === 'birthday' ? 'badge-info' : 'badge-warning' ?>"><?= e($co['occasion']) ?> (<?= e($co['occasion_date']) ?>)</span></td>
              <td><code><strong><?= e($co['code']) ?></strong></code></td>
              <td><?= (int)$co['discount_pct'] ?>% Off <?= $co['is_used'] ? '<span class="badge badge-neutral">Used</span>' : '<span class="badge badge-success">Active</span>' ?></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft" href="<?= e(build_whatsapp_url($co['c_phno'], $wish)) ?>" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                  <a class="btn btn-sm btn-secondary" href="<?= e(build_sms_url($co['c_phno'], $wish)) ?>">SMS</a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<div class="dashboard-split" style="margin-block-end: 1.25rem;">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">7-Day Sales Activity</h2>
      <a href="salesreport.php" class="btn btn-ghost btn-sm">Full Report</a>
    </div>
    <div class="mini-chart" role="img" aria-label="Sales revenue over the last 7 days">
      <?php foreach ($salesByDay as $dateStr => $amt):
        $pct = $amt > 0 ? max(8, (int)round(($amt / $maxDayAmt) * 100)) : 4;
        $shortLabel = date('D', strtotime($dateStr));
      ?>
        <div class="mini-bar-col" title="<?= e($dateStr . ': ' . format_currency($amt)) ?>">
          <span class="mini-bar-value"><?= $amt > 0 ? '₹' . number_format($amt, 0) : '–' ?></span>
          <div class="mini-bar-track">
            <div class="mini-bar" style="block-size: <?= $pct ?>%;"></div>
          </div>
          <span class="mini-bar-label"><?= e($shortLabel) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Stock by Category</h2>
      <a href="inventory-view.php" class="btn btn-ghost btn-sm">All Categories</a>
    </div>
    <?php if (empty($categoryStats)): ?>
      <div class="empty-state">No inventory categories recorded yet.</div>
    <?php else: ?>
      <div class="bar-list">
        <?php foreach ($categoryStats as $cat):
          $units = (int)$cat['units'];
          $pct = max(4, (int)round(($units / $maxCatUnits) * 100));
        ?>
          <div class="bar-item">
            <div class="bar-item-head">
              <strong><?= e($cat['category']) ?></strong>
              <span class="field-hint num"><?= number_format($units) ?> units &bull; <?= (int)$cat['skus'] ?> SKU<?= (int)$cat['skus'] === 1 ? '' : 's' ?></span>
            </div>
            <div class="bar-track" aria-hidden="true">
              <div class="bar-fill" style="inline-size: <?= $pct ?>%;"></div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<div class="dashboard-split">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Low Stock Watchlist</h2>
      <a href="stockreport.php" class="btn btn-ghost btn-sm">View all</a>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Low stock medicines">
      <table class="data-table" style="min-inline-size: 420px;">
        <thead>
          <tr>
            <th scope="col">Medicine</th>
            <th scope="col">Category</th>
            <th scope="col">Rack</th>
            <th scope="col">Qty</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($lowStockRows)): ?>
            <tr><td colspan="4" class="empty-state">All medicines are sufficiently stocked.</td></tr>
          <?php else: ?>
            <?php foreach ($lowStockRows as $row): ?>
              <tr>
                <td><strong><?= e($row['med_name']) ?></strong></td>
                <td><?= e($row['category']) ?></td>
                <td><?= e($row['location_rack']) ?></td>
                <td class="num"><span class="badge badge-danger"><?= (int)$row['med_qty'] ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Recent Sales Invoices</h2>
      <a href="sales-view.php" class="btn btn-ghost btn-sm">View all</a>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Recent sales invoices">
      <table class="data-table" style="min-inline-size: 420px;">
        <thead>
          <tr>
            <th scope="col">Invoice</th>
            <th scope="col">Customer</th>
            <th scope="col">Date</th>
            <th scope="col">Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($recentSales)): ?>
            <tr><td colspan="4" class="empty-state">No sales recorded yet.</td></tr>
          <?php else: ?>
            <?php foreach ($recentSales as $sale): ?>
              <tr>
                <td class="num"><a href="pos2.php?sid=<?= (int)$sale['sale_id'] ?>">#<?= (int)$sale['sale_id'] ?></a></td>
                <td><?= e($sale['customer_name'] ?: 'Walk-in') ?></td>
                <td class="num"><?= e($sale['s_date']) ?></td>
                <td class="num"><strong><?= e(format_currency($sale['total_amt'])) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
