<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);

$start = trim((string)($_POST['start'] ?? $_GET['start'] ?? date('Y-m-d', strtotime('-30 days'))));
$end = trim((string)($_POST['end'] ?? $_GET['end'] ?? date('Y-m-d')));
$exportMode = trim((string)($_GET['export'] ?? ''));
$error = '';

$rateSlabs = [];
foreach (allowed_gst_rates() as $r) {
    $key = number_format($r, 2, '.', '');
    $rateSlabs[$key] = [
        'gst_percent' => $r,
        'cgst_rate' => round($r / 2.0, 2),
        'sgst_rate' => round($r / 2.0, 2),
        'invoice_count' => 0,
        'total_qty' => 0,
        'taxable_amt' => 0.0,
        'cgst_amt' => 0.0,
        'sgst_amt' => 0.0,
        'total_gst' => 0.0,
        'gross_value' => 0.0,
    ];
}

$hsnRows = [];
$invoices = [];
$paymentTotals = ['Cash' => 0.0, 'UPI' => 0.0, 'Card' => 0.0, 'Credit' => 0.0];
$kpi = [
    'invoice_count' => 0,
    'taxable_amt' => 0.0,
    'cgst_amt' => 0.0,
    'sgst_amt' => 0.0,
    'total_gst' => 0.0,
    'bill_discount_amt' => 0.0,
    'loyalty_discount_amt' => 0.0,
    'round_off' => 0.0,
    'grand_total' => 0.0,
];

