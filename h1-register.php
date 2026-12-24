<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$isAdmin = $auth['is_admin'];

$start = trim((string)($_GET['start'] ?? $_POST['start'] ?? date('Y-m-d', strtotime('-30 days'))));
$end = trim((string)($_GET['end'] ?? $_POST['end'] ?? date('Y-m-d')));
$scheduleFilter = strtoupper(trim((string)($_GET['schedule'] ?? $_POST['schedule'] ?? 'ALL')));
if (!in_array($scheduleFilter, ['ALL', 'H1', 'X', 'NDPS'], true)) {
    $scheduleFilter = 'ALL';
}
$exportMode = trim((string)($_GET['export'] ?? ''));
$error = '';

$rows = [];
$totalDispensed = 0;
$countsBySched = ['H1' => 0, 'X' => 0, 'NDPS' => 0];

if ($start !== '' && $end !== '') {
    if (!valid_iso_date($start) || !valid_iso_date($end)) {
        $error = 'Please enter valid start and end dates (YYYY-MM-DD).';
    } elseif ($start > $end) {
        $error = 'Start date cannot be later than end date.';
    } else {
        $sql = "SELECT cr.reg_id, cr.entry_date, cr.sale_id, cr.med_id, cr.drug_schedule,
                       cr.batch_no, cr.qty_dispensed, cr.patient_name, cr.patient_age, cr.patient_address,
                       cr.doctor_name, cr.doctor_reg_no, cr.pharmacist_id, cr.balance_after, cr.created_at,
                       m.med_name, CONCAT(e.e_fname, ' ', e.e_lname) AS pharmacist_name
                FROM controlled_register cr
                LEFT JOIN meds m ON m.med_id = cr.med_id
                LEFT JOIN employee e ON e.e_id = cr.pharmacist_id
                WHERE cr.entry_date >= ? AND cr.entry_date <= ?";
        $types = 'ss';
        $params = [$start, $end];
        if ($scheduleFilter !== 'ALL') {
            $sql .= ' AND cr.drug_schedule = ?';
            $types .= 's';
            $params[] = $scheduleFilter;
        }
        $sql .= ' ORDER BY cr.entry_date DESC, cr.reg_id DESC';

        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
                $totalDispensed += (int)$r['qty_dispensed'];
                $sc = (string)$r['drug_schedule'];
                if (isset($countsBySched[$sc])) {
                    $countsBySched[$sc]++;
                }
            }
            $stmt->close();
        }

        if ($exportMode === 'csv') {
            $fname = 'schedule-h1-register-' . $start . '-to-' . $end . '.csv';
            header('Content-Type: text/csv; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            $out = fopen('php://output', 'wb');
            if ($out !== false) {
                $write = function (array $cols) use ($out): void {
                    fputcsv($out, array_map('csv_safe_cell', $cols));
                };
                $write(['Pharmacy', $settings['pharmacy_name'], 'DL No. 20', $settings['dl_no_20'], 'DL No. 21', $settings['dl_no_21'], 'GSTIN', $settings['gstin']]);
                $write(['Period', $start . ' to ' . $end, 'Schedule Filter', $scheduleFilter]);
                $write([]);
                $write([
                    'Sl. No.', 'Date', 'Invoice #', 'Prescriber Name', 'Doctor Reg. No.',
                    'Patient Name', 'Patient Age', 'Patient Address', 'Drug Name',
                    'Schedule', 'Batch No.', 'Qty Dispensed', 'Balance Stock', 'Pharmacist ID', 'Pharmacist Name'
                ]);
                foreach ($rows as $r) {
                    $write([
                        $r['reg_id'],
                        $r['entry_date'],
                        '#' . (int)$r['sale_id'],
                        $r['doctor_name'],
                        $r['doctor_reg_no'],
                        $r['patient_name'],
                        $r['patient_age'],
                        $r['patient_address'],
                        $r['med_name'] ?: ('Med #' . $r['med_id']),
                        $r['drug_schedule'],
                        $r['batch_no'],
                        $r['qty_dispensed'],
                        $r['balance_after'],
                        $r['pharmacist_id'],
                        $r['pharmacist_name'] ?: ('Staff #' . $r['pharmacist_id']),
                    ]);
                }
                fclose($out);
            }
            $conn->close();
            exit();
        }
    }
}

