<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$start = trim($_POST['start'] ?? $_GET['start'] ?? date('Y-m-d', strtotime('-60 days')));
$end = trim($_POST['end'] ?? $_GET['end'] ?? date('Y-m-d'));
$error = '';

$pamt = 0.0;
$samt = 0.0;
$purchases = [];
$sales = [];

if ($start !== '' && $end !== '') {
    if (!valid_iso_date($start) || !valid_iso_date($end)) {
        $error = 'Please enter valid start and end dates (YYYY-MM-DD).';
    } elseif ($start > $end) {
        $error = 'Start date cannot be later than end date.';
    } else {
        $stmtP = $conn->prepare('SELECT P_AMT(?, ?) AS PAMT');
        $stmtP->bind_param('ss', $start, $end);
        $stmtP->execute();
        $pamt = (float)($stmtP->get_result()->fetch_assoc()['PAMT'] ?? 0);
        $stmtP->close();

        $stmtS = $conn->prepare('SELECT S_AMT(?, ?) AS SAMT');
        $stmtS->bind_param('ss', $start, $end);
        $stmtS->execute();
        $samt = (float)($stmtS->get_result()->fetch_assoc()['SAMT'] ?? 0);
        $stmtS->close();

        $stmtPur = $conn->prepare(
            'SELECT p.p_id, p.sup_id, s.sup_name, p.med_id, m.med_name, p.p_qty, p.p_cost, p.pur_date
             FROM purchase p
             LEFT JOIN suppliers s ON s.sup_id = p.sup_id
             LEFT JOIN meds m ON m.med_id = p.med_id
             WHERE p.pur_date >= ? AND p.pur_date <= ?
             ORDER BY p.pur_date DESC'
        );
        $stmtPur->bind_param('ss', $start, $end);
        $stmtPur->execute();
        $resPur = $stmtPur->get_result();
        while ($r = $resPur->fetch_assoc()) {
            $purchases[] = $r;
        }
        $stmtPur->close();

        $stmtSal = $conn->prepare(
            "SELECT sa.sale_id, sa.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, sa.e_id, sa.s_date, sa.total_amt
             FROM sales sa
             LEFT JOIN customer c ON c.c_id = sa.c_id
             WHERE sa.s_date >= ? AND sa.s_date <= ?
             ORDER BY sa.s_date DESC, sa.sale_id DESC"
        );
        $stmtSal->bind_param('ss', $start, $end);
        $stmtSal->execute();
        $resSal = $stmtSal->get_result();
        while ($r = $resSal->fetch_assoc()) {
            $sales[] = $r;
        }
        $stmtSal->close();
    }
}

$profit = $samt - $pamt;
$headerBtn = '<button type="button" class="btn btn-secondary btn-sm no-print" data-print-page>' . icon('printer', 16) . '<span>Print Report</span></button>';
render_page_start('Transactions & Profit Report', 'admin', (string)$_SESSION['user'], 'Compare supplier purchase spend against sales revenue over any date range', $headerBtn);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="salesreport.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="start">Start Date</label>
      <input type="date" id="start" name="start" value="<?= e($start) ?>" required>
    </div>

    <div class="form-field">
      <label for="end">End Date</label>
      <input type="date" id="end" name="end" value="<?= e($end) ?>" required>
    </div>

    <div class="form-field" style="flex-direction: row; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
      <button type="submit" name="submit" value="1" class="btn btn-primary">Generate Report</button>
      <a class="btn btn-ghost btn-sm" href="salesreport.php?start=<?= e(date('Y-m-d', strtotime('-7 days'))) ?>&end=<?= e(date('Y-m-d')) ?>">Last 7 Days</a>
      <a class="btn btn-ghost btn-sm" href="salesreport.php?start=<?= e(date('Y-m-d', strtotime('-30 days'))) ?>&end=<?= e(date('Y-m-d')) ?>">Last 30 Days</a>
      <a class="btn btn-ghost btn-sm" href="salesreport.php?start=<?= e(date('Y-m-01')) ?>&end=<?= e(date('Y-m-d')) ?>">This Month</a>
    </div>
  </form>
</section>

