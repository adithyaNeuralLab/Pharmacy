<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/analytics_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$currencySymbol = (string)($settings['currency_symbol'] ?? '₹');

// Default to This FY (Apr-Mar) or explicit start/end
$presets = get_date_range_presets();
$defaultStart = $presets[2]['start']; // 30d
$defaultEnd = $presets[2]['end'];

$start = trim((string)($_POST['start'] ?? $_GET['start'] ?? $defaultStart));
$end = trim((string)($_POST['end'] ?? $_GET['end'] ?? $defaultEnd));
$deadDays = max(7, min(730, (int)($_POST['dead_days'] ?? $_GET['dead_days'] ?? 60)));
$exportMode = trim((string)($_GET['export'] ?? ''));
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

$costMap = analytics_med_unit_cost_map($conn);
$pnl = analytics_compute_monthly_pnl($conn, $start, $end, $costMap);

// CSV Export for Monthly Profit & Loss Summary (formula-injection safe)
if ($exportMode === 'pnl_csv') {
    $filename = 'profit-loss-summary-' . $start . '-to-' . $end . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        $writeRow = function (array $cols) use ($out): void {
            fputcsv($out, array_map('csv_safe_cell', $cols));
        };
        $writeRow(['Pharmacy', $settings['pharmacy_name'], 'Period', $start . ' to ' . $end]);
        $writeRow([]);
        $writeRow(['Month', 'Finalized Invoices', 'Gross Revenue', 'GST (CGST+SGST)', 'Net Revenue (Ex-GST)', 'COGS (Batch Cost)', 'Gross Profit', 'Gross Margin (%)']);
        foreach ($pnl['months'] as $m) {
            $writeRow([
                $m['month'],
                $m['invoice_count'],
                number_format($m['gross_revenue'], 2, '.', ''),
                number_format($m['gst_total'], 2, '.', ''),
                number_format($m['net_revenue'], 2, '.', ''),
                number_format($m['cogs'], 2, '.', ''),
                number_format($m['gross_profit'], 2, '.', ''),
                number_format($m['margin_pct'], 1, '.', ''),
            ]);
        }
        $t = $pnl['totals'];
        $writeRow([
            'TOTAL',
            $t['invoice_count'],
            number_format($t['gross_revenue'], 2, '.', ''),
            number_format($t['gst_total'], 2, '.', ''),
            number_format($t['net_revenue'], 2, '.', ''),
            number_format($t['cogs'], 2, '.', ''),
            number_format($t['gross_profit'], 2, '.', ''),
            number_format($t['margin_pct'], 1, '.', ''),
        ]);
        fclose($out);
    }
    $conn->close();
    exit();
}

// 1. Sales Trend (Daily, Weekly, Monthly)
$trendDaily = ['labels' => [], 'values' => []];
$stmtD = $conn->prepare(
    "SELECT s_date AS bucket, COALESCE(SUM(total_amt), 0.00) AS rev
     FROM sales
     WHERE status = 'Finalized' AND s_date >= ? AND s_date <= ?
     GROUP BY s_date
     ORDER BY s_date ASC"
);
if ($stmtD) {
    $stmtD->bind_param('ss', $start, $end);
    $stmtD->execute();
    $res = $stmtD->get_result();
    while ($r = $res->fetch_assoc()) {
        $trendDaily['labels'][] = (string)$r['bucket'];
        $trendDaily['values'][] = round((float)$r['rev'], 2);
    }
    $stmtD->close();
}

$trendWeekly = ['labels' => [], 'values' => []];
$stmtW = $conn->prepare(
    "SELECT YEARWEEK(s_date, 3) AS yw,
            MIN(s_date) AS week_start,
            COALESCE(SUM(total_amt), 0.00) AS rev
     FROM sales
     WHERE status = 'Finalized' AND s_date >= ? AND s_date <= ?
     GROUP BY yw
     ORDER BY yw ASC"
);
if ($stmtW) {
    $stmtW->bind_param('ss', $start, $end);
    $stmtW->execute();
    $res = $stmtW->get_result();
    while ($r = $res->fetch_assoc()) {
        $trendWeekly['labels'][] = 'Wk ' . date('d M', strtotime((string)$r['week_start']));
        $trendWeekly['values'][] = round((float)$r['rev'], 2);
    }
    $stmtW->close();
}