if ($start !== '' && $end !== '') {
    if (!valid_iso_date($start) || !valid_iso_date($end)) {
        $error = 'Please enter valid start and end dates (YYYY-MM-DD).';
    } elseif ($start > $end) {
        $error = 'Start date cannot be later than end date.';
    } else {
        // 1. GSTR-1 Rate-Wise Aggregation (Finalized Invoices)
        $stmtRate = $conn->prepare(
            "SELECT
                CASE WHEN si.gst_percent > 0 OR si.taxable_amt > 0 THEN si.gst_percent ELSE COALESCE(m.gst_percent, 0) END AS rate,
                COUNT(DISTINCT s.sale_id) AS invoice_count,
                COALESCE(SUM(si.sale_qty), 0) AS total_qty,
                COALESCE(SUM(si.taxable_amt), 0.00) AS taxable_amt,
                COALESCE(SUM(si.cgst_amt), 0.00) AS cgst_amt,
                COALESCE(SUM(si.sgst_amt), 0.00) AS sgst_amt,
                COALESCE(SUM(si.taxable_amt + si.cgst_amt + si.sgst_amt), 0.00) AS supply_val
             FROM sales s
             INNER JOIN sales_items si ON si.sale_id = s.sale_id
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
             GROUP BY rate
             ORDER BY rate ASC"
        );
        $stmtRate->bind_param('ss', $start, $end);
        $stmtRate->execute();
        $resRate = $stmtRate->get_result();
        while ($row = $resRate->fetch_assoc()) {
            $r = round((float)$row['rate'], 2);
            $k = number_format($r, 2, '.', '');
            if (!isset($rateSlabs[$k])) {
                $rateSlabs[$k] = [
                    'gst_percent' => $r,
                    'cgst_rate' => round($r / 2.0, 2),
                    'sgst_rate' => round($r / 2.0, 2),
                    'invoice_count' => 0,
                    'total_qty' => 0,
                    'taxable_amt' => 0.0,
                    'cgst_amt' => 0.0,
                    'sgst_amt' => 0.0,
                    'total_gst' => 0.0,
                    'gross_value' => 0.0,
                ];
            }
            $cgst = round((float)$row['cgst_amt'], 2);
            $sgst = round((float)$row['sgst_amt'], 2);
            $rateSlabs[$k]['invoice_count'] = (int)$row['invoice_count'];
            $rateSlabs[$k]['total_qty'] = (int)$row['total_qty'];
            $rateSlabs[$k]['taxable_amt'] = round((float)$row['taxable_amt'], 2);
            $rateSlabs[$k]['cgst_amt'] = $cgst;
            $rateSlabs[$k]['sgst_amt'] = $sgst;
            $rateSlabs[$k]['total_gst'] = round($cgst + $sgst, 2);
            $rateSlabs[$k]['gross_value'] = round((float)$row['supply_val'], 2);
        }
        $stmtRate->close();
        ksort($rateSlabs, SORT_NUMERIC);

        // 2. HSN-Wise Summary (GSTR-1 Table 12 Style)
        $stmtHsn = $conn->prepare(
            "SELECT
                COALESCE(NULLIF(si.hsn_code, ''), NULLIF(m.hsn_code, ''), 'UNSPECIFIED') AS hsn_code,
                CASE WHEN si.gst_percent > 0 OR si.taxable_amt > 0 THEN si.gst_percent ELSE COALESCE(m.gst_percent, 0) END AS rate,
                COALESCE(SUM(si.sale_qty), 0) AS total_qty,
                COALESCE(SUM(si.taxable_amt), 0.00) AS taxable_amt,
                COALESCE(SUM(si.cgst_amt), 0.00) AS cgst_amt,
                COALESCE(SUM(si.sgst_amt), 0.00) AS sgst_amt,
                COALESCE(SUM(si.taxable_amt + si.cgst_amt + si.sgst_amt), 0.00) AS supply_val
             FROM sales s
             INNER JOIN sales_items si ON si.sale_id = s.sale_id
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
             GROUP BY hsn_code, rate
             ORDER BY hsn_code ASC, rate ASC"
        );
        $stmtHsn->bind_param('ss', $start, $end);
        $stmtHsn->execute();
        $resHsn = $stmtHsn->get_result();
        while ($row = $resHsn->fetch_assoc()) {
            $hsnRows[] = $row;
        }
        $stmtHsn->close();

        // 3. Payment Mode Totals for Period
        $stmtPay = $conn->prepare(
            "SELECT sp.payment_mode, COALESCE(SUM(sp.amount), 0.00) AS amt
             FROM sales_payments sp
             INNER JOIN sales s ON s.sale_id = sp.sale_id
             WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
             GROUP BY sp.payment_mode"
        );
        $stmtPay->bind_param('ss', $start, $end);
        $stmtPay->execute();
        $resPay = $stmtPay->get_result();
        while ($row = $resPay->fetch_assoc()) {
            $m = (string)$row['payment_mode'];
            if (isset($paymentTotals[$m])) {
                $paymentTotals[$m] = round((float)$row['amt'], 2);
            }
        }
        $stmtPay->close();

        // 4. Finalized Invoices Register
        $stmtInv = $conn->prepare(
            "SELECT s.sale_id, s.s_date, s.s_time,
                    CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name,
                    s.subtotal_amt, s.bill_discount_amt, s.discount_amt,
                    s.taxable_amt, s.cgst_amt, s.sgst_amt, s.round_off, s.total_amt,
                    (SELECT GROUP_CONCAT(CONCAT(sp.payment_mode, ':', FORMAT(sp.amount, 2)) ORDER BY sp.payment_id SEPARATOR ' | ')
                     FROM sales_payments sp WHERE sp.sale_id = s.sale_id) AS payment_summary
             FROM sales s
             LEFT JOIN customer c ON c.c_id = s.c_id
             WHERE s.status = 'Finalized' AND s.s_date >= ? AND s.s_date <= ?
             ORDER BY s.s_date DESC, s.sale_id DESC"
        );
        $stmtInv->bind_param('ss', $start, $end);
        $stmtInv->execute();
        $resInv = $stmtInv->get_result();
        while ($row = $resInv->fetch_assoc()) {
            $invoices[] = $row;
            $kpi['invoice_count']++;
            $kpi['taxable_amt'] = round($kpi['taxable_amt'] + (float)$row['taxable_amt'], 2);
            $kpi['cgst_amt'] = round($kpi['cgst_amt'] + (float)$row['cgst_amt'], 2);
            $kpi['sgst_amt'] = round($kpi['sgst_amt'] + (float)$row['sgst_amt'], 2);
            $kpi['bill_discount_amt'] = round($kpi['bill_discount_amt'] + (float)$row['bill_discount_amt'], 2);
            $kpi['loyalty_discount_amt'] = round($kpi['loyalty_discount_amt'] + (float)$row['discount_amt'], 2);
            $kpi['round_off'] = round($kpi['round_off'] + (float)$row['round_off'], 2);
            $kpi['grand_total'] = round($kpi['grand_total'] + (float)$row['total_amt'], 2);
        }
        $stmtInv->close();
        $kpi['total_gst'] = round($kpi['cgst_amt'] + $kpi['sgst_amt'], 2);

        // Server-side CSV Export (GSTR-1 Rate Summary + Invoice Register) with formula-injection sanitization
        if ($exportMode === 'csv') {
            $filename = 'gstr1-summary-' . $start . '-to-' . $end . '.csv';
            header('Content-Type: text/csv; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: attachment; filename="' . $filename . '"');

            $out = fopen('php://output', 'wb');
            if ($out !== false) {
                $writeRow = function (array $cols) use ($out): void {
                    fputcsv($out, array_map('csv_safe_cell', $cols));
                };

                $writeRow(['Pharmacy', $settings['pharmacy_name'], 'GSTIN', $settings['gstin'], 'Period', $start . ' to ' . $end]);
                $writeRow([]);
                $writeRow(['GSTR-1 SUMMARY BY TAX RATE']);
                $writeRow(['GST Slab (%)', 'CGST Rate (%)', 'SGST Rate (%)', 'Invoices', 'Qty Sold', 'Taxable Value', 'CGST Amount', 'SGST Amount', 'Total GST', 'Total Supply Value']);
                foreach ($rateSlabs as $slab) {
                    $writeRow([
                        number_format($slab['gst_percent'], 2, '.', ''),
                        number_format($slab['cgst_rate'], 2, '.', ''),
                        number_format($slab['sgst_rate'], 2, '.', ''),
                        $slab['invoice_count'],
                        $slab['total_qty'],
                        number_format($slab['taxable_amt'], 2, '.', ''),
                        number_format($slab['cgst_amt'], 2, '.', ''),
                        number_format($slab['sgst_amt'], 2, '.', ''),
                        number_format($slab['total_gst'], 2, '.', ''),
                        number_format($slab['gross_value'], 2, '.', ''),
                    ]);
                }
                $writeRow([]);
                $writeRow(['INVOICE-WISE GST REGISTER']);
                $writeRow(['Invoice #', 'Date', 'Customer', 'Taxable Value', 'CGST', 'SGST', 'Bill Discount', 'Loyalty Discount', 'Round-Off', 'Invoice Total', 'Payments']);
                foreach ($invoices as $inv) {
                    $writeRow([
                        '#' . (int)$inv['sale_id'],
                        $inv['s_date'],
                        $inv['customer_name'] ?: 'Walk-in',
                        number_format((float)$inv['taxable_amt'], 2, '.', ''),
                        number_format((float)$inv['cgst_amt'], 2, '.', ''),
                        number_format((float)$inv['sgst_amt'], 2, '.', ''),
                        number_format((float)$inv['bill_discount_amt'], 2, '.', ''),
                        number_format((float)$inv['discount_amt'], 2, '.', ''),
                        number_format((float)$inv['round_off'], 2, '.', ''),
                        number_format((float)$inv['total_amt'], 2, '.', ''),
                        $inv['payment_summary'] ?: 'Cash',
                    ]);
                }
                fclose($out);
            }
            $conn->close();
            exit();
        }
    }
}