<section class="kpi-grid" aria-label="Financial summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total Sales Revenue</div>
      <div class="kpi-value"><?= e(format_currency($samt)) ?></div>
      <div class="kpi-sub"><?= count($sales) ?> invoice<?= count($sales) === 1 ? '' : 's' ?></div>
    </div>
    <span class="kpi-icon"><?= icon('chart', 22) ?></span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total Stock Purchases</div>
      <div class="kpi-value"><?= e(format_currency($pamt)) ?></div>
      <div class="kpi-sub"><?= count($purchases) ?> batch<?= count($purchases) === 1 ? '' : 'es' ?></div>
    </div>
    <span class="kpi-icon is-info"><?= icon('package', 22) ?></span>
  </div>

  <div class="kpi-card">
    <div>
      <div class="kpi-label">Net Cashflow (Sales &minus; Purchases)</div>
      <div class="kpi-value" style="color: <?= $profit >= 0 ? 'var(--success)' : 'var(--danger)' ?>;">
        <?= e(format_currency($profit)) ?>
      </div>
      <div class="kpi-sub"><?= e($start) ?> to <?= e($end) ?></div>
    </div>
    <span class="kpi-icon <?= $profit >= 0 ? '' : 'is-danger' ?>"><?= icon('receipt', 22) ?></span>
  </div>
</section>

<div class="stack-lg">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Stock Purchases (<?= count($purchases) ?>)</h2>
      <div class="toolbar-meta">
        <span class="badge badge-info">Total: <?= e(format_currency($pamt)) ?></span>
        <button type="button" class="btn btn-secondary btn-sm no-print" data-export-csv="report-purchases-table" data-export-name="purchases-report.csv">
          <?= icon('download', 15) ?><span>Export CSV</span>
        </button>
      </div>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Purchases in selected date range">
      <table class="data-table" id="report-purchases-table">
        <thead>
          <tr>
            <th scope="col">Purchase ID</th>
            <th scope="col">Supplier</th>
            <th scope="col">Medicine</th>
            <th scope="col">Qty</th>
            <th scope="col">Purchase Date</th>
            <th scope="col">Cost</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($purchases)): ?>
            <tr><td colspan="6" class="empty-state">No purchases recorded in this period.</td></tr>
          <?php else: ?>
            <?php foreach ($purchases as $row): ?>
              <tr>
                <td class="num">#<?= (int)$row['p_id'] ?></td>
                <td><?= e($row['sup_name'] ?: ('Supplier #' . $row['sup_id'])) ?></td>
                <td><strong><?= e($row['med_name'] ?: ('Medicine #' . $row['med_id'])) ?></strong></td>
                <td class="num"><?= (int)$row['p_qty'] ?></td>
                <td class="num"><?= e($row['pur_date']) ?></td>
                <td class="num"><strong><?= e(format_currency($row['p_cost'])) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Sales Invoices (<?= count($sales) ?>)</h2>
      <div class="toolbar-meta">
        <span class="badge badge-success">Total: <?= e(format_currency($samt)) ?></span>
        <button type="button" class="btn btn-secondary btn-sm no-print" data-export-csv="report-sales-table" data-export-name="sales-report.csv">
          <?= icon('download', 15) ?><span>Export CSV</span>
        </button>
      </div>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Sales in selected date range">
      <table class="data-table" id="report-sales-table">
        <thead>
          <tr>
            <th scope="col">Sale ID</th>
            <th scope="col">Customer</th>
            <th scope="col">Employee ID</th>
            <th scope="col">Sale Date</th>
            <th scope="col">Sale Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($sales)): ?>
            <tr><td colspan="5" class="empty-state">No sales recorded in this period.</td></tr>
          <?php else: ?>
            <?php foreach ($sales as $row): ?>
              <tr>
                <td class="num"><a href="pos2.php?sid=<?= (int)$row['sale_id'] ?>">#<?= (int)$row['sale_id'] ?></a></td>
                <td><?= e($row['customer_name'] ?: ('Customer #' . $row['c_id'])) ?></td>
                <td class="num">#<?= (int)$row['e_id'] ?></td>
                <td class="num"><?= e($row['s_date']) ?></td>
                <td class="num"><strong><?= e(format_currency($row['total_amt'])) ?></strong></td>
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
