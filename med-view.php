<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$actor = require_authenticated($conn);
$isAdmin = (bool)$actor['is_admin'];
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$currencySymbol = (string)($settings['currency_symbol'] ?? '₹');

$medId = (int)($_GET['id'] ?? 0);
if ($medId <= 0) {
    redirect_with_flash($isAdmin ? 'inventory-view.php' : 'pharm-inventory.php', 'error', 'Invalid medicine ID specified.');
}

$stmtMed = $conn->prepare(
    'SELECT med_id, med_name, med_qty, category, med_price, mrp, hsn_code, gst_percent, location_rack,
            barcode, min_stock, reorder_qty, composition, contraindications,
            dosage_form, pack_size, manufacturer, uses, side_effects,
            storage_conditions, storage_category, pregnancy_lactation_notes,
            COALESCE(drug_schedule, \'OTC\') AS drug_schedule, requires_rx
     FROM meds WHERE med_id = ? LIMIT 1'
);
$stmtMed->bind_param('i', $medId);
$stmtMed->execute();
$med = $stmtMed->get_result()->fetch_assoc();
$stmtMed->close();

if (!$med) {
    $conn->close();
    redirect_with_flash($isAdmin ? 'inventory-view.php' : 'pharm-inventory.php', 'error', 'Medicine record not found.');
}

$salts = get_med_salts($conn, $medId);
$availability = medicine_availability_status($conn, $medId);
$substitutes = find_medicine_substitutes($conn, $medId, true);

// Batches for this medicine
$batches = [];
$stmtB = $conn->prepare(
    'SELECT b.batch_id, b.batch_no, b.mfg_date, b.exp_date, b.batch_qty, b.unit_cost, s.sup_name
     FROM med_batches b
     LEFT JOIN suppliers s ON s.sup_id = b.sup_id
     WHERE b.med_id = ?
     ORDER BY b.exp_date ASC, b.batch_id ASC'
);
if ($stmtB) {
    $stmtB->bind_param('i', $medId);
    $stmtB->execute();
    $resB = $stmtB->get_result();
    while ($r = $resB->fetch_assoc()) {
        $batches[] = $r;
    }
    $stmtB->close();
}

// Drug interactions involving this medicine
$interactions = [];
$stmtInt = $conn->prepare(
    "SELECT di.interaction_id, di.severity, di.description,
            CASE WHEN di.med_id_1 = ? THEN m2.med_id ELSE m1.med_id END AS other_med_id,
            CASE WHEN di.med_id_1 = ? THEN m2.med_name ELSE m1.med_name END AS other_med_name
     FROM drug_interactions di
     INNER JOIN meds m1 ON m1.med_id = di.med_id_1
     INNER JOIN meds m2 ON m2.med_id = di.med_id_2
     WHERE di.med_id_1 = ? OR di.med_id_2 = ?
     ORDER BY FIELD(di.severity, 'Severe', 'Moderate', 'Mild'), other_med_name ASC"
);
if ($stmtInt) {
    $stmtInt->bind_param('iiii', $medId, $medId, $medId, $medId);
    $stmtInt->execute();
    $resI = $stmtInt->get_result();
    while ($r = $resI->fetch_assoc()) {
        $interactions[] = $r;
    }
    $stmtInt->close();
}

// 30-day sales trend for this medicine (units sold per day)
$trendLabels = [];
$trendValues = [];
$totalUnits30d = 0;
$totalRev30d = 0.0;
$stmtTr = $conn->prepare(
    "SELECT s.s_date, SUM(si.sale_qty) AS units, SUM(si.tot_price) AS rev
     FROM sales_items si
     INNER JOIN sales s ON s.sale_id = si.sale_id
     WHERE si.med_id = ? AND s.status = 'Finalized'
       AND s.s_date >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
     GROUP BY s.s_date
     ORDER BY s.s_date ASC"
);
if ($stmtTr) {
    $stmtTr->bind_param('i', $medId);
    $stmtTr->execute();
    $resTr = $stmtTr->get_result();
    while ($r = $resTr->fetch_assoc()) {
        $trendLabels[] = (string)$r['s_date'];
        $u = (int)$r['units'];
        $trendValues[] = $u;
        $totalUnits30d += $u;
        $totalRev30d = round($totalRev30d + (float)$r['rev'], 2);
    }
    $stmtTr->close();
}

$posBase = $isAdmin ? 'pos1.php' : 'pharm-pos1.php';
$backHref = $isAdmin ? 'inventory-view.php' : 'pharm-inventory.php';
$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">';
if ($isAdmin) {
    $headerActions .= '<a href="inventory-update.php?id=' . (int)$med['med_id'] . '" class="btn btn-primary btn-sm">' . icon('edit', 15) . '<span>Edit Medicine &amp; Clinical Info</span></a>';
}
$headerActions .= '<a href="' . e($backHref) . '" class="btn btn-secondary btn-sm">' . icon('arrow-left', 15) . '<span>Back to Inventory</span></a>';
$headerActions .= '</div>';

render_page_start(
    (string)$med['med_name'],
    $actor['role'],
    $actor['label'],
    'Clinical monograph, normalized salt composition, storage conditions, batches, sales trend, interactions, and substitutes',
    $headerActions
);

$qty = (int)$med['med_qty'];
$minStock = (int)($med['min_stock'] ?? 50);
$stockBadge = $qty <= 0 ? 'badge-danger' : ($qty < $minStock ? 'badge-warning' : 'badge-success');
$mrpVal = (float)($med['mrp'] ?? 0) > 0 ? (float)$med['mrp'] : (float)$med['med_price'];
?>

<?php if (!$availability['available']): ?>
  <div class="alert alert-warning" role="alert" style="margin-block-end: 1.25rem;">
    <span>
      <strong><?= $availability['reason'] === 'expired' ? 'Expired Stock Alert:' : 'Out of Stock:' ?></strong>
      <?= e($med['med_name']) ?> is currently unavailable for dispensing.
      <?php if (!empty($substitutes)): ?>
        See <strong><?= count($substitutes) ?> in-stock substitute<?= count($substitutes) === 1 ? '' : 's' ?></strong> below with identical salt &amp; strength.
      <?php endif; ?>
    </span>
  </div>
<?php endif; ?>

<!-- Top Summary Header Card -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title" style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;">
        <span><?= e($med['med_name']) ?></span>
        <span class="badge badge-neutral">#<?= (int)$med['med_id'] ?></span>
        <?= drug_schedule_badge_html((string)$med['drug_schedule'], (int)$med['requires_rx'] === 1, true) ?>
        <?= storage_category_badge_html((string)($med['storage_category'] ?? 'Room Temp'), true) ?>
      </h2>
      <p class="card-subtitle">
        <?= e($med['manufacturer'] !== '' ? $med['manufacturer'] : 'Manufacturer not recorded') ?>
        <?php if ($med['dosage_form'] !== ''): ?> &bull; <?= e($med['dosage_form']) ?><?php endif; ?>
        <?php if ($med['pack_size'] !== ''): ?> &bull; <?= e($med['pack_size']) ?><?php endif; ?>
      </p>
    </div>
    <span class="badge <?= e($stockBadge) ?>" style="font-size:0.9rem;padding:0.35rem 0.7rem;">
      <?= $qty ?> units in stock
    </span>
  </div>

  <div class="clinical-profile-grid">
    <div class="invoice-meta-item">
      <small>Selling Price / MRP</small>
      <strong><?= e(format_currency($med['med_price'])) ?></strong>
      <div class="field-hint">MRP: <?= e(format_currency($mrpVal)) ?> &bull; GST <?= e(rtrim(rtrim(number_format((float)$med['gst_percent'], 2), '0'), '.')) ?>%</div>
    </div>
    <div class="invoice-meta-item">
      <small>Rack, Barcode &amp; HSN</small>
      <strong><?= e($med['location_rack']) ?></strong>
      <div class="field-hint">
        <?php if (!empty($med['barcode'])): ?>Barcode: <code><?= e($med['barcode']) ?></code><?php endif; ?>
        <?php if (!empty($med['hsn_code'])): ?> &bull; HSN: <code><?= e($med['hsn_code']) ?></code><?php endif; ?>
      </div>
    </div>
    <div class="invoice-meta-item">
      <small>Normalized Salt Composition</small>
      <?php if (!empty($salts)): ?>
        <div style="display:flex;gap:0.35rem;flex-wrap:wrap;margin-block-start:0.25rem;">
          <?php foreach ($salts as $sl): ?>
            <span class="badge badge-info"><?= e($sl['salt_name']) ?><?= $sl['strength'] !== '' ? (' ' . e($sl['strength'])) : '' ?></span>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <strong><?= e($med['composition'] !== '' ? $med['composition'] : 'Not specified') ?></strong>
      <?php endif; ?>
    </div>
    <div class="invoice-meta-item">
      <small>Storage Conditions</small>
      <strong><?= e($med['storage_conditions'] !== '' ? $med['storage_conditions'] : 'Store below 25°C') ?></strong>
      <div class="field-hint">Category: <?= e($med['storage_category'] ?: 'Room Temp') ?></div>
    </div>
  </div>
</section>

<!-- Clinical Monograph Details -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Clinical Information &amp; Monograph</h2>
    <span class="badge badge-neutral"><?= e($med['category']) ?></span>
  </div>
  <div class="form-grid">
    <div class="invoice-meta-item">
      <small>Uses &amp; Indications</small>
      <p style="margin:0.3rem 0 0;"><?= e($med['uses'] ?: 'No therapeutic uses recorded yet.') ?></p>
    </div>
    <div class="invoice-meta-item">
      <small>Common Side Effects</small>
      <p style="margin:0.3rem 0 0;"><?= e($med['side_effects'] ?: 'No side effects recorded yet.') ?></p>
    </div>
    <div class="invoice-meta-item">
      <small>Pregnancy &amp; Lactation Notes</small>
      <p style="margin:0.3rem 0 0;"><?= e($med['pregnancy_lactation_notes'] ?: 'Consult prescribing physician before use during pregnancy or breastfeeding.') ?></p>
    </div>
    <div class="invoice-meta-item">
      <small>Contraindications &amp; Warnings</small>
      <p style="margin:0.3rem 0 0;"><?= e($med['contraindications'] ?: 'None recorded.') ?></p>
    </div>
  </div>
</section>

<!-- Generic / Brand Substitutes (Same Salt + Strength, Sorted Cheapest First) -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">In-Stock Substitutes (Same Salt &amp; Strength)</h2>
      <p class="card-subtitle">Exact therapeutic equivalents sorted cheapest first with customer savings<?= $isAdmin ? ' and pharmacy margin' : '' ?>.</p>
    </div>
    <span class="badge badge-info"><?= count($substitutes) ?> alternative<?= count($substitutes) === 1 ? '' : 's' ?></span>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="In-stock substitutes">
    <table class="data-table">
      <thead>
        <tr>
          <th scope="col">Substitute Medicine</th>
          <th scope="col">Manufacturer &amp; Pack</th>
          <th scope="col">Stock &amp; Storage</th>
          <th scope="col">Price</th>
          <th scope="col">Customer Savings</th>
          <?php if ($isAdmin): ?><th scope="col">Margin %</th><?php endif; ?>
          <th scope="col">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($substitutes)): ?>
          <tr><td colspan="<?= $isAdmin ? 7 : 6 ?>" class="empty-state">No in-stock substitutes with identical salt &amp; strength are currently available.</td></tr>
        <?php else: ?>
          <?php foreach ($substitutes as $sub): ?>
            <tr>
              <td>
                <a href="med-view.php?id=<?= (int)$sub['med_id'] ?>"><strong><?= e($sub['med_name']) ?></strong></a>
                <?= drug_schedule_badge_html((string)$sub['drug_schedule'], (bool)$sub['requires_rx']) ?>
                <div class="field-hint">Rack: <?= e($sub['location_rack']) ?></div>
              </td>
              <td>
                <div><?= e($sub['manufacturer'] ?: '—') ?></div>
                <div class="field-hint"><?= e($sub['pack_size'] ?: $sub['dosage_form'] ?: '') ?></div>
              </td>
              <td>
                <span class="badge badge-success"><?= (int)$sub['med_qty'] ?> units</span>
                <?= storage_category_badge_html((string)$sub['storage_category']) ?>
                <?php if (!empty($sub['next_exp'])): ?>
                  <div class="field-hint">Exp: <?= e($sub['next_exp']) ?></div>
                <?php endif; ?>
              </td>
              <td class="num"><strong><?= e(format_currency($sub['med_price'])) ?></strong></td>
              <td class="num">
                <?php if ($sub['savings_amount'] > 0): ?>
                  <span class="badge badge-success">Save <?= e(format_currency($sub['savings_amount'])) ?> (<?= e(number_format($sub['savings_pct'], 1)) ?>%)</span>
                <?php elseif ($sub['savings_amount'] < 0): ?>
                  <span class="field-hint">+<?= e(format_currency(abs($sub['savings_amount']))) ?> higher</span>
                <?php else: ?>
                  <span class="badge badge-neutral">Same price</span>
                <?php endif; ?>
              </td>
              <?php if ($isAdmin): ?>
                <td class="num">
                  <span class="badge <?= $sub['margin_pct'] >= 20 ? 'badge-success' : 'badge-warning' ?>">
                    <?= e(number_format((float)$sub['margin_pct'], 1)) ?>%
                  </span>
                </td>
              <?php endif; ?>
              <td>
                <a href="<?= e($posBase . '?premed=' . (int)$sub['med_id']) ?>" class="btn btn-sm btn-primary">
                  <?= icon('cart', 14) ?><span>Use in POS</span>
                </a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Sales Trend + Drug Interactions -->
