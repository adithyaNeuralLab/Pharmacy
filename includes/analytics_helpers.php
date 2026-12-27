<?php
/**
 * Shared Analytics, Inventory Intelligence, Demand Forecasting, P&L & Date-Range Presets Helpers.
 * Single source of truth used by insights.php, reorder-suggestions.php, pharm-performance.php, and all reports.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/pharmacy_helpers.php';

/**
 * Compute standard pharmacy date-range presets: Today, 7d, 30d, and This FY (Apr-Mar).
 */
function get_date_range_presets(?string $todayIso = null): array
{
    $baseTs = $todayIso !== null && valid_iso_date($todayIso) ? strtotime($todayIso) : time();
    $today = date('Y-m-d', $baseTs);
    $year = (int)date('Y', $baseTs);
    $month = (int)date('n', $baseTs);
    $fyStartYear = $month >= 4 ? $year : ($year - 1);
    $fyStart = sprintf('%04d-04-01', $fyStartYear);

    return [
        [
            'key' => 'today',
            'label' => 'Today',
            'start' => $today,
            'end' => $today,
        ],
        [
            'key' => '7d',
            'label' => '7d',
            'start' => date('Y-m-d', strtotime('-6 days', $baseTs)),
            'end' => $today,
        ],
        [
            'key' => '30d',
            'label' => '30d',
            'start' => date('Y-m-d', strtotime('-29 days', $baseTs)),
            'end' => $today,
        ],
        [
            'key' => 'fy',
            'label' => 'This FY (Apr–Mar)',
            'start' => $fyStart,
            'end' => $today,
        ],
    ];
}

/**
 * Render consistent clickable date-range preset buttons for any report page.
 */