$csvQuery = 'gstreport.php?export=csv&start=' . rawurlencode($start) . '&end=' . rawurlencode($end);
$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="' . e($csvQuery) . '" class="btn btn-primary btn-sm">' . icon('download', 15) . '<span>Export GSTR-1 CSV</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 16) . '<span>Print Report</span></button>'
    . '</div>';
render_page_start('GST Summary Report', 'admin', (string)$_SESSION['user'], 'GSTR-1 style tax slab breakdown, HSN summary, and invoice GST register', $headerBtn);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="gstreport.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="start">Start Date</label>
      <input type="date" id="start" name="start" value="<?= e($start) ?>" required>
    </div>

    <div class="form-field">
      <label for="end">End Date</label>
      <input type="date" id="end" name="end" value="<?= e($end) ?>" required>
    </div>

    <div class="form-field" style="flex-direction: row; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
      <button type="submit" name="submit" value="1" class="btn btn-primary">Generate GST Report</button>
      <a class="btn btn-ghost btn-sm" href="gstreport.php?start=<?= e(date('Y-m-d', strtotime('-7 days'))) ?>&end=<?= e(date('Y-m-d')) ?>">Last 7 Days</a>
      <a class="btn btn-ghost btn-sm" href="gstreport.php?start=<?= e(date('Y-m-d', strtotime('-30 days'))) ?>&end=<?= e(date('Y-m-d')) ?>">Last 30 Days</a>
      <a class="btn btn-ghost btn-sm" href="gstreport.php?start=<?= e(date('Y-m-01')) ?>&end=<?= e(date('Y-m-d')) ?>">This Month</a>
      <a class="btn btn-ghost btn-sm" href="gstreport.php?start=<?= e(date('Y-m-d', strtotime('-90 days'))) ?>&end=<?= e(date('Y-m-d')) ?>">Last 90 Days</a>
    </div>
  </form>