$trendMonthly = ['labels' => [], 'values' => []];
foreach ($pnl['months'] as $pm) {
    $trendMonthly['labels'][] = $pm['month'];
    $trendMonthly['values'][] = $pm['gross_revenue'];
}

// 2. Top 10 Selling Medicines & Top 10 by Profit
$medPerf = [];
$stmtMed = $conn->prepare(
    "SELECT si.med_id,
            COALESCE(m.med_name, CONCAT('Med #', si.med_id)) AS med_name,
            COALESCE(m.category, 'General') AS category,
            SUM(si.sale_qty) AS units_sold,
            SUM(si.tot_price) AS gross_rev,
            SUM(CASE WHEN si.taxable_amt > 0 THEN si.taxable_amt ELSE (si.tot_price - si.cgst_amt - si.sgst_amt) END) AS net_rev,
            SUM(si.sale_qty * COALESCE(
                (SELECT b.unit_cost FROM med_batches b
                 WHERE b.med_id = si.med_id AND b.batch_no = SUBSTRING_INDEX(COALESCE(si.batch_no, ''), ',', 1)
                 LIMIT 1),
                0
            )) AS exact_batch_cogs,
            SUM(CASE WHEN (SELECT b.unit_cost FROM med_batches b
                           WHERE b.med_id = si.med_id AND b.batch_no = SUBSTRING_INDEX(COALESCE(si.batch_no, ''), ',', 1)
                           LIMIT 1) IS NULL THEN si.sale_qty ELSE 0 END) AS fallback_qty
     FROM sales_items si
     INNER JOIN sales s ON s.sale_id = si.sale_id
     LEFT JOIN meds m ON m.med_id = si.med_id
     WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
     GROUP BY si.med_id, m.med_name, m.category"
);
if ($stmtMed) {
    $stmtMed->bind_param('ss', $start, $end);
    $stmtMed->execute();
    $res = $stmtMed->get_result();
    while ($r = $res->fetch_assoc()) {
        $mid = (int)$r['med_id'];
        $cogs = round((float)$r['exact_batch_cogs'] + ((int)$r['fallback_qty'] * (float)($costMap[$mid] ?? 0.0)), 2);
        $netRev = round((float)$r['net_rev'], 2);
        $grossRev = round((float)$r['gross_rev'], 2);
        $profit = round($netRev - $cogs, 2);
        $medPerf[] = [
            'med_id' => $mid,
            'med_name' => (string)$r['med_name'],
            'category' => (string)$r['category'],
            'units_sold' => (int)$r['units_sold'],
            'gross_rev' => $grossRev,
            'net_rev' => $netRev,
            'cogs' => $cogs,
            'profit' => $profit,
            'margin_pct' => $netRev > 0 ? round(($profit / $netRev) * 100.0, 1) : 0.0,
        ];
    }
    $stmtMed->close();
}

$topSelling = $medPerf;
usort($topSelling, fn ($a, $b) => $b['gross_rev'] <=> $a['gross_rev']);
$topSelling = array_slice($topSelling, 0, 10);

$topProfit = $medPerf;
usort($topProfit, fn ($a, $b) => $b['profit'] <=> $a['profit']);
$topProfit = array_slice($topProfit, 0, 10);

// 3. Category Share Donut
$catTotals = [];
foreach ($medPerf as $mp) {
    $cat = $mp['category'] ?: 'Other';
    $catTotals[$cat] = round(($catTotals[$cat] ?? 0.0) + $mp['gross_rev'], 2);
}
arsort($catTotals);