<div class="dashboard-split" style="margin-block-end: 1.25rem;">
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">30-Day Dispensing Trend</h2>
        <p class="card-subtitle"><?= (int)$totalUnits30d ?> units dispensed (<?= e(format_currency($totalRev30d)) ?>) over last 30 days.</p>
      </div>
    </div>
    <div id="med-sales-trend-chart" class="chart-box"></div>
  </section>

  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Recorded Drug Interactions (<?= count($interactions) ?>)</h2>
        <p class="card-subtitle">Clinical interactions screened automatically in POS.</p>
      </div>
      <a href="drug-interactions.php" class="btn btn-ghost btn-sm">Interaction Checker</a>
    </div>
    <?php if (empty($interactions)): ?>
      <p class="empty-state">No known drug interactions recorded for <?= e($med['med_name']) ?>.</p>
    <?php else: ?>
      <div class="alerts-widget-list">
        <?php foreach ($interactions as $ix):
          $sevCls = $ix['severity'] === 'Severe' ? 'badge-danger' : ($ix['severity'] === 'Moderate' ? 'badge-warning' : 'badge-info');
        ?>
          <div class="alerts-widget-item">
            <div>
              <div style="display:flex;align-items:center;gap:0.45rem;margin-block-end:0.2rem;">
                <span class="badge <?= e($sevCls) ?>"><?= e($ix['severity']) ?></span>
                <a href="med-view.php?id=<?= (int)$ix['other_med_id'] ?>"><strong><?= e($ix['other_med_name']) ?></strong></a>
              </div>
              <div class="field-hint"><?= e($ix['description']) ?></div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<!-- Active Batches & FEFO Queue -->
