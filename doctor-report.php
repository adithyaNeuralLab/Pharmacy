<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/analytics_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);

$start = trim((string)($_POST['start'] ?? $_GET['start'] ?? date('Y-m-d', strtotime('-30 days'))));
$end = trim((string)($_POST['end'] ?? $_GET['end'] ?? date('Y-m-d')));
$doctorFilter = (int)($_POST['doctor_id'] ?? $_GET['doctor_id'] ?? 0);
$exportMode = trim((string)($_GET['export'] ?? ''));
$error = '';

// Doctors list for optional dropdown filter
$doctorsList = [];
if ($dRes = $conn->query('SELECT doctor_id, name, specialization, registration_no, commission_percent FROM doctors ORDER BY name ASC')) {
    while ($dr = $dRes->fetch_assoc()) {
        $doctorsList[] = $dr;
    }
}

$doctorSummary = [];
$detailRows = [];
$kpi = [
    'active_doctors' => 0,
    'rx_count' => 0,
    'invoice_count' => 0,
    'total_revenue' => 0.0,
    'total_commission' => 0.0,
];

if ($start !== '' && $end !== '') {
    if (!valid_iso_date($start) || !valid_iso_date($end)) {
        $error = 'Please enter valid start and end dates (YYYY-MM-DD).';
    } elseif ($start > $end) {
        $error = 'Start date cannot be later than end date.';
    } else {
        $sql = "SELECT DISTINCT
                    p.rx_id, p.rx_date, p.status AS rx_status,
                    p.doctor_id, p.doctor_name AS rx_doctor_name, p.doctor_reg_no AS rx_doctor_reg_no,
                    d.name AS dir_doctor_name, d.specialization, d.registration_no AS dir_reg_no,
                    d.clinic, COALESCE(d.commission_percent, 0.00) AS commission_percent,
                    s.sale_id, s.s_date, s.total_amt, s.c_id,
                    CONCAT(c.c_fname, ' ', c.c_lname) AS patient_name
                FROM prescriptions p
                INNER JOIN sales s
                    ON (s.rx_id = p.rx_id OR p.sale_id = s.sale_id)
                LEFT JOIN doctors d ON d.doctor_id = p.doctor_id
                LEFT JOIN customer c ON c.c_id = s.c_id
                WHERE s.status = 'Finalized'
                  AND s.s_date >= ? AND s.s_date <= ?";
        $types = 'ss';
        $params = [$start, $end];

        if ($doctorFilter > 0) {
            $sql .= ' AND p.doctor_id = ?';
            $types .= 'i';
            $params[] = $doctorFilter;
        }
        $sql .= ' ORDER BY s.s_date DESC, s.sale_id DESC';

        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();

            $seenSales = [];
            $seenRx = [];

            while ($row = $res->fetch_assoc()) {
                $docId = (int)($row['doctor_id'] ?? 0);
                $docName = trim((string)($row['dir_doctor_name'] ?: $row['rx_doctor_name'] ?: 'Unknown Prescriber'));
                $docReg = trim((string)($row['dir_reg_no'] ?: $row['rx_doctor_reg_no'] ?: ''));
                $commPct = round((float)($row['commission_percent'] ?? 0.0), 2);
                $saleAmt = round((float)($row['total_amt'] ?? 0.0), 2);
                $commAmt = round(($saleAmt * $commPct) / 100.0, 2);

                $row['display_doctor_name'] = $docName;
                $row['display_reg_no'] = $docReg;
                $row['commission_amt'] = $commAmt;
                $detailRows[] = $row;

                $groupKey = $docId > 0
                    ? ('id:' . $docId)
                    : ('ext:' . strtolower($docName) . '|' . strtolower($docReg));

                if (!isset($doctorSummary[$groupKey])) {
                    $doctorSummary[$groupKey] = [
                        'doctor_id' => $docId,
                        'name' => $docName,
                        'specialization' => (string)($row['specialization'] ?? ''),
                        'clinic' => (string)($row['clinic'] ?? ''),
                        'registration_no' => $docReg,
                        'commission_percent' => $commPct,
                        'rx_ids' => [],
                        'sale_ids' => [],
                        'total_revenue' => 0.0,
                        'total_commission' => 0.0,
                    ];
                }

                $rxIdKey = (int)$row['rx_id'];
                $saleIdKey = (int)$row['sale_id'];
                $doctorSummary[$groupKey]['rx_ids'][$rxIdKey] = true;
                if (!isset($doctorSummary[$groupKey]['sale_ids'][$saleIdKey])) {
                    $doctorSummary[$groupKey]['sale_ids'][$saleIdKey] = true;
                    $doctorSummary[$groupKey]['total_revenue'] = round($doctorSummary[$groupKey]['total_revenue'] + $saleAmt, 2);
                    $doctorSummary[$groupKey]['total_commission'] = round($doctorSummary[$groupKey]['total_commission'] + $commAmt, 2);
                }

                $seenRx[$rxIdKey] = true;
                if (!isset($seenSales[$saleIdKey])) {
                    $seenSales[$saleIdKey] = true;
                    $kpi['total_revenue'] = round($kpi['total_revenue'] + $saleAmt, 2);
                    $kpi['total_commission'] = round($kpi['total_commission'] + $commAmt, 2);
                }
            }
            $stmt->close();

            usort($doctorSummary, fn ($a, $b) => $b['total_revenue'] <=> $a['total_revenue']);

            $kpi['active_doctors'] = count($doctorSummary);
            $kpi['rx_count'] = count($seenRx);
            $kpi['invoice_count'] = count($seenSales);
        }

        if ($exportMode === 'csv') {
            $filename = 'doctor-sales-report-' . $start . '-to-' . $end . '.csv';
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
                $writeRow(['DOCTOR-WISE SALES SUMMARY']);
                $writeRow(['Doctor Name', 'Registration No.', 'Specialization', 'Clinic', 'Linked Rx', 'Invoices', 'Total Sales Revenue', 'Commission (%)', 'Estimated Commission']);
                foreach ($doctorSummary as $ds) {
                    $writeRow([
                        $ds['name'],
                        $ds['registration_no'] ?: 'Unregistered',
                        $ds['specialization'],
                        $ds['clinic'],
                        count($ds['rx_ids']),
                        count($ds['sale_ids']),
                        number_format($ds['total_revenue'], 2, '.', ''),
                        number_format($ds['commission_percent'], 2, '.', ''),
                        number_format($ds['total_commission'], 2, '.', ''),
                    ]);
                }
                $writeRow([]);
                $writeRow(['PRESCRIPTION-TO-INVOICE DETAIL REGISTER']);
                $writeRow(['Rx #', 'Rx Date', 'Doctor', 'Reg. No.', 'Patient', 'Invoice #', 'Invoice Date', 'Invoice Total', 'Commission']);
                foreach ($detailRows as $dr) {
                    $writeRow([
                        '#' . (int)$dr['rx_id'],
                        $dr['rx_date'],
                        $dr['display_doctor_name'],
                        $dr['display_reg_no'],
                        $dr['patient_name'] ?: ('Customer #' . (int)$dr['c_id']),
                        '#' . (int)$dr['sale_id'],
                        $dr['s_date'],
                        number_format((float)$dr['total_amt'], 2, '.', ''),
                        number_format((float)$dr['commission_amt'], 2, '.', ''),
                    ]);
                }
                fclose($out);
            }
            $conn->close();
            exit();
        }
    }
}