</section>

<div class="print-only" style="margin-block-end: 1rem; border-block-end: 1px solid #cbd5e1; padding-block-end: 0.75rem;">
  <strong style="font-size: 1.2rem;"><?= e($settings['pharmacy_name']) ?></strong>
  <div style="font-size: 0.85rem; color: #475569;">
    GSTIN: <?= e($settings['gstin'] ?: 'N/A') ?> &bull; GSTR-1 Outward Supply Summary (<?= e($start) ?> to <?= e($end) ?>)
  </div>
</div>

<section class="kpi-grid" aria-label="GST report summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total Taxable Value</div>
      <div class="kpi-value"><?= e(format_currency($kpi['taxable_amt'])) ?></div>
      <div class="kpi-sub"><?= $kpi['invoice_count'] ?> finalized invoice<?= $kpi['invoice_count'] === 1 ? '' : 's' ?></div>
    </div>
    <span class="kpi-icon"><?= icon('receipt', 22) ?></span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total GST (CGST + SGST)</div>
      <div class="kpi-value"><?= e(format_currency($kpi['total_gst'])) ?></div>
      <div class="kpi-sub">CGST <?= e(format_currency($kpi['cgst_amt'])) ?> &bull; SGST <?= e(format_currency($kpi['sgst_amt'])) ?></div>
    </div>
    <span class="kpi-icon is-info"><?= icon('percent', 22) ?></span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Net Invoice Value</div>
      <div class="kpi-value"><?= e(format_currency($kpi['grand_total'])) ?></div>
      <div class="kpi-sub">Round-off: <?= ($kpi['round_off'] >= 0 ? '+' : '') . e(format_currency($kpi['round_off'])) ?></div>
    </div>
    <span class="kpi-icon"><?= icon('chart', 22) ?></span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Collections Breakdown</div>
      <div class="kpi-value"><?= e(format_currency(array_sum($paymentTotals))) ?></div>
      <div class="kpi-sub">
        Cash <?= e(format_currency($paymentTotals['Cash'])) ?> &bull; UPI <?= e(format_currency($paymentTotals['UPI'])) ?>
        &bull; Card <?= e(format_currency($paymentTotals['Card'])) ?> &bull; Credit <?= e(format_currency($paymentTotals['Credit'])) ?>
      </div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('award', 22) ?></span>
  </div>
</section>

