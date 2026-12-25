<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$actor = require_authenticated($conn);
$isAdmin = (bool)$actor['is_admin'];
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);

// Load customer list for selector
$customers = [];
if ($cRes = $conn->query('SELECT c_id, c_fname, c_lname, c_phno, blood_group, c_age FROM customer ORDER BY c_fname ASC, c_lname ASC')) {
    while ($c = $cRes->fetch_assoc()) {
        $customers[] = $c;
    }
}

$cid = (int)($_POST['cid'] ?? $_GET['cid'] ?? 0);
if ($cid <= 0 && !empty($customers)) {
    $cid = (int)$customers[0]['c_id'];
}

$error = '';

// Handle "Repeat Last Purchase" -> creates a new Draft POS order loaded with the customer's last finalized cart
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['repeat_last_purchase'])) {
    if (!verify_csrf()) {
        $error = 'Security verification failed. Please try again.';
    } elseif ($cid <= 0) {
        $error = 'Please select a valid patient first.';
    } else {
        // Resolve acting employee ID (Admin's employee ID or Pharmacist's e_id)
        $actingEid = (int)$actor['user_id'];
        if ($isAdmin) {
            $stmtAdm = $conn->prepare('SELECT id FROM admin WHERE a_username = ? LIMIT 1');
            if ($stmtAdm) {
                $stmtAdm->bind_param('s', $_SESSION['user']);
                $stmtAdm->execute();
                if ($aRow = $stmtAdm->get_result()->fetch_assoc()) {
                    $actingEid = (int)$aRow['id'];
                }
                $stmtAdm->close();
            }
        }

        // Verify customer exists
        $stmtCustChk = $conn->prepare('SELECT c_id, c_fname, c_lname FROM customer WHERE c_id = ? LIMIT 1');
        $stmtCustChk->bind_param('i', $cid);
        $stmtCustChk->execute();
        $custFound = $stmtCustChk->get_result()->fetch_assoc();
        $stmtCustChk->close();

        if (!$custFound) {
            $error = 'Selected patient was not found.';
        } else {
            // Find the customer's most recent Finalized sale that has at least 1 line item
            $stmtLast = $conn->prepare(
                "SELECT s.sale_id
                 FROM sales s
                 INNER JOIN sales_items si ON si.sale_id = s.sale_id
                 WHERE s.c_id = ? AND s.status = 'Finalized'
                 GROUP BY s.sale_id
                 ORDER BY s.s_date DESC, s.s_time DESC, s.sale_id DESC
                 LIMIT 1"
            );
            $stmtLast->bind_param('i', $cid);
            $stmtLast->execute();
            $lastSaleRow = $stmtLast->get_result()->fetch_assoc();
            $stmtLast->close();

            if (!$lastSaleRow) {
                $error = 'No previous finalized purchase was found for this patient to repeat.';
            } else {
                $sourceSaleId = (int)$lastSaleRow['sale_id'];
                $lastItems = [];
                $stmtItems = $conn->prepare(
                    'SELECT si.med_id, si.sale_qty, m.med_name
                     FROM sales_items si
                     LEFT JOIN meds m ON m.med_id = si.med_id
                     WHERE si.sale_id = ?
                     ORDER BY si.med_id ASC'
                );
                $stmtItems->bind_param('i', $sourceSaleId);
                $stmtItems->execute();
                $resItems = $stmtItems->get_result();
                while ($ir = $resItems->fetch_assoc()) {
                    $lastItems[] = $ir;
                }
                $stmtItems->close();

                if (empty($lastItems)) {
                    $error = 'The previous invoice has no line items to repeat.';
                } else {
                    $conn->begin_transaction();
                    try {
                        $stmtNewSale = $conn->prepare("INSERT INTO sales (c_id, rx_id, status, e_id) VALUES (?, NULL, 'Draft', ?)");
                        $stmtNewSale->bind_param('ii', $cid, $actingEid);
                        if (!$stmtNewSale->execute()) {
                            throw new RuntimeException('Could not initialize new POS draft order.');
                        }
                        $newSid = (int)$conn->insert_id;
                        $stmtNewSale->close();

                        $loadedCount = 0;
                        $skippedNotes = [];

                        $stmtMedLock = $conn->prepare(
                            'SELECT med_id, med_name, med_qty, med_price, mrp, hsn_code, gst_percent
                             FROM meds
                             WHERE med_id = ?
                             LIMIT 1 FOR UPDATE'
                        );
                        $stmtInsItem = $conn->prepare(
                            'INSERT INTO sales_items (sale_id, med_id, sale_qty, hsn_code, mrp, unit_price, gst_percent, taxable_amt, cgst_amt, sgst_amt, tot_price, batch_no)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                        );

                        foreach ($lastItems as $li) {
                            $mid = (int)$li['med_id'];
                            $wantQty = max(1, (int)$li['sale_qty']);

                            $stmtMedLock->bind_param('i', $mid);
                            $stmtMedLock->execute();
                            $medRow = $stmtMedLock->get_result()->fetch_assoc();

                            if (!$medRow) {
                                $skippedNotes[] = ($li['med_name'] ?: ('Med #' . $mid)) . ' (discontinued)';
                                continue;
                            }

                            $availQty = (int)$medRow['med_qty'];
                            if ($availQty <= 0) {
                                $skippedNotes[] = $medRow['med_name'] . ' (out of stock)';
                                continue;
                            }

                            $allocQty = min($wantQty, $availQty);
                            if ($allocQty < $wantQty) {
                                $skippedNotes[] = $medRow['med_name'] . ' (reduced from ' . $wantQty . ' to ' . $allocQty . ' due to stock)';
                            }

                            $unitPrice = round((float)$medRow['med_price'], 2);
                            $mrpVal = (float)($medRow['mrp'] ?? 0) > 0 ? round((float)$medRow['mrp'], 2) : $unitPrice;
                            $hsnVal = (string)($medRow['hsn_code'] ?? '');
                            $gstRate = round((float)($medRow['gst_percent'] ?? 0), 2);
                            $totPrice = round($unitPrice * $allocQty, 2);
                            $gstBreak = calculate_line_gst_inclusive($totPrice, $gstRate);
                            $batchNo = fefo_allocate_stock($conn, $mid, $allocQty);

                            $stmtInsItem->bind_param(
                                'iiisddddddds',
                                $newSid,
                                $mid,
                                $allocQty,
                                $hsnVal,
                                $mrpVal,
                                $unitPrice,
                                $gstRate,
                                $gstBreak['taxable'],
                                $gstBreak['cgst'],
                                $gstBreak['sgst'],
                                $totPrice,
                                $batchNo
                            );
                            if (!$stmtInsItem->execute()) {
                                throw new RuntimeException('Could not load ' . $medRow['med_name'] . ' into the repeat order.');
                            }
                            $loadedCount++;
                        }

                        $stmtMedLock->close();
                        $stmtInsItem->close();

                        if ($loadedCount === 0) {
                            throw new RuntimeException('None of the medicines from Invoice #' . $sourceSaleId . ' are currently in stock.');
                        }

                        $conn->commit();
                        recalculate_sale_total($conn, $newSid);

                        audit_log(
                            'pos_repeat_purchase',
                            'sale',
                            (string)$newSid,
                            ['source_sale_id' => $sourceSaleId],
                            [
                                'c_id' => $cid,
                                'items_loaded' => $loadedCount,
                                'notes' => $skippedNotes,
                            ],
                            $conn
                        );

                        $msg = 'Loaded ' . $loadedCount . ' item' . ($loadedCount === 1 ? '' : 's') . ' from Invoice #' . $sourceSaleId . ' into new POS Order #' . $newSid . '.';
                        if (!empty($skippedNotes)) {
                            $msg .= ' Note: ' . implode('; ', $skippedNotes) . '.';
                        }

                        if ($isAdmin) {
                            $_SESSION['active_admin_sale_id'] = $newSid;
                            redirect_with_flash('pos1.php?sid=' . $newSid, 'success', $msg);
                        } else {
                            $_SESSION['active_pharm_sale_id'] = $newSid;
                            redirect_with_flash('pharm-pos1.php?sid=' . $newSid, 'success', $msg);
                        }
                    } catch (Throwable $e) {
                        $conn->rollback();
                        $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not create repeat purchase order.';
                    }
                }
            }
        }
    }
}

// Fetch selected customer clinical profile
$patient = null;
$structuredAllergies = [];
$salesHistory = [];
$rxHistory = [];
$medSummary = [];
$timeline = [];
$canRepeatLast = false;
$totalSpend = 0.0;
$finalizedCount = 0;

if ($cid > 0) {
    $stmtPat = $conn->prepare(
        'SELECT c_id, c_fname, c_lname, c_age, c_sex, date_of_birth, gender, blood_group,
                known_allergies, chronic_conditions, emergency_contact, c_phno, c_mail, loyalty_points
         FROM customer
         WHERE c_id = ?
         LIMIT 1'
    );
    $stmtPat->bind_param('i', $cid);
    $stmtPat->execute();
    $patient = $stmtPat->get_result()->fetch_assoc();
    $stmtPat->close();
}

if ($patient) {
    $structuredAllergies = get_customer_allergies($conn, $cid);

    // Past invoices
    $stmtSales = $conn->prepare(
        "SELECT s.sale_id, s.s_date, s.s_time, s.total_amt, s.status, s.rx_id, s.e_id,
                CONCAT(e.e_fname, ' ', e.e_lname) AS staff_name,
                (SELECT GROUP_CONCAT(CONCAT(sp.payment_mode, ': ', FORMAT(sp.amount, 2)) ORDER BY sp.payment_id SEPARATOR ' | ')
                 FROM sales_payments sp WHERE sp.sale_id = s.sale_id) AS payment_summary
         FROM sales s
         LEFT JOIN employee e ON e.e_id = s.e_id
         WHERE s.c_id = ?
         ORDER BY s.s_date DESC, s.s_time DESC, s.sale_id DESC"
    );
    $stmtSales->bind_param('i', $cid);
    $stmtSales->execute();
    $resSales = $stmtSales->get_result();
    $saleIds = [];
    while ($sr = $resSales->fetch_assoc()) {
        $sr['items'] = [];
        $salesHistory[(int)$sr['sale_id']] = $sr;
        $saleIds[] = (int)$sr['sale_id'];
        if (($sr['status'] ?? '') === 'Finalized') {
            $finalizedCount++;
            $totalSpend = round($totalSpend + (float)$sr['total_amt'], 2);
        }
    }
    $stmtSales->close();

    // Fetch line items for all patient invoices
    if (!empty($saleIds)) {
        $placeholders = implode(',', array_fill(0, count($saleIds), '?'));
        $types = str_repeat('i', count($saleIds));
        $stmtSi = $conn->prepare(
            "SELECT si.sale_id, si.med_id, si.sale_qty, si.unit_price, si.tot_price, si.batch_no,
                    m.med_name, m.composition, COALESCE(m.drug_schedule, 'OTC') AS drug_schedule, m.requires_rx
             FROM sales_items si
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE si.sale_id IN ($placeholders)
             ORDER BY si.sale_id DESC, si.med_id ASC"
        );
        $stmtSi->bind_param($types, ...$saleIds);
        $stmtSi->execute();
        $resSi = $stmtSi->get_result();
        while ($ir = $resSi->fetch_assoc()) {
            $saleIdKey = (int)$ir['sale_id'];
            if (isset($salesHistory[$saleIdKey])) {
                $salesHistory[$saleIdKey]['items'][] = $ir;
                if (($salesHistory[$saleIdKey]['status'] ?? '') === 'Finalized') {
                    $canRepeatLast = true;
                    $mid = (int)$ir['med_id'];
                    if (!isset($medSummary[$mid])) {
                        $medSummary[$mid] = [
                            'med_id' => $mid,
                            'med_name' => $ir['med_name'] ?: ('Med #' . $mid),
                            'composition' => (string)($ir['composition'] ?? ''),
                            'drug_schedule' => (string)($ir['drug_schedule'] ?? 'OTC'),
                            'requires_rx' => (int)($ir['requires_rx'] ?? 0),
                            'times_dispensed' => 0,
                            'total_qty' => 0,
                            'last_date' => (string)($salesHistory[$saleIdKey]['s_date'] ?? ''),
                        ];
                    }
                    $medSummary[$mid]['times_dispensed']++;
                    $medSummary[$mid]['total_qty'] += (int)$ir['sale_qty'];
                    $sDate = (string)($salesHistory[$saleIdKey]['s_date'] ?? '');
                    if ($sDate > $medSummary[$mid]['last_date']) {
                        $medSummary[$mid]['last_date'] = $sDate;
                    }
                }
            }
        }
        $stmtSi->close();
    }

    // Past prescriptions
    $stmtRx = $conn->prepare(
        "SELECT p.rx_id, p.doctor_id, p.doctor_name, p.doctor_reg_no, p.rx_date, p.notes,
                p.file_path, p.status, p.verified_by, p.sale_id, p.created_at,
                d.specialization, d.clinic
         FROM prescriptions p
         LEFT JOIN doctors d ON d.doctor_id = p.doctor_id
         WHERE p.c_id = ?
         ORDER BY p.rx_date DESC, p.rx_id DESC"
    );
    $stmtRx->bind_param('i', $cid);
    $stmtRx->execute();
    $resRx = $stmtRx->get_result();
    while ($rr = $resRx->fetch_assoc()) {
        $rxHistory[] = $rr;
    }
    $stmtRx->close();

    // Build unified reverse-chronological timeline
    foreach ($salesHistory as $s) {
        $sortTs = trim((string)($s['s_date'] ?? '1970-01-01') . ' ' . (string)($s['s_time'] ?? '00:00:00'));
        $timeline[] = [
            'type' => 'sale',
            'sort_ts' => $sortTs,
            'date' => (string)($s['s_date'] ?? ''),
            'time' => (string)($s['s_time'] ?? ''),
            'data' => $s,
        ];
    }
    foreach ($rxHistory as $rx) {
        $sortTs = trim((string)($rx['rx_date'] ?? '1970-01-01') . ' 23:59:59');
        $timeline[] = [
            'type' => 'rx',
            'sort_ts' => $sortTs,
            'date' => (string)($rx['rx_date'] ?? ''),
            'time' => '',
            'data' => $rx,
        ];
    }
    usort($timeline, fn ($a, $b) => strcmp($b['sort_ts'], $a['sort_ts']));
}

$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">';
if ($patient && $canRepeatLast) {
    $headerActions .= '<form method="post" action="patient-history.php?cid=' . (int)$cid . '" style="display:inline;">'
        . csrf_field()
        . '<input type="hidden" name="cid" value="' . (int)$cid . '">'
        . '<button type="submit" name="repeat_last_purchase" value="1" class="btn btn-primary btn-sm">'
        . icon('repeat', 15) . '<span>Repeat Last Purchase</span></button></form>';
}
if ($patient && $isAdmin) {
    $headerActions .= '<a href="customer-update.php?id=' . (int)$cid . '" class="btn btn-secondary btn-sm">'
        . icon('edit', 15) . '<span>Edit Profile &amp; Allergies</span></a>';
}
$headerActions .= '<button type="button" class="btn btn-secondary btn-sm" data-print-page>'
    . icon('printer', 15) . '<span>Print History</span></button></div>';

render_page_start(
    'Patient Medication History',
    $actor['role'],
    $actor['label'],
    'Clinical profile, documented allergies, prescriptions, and complete dispensing timeline',
    $headerActions
);
?>

<section class="card no-print" style="margin-block-end: 1.25rem;">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="get" action="patient-history.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="patient-quick-filter">Filter Patient</label>
      <input type="search" id="patient-quick-filter" placeholder="Type name, phone, or ID...">
    </div>
    <div class="form-field">
      <label for="cid">Select Patient</label>
      <select id="cid" name="cid" required>
        <?php if (empty($customers)): ?>
          <option value="">No patients registered</option>
        <?php else: ?>
          <?php foreach ($customers as $c):
            $cLabel = trim($c['c_fname'] . ' ' . $c['c_lname']);
            $bg = trim((string)($c['blood_group'] ?? ''));
          ?>
            <option value="<?= (int)$c['c_id'] ?>"
                    data-search="<?= e(strtolower($cLabel . ' ' . $c['c_phno'] . ' ' . $c['c_id'] . ' ' . $bg)) ?>"
                    <?= (int)$c['c_id'] === $cid ? 'selected' : '' ?>>
              #<?= (int)$c['c_id'] ?> &mdash; <?= e($cLabel) ?> (<?= e($c['c_phno']) ?>)<?= $bg !== '' ? ' [' . e($bg) . ']' : '' ?>
            </option>
          <?php endforeach; ?>
        <?php endif; ?>
      </select>
    </div>
    <div class="form-field">
      <button type="submit" class="btn btn-primary"><?= icon('search', 16) ?><span>Load Clinical History</span></button>
    </div>
  </form>
</section>

<?php if (!$patient): ?>
  <section class="card">
    <p class="empty-state">Select a patient above to inspect their clinical profile and dispensing history.</p>
  </section>
<?php else:
  $patientFullName = trim($patient['c_fname'] . ' ' . $patient['c_lname']);
  $tier = loyalty_tier((int)($patient['loyalty_points'] ?? 0));
  $genderLabel = trim((string)($patient['gender'] ?: $patient['c_sex']));
  $bloodGroup = trim((string)($patient['blood_group'] ?? ''));
  $freeTextAllergies = trim((string)($patient['known_allergies'] ?? ''));
  $chronicConds = trim((string)($patient['chronic_conditions'] ?? ''));
  $emergContact = trim((string)($patient['emergency_contact'] ?? ''));
  $hasAnyAllergy = !empty($structuredAllergies) || $freeTextAllergies !== '';
?>
  <!-- Printable Clinic Header -->
  <div class="statutory-register-header print-only" style="display:none;">
    <div>
      <h2 style="margin:0;"><?= e($settings['pharmacy_name']) ?> &mdash; Patient Medication Record</h2>
      <p class="field-hint" style="margin:0.2rem 0 0;">
        <?= e($settings['pharmacy_address']) ?> &bull; Ph: <?= e($settings['pharmacy_phone']) ?> &bull; Generated <?= e(date('d M Y H:i')) ?>
      </p>
    </div>
  </div>

  <!-- Patient Clinical Profile Card -->
  <section class="card" style="margin-block-end: 1.25rem;">
    <div class="card-header">
      <div>
        <h2 class="card-title" style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;">
          <span><?= e($patientFullName) ?></span>
          <span class="badge badge-neutral">Patient #<?= (int)$patient['c_id'] ?></span>
          <?php if ($bloodGroup !== ''): ?>
            <span class="badge badge-danger" title="Blood Group"><?= e($bloodGroup) ?></span>
          <?php endif; ?>
          <span class="badge <?= e($tier['class']) ?>"><?= e($tier['label']) ?> &bull; <?= (int)($patient['loyalty_points'] ?? 0) ?> pts</span>
        </h2>
        <p class="card-subtitle">
          <?= (int)$patient['c_age'] ?> yrs &bull; <?= e($genderLabel ?: 'Not specified') ?>
          <?php if (!empty($patient['date_of_birth'])): ?> &bull; DOB: <?= e($patient['date_of_birth']) ?><?php endif; ?>
        </p>
      </div>
      <?php if ($canRepeatLast): ?>
        <form method="post" action="patient-history.php?cid=<?= (int)$cid ?>" class="no-print">
          <?= csrf_field() ?>
          <input type="hidden" name="cid" value="<?= (int)$cid ?>">
          <button type="submit" name="repeat_last_purchase" value="1" class="btn btn-primary">
            <?= icon('repeat', 16) ?><span>Repeat Last Purchase in POS</span>
          </button>
        </form>
      <?php endif; ?>
    </div>

    <div class="clinical-profile-grid">
      <div class="invoice-meta-item">
        <small>Phone &amp; Email</small>
        <strong><?= e($patient['c_phno']) ?></strong>
        <div class="field-hint"><?= e($patient['c_mail']) ?></div>
      </div>
      <div class="invoice-meta-item">
        <small>Emergency Contact</small>
        <strong><?= e($emergContact !== '' ? $emergContact : 'Not recorded') ?></strong>
      </div>
      <div class="invoice-meta-item">
        <small>Chronic Conditions</small>
        <strong><?= e($chronicConds !== '' ? $chronicConds : 'None recorded') ?></strong>
      </div>
      <div class="invoice-meta-item">
        <small>Documented Drug Allergies</small>
        <?php if ($hasAnyAllergy): ?>
          <div style="display:flex;gap:0.35rem;flex-wrap:wrap;margin-block-start:0.25rem;">
            <?php foreach ($structuredAllergies as $sa):
              $sevCls = $sa['severity'] === 'Severe' ? 'badge-danger' : ($sa['severity'] === 'Moderate' ? 'badge-warning' : 'badge-info');
            ?>
              <span class="badge <?= e($sevCls) ?>" title="<?= e($sa['reaction_notes'] ?: '') ?>">
                <?= e($sa['ingredient']) ?> (<?= e($sa['severity']) ?>)
              </span>
            <?php endforeach; ?>
            <?php if ($freeTextAllergies !== ''): ?>
              <span class="field-hint" style="width:100%;">Notes: <?= e($freeTextAllergies) ?></span>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <span class="badge badge-success">No Known Drug Allergies (NKDA)</span>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- Summary KPIs -->
  <section class="kpi-grid" aria-label="Patient history summary" style="margin-block-end: 1.25rem;">
    <article class="kpi-card">
      <div class="kpi-icon"><?= icon('receipt', 22) ?></div>
      <div class="kpi-body">
        <div class="kpi-label">Finalized Invoices</div>
        <div class="kpi-value"><?= $finalizedCount ?></div>
      </div>
    </article>
    <article class="kpi-card">
      <div class="kpi-icon"><?= icon('chart', 22) ?></div>
      <div class="kpi-body">
        <div class="kpi-label">Lifetime Pharmacy Spend</div>
        <div class="kpi-value"><?= e(format_currency($totalSpend)) ?></div>
      </div>
    </article>
    <article class="kpi-card">
      <div class="kpi-icon"><?= icon('pill', 22) ?></div>
      <div class="kpi-body">
        <div class="kpi-label">Distinct Medicines</div>
        <div class="kpi-value"><?= count($medSummary) ?></div>
      </div>
    </article>
    <article class="kpi-card">
      <div class="kpi-icon"><?= icon('file-text', 22) ?></div>
      <div class="kpi-body">
        <div class="kpi-label">Prescriptions on File</div>
        <div class="kpi-value"><?= count($rxHistory) ?></div>
      </div>
    </article>
  </section>

  <!-- Distinct Medicines Dispensed Summary -->
  <section class="card" style="margin-block-end: 1.25rem;">
    <div class="card-header">
      <div>
        <h2 class="card-title">Medicines Dispensed Summary</h2>
        <p class="card-subtitle">Aggregated dispensing profile across all finalized invoices for <?= e($patientFullName) ?>.</p>
      </div>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Patient medicines summary">
      <table class="data-table" data-sortable>
        <thead>
          <tr>
            <th scope="col" data-sort="text">Medicine</th>
            <th scope="col" data-sort="text">Composition</th>
            <th scope="col" data-sort="number">Times Dispensed</th>
            <th scope="col" data-sort="number">Total Units</th>
            <th scope="col" data-sort="date">Last Dispensed</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($medSummary)): ?>
            <tr><td colspan="5" class="empty-state">No finalized medicine purchases recorded for this patient yet.</td></tr>
          <?php else: ?>
            <?php foreach ($medSummary as $ms): ?>
              <tr>
                <td>
                  <strong><?= e($ms['med_name']) ?></strong>
                  <?= drug_schedule_badge_html($ms['drug_schedule'], (int)$ms['requires_rx'] === 1) ?>
                </td>
                <td><?= e($ms['composition'] !== '' ? $ms['composition'] : '—') ?></td>
                <td class="num"><?= (int)$ms['times_dispensed'] ?></td>
                <td class="num"><strong><?= (int)$ms['total_qty'] ?></strong></td>
                <td><?= e($ms['last_date'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Chronological Timeline (Invoices + Prescriptions) -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Chronological Medication &amp; Prescription Timeline</h2>
        <p class="card-subtitle">Complete reverse-chronological history of pharmacy visits, invoices, and uploaded prescriptions.</p>
      </div>
    </div>

    <?php if (empty($timeline)): ?>
      <p class="empty-state">No invoices or prescriptions recorded for <?= e($patientFullName) ?> yet.</p>
    <?php else: ?>
      <div class="clinical-timeline">
        <?php foreach ($timeline as $entry): ?>
          <?php if ($entry['type'] === 'sale'):
            $s = $entry['data'];
            $isFinal = ($s['status'] ?? '') === 'Finalized';
            $canOpenReceipt = $isAdmin || ((int)$s['e_id'] === (int)$actor['user_id']);
            $receiptUrl = $isAdmin ? ('pos2.php?sid=' . (int)$s['sale_id']) : ('pharm-pos2.php?sid=' . (int)$s['sale_id']);
          ?>
            <article class="timeline-entry">
              <div class="timeline-badge is-sale"><?= icon('receipt', 16) ?></div>
              <div class="timeline-body">
                <div class="timeline-head">
                  <div>
                    <strong>Invoice #<?= (int)$s['sale_id'] ?></strong>
                    <span class="badge <?= $isFinal ? 'badge-success' : 'badge-warning' ?>"><?= e($s['status']) ?></span>
                    <?php if (!empty($s['rx_id'])): ?>
                      <span class="badge badge-info">Linked Rx #<?= (int)$s['rx_id'] ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="field-hint">
                    <?= e($s['s_date'] ?: '—') ?><?= !empty($s['s_time']) ? ' &bull; ' . e($s['s_time']) : '' ?>
                    &bull; Dispenser: <?= e($s['staff_name'] ?: ('Emp #' . (int)$s['e_id'])) ?>
                  </div>
                </div>

                <?php if (!empty($s['items'])): ?>
                  <ul class="timeline-items">
                    <?php foreach ($s['items'] as $it): ?>
                      <li>
                        <span>
                          <strong><?= e($it['med_name'] ?: ('Med #' . (int)$it['med_id'])) ?></strong>
                          <?= drug_schedule_badge_html((string)($it['drug_schedule'] ?? 'OTC'), (int)$it['requires_rx'] === 1) ?>
                          &times; <?= (int)$it['sale_qty'] ?>
                          <?php if (!empty($it['batch_no'])): ?>
                            <span class="field-hint">(Batch: <code><?= e($it['batch_no']) ?></code>)</span>
                          <?php endif; ?>
                        </span>
                        <span class="num"><?= e(format_currency($it['tot_price'])) ?></span>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                <?php else: ?>
                  <p class="field-hint" style="margin:0.35rem 0;">No line items on this draft.</p>
                <?php endif; ?>

                <div class="timeline-foot">
                  <span class="field-hint">
                    <?php if (!empty($s['payment_summary'])): ?>Payments: <?= e($s['payment_summary']) ?><?php endif; ?>
                  </span>
                  <div style="display:flex;align-items:center;gap:0.75rem;">
                    <strong>Total: <?= e(format_currency($s['total_amt'])) ?></strong>
                    <?php if ($canOpenReceipt): ?>
                      <a href="<?= e($receiptUrl) ?>" class="btn btn-sm btn-secondary no-print">
                        <?= icon('eye', 14) ?><span>View Receipt</span>
                      </a>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </article>
          <?php else:
            $rx = $entry['data'];
            $rxBadge = $rx['status'] === 'Verified' ? 'badge-success'
              : ($rx['status'] === 'Dispensed' ? 'badge-info'
              : ($rx['status'] === 'Rejected' ? 'badge-danger' : 'badge-warning'));
          ?>
            <article class="timeline-entry">
              <div class="timeline-badge is-rx"><?= icon('file-text', 16) ?></div>
              <div class="timeline-body">
                <div class="timeline-head">
                  <div>
                    <strong>Prescription #<?= (int)$rx['rx_id'] ?></strong>
                    <span class="badge <?= e($rxBadge) ?>"><?= e($rx['status']) ?></span>
                    <?php if (!empty($rx['sale_id'])): ?>
                      <span class="badge badge-neutral">Dispensed in Invoice #<?= (int)$rx['sale_id'] ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="field-hint">Rx Date: <?= e($rx['rx_date']) ?></div>
                </div>
                <p style="margin:0.35rem 0;">
                  Prescriber: <strong><?= e($rx['doctor_name']) ?></strong>
                  <?php if (!empty($rx['doctor_reg_no'])): ?> (Reg: <code><?= e($rx['doctor_reg_no']) ?></code>)<?php endif; ?>
                  <?php if (!empty($rx['specialization'])): ?> &mdash; <?= e($rx['specialization']) ?><?php endif; ?>
                  <?php if (!empty($rx['clinic'])): ?> &bull; <?= e($rx['clinic']) ?><?php endif; ?>
                </p>
                <?php if (!empty($rx['notes'])): ?>
                  <p class="field-hint" style="margin:0.2rem 0 0;"><?= e($rx['notes']) ?></p>
                <?php endif; ?>
                <?php if (!empty($rx['file_path'])): ?>
                  <div style="margin-block-start:0.45rem;" class="no-print">
                    <a href="prescription-file.php?id=<?= (int)$rx['rx_id'] ?>" target="_blank" rel="noopener" class="btn btn-sm btn-secondary">
                      <?= icon('eye', 14) ?><span>View Rx Attachment</span>
                    </a>
                  </div>
                <?php endif; ?>
              </div>
            </article>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<script>
  (function () {
    const filter = document.getElementById('patient-quick-filter');
    const sel = document.getElementById('cid');
    if (!filter || !sel) return;
    filter.addEventListener('input', () => {
      const term = filter.value.trim().toLowerCase();
      for (const opt of sel.options) {
        const hay = opt.dataset.search || opt.textContent.toLowerCase();
        opt.hidden = term !== '' && !hay.includes(term);
      }
    });
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