$csvHref = 'h1-register.php?export=csv&start=' . rawurlencode($start) . '&end=' . rawurlencode($end) . '&schedule=' . rawurlencode($scheduleFilter);
$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . '<a href="controlled-reconciliation.php" class="btn btn-secondary btn-sm">' . icon('clipboard-check', 15) . '<span>Daily Reconciliation</span></a>'
    . '<a href="' . e($csvHref) . '" class="btn btn-primary btn-sm">' . icon('download', 15) . '<span>Export CSV</span></a>'
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Register</span></button>'
    . '</div>';
render_page_start('Schedule H1 & Controlled Register', $auth['role'], $auth['label'], 'Statutory read-only register for Schedule H1, Schedule X, and NDPS dispensed drugs (Rule 65(3)(1))', $headerBtn);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="get" action="h1-register.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="h1-start">Start Date</label>
      <input type="date" id="h1-start" name="start" value="<?= e($start) ?>" required>
    </div>
    <div class="form-field">
      <label for="h1-end">End Date</label>
      <input type="date" id="h1-end" name="end" value="<?= e($end) ?>" required>
    </div>
    <div class="form-field">
      <label for="h1-sched">Schedule</label>
      <select id="h1-sched" name="schedule">
        <option value="ALL"<?= $scheduleFilter === 'ALL' ? ' selected' : '' ?>>All Controlled (H1 / X / NDPS)</option>
        <option value="H1"<?= $scheduleFilter === 'H1' ? ' selected' : '' ?>>Schedule H1 Only</option>
        <option value="X"<?= $scheduleFilter === 'X' ? ' selected' : '' ?>>Schedule X Only</option>
        <option value="NDPS"<?= $scheduleFilter === 'NDPS' ? ' selected' : '' ?>>NDPS Only</option>
      </select>
    </div>
    <div class="form-field" style="flex-direction: row; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
      <button type="submit" class="btn btn-primary">Filter Register</button>
      <a class="btn btn-ghost btn-sm" href="h1-register.php?start=<?= e(date('Y-m-d')) ?>&end=<?= e(date('Y-m-d')) ?>&schedule=<?= e($scheduleFilter) ?>">Today</a>
      <a class="btn btn-ghost btn-sm" href="h1-register.php?start=<?= e(date('Y-m-d', strtotime('-30 days'))) ?>&end=<?= e(date('Y-m-d')) ?>&schedule=<?= e($scheduleFilter) ?>">Last 30 Days</a>
    </div>
  </form>
</section>