function render_date_range_presets(
    string $basePage,
    array $extraParams = [],
    string $activeStart = '',
    string $activeEnd = ''
): string {
    $presets = get_date_range_presets();
    $html = '<div class="date-presets-bar" role="group" aria-label="Date range presets">';
    foreach ($presets as $p) {
        $query = array_merge($extraParams, ['start' => $p['start'], 'end' => $p['end']]);
        $href = $basePage . '?' . http_build_query($query);
        $isActive = ($activeStart === $p['start'] && $activeEnd === $p['end']);
        $cls = $isActive ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm';
        $html .= '<a class="' . $cls . '" href="' . e($href) . '" data-date-preset="' . e($p['key']) . '">'
            . e($p['label']) . '</a>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Compute weighted average unit cost per medicine from `med_batches` (fallback latest `purchase`, fallback 65% of selling price).
 */
function analytics_med_unit_cost_map(mysqli $conn): array
{
    $costMap = [];

    // 1. Weighted average from med_batches (prefer active stock, fallback all batches)
    $resB = $conn->query(
        'SELECT med_id,
                SUM(CASE WHEN batch_qty > 0 THEN batch_qty * unit_cost ELSE 0 END) AS active_val,
                SUM(CASE WHEN batch_qty > 0 THEN batch_qty ELSE 0 END) AS active_qty,
                AVG(NULLIF(unit_cost, 0)) AS avg_cost
         FROM med_batches
         WHERE unit_cost > 0
         GROUP BY med_id'
    );
    if ($resB) {
        while ($r = $resB->fetch_assoc()) {
            $mid = (int)$r['med_id'];
            $aq = (int)$r['active_qty'];
            if ($aq > 0) {
                $costMap[$mid] = round(((float)$r['active_val']) / $aq, 2);
            } elseif ($r['avg_cost'] !== null) {
                $costMap[$mid] = round((float)$r['avg_cost'], 2);
            }
        }
        $resB->free();
    }

    // 2. Fallback to purchase history weighted unit cost
    $resP = $conn->query(
        'SELECT med_id, SUM(p_cost) / NULLIF(SUM(p_qty), 0) AS pur_unit_cost
         FROM purchase
         WHERE p_qty > 0 AND p_cost > 0
         GROUP BY med_id'
    );
    if ($resP) {
        while ($r = $resP->fetch_assoc()) {
            $mid = (int)$r['med_id'];
            if (!isset($costMap[$mid]) && $r['pur_unit_cost'] !== null) {
                $costMap[$mid] = round((float)$r['pur_unit_cost'], 2);
            }
        }
        $resP->free();
    }

    // 3. Final fallback to 65% of selling price for medicines with no batch/purchase records yet
    $resM = $conn->query('SELECT med_id, med_price FROM meds');
    if ($resM) {
        while ($r = $resM->fetch_assoc()) {
            $mid = (int)$r['med_id'];
            if (!isset($costMap[$mid])) {
                $costMap[$mid] = round(((float)$r['med_price']) * 0.65, 2);
            }
        }
        $resM->free();
    }

    return $costMap;
}

/**
 * Simple Demand Forecasting per medicine:
 * - Average daily sales over last 30 / 60 / 90 days (weighted moving average: 50% 30d + 30% 60d + 20% 90d)
 * - Weekly seasonality factor (from 90-day weekday profile + recent 7-day momentum, clamped to [0.80, 1.35])
 * - Forecast need for next $horizonDays days (default 14), days-of-stock remaining, and suggested reorder qty.
 */
function analytics_compute_demand_forecasts(mysqli $conn, int $horizonDays = 14): array
{
    $horizonDays = max(1, min(90, $horizonDays));
    $forecasts = [];

    // Load all medicines
    $meds = [];
    if ($resM = $conn->query('SELECT med_id, med_name, category, med_qty, min_stock, reorder_qty, med_price, location_rack FROM meds ORDER BY med_name ASC')) {
        while ($r = $resM->fetch_assoc()) {
            $meds[(int)$r['med_id']] = $r;
        }
        $resM->free();
    }

    // Pharmacy-wide 90-day weekday totals to estimate weekly seasonality baseline
    $globalWeekdayQty = array_fill(1, 7, 0);
    $resGw = $conn->query(
        "SELECT DAYOFWEEK(s.s_date) AS dow, COALESCE(SUM(si.sale_qty), 0) AS qty
         FROM sales_items si
         INNER JOIN sales s ON s.sale_id = si.sale_id
         WHERE s.status = 'Finalized'
           AND s.s_date >= DATE_SUB(CURDATE(), INTERVAL 89 DAY)
           AND s.s_date <= CURDATE()
         GROUP BY DAYOFWEEK(s.s_date)"
    );
    if ($resGw) {
        while ($r = $resGw->fetch_assoc()) {
            $d = (int)$r['dow'];
            if ($d >= 1 && $d <= 7) {
                $globalWeekdayQty[$d] = (int)$r['qty'];
            }
        }
        $resGw->free();
    }

    $globalTotal90 = array_sum($globalWeekdayQty);
    $globalWeekdayAvg = $globalTotal90 > 0 ? ($globalTotal90 / 7.0) : 0.0;
    // Upcoming 7-day weekday index ratio weighted toward the next 3 immediate trading days
    $upcomingWeekdayFactor = 1.0;
    if ($globalWeekdayAvg > 0) {
        $sumIdx = 0.0;
        for ($offset = 1; $offset <= 3; $offset++) {
            $dow = (int)date('w', strtotime("+{$offset} days")) + 1; // MySQL DAYOFWEEK: 1=Sun..7=Sat
            $sumIdx += ($globalWeekdayQty[$dow] / $globalWeekdayAvg);
        }
        $upcomingWeekdayFactor = $sumIdx / 3.0;
        if ($upcomingWeekdayFactor <= 0.1) {
            $upcomingWeekdayFactor = 1.0;
        }
    }

    // Per-medicine 7 / 30 / 60 / 90 day sales volumes
    $salesAgg = [];
    $resAgg = $conn->query(
        "SELECT si.med_id,
                SUM(CASE WHEN s.s_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) THEN si.sale_qty ELSE 0 END) AS qty_7,
                SUM(CASE WHEN s.s_date >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) THEN si.sale_qty ELSE 0 END) AS qty_30,
                SUM(CASE WHEN s.s_date >= DATE_SUB(CURDATE(), INTERVAL 59 DAY) THEN si.sale_qty ELSE 0 END) AS qty_60,
                SUM(si.sale_qty) AS qty_90
         FROM sales_items si
         INNER JOIN sales s ON s.sale_id = si.sale_id
         WHERE s.status = 'Finalized'
           AND s.s_date >= DATE_SUB(CURDATE(), INTERVAL 89 DAY)
           AND s.s_date <= CURDATE()
         GROUP BY si.med_id"
    );
    if ($resAgg) {
        while ($r = $resAgg->fetch_assoc()) {
            $salesAgg[(int)$r['med_id']] = [
                'qty_7' => (int)$r['qty_7'],
                'qty_30' => (int)$r['qty_30'],
                'qty_60' => (int)$r['qty_60'],
                'qty_90' => (int)$r['qty_90'],
            ];
        }
        $resAgg->free();
    }

    foreach ($meds as $mid => $m) {
        $agg = $salesAgg[$mid] ?? ['qty_7' => 0, 'qty_30' => 0, 'qty_60' => 0, 'qty_90' => 0];
        $avg7 = $agg['qty_7'] / 7.0;
        $avg30 = $agg['qty_30'] / 30.0;
        $avg60 = $agg['qty_60'] / 60.0;
        $avg90 = $agg['qty_90'] / 90.0;

        $baseDaily = (0.50 * $avg30) + (0.30 * $avg60) + (0.20 * $avg90);
        if ($agg['qty_90'] > 0 && $baseDaily > 0) {
            $momentum = $avg30 > 0 ? ($avg7 / $avg30) : 1.0;
            $rawSeason = (0.65 * $upcomingWeekdayFactor) + (0.35 * $momentum);
            $seasonFactor = round(max(0.80, min(1.35, $rawSeason)), 2);
        } else {
            $seasonFactor = 1.00;
        }

        $forecastDaily = round($baseDaily * $seasonFactor, 3);
        $forecastNeed = $forecastDaily > 0 ? (int)ceil($forecastDaily * $horizonDays) : 0;
        $stock = (int)$m['med_qty'];
        $daysRemaining = $forecastDaily > 0 ? round($stock / $forecastDaily, 1) : null;
        $suggestedReorder = max(0, $forecastNeed - $stock);

        $forecasts[$mid] = [
            'med_id' => $mid,
            'med_name' => (string)$m['med_name'],
            'category' => (string)$m['category'],
            'med_qty' => $stock,
            'min_stock' => (int)$m['min_stock'],
            'reorder_qty' => (int)$m['reorder_qty'],
            'qty_30' => $agg['qty_30'],
            'qty_60' => $agg['qty_60'],
            'qty_90' => $agg['qty_90'],
            'avg_30' => round($avg30, 2),
            'avg_60' => round($avg60, 2),
            'avg_90' => round($avg90, 2),
            'seasonality_factor' => $seasonFactor,
            'forecast_daily' => round($forecastDaily, 2),
            'forecast_14d' => $forecastNeed,
            'days_remaining' => $daysRemaining,
            'suggested_reorder' => $suggestedReorder,
        ];
    }

    return $forecasts;
}