$csvQuery = 'doctor-report.php?export=csv&start=' . rawurlencode($start)
    . '&end=' . rawurlencode($end)
    . ($doctorFilter > 0 ? '&doctor_id=' . $doctorFilter : '');
$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="' . e($csvQuery) . '" class="btn btn-primary btn-sm">' . icon('download', 15) . '<span>Export CSV</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Report</span></button>'
    . '</div>';

render_page_start(
    'Doctor-Wise Sales Report',
    'admin',
    (string)$_SESSION['user'],
    'Prescriptions linked to finalized invoices, referred revenue, and referral commission summary',
    $headerActions
);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="doctor-report.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="start">Start Date</label>
      <input type="date" id="start" name="start" required value="<?= e($start) ?>">
    </div>
    <div class="form-field">
      <label for="end">End Date</label>
      <input type="date" id="end" name="end" required value="<?= e($end) ?>">
    </div>
    <div class="form-field">
      <label for="doctor_id">Doctor (Optional)</label>
      <select id="doctor_id" name="doctor_id">
        <option value="0">All Prescribing Doctors</option>
        <?php foreach ($doctorsList as $dl): ?>
          <option value="<?= (int)$dl['doctor_id'] ?>" <?= (int)$dl['doctor_id'] === $doctorFilter ? 'selected' : '' ?>>
            <?= e($dl['name']) ?> (<?= e($dl['registration_no']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-field">
      <button type="submit" class="btn btn-primary"><?= icon('search', 16) ?><span>Generate Report</span></button>
    </div>
    <div class="form-field span-full">
      <?= render_date_range_presets('doctor-report.php', $doctorFilter > 0 ? ['doctor_id' => $doctorFilter] : [], $start, $end) ?>
    </div>
  </form>
</section>

<section class="kpi-grid" aria-label="Doctor sales summary metrics" style="margin-block-end: 1.25rem;">
  <article class="kpi-card">
    <div class="kpi-icon"><?= icon('user-check', 22) ?></div>
    <div class="kpi-body">
      <div class="kpi-label">Active Prescribers</div>
      <div class="kpi-value"><?= (int)$kpi['active_doctors'] ?></div>
    </div>
  </article>
  <article class="kpi-card">
    <div class="kpi-icon"><?= icon('file-text', 22) ?></div>
    <div class="kpi-body">
      <div class="kpi-label">Dispensed Prescriptions</div>
      <div class="kpi-value"><?= (int)$kpi['rx_count'] ?></div>
    </div>
  </article>
  <article class="kpi-card">
    <div class="kpi-icon"><?= icon('chart', 22) ?></div>
    <div class="kpi-body">
      <div class="kpi-label">Referred Sales Revenue</div>
      <div class="kpi-value"><?= e(format_currency($kpi['total_revenue'])) ?></div>
    </div>
  </article>
  <article class="kpi-card">
    <div class="kpi-icon"><?= icon('percent', 22) ?></div>
    <div class="kpi-body">
      <div class="kpi-label">Estimated Commission</div>
      <div class="kpi-value"><?= e(format_currency($kpi['total_commission'])) ?></div>
    </div>
  </article>
</section>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Doctor-Wise Revenue &amp; Commission Summary</h2>
      <p class="card-subtitle">Finalized invoices linked to prescriptions between <?= e($start) ?> and <?= e($end) ?>.</p>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Doctor sales summary">
    <table class="data-table" id="doctor-summary-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-sort="text">Doctor</th>
          <th scope="col" data-sort="text">Registration No.</th>
          <th scope="col" data-sort="text">Specialization &amp; Clinic</th>
          <th scope="col" data-sort="number">Linked Rx</th>
          <th scope="col" data-sort="number">Invoices</th>
          <th scope="col" data-sort="number">Referred Revenue</th>
          <th scope="col" data-sort="number">Comm. %</th>
          <th scope="col" data-sort="number">Est. Commission</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($doctorSummary)): ?>
          <tr><td colspan="8" class="empty-state">No prescription-linked finalized invoices found in this date range.</td></tr>
        <?php else: ?>
          <?php foreach ($doctorSummary as $ds): ?>
            <tr>
              <td>
                <strong><?= e($ds['name']) ?></strong>
                <?php if ($ds['doctor_id'] <= 0): ?>
                  <span class="badge badge-neutral">External</span>
                <?php endif; ?>
              </td>
              <td><code><?= e($ds['registration_no'] !== '' ? $ds['registration_no'] : '—') ?></code></td>
              <td>
                <div><?= e($ds['specialization'] !== '' ? $ds['specialization'] : '—') ?></div>
                <?php if ($ds['clinic'] !== ''): ?>
                  <div class="field-hint"><?= e($ds['clinic']) ?></div>
                <?php endif; ?>
              </td>
              <td class="num"><?= count($ds['rx_ids']) ?></td>
              <td class="num"><?= count($ds['sale_ids']) ?></td>
              <td class="num"><strong><?= e(format_currency($ds['total_revenue'])) ?></strong></td>
              <td class="num"><?= e(number_format($ds['commission_percent'], 2)) ?>%</td>
              <td class="num"><?= e(format_currency($ds['total_commission'])) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<section class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Prescription-to-Invoice Register</h2>
      <p class="card-subtitle">Line-level linkage between verified/dispensed prescriptions and finalized POS invoices.</p>
    </div>
  </div>

  <div class="table-toolbar no-print">
    <div class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" placeholder="Search doctor, patient, Rx #, or invoice #..." data-table-filter="#doctor-detail-table" aria-label="Search prescription-to-invoice register">
    </div>
    <div class="toolbar-meta">
      <span data-table-count="#doctor-detail-table"><?= count($detailRows) ?> records</span>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Prescription to invoice register">
    <table class="data-table" id="doctor-detail-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-sort="number">Rx #</th>
          <th scope="col" data-sort="date">Rx Date</th>
          <th scope="col" data-sort="text">Doctor</th>
          <th scope="col" data-sort="text">Patient</th>
          <th scope="col" data-sort="number">Invoice #</th>
          <th scope="col" data-sort="date">Invoice Date</th>
          <th scope="col" data-sort="number">Invoice Total</th>
          <th scope="col" data-sort="number">Est. Commission</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($detailRows)): ?>
          <tr><td colspan="8" class="empty-state">No linked prescription invoices in this period.</td></tr>
        <?php else: ?>
          <?php foreach ($detailRows as $dr): ?>
            <tr>
              <td class="num">#<?= (int)$dr['rx_id'] ?></td>
              <td><?= e($dr['rx_date']) ?></td>
              <td>
                <strong><?= e($dr['display_doctor_name']) ?></strong>
                <?php if ($dr['display_reg_no'] !== ''): ?>
                  <div class="field-hint"><code><?= e($dr['display_reg_no']) ?></code></div>
                <?php endif; ?>
              </td>
              <td>
                <a href="patient-history.php?cid=<?= (int)$dr['c_id'] ?>">
                  <?= e($dr['patient_name'] ?: ('Customer #' . (int)$dr['c_id'])) ?>
                </a>
              </td>
              <td class="num">
                <a href="pos2.php?sid=<?= (int)$dr['sale_id'] ?>"><strong>#<?= (int)$dr['sale_id'] ?></strong></a>
              </td>
              <td><?= e($dr['s_date']) ?></td>
              <td class="num"><strong><?= e(format_currency($dr['total_amt'])) ?></strong></td>
              <td class="num"><?= e(format_currency($dr['commission_amt'])) ?></td>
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
