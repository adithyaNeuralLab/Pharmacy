<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/customer_helpers.php';

require_pharmacist();
ensure_pharmacy_upgrade_schema($conn);
$ename = get_pharmacist_name($conn);
$eid = (int)$_SESSION['user'];

$medCount = (int)($conn->query('SELECT COUNT(*) AS c FROM meds')->fetch_assoc()['c'] ?? 0);
$lowStockCount = (int)($conn->query('SELECT COUNT(*) AS c FROM meds WHERE med_qty < min_stock')->fetch_assoc()['c'] ?? 0);
$customerCount = (int)($conn->query('SELECT COUNT(*) AS c FROM customer')->fetch_assoc()['c'] ?? 0);

$stmtSales = $conn->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amt), 0) AS rev FROM sales WHERE e_id = ?');
$stmtSales->bind_param('i', $eid);
$stmtSales->execute();
$myStats = $stmtSales->get_result()->fetch_assoc();
$stmtSales->close();

$myRecentSales = [];
$stmtRecent = $conn->prepare(
    "SELECT s.sale_id, s.s_date, s.total_amt, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name
     FROM sales s
     LEFT JOIN customer c ON c.c_id = s.c_id
     WHERE s.e_id = ?
     ORDER BY s.sale_id DESC
     LIMIT 5"
);
$stmtRecent->bind_param('i', $eid);
$stmtRecent->execute();
$resRecent = $stmtRecent->get_result();
while ($r = $resRecent->fetch_assoc()) {
    $myRecentSales[] = $r;
}
$stmtRecent->close();

$recentMeds = [];
if ($res = $conn->query('SELECT med_id, med_name, med_qty, category, med_price, location_rack FROM meds ORDER BY med_qty ASC LIMIT 6')) {
    while ($r = $res->fetch_assoc()) {
        $recentMeds[] = $r;
    }
}

$dashboardAlerts = fetch_user_notifications($conn, 'pharmacist', $eid, 6, false);
$dashboardUnreadAlerts = count_unread_notifications($conn, 'pharmacist', $eid);
$celebrationOffers = ensure_celebration_coupons($conn, 7);
$refillsDueWeek = get_refills_due_window($conn, 7);
$settings = get_pharmacy_settings($conn);
$pharmName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');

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

  <a href="pharm-sales.php" class="kpi-card">
    <div>
      <div class="kpi-label">Your Processed Sales</div>
      <div class="kpi-value"><?= (int)($myStats['cnt'] ?? 0) ?></div>
      <div class="kpi-sub"><?= e(format_currency($myStats['rev'] ?? 0)) ?> total billed</div>
    </div>
    <span class="kpi-icon"><?= icon('receipt', 22) ?></span>
  </a>
</section>

<section class="quick-actions-grid" aria-label="Quick actions">
  <a href="pharm-pos1.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('cart', 22) ?></span>
    <span class="action-tile-body">
      <strong>Start New Sale</strong>
      <span>Scan barcode &amp; FEFO bill</span>
    </span>
  </a>

  <a href="prescriptions.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('file-text', 22) ?></span>
    <span class="action-tile-body">
      <strong>Prescriptions</strong>
      <span>Verify &amp; dispense Rx</span>
    </span>
  </a>

  <a href="drug-interactions.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('shield-alert', 22) ?></span>
    <span class="action-tile-body">
      <strong>Interaction Checker</strong>
      <span>Screen drug combinations</span>
    </span>
  </a>

  <a href="pharm-sales.php" class="action-tile">
    <span class="action-tile-icon"><?= icon('history', 22) ?></span>
    <span class="action-tile-body">
      <strong>My Sales History</strong>
      <span>Review &amp; reprint receipts</span>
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
    <p class="empty-state" style="padding:1.25rem 1rem;">No active alerts right now. Counter alerts for low stock, expiry, pending prescriptions, and refills will appear here.</p>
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
      <a href="refills.php" class="btn btn-ghost btn-sm">Refills Queue</a>
      <a href="customer-khata.php" class="btn btn-ghost btn-sm">Customer Khata</a>
    </div>
  </div>
  <?php if (empty($celebrationOffers)): ?>
    <p class="empty-state" style="padding:1rem;">No customer birthdays or anniversaries in the next 7 days.</p>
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

<div class="dashboard-split">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Stock Availability Snapshot</h2>
      <a href="pharm-inventory.php" class="btn btn-ghost btn-sm">Full Inventory</a>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Medicine stock snapshot">
      <table class="data-table" style="min-inline-size: 420px;">
        <thead>
          <tr>
            <th scope="col">Medicine</th>
            <th scope="col">Rack</th>
            <th scope="col">Price</th>
            <th scope="col">Stock</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($recentMeds)): ?>
            <tr><td colspan="4" class="empty-state">No medicines found in inventory.</td></tr>
          <?php else: ?>
            <?php foreach ($recentMeds as $m):
              $qty = (int)$m['med_qty'];
              $badgeClass = $qty <= 0 ? 'badge-danger' : ($qty < 50 ? 'badge-warning' : 'badge-success');
            ?>
              <tr>
                <td>
                  <strong><?= e($m['med_name']) ?></strong>
                  <div class="field-hint"><?= e($m['category']) ?></div>
                </td>
                <td><span class="badge badge-neutral"><?= e($m['location_rack']) ?></span></td>
                <td class="num"><?= e(format_currency($m['med_price'])) ?></td>
                <td class="num"><span class="badge <?= $badgeClass ?>"><?= $qty ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">My Recent Invoices</h2>
      <a href="pharm-sales.php" class="btn btn-ghost btn-sm">View all</a>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Your recent invoices">
      <table class="data-table" style="min-inline-size: 400px;">
        <thead>
          <tr>
            <th scope="col">Invoice</th>
            <th scope="col">Customer</th>
            <th scope="col">Date</th>
            <th scope="col">Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($myRecentSales)): ?>
            <tr><td colspan="4" class="empty-state">No sales processed yet.</td></tr>
          <?php else: ?>
            <?php foreach ($myRecentSales as $sale): ?>
              <tr>
                <td class="num"><a href="pharm-pos2.php?sid=<?= (int)$sale['sale_id'] ?>">#<?= (int)$sale['sale_id'] ?></a></td>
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