/**
 * ABC Inventory Revenue Classification (A = top 80% revenue, B = next 15% [80-95%], C = remaining 5% / zero).
 */
function analytics_compute_abc_analysis(mysqli $conn, string $start, string $end): array
{
    $stmt = $conn->prepare(
        "SELECT m.med_id, m.med_name, m.category, m.med_qty,
                COALESCE(SUM(CASE WHEN s.sale_id IS NOT NULL THEN si.sale_qty ELSE 0 END), 0) AS units_sold,
                COALESCE(SUM(CASE WHEN s.sale_id IS NOT NULL THEN si.tot_price ELSE 0.00 END), 0.00) AS revenue
         FROM meds m
         LEFT JOIN sales_items si ON si.med_id = m.med_id
         LEFT JOIN sales s ON s.sale_id = si.sale_id
             AND s.status = 'Finalized'
             AND s.s_date >= ? AND s.s_date <= ?
         GROUP BY m.med_id, m.med_name, m.category, m.med_qty
         ORDER BY revenue DESC, units_sold DESC, m.med_name ASC"
    );

    $rows = [];
    $totalRev = 0.0;
    if ($stmt) {
        $stmt->bind_param('ss', $start, $end);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $rev = round((float)$r['revenue'], 2);
            $r['revenue'] = $rev;
            $r['units_sold'] = (int)$r['units_sold'];
            $r['med_qty'] = (int)$r['med_qty'];
            $totalRev = round($totalRev + $rev, 2);
            $rows[] = $r;
        }
        $stmt->close();
    }

    $summary = [
        'A' => ['skus' => 0, 'revenue' => 0.0, 'share_pct' => 0.0],
        'B' => ['skus' => 0, 'revenue' => 0.0, 'share_pct' => 0.0],
        'C' => ['skus' => 0, 'revenue' => 0.0, 'share_pct' => 0.0],
    ];

    $cumRev = 0.0;
    foreach ($rows as &$r) {
        $prevPct = $totalRev > 0 ? ($cumRev / $totalRev) * 100.0 : 100.0;
        $cumRev = round($cumRev + $r['revenue'], 2);
        $sharePct = $totalRev > 0 ? round(($r['revenue'] / $totalRev) * 100.0, 2) : 0.0;
        $cumPct = $totalRev > 0 ? round(($cumRev / $totalRev) * 100.0, 2) : 0.0;

        if ($r['revenue'] <= 0 || $totalRev <= 0) {
            $cls = 'C';
        } elseif ($prevPct < 80.0) {
            $cls = 'A';
        } elseif ($prevPct < 95.0) {
            $cls = 'B';
        } else {
            $cls = 'C';
        }

        $r['share_pct'] = $sharePct;
        $r['cum_pct'] = $cumPct;
        $r['abc_class'] = $cls;

        $summary[$cls]['skus']++;
        $summary[$cls]['revenue'] = round($summary[$cls]['revenue'] + $r['revenue'], 2);
    }
    unset($r);

    foreach ($summary as $k => &$s) {
        $s['share_pct'] = $totalRev > 0 ? round(($s['revenue'] / $totalRev) * 100.0, 1) : 0.0;
    }
    unset($s);

    return [
        'total_revenue' => $totalRev,
        'summary' => $summary,
        'items' => $rows,
    ];
}

