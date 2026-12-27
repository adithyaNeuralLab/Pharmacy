<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/analytics_helpers.php';

require_pharmacist();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$currencySymbol = (string)($settings['currency_symbol'] ?? '₹');
$ename = get_pharmacist_name($conn);
$eid = (int)$_SESSION['user'];

$presets = get_date_range_presets();
$defaultStart = $presets[2]['start'];
$defaultEnd = $presets[2]['end'];

$start = trim((string)($_POST['start'] ?? $_GET['start'] ?? $defaultStart));
$end = trim((string)($_POST['end'] ?? $_GET['end'] ?? $defaultEnd));
$error = '';

if (!valid_iso_date($start) || !valid_iso_date($end)) {
    $error = 'Please enter valid start and end dates (YYYY-MM-DD).';
    $start = $defaultStart;
    $end = $defaultEnd;
} elseif ($start > $end) {
    $error = 'Start date cannot be later than end date.';
    $start = $defaultStart;
    $end = $defaultEnd;
}

// Personal KPIs (strictly scoped to signed-in pharmacist e_id)
$kpi = ['invoices' => 0, 'revenue' => 0.0, 'avg_basket' => 0.0, 'rx_linked' => 0];
$stmtKpi = $conn->prepare(
    "SELECT COUNT(*) AS cnt,
            COALESCE(SUM(total_amt), 0.00) AS rev,
            SUM(CASE WHEN rx_id IS NOT NULL THEN 1 ELSE 0 END) AS rx_cnt
     FROM sales
     WHERE e_id = ? AND status = 'Finalized' AND s_date >= ? AND s_date <= ?"
);
if ($stmtKpi) {
    $stmtKpi->bind_param('iss', $eid, $start, $end);
    $stmtKpi->execute();
    if ($r = $stmtKpi->get_result()->fetch_assoc()) {
        $kpi['invoices'] = (int)$r['cnt'];
        $kpi['revenue'] = round((float)$r['rev'], 2);
        $kpi['avg_basket'] = $kpi['invoices'] > 0 ? round($kpi['revenue'] / $kpi['invoices'], 2) : 0.0;
        $kpi['rx_linked'] = (int)$r['rx_cnt'];
    }
    $stmtKpi->close();
}

// Personal daily sales trend
$myTrend = ['labels' => [], 'values' => []];
$stmtTrend = $conn->prepare(
    "SELECT s_date, COALESCE(SUM(total_amt), 0.00) AS rev
     FROM sales
     WHERE e_id = ? AND status = 'Finalized' AND s_date >= ? AND s_date <= ?
     GROUP BY s_date
     ORDER BY s_date ASC"
);
if ($stmtTrend) {
    $stmtTrend->bind_param('iss', $eid, $start, $end);
    $stmtTrend->execute();
    $res = $stmtTrend->get_result();
    while ($r = $res->fetch_assoc()) {
        $myTrend['labels'][] = (string)$r['s_date'];
        $myTrend['values'][] = round((float)$r['rev'], 2);
    }
    $stmtTrend->close();
}

// Top 10 medicines dispensed by this pharmacist (no COGS/profit data exposed)
$myTopMeds = [];
$stmtMeds = $conn->prepare(
    "SELECT COALESCE(m.med_name, CONCAT('Med #', si.med_id)) AS med_name,
            SUM(si.sale_qty) AS units_dispensed,
            SUM(si.tot_price) AS billed_amt
     FROM sales_items si
     INNER JOIN sales s ON s.sale_id = si.sale_id
     LEFT JOIN meds m ON m.med_id = si.med_id
     WHERE s.e_id = ? AND s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
     GROUP BY si.med_id, m.med_name
     ORDER BY units_dispensed DESC, billed_amt DESC
     LIMIT 10"
);
if ($stmtMeds) {
    $stmtMeds->bind_param('iss', $eid, $start, $end);
    $stmtMeds->execute();
    $res = $stmtMeds->get_result();
    while ($r = $res->fetch_assoc()) {
        $myTopMeds[] = $r;
    }
    $stmtMeds->close();
}

// Payment mode split for this pharmacist's bills
$myPaySplit = [];
$stmtPay = $conn->prepare(
    "SELECT sp.payment_mode, COALESCE(SUM(sp.amount), 0.00) AS amt
     FROM sales_payments sp
     INNER JOIN sales s ON s.sale_id = sp.sale_id
     WHERE s.e_id = ? AND s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
     GROUP BY sp.payment_mode
     ORDER BY amt DESC"
);
if ($stmtPay) {
    $stmtPay->bind_param('iss', $eid, $start, $end);
    $stmtPay->execute();
    $res = $stmtPay->get_result();
    while ($r = $res->fetch_assoc()) {
        $myPaySplit[(string)$r['payment_mode']] = round((float)$r['amt'], 2);
    }
    $stmtPay->close();
}