// 4. Sales by Hour-of-Day Heatmap (Mon..Sun x 00..23)
$dowLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$hourLabels = array_map(fn ($h) => sprintf('%02d', $h), range(0, 23));
$heatMatrix = array_fill(0, 7, array_fill(0, 24, 0.0));
$stmtHeat = $conn->prepare(
    "SELECT WEEKDAY(s_date) AS wd, HOUR(COALESCE(s_time, '09:00:00')) AS hr, COALESCE(SUM(total_amt), 0.00) AS rev
     FROM sales
     WHERE status = 'Finalized' AND s_date >= ? AND s_date <= ?
     GROUP BY wd, hr"
);
if ($stmtHeat) {
    $stmtHeat->bind_param('ss', $start, $end);
    $stmtHeat->execute();
    $res = $stmtHeat->get_result();
    while ($r = $res->fetch_assoc()) {
        $wd = (int)$r['wd'];
        $hr = (int)$r['hr'];
        if ($wd >= 0 && $wd < 7 && $hr >= 0 && $hr < 24) {
            $heatMatrix[$wd][$hr] = round((float)$r['rev'], 2);
        }
    }
    $stmtHeat->close();
}

// 5. Payment-Mode Split
$paySplit = [];
$stmtPay = $conn->prepare(
    "SELECT sp.payment_mode, COALESCE(SUM(sp.amount), 0.00) AS amt
     FROM sales_payments sp
     INNER JOIN sales s ON s.sale_id = sp.sale_id
     WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
     GROUP BY sp.payment_mode
     ORDER BY amt DESC"
);
if ($stmtPay) {
    $stmtPay->bind_param('ss', $start, $end);
    $stmtPay->execute();
    $res = $stmtPay->get_result();
    while ($r = $res->fetch_assoc()) {
        $paySplit[(string)$r['payment_mode']] = round((float)$r['amt'], 2);
    }
    $stmtPay->close();
}

// 6. New vs Returning Customers in Date Range
$newCustCount = 0;
$returningCustCount = 0;
$newCustRev = 0.0;
$returningCustRev = 0.0;
$stmtCust = $conn->prepare(
    "SELECT s.c_id,
            SUM(s.total_amt) AS period_rev,
            COUNT(*) AS period_orders,
            (SELECT MIN(s2.s_date) FROM sales s2 WHERE s2.c_id = s.c_id AND s2.status = 'Finalized') AS first_sale_date
     FROM sales s
     WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
     GROUP BY s.c_id"
);
if ($stmtCust) {
    $stmtCust->bind_param('ss', $start, $end);
    $stmtCust->execute();
    $res = $stmtCust->get_result();
    while ($r = $res->fetch_assoc()) {
        $firstDate = (string)($r['first_sale_date'] ?? '');
        $periodOrders = (int)$r['period_orders'];
        $pRev = round((float)$r['period_rev'], 2);
        if ($firstDate >= $start && $periodOrders === 1) {
            $newCustCount++;
            $newCustRev = round($newCustRev + $pRev, 2);
        } else {
            $returningCustCount++;
            $returningCustRev = round($returningCustRev + $pRev, 2);
        }
    }
    $stmtCust->close();
}

// 7. Inventory Analytics: ABC, Dead Stock, Stock Turnover & Demand Forecast
$abc = analytics_compute_abc_analysis($conn, $start, $end);
$deadStock = analytics_compute_dead_stock($conn, $deadDays, $costMap);
$forecasts = analytics_compute_demand_forecasts($conn, 14);

// Current Inventory Cost Value for Stock Turnover Ratio
$inventoryCostValue = 0.0;
foreach ($forecasts as $mid => $f) {
    $uCost = (float)($costMap[$mid] ?? 0.0);
    $inventoryCostValue = round($inventoryCostValue + ($f['med_qty'] * $uCost), 2);
}
$periodDays = max(1, (int)round((strtotime($end) - strtotime($start)) / 86400) + 1);
$periodCogs = (float)$pnl['totals']['cogs'];
$periodTurnover = $inventoryCostValue > 0 ? round($periodCogs / $inventoryCostValue, 2) : 0.0;
$annualizedTurnover = $inventoryCostValue > 0 ? round(($periodCogs / $inventoryCostValue) * (365.0 / $periodDays), 2) : 0.0;