/**
 * Dead / Slow-Moving Stock: medicines with stock > 0 and zero finalized sales in the last $deadDays days.
 */
function analytics_compute_dead_stock(mysqli $conn, int $deadDays = 60, ?array $costMap = null): array
{
    $deadDays = max(7, min(730, $deadDays));
    $costs = $costMap ?? analytics_med_unit_cost_map($conn);

    $stmt = $conn->prepare(
        "SELECT m.med_id, m.med_name, m.category, m.med_qty, m.location_rack, m.med_price,
                MAX(CASE WHEN s.status = 'Finalized' THEN s.s_date ELSE NULL END) AS last_sale_date
         FROM meds m
         LEFT JOIN sales_items si ON si.med_id = m.med_id
         LEFT JOIN sales s ON s.sale_id = si.sale_id
         WHERE m.med_qty > 0
         GROUP BY m.med_id, m.med_name, m.category, m.med_qty, m.location_rack, m.med_price
         HAVING last_sale_date IS NULL OR last_sale_date < DATE_SUB(CURDATE(), INTERVAL ? DAY)
         ORDER BY m.med_qty DESC, m.med_name ASC"
    );

    $items = [];
    $totalLocked = 0.0;
    $todayTs = strtotime(date('Y-m-d'));

    if ($stmt) {
        $stmt->bind_param('i', $deadDays);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $mid = (int)$r['med_id'];
            $qty = (int)$r['med_qty'];
            $unitCost = (float)($costs[$mid] ?? round((float)$r['med_price'] * 0.65, 2));
            $valLocked = round($qty * $unitCost, 2);
            $lastDate = $r['last_sale_date'] ? (string)$r['last_sale_date'] : null;
            $daysIdle = $lastDate !== null ? (int)floor(($todayTs - strtotime($lastDate)) / 86400) : null;

            $items[] = [
                'med_id' => $mid,
                'med_name' => (string)$r['med_name'],
                'category' => (string)$r['category'],
                'location_rack' => (string)$r['location_rack'],
                'med_qty' => $qty,
                'unit_cost' => $unitCost,
                'value_locked' => $valLocked,
                'last_sale_date' => $lastDate,
                'days_idle' => $daysIdle,
            ];
            $totalLocked = round($totalLocked + $valLocked, 2);
        }
        $stmt->close();
    }

    usort($items, fn ($a, $b) => $b['value_locked'] <=> $a['value_locked']);

    return [
        'dead_days' => $deadDays,
        'total_skus' => count($items),
        'total_value_locked' => $totalLocked,
        'items' => $items,
    ];
}

/**
 * Monthly Profit & Loss Summary (Gross Revenue, GST, Net Revenue ex-GST, Batch COGS, Gross Profit, Margin %).
 */