$chartPayload = [
    'currency' => $currencySymbol,
    'trend' => $myTrend,
    'topMeds' => [
        'labels' => array_column($myTopMeds, 'med_name'),
        'values' => array_map('intval', array_column($myTopMeds, 'units_dispensed')),
        'subLabels' => array_map(fn ($r) => format_currency($r['billed_amt']), $myTopMeds),
    ],
    'paymentSplit' => [
        'labels' => array_keys($myPaySplit),
        'values' => array_values($myPaySplit),
    ],
];

$headerBtn = '<a href="pharm-sales.php" class="btn btn-secondary btn-sm">' . icon('receipt', 15) . '<span>My Sales History</span></a>';
render_page_start(
    'My Performance',
    'pharmacist',
    $ename,
    'Personal counter dispensing activity, daily billing trend, and payment breakdown',
    $headerBtn
);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="get" action="pharm-performance.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="start">Start Date</label>
      <input type="date" id="start" name="start" value="<?= e($start) ?>" required>
    </div>
    <div class="form-field">
      <label for="end">End Date</label>
      <input type="date" id="end" name="end" value="<?= e($end) ?>" required>
    </div>
    <div class="form-field">
      <button type="submit" class="btn btn-primary"><?= icon('chart', 16) ?><span>Update View</span></button>
    </div>
    <div class="form-field span-full">
      <?= render_date_range_presets('pharm-performance.php', [], $start, $end) ?>
    </div>
  </form>
</section>

<section class="kpi-grid" aria-label="Personal performance summary" style="margin-block-end: 1.25rem;">
  <article class="kpi-card">
    <div>
      <div class="kpi-label">My Finalized Bills</div>
      <div class="kpi-value"><?= (int)$kpi['invoices'] ?></div>
      <div class="kpi-sub"><?= e($start) ?> to <?= e($end) ?></div>
    </div>
    <span class="kpi-icon"><?= icon('receipt', 22) ?></span>
  </article>
  <article class="kpi-card">
    <div>
      <div class="kpi-label">My Counter Billing</div>
      <div class="kpi-value"><?= e(format_currency($kpi['revenue'])) ?></div>
      <div class="kpi-sub">Finalized invoices processed by you</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('chart', 22) ?></span>
  </article>
  <article class="kpi-card">
    <div>
      <div class="kpi-label">Average Basket Value</div>
      <div class="kpi-value"><?= e(format_currency($kpi['avg_basket'])) ?></div>
      <div class="kpi-sub">Per finalized invoice</div>
    </div>
    <span class="kpi-icon"><?= icon('cart', 22) ?></span>
  </article>
  <article class="kpi-card">
    <div>
      <div class="kpi-label">Rx-Linked Dispenses</div>
      <div class="kpi-value"><?= (int)$kpi['rx_linked'] ?></div>
      <div class="kpi-sub">Verified prescriptions dispensed</div>
    </div>
    <span class="kpi-icon"><?= icon('file-text', 22) ?></span>
  </article>
</section>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">My Daily Sales Trend</h2>
  </div>
  <div id="pharm-chart-trend" class="chart-box"></div>
</section>

<div class="dashboard-split">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Top Medicines I Dispensed (Units)</h2>
    </div>
    <div id="pharm-chart-meds" class="chart-box"></div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">My Payment-Mode Split</h2>
    </div>
    <div id="pharm-chart-payments" class="chart-box"></div>
  </section>
</div>

<script src="assets/js/charts.js"></script>
<script>
  document.addEventListener('DOMContentLoaded', () => {
    const data = <?= json_encode($chartPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const sym = data.currency || '₹';
    const fmtMoney = (v) => sym + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmtUnits = (v) => `${Math.round(Number(v || 0))} units`;

    PharmaciaCharts.line(document.getElementById('pharm-chart-trend'), {
      labels: data.trend.labels,
      values: data.trend.values,
      formatValue: fmtMoney,
      ariaLabel: 'My daily sales trend',
      emptyText: 'No finalized sales recorded in this date range.',
    });

    PharmaciaCharts.bar(document.getElementById('pharm-chart-meds'), {
      labels: data.topMeds.labels,
      values: data.topMeds.values,
      subLabels: data.topMeds.subLabels,
      horizontal: true,
      formatValue: fmtUnits,
      ariaLabel: 'Top medicines dispensed by you',
    });

    PharmaciaCharts.donut(document.getElementById('pharm-chart-payments'), {
      labels: data.paymentSplit.labels,
      values: data.paymentSplit.values,
      formatValue: fmtMoney,
      centerSub: 'Payments',
      ariaLabel: 'My payment mode split',
    });
  });
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