// Sort forecasts by 14d need desc for display
$forecastRows = array_values($forecasts);
usort($forecastRows, fn ($a, $b) => $b['forecast_14d'] <=> $a['forecast_14d'] ?: strcmp($a['med_name'], $b['med_name']));

$chartPayload = [
    'currency' => $currencySymbol,
    'trend' => [
        'daily' => $trendDaily,
        'weekly' => $trendWeekly,
        'monthly' => $trendMonthly,
    ],
    'topSelling' => [
        'labels' => array_column($topSelling, 'med_name'),
        'values' => array_column($topSelling, 'gross_rev'),
        'subLabels' => array_map(fn ($r) => $r['units_sold'] . ' units', $topSelling),
    ],
    'topProfit' => [
        'labels' => array_column($topProfit, 'med_name'),
        'values' => array_column($topProfit, 'profit'),
        'subLabels' => array_map(fn ($r) => $r['margin_pct'] . '% margin', $topProfit),
    ],
    'categoryShare' => [
        'labels' => array_keys($catTotals),
        'values' => array_values($catTotals),
    ],
    'heatmap' => [
        'rows' => $dowLabels,
        'cols' => $hourLabels,
        'matrix' => $heatMatrix,
    ],
    'paymentSplit' => [
        'labels' => array_keys($paySplit),
        'values' => array_values($paySplit),
    ],
    'customerSplit' => [
        'labels' => ['New Customers', 'Returning Customers'],
        'values' => [$newCustCount, $returningCustCount],
    ],
];

$pnlCsvHref = 'insights.php?export=pnl_csv&start=' . rawurlencode($start) . '&end=' . rawurlencode($end);
$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="' . e($pnlCsvHref) . '" class="btn btn-primary btn-sm">' . icon('download', 15) . '<span>Export P&amp;L CSV</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Insights</span></button>'
    . '</div>';

render_page_start(
    'Pharmacy Insights & Analytics',
    'admin',
    (string)$_SESSION['user'],
    'Sales trends, profitability, ABC inventory intelligence, dead stock, demand forecasting, and monthly P&L',
    $headerActions
);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="get" action="insights.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="start">Start Date</label>
      <input type="date" id="start" name="start" value="<?= e($start) ?>" required>
    </div>
    <div class="form-field">
      <label for="end">End Date</label>
      <input type="date" id="end" name="end" value="<?= e($end) ?>" required>
    </div>
    <div class="form-field">
      <label for="dead_days">Dead-Stock Window (Days)</label>
      <input type="number" id="dead_days" name="dead_days" min="7" max="730" value="<?= (int)$deadDays ?>">
    </div>
    <div class="form-field">
      <button type="submit" class="btn btn-primary"><?= icon('chart', 16) ?><span>Update Insights</span></button>
    </div>
    <div class="form-field span-full">
      <?= render_date_range_presets('insights.php', ['dead_days' => $deadDays], $start, $end) ?>
    </div>
  </form>
</section>

<!-- Top Financial & Inventory KPIs -->
<section class="kpi-grid" aria-label="Insights KPIs" style="margin-block-end: 1.25rem;">
  <article class="kpi-card">
    <div>
      <div class="kpi-label">Gross Revenue</div>
      <div class="kpi-value"><?= e(format_currency($pnl['totals']['gross_revenue'])) ?></div>
      <div class="kpi-sub"><?= (int)$pnl['totals']['invoice_count'] ?> finalized invoice<?= (int)$pnl['totals']['invoice_count'] === 1 ? '' : 's' ?> &bull; GST <?= e(format_currency($pnl['totals']['gst_total'])) ?></div>
    </div>
    <span class="kpi-icon"><?= icon('chart', 22) ?></span>
  </article>

  <article class="kpi-card">
    <div>
      <div class="kpi-label">Gross Profit &amp; Margin</div>
      <div class="kpi-value" style="color: <?= $pnl['totals']['gross_profit'] >= 0 ? 'var(--success)' : 'var(--danger)' ?>;">
        <?= e(format_currency($pnl['totals']['gross_profit'])) ?>
      </div>
      <div class="kpi-sub">Margin: <strong><?= e(number_format($pnl['totals']['margin_pct'], 1)) ?>%</strong> (COGS <?= e(format_currency($pnl['totals']['cogs'])) ?>)</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('percent', 22) ?></span>
  </article>

  <article class="kpi-card">
    <div>
      <div class="kpi-label">Stock Turnover Ratio</div>
      <div class="kpi-value"><?= e(number_format($annualizedTurnover, 2)) ?>&times;</div>
      <div class="kpi-sub">Period: <?= e(number_format($periodTurnover, 2)) ?>&times; &bull; Inv. Cost <?= e(format_currency($inventoryCostValue)) ?></div>
    </div>
    <span class="kpi-icon"><?= icon('repeat', 22) ?></span>
  </article>

  <article class="kpi-card">
    <div>
      <div class="kpi-label">Dead Stock Locked (<?= (int)$deadDays ?>d)</div>
      <div class="kpi-value"><?= e(format_currency($deadStock['total_value_locked'])) ?></div>
      <div class="kpi-sub"><?= (int)$deadStock['total_skus'] ?> SKU<?= (int)$deadStock['total_skus'] === 1 ? '' : 's' ?> with no sale in <?= (int)$deadDays ?>+ days</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('alert', 22) ?></span>
  </article>