<div class="stack-lg">
  <!-- GSTR-1 Rate-Wise Summary -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">GSTR-1 Style Summary by Tax Rate</h2>
        <p class="page-subtitle">Finalized intra-state outward supplies from <?= e($start) ?> to <?= e($end) ?></p>
      </div>
      <div class="toolbar-meta">
        <button type="button" class="btn btn-secondary btn-sm no-print" data-export-csv="gst-rate-table" data-export-name="gstr1-by-rate.csv">
          <?= icon('download', 15) ?><span>Export Table CSV</span>
        </button>
      </div>
    </div>

    <div class="table-wrapper" tabindex="0" role="region" aria-label="GSTR-1 tax rate summary">
      <table class="data-table" id="gst-rate-table">
        <thead>
          <tr>
            <th scope="col">GST Rate</th>
            <th scope="col">Split (CGST+SGST)</th>
            <th scope="col">Invoices</th>
            <th scope="col">Units Sold</th>
            <th scope="col">Taxable Value</th>
            <th scope="col">CGST</th>
            <th scope="col">SGST</th>
            <th scope="col">Total GST</th>
            <th scope="col">Total Supply</th>
          </tr>
        </thead>
        <tbody>
          <?php
          $sumQty = 0;
          $sumTaxable = 0.0;
          $sumCgst = 0.0;
          $sumSgst = 0.0;
          $sumGst = 0.0;
          $sumSupply = 0.0;
          foreach ($rateSlabs as $slab):
            $sumQty += $slab['total_qty'];
            $sumTaxable = round($sumTaxable + $slab['taxable_amt'], 2);
            $sumCgst = round($sumCgst + $slab['cgst_amt'], 2);
            $sumSgst = round($sumSgst + $slab['sgst_amt'], 2);
            $sumGst = round($sumGst + $slab['total_gst'], 2);
            $sumSupply = round($sumSupply + $slab['gross_value'], 2);
            $rLabel = rtrim(rtrim(number_format($slab['gst_percent'], 2), '0'), '.');
            $hLabel = rtrim(rtrim(number_format($slab['cgst_rate'], 2), '0'), '.');
          ?>
            <tr>
              <td><span class="badge <?= $slab['total_qty'] > 0 ? 'badge-info' : 'badge-neutral' ?>"><?= e($rLabel) ?>% GST</span></td>
              <td class="num"><?= e($hLabel) ?>% + <?= e($hLabel) ?>%</td>
              <td class="num"><?= (int)$slab['invoice_count'] ?></td>
              <td class="num"><?= (int)$slab['total_qty'] ?></td>
              <td class="num"><?= e(format_currency($slab['taxable_amt'])) ?></td>
              <td class="num"><?= e(format_currency($slab['cgst_amt'])) ?></td>
              <td class="num"><?= e(format_currency($slab['sgst_amt'])) ?></td>
              <td class="num"><strong><?= e(format_currency($slab['total_gst'])) ?></strong></td>
              <td class="num"><strong><?= e(format_currency($slab['gross_value'])) ?></strong></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <td colspan="3"><strong>Total Outward Supplies</strong></td>
            <td class="num"><strong><?= $sumQty ?></strong></td>
            <td class="num"><strong><?= e(format_currency($sumTaxable)) ?></strong></td>
            <td class="num"><strong><?= e(format_currency($sumCgst)) ?></strong></td>
            <td class="num"><strong><?= e(format_currency($sumSgst)) ?></strong></td>
            <td class="num"><strong><?= e(format_currency($sumGst)) ?></strong></td>
            <td class="num"><strong><?= e(format_currency($sumSupply)) ?></strong></td>
          </tr>
        </tfoot>
      </table>
    </div>
  </section>

  <!-- HSN-Wise Summary (GSTR-1 Table 12) -->
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">HSN-Wise Summary (<?= count($hsnRows) ?>)</h2>
      <div class="toolbar-meta">
        <button type="button" class="btn btn-secondary btn-sm no-print" data-export-csv="gst-hsn-table" data-export-name="gstr1-hsn-summary.csv">
          <?= icon('download', 15) ?><span>Export CSV</span>
        </button>
      </div>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="HSN wise GST summary">
      <table class="data-table" id="gst-hsn-table" data-sortable>
        <thead>
          <tr>
            <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="gst-hsn-table" command="--sort" aria-description="Sortable"><span>HSN Code</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-hsn-table" command="--sort" aria-description="Sortable"><span>GST %</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-hsn-table" command="--sort" aria-description="Sortable"><span>Total Qty</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-hsn-table" command="--sort" aria-description="Sortable"><span>Taxable Value</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-hsn-table" command="--sort" aria-description="Sortable"><span>CGST</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-hsn-table" command="--sort" aria-description="Sortable"><span>SGST</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-hsn-table" command="--sort" aria-description="Sortable"><span>Total Supply</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($hsnRows)): ?>
            <tr data-empty-row><td colspan="7" class="empty-state">No finalized GST transactions found in this period.</td></tr>
          <?php else: ?>
            <?php foreach ($hsnRows as $hr):
              $rLabel = rtrim(rtrim(number_format((float)$hr['rate'], 2), '0'), '.');
            ?>
              <tr>
                <td><code><?= e($hr['hsn_code']) ?></code></td>
                <td class="num" data-value="<?= (float)$hr['rate'] ?>"><?= e($rLabel) ?>%</td>
                <td class="num" data-value="<?= (int)$hr['total_qty'] ?>"><?= (int)$hr['total_qty'] ?></td>
                <td class="num" data-value="<?= (float)$hr['taxable_amt'] ?>"><?= e(format_currency($hr['taxable_amt'])) ?></td>
                <td class="num" data-value="<?= (float)$hr['cgst_amt'] ?>"><?= e(format_currency($hr['cgst_amt'])) ?></td>
                <td class="num" data-value="<?= (float)$hr['sgst_amt'] ?>"><?= e(format_currency($hr['sgst_amt'])) ?></td>
                <td class="num" data-value="<?= (float)$hr['supply_val'] ?>"><strong><?= e(format_currency($hr['supply_val'])) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Invoice-Wise GST Register -->
  <section class="card">
    <div class="table-toolbar">
      <search class="search-box">
        <span class="search-icon"><?= icon('search', 16) ?></span>
        <input type="search" id="gst-inv-search" placeholder="Filter invoices by ID, customer, date, or payment mode..." aria-label="Filter GST invoice register" data-table-filter="gst-invoices-table">
        <kbd class="search-kbd" aria-hidden="true">/</kbd>
      </search>
      <div class="toolbar-meta">
        <span data-row-count="gst-invoices-table"><?= count($invoices) ?> record<?= count($invoices) === 1 ? '' : 's' ?></span>
        <button type="button" class="btn btn-secondary btn-sm no-print" data-export-csv="gst-invoices-table" data-export-name="gst-invoice-register.csv">
          <?= icon('download', 15) ?><span>Export CSV</span>
        </button>
      </div>
    </div>

    <div class="table-wrapper" tabindex="0" role="region" aria-label="Invoice wise GST register">
      <table class="data-table" id="gst-invoices-table" data-sortable>
        <thead>
          <tr>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Invoice #</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Customer</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Taxable</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>CGST</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>SGST</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Discounts</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Round-Off</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Total</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="gst-invoices-table" command="--sort" aria-description="Sortable"><span>Payments</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($invoices)): ?>
            <tr data-empty-row><td colspan="10" class="empty-state">No finalized invoices recorded in this date range.</td></tr>
          <?php else: ?>
            <?php foreach ($invoices as $inv):
              $totDisc = round((float)$inv['bill_discount_amt'] + (float)$inv['discount_amt'], 2);
              $ro = (float)$inv['round_off'];
            ?>
              <tr>
                <td class="num" data-value="<?= (int)$inv['sale_id'] ?>"><a href="pos2.php?sid=<?= (int)$inv['sale_id'] ?>"><strong>#<?= (int)$inv['sale_id'] ?></strong></a></td>
                <td class="num"><?= e($inv['s_date']) ?></td>
                <td><?= e($inv['customer_name'] ?: 'Walk-in') ?></td>
                <td class="num" data-value="<?= (float)$inv['taxable_amt'] ?>"><?= e(format_currency($inv['taxable_amt'])) ?></td>
                <td class="num" data-value="<?= (float)$inv['cgst_amt'] ?>"><?= e(format_currency($inv['cgst_amt'])) ?></td>
                <td class="num" data-value="<?= (float)$inv['sgst_amt'] ?>"><?= e(format_currency($inv['sgst_amt'])) ?></td>
                <td class="num" data-value="<?= $totDisc ?>"><?= e(format_currency($totDisc)) ?></td>
                <td class="num" data-value="<?= $ro ?>"><?= ($ro >= 0 ? '+' : '') . e(format_currency($ro)) ?></td>
                <td class="num" data-value="<?= (float)$inv['total_amt'] ?>"><strong><?= e(format_currency($inv['total_amt'])) ?></strong></td>
                <td><span class="field-hint"><?= e($inv['payment_summary'] ?: 'Cash') ?></span></td>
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