function analytics_compute_monthly_pnl(mysqli $conn, string $start, string $end, ?array $costMap = null): array
{
    $costs = $costMap ?? analytics_med_unit_cost_map($conn);
    $months = [];

    // 1. Invoice-level revenue & GST by month
    $stmtS = $conn->prepare(
        "SELECT DATE_FORMAT(s_date, '%Y-%m') AS ym,
                COUNT(*) AS invoice_count,
                COALESCE(SUM(total_amt), 0.00) AS gross_revenue,
                COALESCE(SUM(cgst_amt + sgst_amt), 0.00) AS gst_total,
                COALESCE(SUM(CASE WHEN taxable_amt > 0 THEN taxable_amt ELSE (total_amt - cgst_amt - sgst_amt) END), 0.00) AS net_revenue
         FROM sales
         WHERE status = 'Finalized' AND s_date >= ? AND s_date <= ?
         GROUP BY ym
         ORDER BY ym ASC"
    );
    if ($stmtS) {
        $stmtS->bind_param('ss', $start, $end);
        $stmtS->execute();
        $resS = $stmtS->get_result();
        while ($r = $resS->fetch_assoc()) {
            $ym = (string)$r['ym'];
            $months[$ym] = [
                'month' => $ym,
                'invoice_count' => (int)$r['invoice_count'],
                'gross_revenue' => round((float)$r['gross_revenue'], 2),
                'gst_total' => round((float)$r['gst_total'], 2),
                'net_revenue' => round((float)$r['net_revenue'], 2),
                'cogs' => 0.0,
                'gross_profit' => 0.0,
                'margin_pct' => 0.0,
            ];
        }
        $stmtS->close();
    }

    // 2. Line-item COGS by month (using exact batch unit_cost when batch_no matches, else weighted costMap)
    $stmtC = $conn->prepare(
        "SELECT DATE_FORMAT(s.s_date, '%Y-%m') AS ym,
                si.med_id,
                si.sale_qty,
                si.batch_no,
                (SELECT b.unit_cost FROM med_batches b
                 WHERE b.med_id = si.med_id AND b.batch_no = SUBSTRING_INDEX(COALESCE(si.batch_no, ''), ',', 1)
                 LIMIT 1) AS batch_unit_cost
         FROM sales_items si
         INNER JOIN sales s ON s.sale_id = si.sale_id
         WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?"
    );
    if ($stmtC) {
        $stmtC->bind_param('ss', $start, $end);
        $stmtC->execute();
        $resC = $stmtC->get_result();
        while ($r = $resC->fetch_assoc()) {
            $ym = (string)$r['ym'];
            if (!isset($months[$ym])) {
                continue;
            }
            $mid = (int)$r['med_id'];
            $qty = (int)$r['sale_qty'];
            $uCost = ($r['batch_unit_cost'] !== null && (float)$r['batch_unit_cost'] > 0)
                ? (float)$r['batch_unit_cost']
                : (float)($costs[$mid] ?? 0.0);
            $months[$ym]['cogs'] = round($months[$ym]['cogs'] + ($qty * $uCost), 2);
        }
        $stmtC->close();
    }

    $totals = [
        'invoice_count' => 0,
        'gross_revenue' => 0.0,
        'gst_total' => 0.0,
        'net_revenue' => 0.0,
        'cogs' => 0.0,
        'gross_profit' => 0.0,
        'margin_pct' => 0.0,
    ];

    foreach ($months as &$m) {
        $m['gross_profit'] = round($m['net_revenue'] - $m['cogs'], 2);
        $m['margin_pct'] = $m['net_revenue'] > 0 ? round(($m['gross_profit'] / $m['net_revenue']) * 100.0, 1) : 0.0;

        $totals['invoice_count'] += $m['invoice_count'];
        $totals['gross_revenue'] = round($totals['gross_revenue'] + $m['gross_revenue'], 2);
        $totals['gst_total'] = round($totals['gst_total'] + $m['gst_total'], 2);
        $totals['net_revenue'] = round($totals['net_revenue'] + $m['net_revenue'], 2);
        $totals['cogs'] = round($totals['cogs'] + $m['cogs'], 2);
    }
    unset($m);

    $totals['gross_profit'] = round($totals['net_revenue'] - $totals['cogs'], 2);
    $totals['margin_pct'] = $totals['net_revenue'] > 0 ? round(($totals['gross_profit'] / $totals['net_revenue']) * 100.0, 1) : 0.0;

    return [
        'months' => array_values($months),
        'totals' => $totals,
    ];
}