</section>

<!-- Sales Trend (Daily / Weekly / Monthly Toggle) -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Sales Revenue Trend</h2>
      <p class="card-subtitle">Finalized sales performance from <?= e($start) ?> to <?= e($end) ?>.</p>
    </div>
    <div class="filter-chips no-print" role="group" aria-label="Trend granularity">
      <button type="button" class="chip-btn" data-trend-mode="daily" aria-pressed="true">Daily</button>
      <button type="button" class="chip-btn" data-trend-mode="weekly" aria-pressed="false">Weekly</button>
      <button type="button" class="chip-btn" data-trend-mode="monthly" aria-pressed="false">Monthly</button>
    </div>
  </div>
  <div id="chart-sales-trend" class="chart-box"></div>
</section>

<!-- Top 10 Selling Medicines & Top 10 by Profit -->
<div class="dashboard-split" style="margin-block-end: 1.25rem;">
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Top 10 Selling Medicines</h2>
        <p class="card-subtitle">Ranked by gross sales revenue in selected period.</p>
      </div>
    </div>
    <div id="chart-top-selling" class="chart-box"></div>
  </section>

  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Top 10 Medicines by Gross Profit</h2>
        <p class="card-subtitle">Net revenue (ex-GST) minus batch COGS.</p>
      </div>
    </div>
    <div id="chart-top-profit" class="chart-box"></div>
  </section>
</div>

<!-- Category Share, Payment Mode Split, New vs Returning Customers -->
<div class="insights-three-col" style="margin-block-end: 1.25rem;">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Category Share</h2>
    </div>
    <div id="chart-category-donut" class="chart-box"></div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Payment-Mode Split</h2>
    </div>
    <div id="chart-payment-donut" class="chart-box"></div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">New vs Returning Customers</h2>
    </div>
    <div id="chart-customer-donut" class="chart-box"></div>
    <div class="field-hint" style="margin-block-start:0.65rem;">
      New: <strong><?= $newCustCount ?></strong> (<?= e(format_currency($newCustRev)) ?>) &bull;
      Returning: <strong><?= $returningCustCount ?></strong> (<?= e(format_currency($returningCustRev)) ?>)
    </div>
  </section>
</div>

<!-- Sales by Hour-of-Day Heatmap -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Sales by Hour-of-Day Heatmap</h2>
      <p class="card-subtitle">Busiest counter hours across weekdays (hover cells for exact revenue).</p>
    </div>
  </div>
  <div id="chart-hour-heatmap" class="chart-box"></div>
</section>