<section class="kpi-grid no-print" aria-label="Controlled register summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Register Entries</div>
      <div class="kpi-value"><?= count($rows) ?></div>
      <div class="kpi-sub"><?= $totalDispensed ?> total units dispensed</div>
    </div>
    <span class="kpi-icon"><?= icon('file-text', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Schedule H1 Entries</div>
      <div class="kpi-value"><?= $countsBySched['H1'] ?></div>
      <div class="kpi-sub">Antibiotics &amp; H1 formulations</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('shield-alert', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Schedule X / NDPS</div>
      <div class="kpi-value"><?= $countsBySched['X'] + $countsBySched['NDPS'] ?></div>
      <div class="kpi-sub">X: <?= $countsBySched['X'] ?> &bull; NDPS: <?= $countsBySched['NDPS'] ?></div>
    </div>
    <span class="kpi-icon is-danger"><?= icon('lock', 22) ?></span>
  </div>
</section>

<section class="card">
  <!-- Statutory Header (Always Visible on Print & Clean Banner on Screen) -->
  <div class="statutory-register-header">
    <div>
      <h2 class="invoice-brand-name">SCHEDULE H1 / CONTROLLED DRUGS REGISTER</h2>
      <div class="field-hint">Maintained under Drugs &amp; Cosmetics Rules, Rule 65(3)(1) &mdash; Read-Only Statutory Record</div>
      <div class="invoice-brand-meta">
        <span><strong><?= e($settings['pharmacy_name']) ?></strong></span>
        <?php if (!empty($settings['pharmacy_address'])): ?>
          <span><?= e($settings['pharmacy_address']) ?></span>
        <?php endif; ?>
        <?php if (!empty($settings['dl_no_20'])): ?>
          <span>DL No. 20: <strong><?= e($settings['dl_no_20']) ?></strong></span>
        <?php endif; ?>
        <?php if (!empty($settings['dl_no_21'])): ?>
          <span>DL No. 21: <strong><?= e($settings['dl_no_21']) ?></strong></span>
        <?php endif; ?>
        <span>Period: <strong><?= e($start) ?> to <?= e($end) ?></strong></span>
      </div>
    </div>
    <span class="badge badge-info no-print">Read-Only</span>
  </div>

  <div class="table-toolbar no-print">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="h1-search" placeholder="Filter by patient, prescriber, reg no, drug, or batch..." aria-label="Filter Schedule H1 register" data-table-filter="h1-register-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="h1-register-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="h1-register-table" data-export-name="h1-register-visible.csv">
        <?= icon('download', 15) ?><span>Export Table CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Statutory Schedule H1 register table">
    <table class="data-table invoice-items-table" id="h1-register-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Sl. No.</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Invoice #</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Prescriber &amp; Reg. No.</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Patient Name, Age &amp; Address</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Drug Name &amp; Schedule</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Batch No.</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Qty Dispensed</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Balance Stock</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="h1-register-table" command="--sort" aria-description="Sortable"><span>Pharmacist</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="10" class="empty-state">No Schedule H1 / X / NDPS dispensing entries recorded in this date range.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $invLink = $isAdmin ? ('pos2.php?sid=' . (int)$row['sale_id']) : ('pharm-pos2.php?sid=' . (int)$row['sale_id']);
          ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['reg_id'] ?>"><?= (int)$row['reg_id'] ?></td>
              <td class="num"><?= e($row['entry_date']) ?></td>
              <td class="num" data-value="<?= (int)$row['sale_id'] ?>">
                <?php if ($isAdmin || (int)$row['pharmacist_id'] === (int)$auth['user_id']): ?>
                  <a href="<?= e($invLink) ?>">#<?= (int)$row['sale_id'] ?></a>
                <?php else: ?>
                  #<?= (int)$row['sale_id'] ?>
                <?php endif; ?>
              </td>
              <td>
                <strong><?= e($row['doctor_name']) ?></strong>
                <div class="field-hint">Reg: <code><?= e($row['doctor_reg_no']) ?></code></div>
              </td>
              <td>
                <strong><?= e($row['patient_name']) ?></strong> (<?= (int)$row['patient_age'] ?> yrs)
                <div class="field-hint"><?= e($row['patient_address']) ?></div>
              </td>
              <td>
                <strong><?= e($row['med_name'] ?: ('Med #' . $row['med_id'])) ?></strong>
                <?= drug_schedule_badge_html((string)$row['drug_schedule'], false) ?>
              </td>
              <td><code><?= e($row['batch_no'] ?: 'General') ?></code></td>
              <td class="num" data-value="<?= (int)$row['qty_dispensed'] ?>"><strong><?= (int)$row['qty_dispensed'] ?></strong></td>
              <td class="num" data-value="<?= (int)$row['balance_after'] ?>"><?= (int)$row['balance_after'] ?></td>
              <td>
                <?= e($row['pharmacist_name'] ?: ('Staff #' . $row['pharmacist_id'])) ?>
                <div class="field-hint">ID #<?= (int)$row['pharmacist_id'] ?></div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="print-only" style="margin-block-start: 2rem; display: flex; justify-content: space-between; font-size: 0.85rem;">
    <div>Registered Pharmacist Signature: ___________________________</div>
    <div>Drug Inspector Verification: ___________________________</div>
  </div>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