<section class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Batches &amp; FEFO Queue (<?= count($batches) ?>)</h2>
      <p class="card-subtitle">Ordered by earliest expiry date for First-Expiry-First-Out dispensing.</p>
    </div>
    <a href="batches.php" class="btn btn-ghost btn-sm">Manage Batches</a>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="Medicine batches">
    <table class="data-table">
      <thead>
        <tr>
          <th scope="col">Batch No.</th>
          <th scope="col">Supplier</th>
          <th scope="col">MFG Date</th>
          <th scope="col">EXP Date</th>
          <th scope="col">Batch Qty</th>
          <?php if ($isAdmin): ?><th scope="col">Unit Cost</th><?php endif; ?>
          <th scope="col">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($batches)): ?>
          <tr><td colspan="<?= $isAdmin ? 7 : 6 ?>" class="empty-state">No batch records logged for this medicine yet.</td></tr>
        <?php else:
          $todayIso = date('Y-m-d');
          $soonIso = date('Y-m-d', strtotime('+60 days'));
          foreach ($batches as $b):
            $bQty = (int)$b['batch_qty'];
            $exp = (string)$b['exp_date'];
            if ($exp <= $todayIso) {
                $stBadge = '<span class="badge badge-danger">Expired</span>';
            } elseif ($bQty <= 0) {
                $stBadge = '<span class="badge badge-neutral">Depleted</span>';
            } elseif ($exp <= $soonIso) {
                $stBadge = '<span class="badge badge-warning">Expiring Soon</span>';
            } else {
                $stBadge = '<span class="badge badge-success">Active</span>';
            }
        ?>
          <tr>
            <td><code><?= e($b['batch_no']) ?></code></td>
            <td><?= e($b['sup_name'] ?: '—') ?></td>
            <td><?= e($b['mfg_date']) ?></td>
            <td><strong><?= e($exp) ?></strong></td>
            <td class="num"><?= $bQty ?></td>
            <?php if ($isAdmin): ?><td class="num"><?= e(format_currency($b['unit_cost'])) ?></td><?php endif; ?>
            <td><?= $stBadge ?></td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</section>

<script src="assets/js/charts.js"></script>
<script>
  document.addEventListener('DOMContentLoaded', () => {
    PharmaciaCharts.line(document.getElementById('med-sales-trend-chart'), {
      labels: <?= json_encode($trendLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
      values: <?= json_encode($trendValues) ?>,
      formatValue: (v) => `${Math.round(Number(v || 0))} units`,
      ariaLabel: '30-day dispensing trend for <?= e($med['med_name']) ?>',
      emptyText: 'No finalized sales for this medicine in the last 30 days.',
    });
  });
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