<!-- Monthly Profit & Loss Summary -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Monthly Profit &amp; Loss Summary</h2>
      <p class="card-subtitle">Net revenue excludes collected GST; COGS uses exact dispensed batch cost (weighted batch average fallback).</p>
    </div>
    <a href="<?= e($pnlCsvHref) ?>" class="btn btn-secondary btn-sm no-print">
      <?= icon('download', 15) ?><span>Export P&amp;L CSV</span>
    </a>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="Monthly profit and loss summary">
    <table class="data-table" id="pnl-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-sort="text">Month</th>
          <th scope="col" data-sort="number">Invoices</th>
          <th scope="col" data-sort="number">Gross Revenue</th>
          <th scope="col" data-sort="number">GST</th>
          <th scope="col" data-sort="number">Net Revenue (Ex-GST)</th>
          <th scope="col" data-sort="number">COGS (Batch)</th>
          <th scope="col" data-sort="number">Gross Profit</th>
          <th scope="col" data-sort="number">Margin %</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($pnl['months'])): ?>
          <tr><td colspan="8" class="empty-state">No finalized invoices found in this period.</td></tr>
        <?php else: ?>
          <?php foreach ($pnl['months'] as $m): ?>
            <tr>
              <td><strong><?= e($m['month']) ?></strong></td>
              <td class="num"><?= (int)$m['invoice_count'] ?></td>
              <td class="num"><?= e(format_currency($m['gross_revenue'])) ?></td>
              <td class="num"><?= e(format_currency($m['gst_total'])) ?></td>
              <td class="num"><?= e(format_currency($m['net_revenue'])) ?></td>
              <td class="num"><?= e(format_currency($m['cogs'])) ?></td>
              <td class="num"><strong><?= e(format_currency($m['gross_profit'])) ?></strong></td>
              <td class="num">
                <span class="badge <?= $m['margin_pct'] >= 20 ? 'badge-success' : ($m['margin_pct'] >= 10 ? 'badge-warning' : 'badge-danger') ?>">
                  <?= e(number_format($m['margin_pct'], 1)) ?>%
                </span>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
      <?php if (!empty($pnl['months'])): $t = $pnl['totals']; ?>
        <tfoot>
          <tr>
            <th>TOTAL</th>
            <th class="num"><?= (int)$t['invoice_count'] ?></th>
            <th class="num"><?= e(format_currency($t['gross_revenue'])) ?></th>
            <th class="num"><?= e(format_currency($t['gst_total'])) ?></th>
            <th class="num"><?= e(format_currency($t['net_revenue'])) ?></th>
            <th class="num"><?= e(format_currency($t['cogs'])) ?></th>
            <th class="num"><?= e(format_currency($t['gross_profit'])) ?></th>
            <th class="num"><?= e(number_format($t['margin_pct'], 1)) ?>%</th>
          </tr>
        </tfoot>
      <?php endif; ?>
    </table>
  </div>
</section>

<!-- Inventory Analytics: ABC Analysis -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">ABC Inventory Revenue Analysis</h2>
      <p class="card-subtitle">Class A = top 80% revenue &bull; Class B = next 15% (80–95%) &bull; Class C = bottom 5% / zero sales.</p>
    </div>
    <div style="display:flex;gap:0.45rem;flex-wrap:wrap;">
      <span class="badge badge-success">A: <?= (int)$abc['summary']['A']['skus'] ?> SKUs (<?= e(number_format($abc['summary']['A']['share_pct'], 1)) ?>%)</span>
      <span class="badge badge-warning">B: <?= (int)$abc['summary']['B']['skus'] ?> SKUs (<?= e(number_format($abc['summary']['B']['share_pct'], 1)) ?>%)</span>
      <span class="badge badge-neutral">C: <?= (int)$abc['summary']['C']['skus'] ?> SKUs (<?= e(number_format($abc['summary']['C']['share_pct'], 1)) ?>%)</span>
    </div>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="ABC inventory analysis">
    <table class="data-table" id="abc-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-sort="text">Class</th>
          <th scope="col" data-sort="text">Medicine</th>
          <th scope="col" data-sort="number">Units Sold</th>
          <th scope="col" data-sort="number">Revenue</th>
          <th scope="col" data-sort="number">Revenue Share</th>
          <th scope="col" data-sort="number">Cumulative %</th>
          <th scope="col" data-sort="number">Current Stock</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($abc['items'] as $it):
          $clsBadge = $it['abc_class'] === 'A' ? 'badge-success' : ($it['abc_class'] === 'B' ? 'badge-warning' : 'badge-neutral');
        ?>
          <tr>
            <td><span class="badge <?= e($clsBadge) ?>">Class <?= e($it['abc_class']) ?></span></td>
            <td><strong><?= e($it['med_name']) ?></strong> <span class="field-hint"><?= e($it['category']) ?></span></td>
            <td class="num"><?= (int)$it['units_sold'] ?></td>
            <td class="num"><strong><?= e(format_currency($it['revenue'])) ?></strong></td>
            <td class="num"><?= e(number_format($it['share_pct'], 1)) ?>%</td>
            <td class="num"><?= e(number_format($it['cum_pct'], 1)) ?>%</td>
            <td class="num"><?= (int)$it['med_qty'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Demand Forecasting & Days of Stock Remaining -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Demand Forecasting &amp; Days of Stock Remaining</h2>
      <p class="card-subtitle">30/60/90-day weighted moving average &times; weekly seasonality factor predicting next 14-day demand.</p>
    </div>
    <a href="reorder-suggestions.php" class="btn btn-secondary btn-sm no-print">
      <?= icon('sparkles', 15) ?><span>Open Reorder Suggestions</span>
    </a>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="Demand forecast table">
    <table class="data-table" id="forecast-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-sort="text">Medicine</th>
          <th scope="col" data-sort="number">Stock</th>
          <th scope="col" data-sort="number">Avg/Day (30/60/90d)</th>
          <th scope="col" data-sort="number">Seasonality</th>
          <th scope="col" data-sort="number">Forecast Need (14d)</th>
          <th scope="col" data-sort="number">Days Remaining</th>
          <th scope="col" data-sort="number">Suggested Reorder</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($forecastRows as $fr):
          $daysRem = $fr['days_remaining'];
          $daysBadge = $daysRem === null ? 'badge-neutral' : ($daysRem <= 7 ? 'badge-danger' : ($daysRem <= 21 ? 'badge-warning' : 'badge-success'));
        ?>
          <tr>
            <td><strong><?= e($fr['med_name']) ?></strong> <span class="field-hint"><?= e($fr['category']) ?></span></td>
            <td class="num"><?= (int)$fr['med_qty'] ?></td>
            <td class="num">
              <strong><?= e(number_format($fr['forecast_daily'], 2)) ?></strong>
              <div class="field-hint"><?= e(number_format($fr['avg_30'], 2)) ?> / <?= e(number_format($fr['avg_60'], 2)) ?> / <?= e(number_format($fr['avg_90'], 2)) ?></div>
            </td>
            <td class="num"><?= e(number_format($fr['seasonality_factor'], 2)) ?>&times;</td>
            <td class="num"><strong><?= (int)$fr['forecast_14d'] ?></strong> units</td>
            <td class="num">
              <span class="badge <?= e($daysBadge) ?>"><?= $daysRem === null ? '∞ (No recent sales)' : (number_format($daysRem, 1) . ' d') ?></span>
            </td>
            <td class="num">
              <?php if ($fr['suggested_reorder'] > 0): ?>
                <span class="badge badge-warning">+<?= (int)$fr['suggested_reorder'] ?> units</span>
              <?php else: ?>
                <span class="field-hint">Covered</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Dead / Slow-Moving Stock -->
<section class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Dead / Slow-Moving Stock (No Sale in <?= (int)$deadDays ?>+ Days)</h2>
      <p class="card-subtitle">Capital locked in non-moving shelf stock valued at batch unit cost.</p>
    </div>
    <span class="badge badge-warning">Value Locked: <?= e(format_currency($deadStock['total_value_locked'])) ?></span>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="Dead stock table">
    <table class="data-table" id="dead-stock-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-sort="text">Medicine</th>
          <th scope="col" data-sort="text">Rack</th>
          <th scope="col" data-sort="number">On-Hand Qty</th>
          <th scope="col" data-sort="number">Unit Cost</th>
          <th scope="col" data-sort="number">Value Locked</th>
          <th scope="col" data-sort="text">Last Sale</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($deadStock['items'])): ?>
          <tr><td colspan="6" class="empty-state">Great news — every stocked medicine has sold within the last <?= (int)$deadDays ?> days!</td></tr>
        <?php else: ?>
          <?php foreach ($deadStock['items'] as $ds): ?>
            <tr>
              <td><strong><?= e($ds['med_name']) ?></strong> <span class="field-hint"><?= e($ds['category']) ?></span></td>
              <td><?= e($ds['location_rack'] ?: '—') ?></td>
              <td class="num"><?= (int)$ds['med_qty'] ?></td>
              <td class="num"><?= e(format_currency($ds['unit_cost'])) ?></td>
              <td class="num"><strong><?= e(format_currency($ds['value_locked'])) ?></strong></td>
              <td>
                <?php if ($ds['last_sale_date']): ?>
                  <?= e($ds['last_sale_date']) ?> <span class="field-hint">(<?= (int)$ds['days_idle'] ?>d ago)</span>
                <?php else: ?>
                  <span class="badge badge-danger">Never Sold</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<script src="assets/js/charts.js"></script>
<script>
  document.addEventListener('DOMContentLoaded', () => {
    const data = <?= json_encode($chartPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const sym = data.currency || '₹';
    const fmtMoney = (v) => sym + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmtCount = (v) => String(Math.round(Number(v || 0))) + ' customer' + (Math.round(Number(v || 0)) === 1 ? '' : 's');

    const trendEl = document.getElementById('chart-sales-trend');
    const renderTrend = (mode) => {
      const series = data.trend[mode] || data.trend.daily;
      PharmaciaCharts.line(trendEl, {
        labels: series.labels,
        values: series.values,
        formatValue: fmtMoney,
        ariaLabel: `Sales revenue trend (${mode})`,
        emptyText: 'No finalized sales recorded in this date range.',
      });
    };

    document.querySelectorAll('[data-trend-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        document.querySelectorAll('[data-trend-mode]').forEach((b) => b.setAttribute('aria-pressed', 'false'));
        btn.setAttribute('aria-pressed', 'true');
        renderTrend(btn.dataset.trendMode);
      });
    });
    renderTrend('daily');

    PharmaciaCharts.bar(document.getElementById('chart-top-selling'), {
      labels: data.topSelling.labels,
      values: data.topSelling.values,
      subLabels: data.topSelling.subLabels,
      horizontal: true,
      formatValue: fmtMoney,
      ariaLabel: 'Top 10 selling medicines by revenue',
    });

    PharmaciaCharts.bar(document.getElementById('chart-top-profit'), {
      labels: data.topProfit.labels,
      values: data.topProfit.values,
      subLabels: data.topProfit.subLabels,
      horizontal: true,
      color: '#16a34a',
      formatValue: fmtMoney,
      ariaLabel: 'Top 10 medicines by gross profit',
    });

    PharmaciaCharts.donut(document.getElementById('chart-category-donut'), {
      labels: data.categoryShare.labels,
      values: data.categoryShare.values,
      formatValue: fmtMoney,
      centerSub: 'Categories',
      ariaLabel: 'Category revenue share',
    });

    PharmaciaCharts.donut(document.getElementById('chart-payment-donut'), {
      labels: data.paymentSplit.labels,
      values: data.paymentSplit.values,
      formatValue: fmtMoney,
      centerSub: 'Payments',
      ariaLabel: 'Payment mode split',
    });

    PharmaciaCharts.donut(document.getElementById('chart-customer-donut'), {
      labels: data.customerSplit.labels,
      values: data.customerSplit.values,
      colors: ['#2563eb', '#0f766e'],
      formatValue: fmtCount,
      centerSub: 'Customers',
      ariaLabel: 'New vs returning customers',
    });

    PharmaciaCharts.heatmap(document.getElementById('chart-hour-heatmap'), {
      rows: data.heatmap.rows,
      cols: data.heatmap.cols,
      matrix: data.heatmap.matrix,
      formatValue: fmtMoney,
      ariaLabel: 'Sales by hour of day heatmap',
    });
  });
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
