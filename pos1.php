<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$currencySymbol = (string)($settings['currency_symbol'] ?? '₹');

$error = '';
$successMsg = '';

// Resolve active sale ID from URL or session
$sid = (int)($_GET['sid'] ?? $_POST['sid'] ?? $_SESSION['active_admin_sale_id'] ?? 0);
if (isset($_GET['new'])) {
    unset($_SESSION['active_admin_sale_id']);
    $sid = 0;
}

$preselectCid = (int)($_GET['cid'] ?? 0);
$preselectRxId = (int)($_GET['rx_id'] ?? 0);
if ($preselectRxId > 0 && isset($_GET['cid'])) {
    // Starting from a verified prescription clears previous active draft
    $sid = 0;
}

// Lookup Admin's employee ID
$eid = (int)($_SESSION['admin_id'] ?? 1);
$stmtAdmin = $conn->prepare('SELECT id FROM admin WHERE a_username = ? LIMIT 1');
$stmtAdmin->bind_param('s', $_SESSION['user']);
$stmtAdmin->execute();
if ($aRow = $stmtAdmin->get_result()->fetch_assoc()) {
    $eid = (int)$aRow['id'];
}
$stmtAdmin->close();

// Step 1: Start a sale for a customer (with optional Verified Rx link)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['custadd'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $cid = (int)($_POST['cid'] ?? 0);
        $rxId = (int)($_POST['rx_id'] ?? 0);
        $rxParam = $rxId > 0 ? $rxId : null;
        if ($cid <= 0) {
            $error = 'Please select a valid customer to start a sale.';
        } else {
            $stmtCust = $conn->prepare('SELECT c_id FROM customer WHERE c_id = ? LIMIT 1');
            $stmtCust->bind_param('i', $cid);
            $stmtCust->execute();
            $custExists = $stmtCust->get_result()->fetch_assoc();
            $stmtCust->close();

            $rxValid = true;
            if ($rxParam !== null) {
                $stmtRx = $conn->prepare("SELECT rx_id FROM prescriptions WHERE rx_id = ? AND c_id = ? AND status = 'Verified' LIMIT 1");
                $stmtRx->bind_param('ii', $rxParam, $cid);
                $stmtRx->execute();
                $rxValid = (bool)$stmtRx->get_result()->fetch_assoc();
                $stmtRx->close();
            }

            if (!$custExists) {
                $error = 'Selected customer was not found.';
            } elseif (!$rxValid) {
                $error = 'Selected prescription is invalid, not verified, or belongs to a different customer.';
            } else {
                $stmtIns = $conn->prepare("INSERT INTO sales (c_id, rx_id, status, e_id) VALUES (?, ?, 'Draft', ?)");
                $stmtIns->bind_param('iii', $cid, $rxParam, $eid);
                if ($stmtIns->execute()) {
                    $sid = (int)$conn->insert_id;
                    $_SESSION['active_admin_sale_id'] = $sid;
                    $successMsg = 'Started new order #' . $sid . ($rxParam ? ' (linked to Rx #' . $rxParam . ')' : '') . '. Now select or scan medicines.';
                } else {
                    $error = 'Could not create sale for the selected customer.';
                }
                $stmtIns->close();
            }
        }
    }
}

// Step 2a: Add medicine item to the active sale using FEFO batch allocation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif ($sid <= 0) {
        $error = 'Please select a customer and click "Start New Sale" first.';
    } else {
        $mid = (int)($_POST['medid'] ?? $_POST['med'] ?? 0);
        $qty = (int)($_POST['mcqty'] ?? 0);

        if ($mid <= 0 || $qty <= 0) {
            $error = 'Please select a medicine and enter a positive quantity.';
        } else {
            $conn->begin_transaction();
            try {
                $stmtSaleLock = $conn->prepare('SELECT sale_id, status FROM sales WHERE sale_id = ? LIMIT 1 FOR UPDATE');
                $stmtSaleLock->bind_param('i', $sid);
                $stmtSaleLock->execute();
                $saleRow = $stmtSaleLock->get_result()->fetch_assoc();
                $stmtSaleLock->close();

                if (!$saleRow) {
                    throw new RuntimeException('Order #' . $sid . ' was not found.');
                }
                if (($saleRow['status'] ?? 'Finalized') === 'Finalized') {
                    throw new RuntimeException('Order #' . $sid . ' is finalized and locked. Start a new sale or use Returns & Refunds.');
                }

                $stmtMed = $conn->prepare('SELECT med_id, med_name, med_qty, med_price, mrp, hsn_code, gst_percent FROM meds WHERE med_id = ? LIMIT 1 FOR UPDATE');
                $stmtMed->bind_param('i', $mid);
                $stmtMed->execute();
                $medData = $stmtMed->get_result()->fetch_assoc();
                $stmtMed->close();

                if (!$medData) {
                    throw new RuntimeException('Please select a valid medicine.');
                }
                if ($qty > (int)$medData['med_qty']) {
                    throw new RuntimeException('Invalid quantity. Available stock for ' . $medData['med_name'] . ' is ' . (int)$medData['med_qty'] . '.');
                }

                $stmtEx = $conn->prepare('SELECT sale_qty, tot_price, batch_no FROM sales_items WHERE sale_id = ? AND med_id = ? LIMIT 1 FOR UPDATE');
                $stmtEx->bind_param('ii', $sid, $mid);
                $stmtEx->execute();
                $existing = $stmtEx->get_result()->fetch_assoc();
                $stmtEx->close();

                $newQty = $qty + (int)($existing['sale_qty'] ?? 0);
                $unitPrice = round((float)$medData['med_price'], 2);
                $mrpVal = (float)($medData['mrp'] ?? 0) > 0 ? round((float)$medData['mrp'], 2) : $unitPrice;
                $hsnVal = (string)($medData['hsn_code'] ?? '');
                $gstRate = round((float)($medData['gst_percent'] ?? 0), 2);
                $newTot = round($unitPrice * $newQty, 2);
                $gstBreak = calculate_line_gst_inclusive($newTot, $gstRate);

                if ($existing) {
                    $stmtDel = $conn->prepare('DELETE FROM sales_items WHERE sale_id = ? AND med_id = ?');
                    $stmtDel->bind_param('ii', $sid, $mid);
                    $stmtDel->execute();
                    $stmtDel->close();
                    fefo_restore_stock($conn, $mid, (int)$existing['sale_qty'], $existing['batch_no']);
                }
                $allocatedBatch = fefo_allocate_stock($conn, $mid, $newQty);
                $stmtItem = $conn->prepare(
                    'INSERT INTO sales_items (sale_id, med_id, sale_qty, hsn_code, mrp, unit_price, gst_percent, taxable_amt, cgst_amt, sgst_amt, tot_price, batch_no)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmtItem->bind_param(
                    'iiisddddddds',
                    $sid,
                    $mid,
                    $newQty,
                    $hsnVal,
                    $mrpVal,
                    $unitPrice,
                    $gstRate,
                    $gstBreak['taxable'],
                    $gstBreak['cgst'],
                    $gstBreak['sgst'],
                    $newTot,
                    $allocatedBatch
                );
                $stmtItem->execute();
                $stmtItem->close();
                $conn->commit();

                recalculate_sale_total($conn, $sid);
                $batchNote = $allocatedBatch ? (' (FEFO Batch: ' . $allocatedBatch . ')') : '';
                $successMsg = 'Added ' . $qty . ' × ' . $medData['med_name'] . ' to Order #' . $sid . $batchNote . '.';
            } catch (Throwable $e) {
                $conn->rollback();
                $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not add medicine to order.';
            }
        }
    }
}

// Step 2b: Adjust line-item quantity (+1 / -1) with FEFO batch sync
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['step_qty']) && $sid > 0) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $mid = (int)($_POST['mid'] ?? 0);
        $delta = (int)($_POST['delta'] ?? 0);
        if ($mid > 0 && ($delta === 1 || $delta === -1)) {
            $conn->begin_transaction();
            try {
                $stmtSaleLock = $conn->prepare('SELECT status FROM sales WHERE sale_id = ? LIMIT 1 FOR UPDATE');
                $stmtSaleLock->bind_param('i', $sid);
                $stmtSaleLock->execute();
                $saleRow = $stmtSaleLock->get_result()->fetch_assoc();
                $stmtSaleLock->close();

                if (!$saleRow || ($saleRow['status'] ?? 'Finalized') === 'Finalized') {
                    throw new RuntimeException('Cannot modify items on a finalized order.');
                }

                $stmtEx = $conn->prepare('SELECT sale_qty, batch_no FROM sales_items WHERE sale_id = ? AND med_id = ? LIMIT 1 FOR UPDATE');
                $stmtEx->bind_param('ii', $sid, $mid);
                $stmtEx->execute();
                $existing = $stmtEx->get_result()->fetch_assoc();
                $stmtEx->close();

                $stmtMed = $conn->prepare('SELECT med_name, med_qty, med_price, mrp, hsn_code, gst_percent FROM meds WHERE med_id = ? LIMIT 1 FOR UPDATE');
                $stmtMed->bind_param('i', $mid);
                $stmtMed->execute();
                $medData = $stmtMed->get_result()->fetch_assoc();
                $stmtMed->close();

                if (!$existing || !$medData) {
                    throw new RuntimeException('Order item not found.');
                }

                $currentQty = (int)$existing['sale_qty'];
                $newQty = $currentQty + $delta;
                if ($delta > 0 && (int)$medData['med_qty'] < 1) {
                    throw new RuntimeException('No additional stock left for ' . $medData['med_name'] . '.');
                }

                $stmtDel = $conn->prepare('DELETE FROM sales_items WHERE sale_id = ? AND med_id = ?');
                $stmtDel->bind_param('ii', $sid, $mid);
                $stmtDel->execute();
                $stmtDel->close();
                fefo_restore_stock($conn, $mid, $currentQty, $existing['batch_no']);

                if ($newQty > 0) {
                    $unitPrice = round((float)$medData['med_price'], 2);
                    $mrpVal = (float)($medData['mrp'] ?? 0) > 0 ? round((float)$medData['mrp'], 2) : $unitPrice;
                    $hsnVal = (string)($medData['hsn_code'] ?? '');
                    $gstRate = round((float)($medData['gst_percent'] ?? 0), 2);
                    $newTot = round($unitPrice * $newQty, 2);
                    $gstBreak = calculate_line_gst_inclusive($newTot, $gstRate);
                    $allocatedBatch = fefo_allocate_stock($conn, $mid, $newQty);
                    $stmtIns = $conn->prepare(
                        'INSERT INTO sales_items (sale_id, med_id, sale_qty, hsn_code, mrp, unit_price, gst_percent, taxable_amt, cgst_amt, sgst_amt, tot_price, batch_no)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmtIns->bind_param(
                        'iiisddddddds',
                        $sid,
                        $mid,
                        $newQty,
                        $hsnVal,
                        $mrpVal,
                        $unitPrice,
                        $gstRate,
                        $gstBreak['taxable'],
                        $gstBreak['cgst'],
                        $gstBreak['sgst'],
                        $newTot,
                        $allocatedBatch
                    );
                    $stmtIns->execute();
                    $stmtIns->close();
                }
                $conn->commit();

                recalculate_sale_total($conn, $sid);
                $successMsg = $newQty > 0
                    ? 'Updated ' . $medData['med_name'] . ' quantity to ' . $newQty . '.'
                    : 'Removed ' . $medData['med_name'] . ' from Order #' . $sid . '.';
            } catch (Throwable $e) {
                $conn->rollback();
                $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not update item quantity.';
            }
        }
    }
}

// Load dropdown lists
$customers = [];
if ($cRes = $conn->query('SELECT c_id, c_fname, c_lname, c_phno, loyalty_points FROM customer ORDER BY c_fname ASC, c_lname ASC')) {
    while ($c = $cRes->fetch_assoc()) {
        $customers[] = $c;
    }
}

$verifiedRxList = [];
if ($rRes = $conn->query("SELECT rx_id, c_id, doctor_name, rx_date FROM prescriptions WHERE status = 'Verified' ORDER BY rx_id DESC")) {
    while ($r = $rRes->fetch_assoc()) {
        $verifiedRxList[] = $r;
    }
}

$meds = [];
if ($mRes = $conn->query("SELECT m.med_id, m.med_name, m.med_qty, m.category, m.med_price, m.mrp, m.hsn_code, m.gst_percent, m.location_rack, m.barcode, m.composition, m.contraindications, COALESCE(m.storage_category, 'Room Temp') AS storage_category, COALESCE(m.drug_schedule, 'OTC') AS drug_schedule, m.requires_rx, (SELECT COUNT(*) FROM med_batches b WHERE b.med_id = m.med_id) AS total_batches FROM meds m ORDER BY m.med_name ASC")) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
    }
}
$fefoMap = fefo_next_batches_map($conn);

$selectedMed = null;
$preMedId = (int)($_GET['premed'] ?? 0);
if (isset($_POST['search']) && !empty($_POST['med'])) {
    $medSearchId = (int)$_POST['med'];
} elseif ($preMedId > 0) {
    $medSearchId = $preMedId;
} else {
    $medSearchId = 0;
}
if ($medSearchId > 0) {
    foreach ($meds as $m) {
        if ((int)$m['med_id'] === $medSearchId) {
            $selectedMed = $m;
            break;
        }
    }
}

// Active order info + line items + interactions + controlled-drug + allergy checks
$activeSale = null;
$orderItems = [];
$orderInteractions = [];
$orderAllergies = [];
$patientAllergyList = [];
$hasRxMed = false;
$hasControlledMed = false;
if ($sid > 0) {
    $stmtSale = $conn->prepare(
        "SELECT s.sale_id, s.c_id, s.rx_id, s.status, rx.status AS rx_status,
                CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.loyalty_points,
                c.blood_group, c.known_allergies, c.chronic_conditions, s.s_date, s.total_amt
         FROM sales s
         LEFT JOIN customer c ON c.c_id = s.c_id
         LEFT JOIN prescriptions rx ON rx.rx_id = s.rx_id
         WHERE s.sale_id = ? LIMIT 1"
    );
    $stmtSale->bind_param('i', $sid);
    $stmtSale->execute();
    $activeSale = $stmtSale->get_result()->fetch_assoc();
    $stmtSale->close();

    if ($activeSale) {
        $_SESSION['active_admin_sale_id'] = $sid;
        $stmtItems = $conn->prepare(
            "SELECT si.med_id, m.med_name, m.med_price, COALESCE(m.composition, '') AS composition,
                    COALESCE(m.drug_schedule, 'OTC') AS drug_schedule,
                    COALESCE(NULLIF(si.unit_price, 0), m.med_price) AS unit_price,
                    COALESCE(NULLIF(si.mrp, 0), NULLIF(m.mrp, 0), m.med_price) AS mrp,
                    COALESCE(NULLIF(si.hsn_code, ''), m.hsn_code, '') AS hsn_code,
                    CASE WHEN si.gst_percent > 0 OR si.taxable_amt > 0 THEN si.gst_percent ELSE COALESCE(m.gst_percent, 0) END AS gst_percent,
                    si.taxable_amt, si.cgst_amt, si.sgst_amt,
                    m.med_qty AS stock_left, m.requires_rx, si.sale_qty, si.tot_price, si.batch_no
             FROM sales_items si
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE si.sale_id = ?"
        );
        $stmtItems->bind_param('i', $sid);
        $stmtItems->execute();
        $resItems = $stmtItems->get_result();
        while ($it = $resItems->fetch_assoc()) {
            $sched = normalize_drug_schedule($it['drug_schedule'] ?? 'OTC');
            if ((int)$it['requires_rx'] === 1 || is_rx_required_schedule($sched)) {
                $hasRxMed = true;
            }
            if (is_controlled_register_schedule($sched)) {
                $hasControlledMed = true;
            }
            $orderItems[] = $it;
        }
        $stmtItems->close();
        $orderInteractions = check_drug_interactions($conn, array_column($orderItems, 'med_id'));
        $patientAllergyList = get_customer_allergies($conn, (int)$activeSale['c_id']);
        $orderAllergies = check_customer_allergies($conn, (int)$activeSale['c_id'], $orderItems);
    } else {
        $sid = 0;
        unset($_SESSION['active_admin_sale_id']);
    }
}

$headerBtn = $sid > 0
    ? '<a href="pos1.php?new=1" class="btn btn-secondary btn-sm">' . icon('plus', 16) . '<span>Start Fresh Order</span></a>'
    : '';
render_page_start('Point of Sale', 'admin', (string)$_SESSION['user'], 'Barcode scanning, FEFO batch dispensing, live interaction checks, and loyalty billing', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<?php if ($successMsg !== ''): ?>
  <div class="alert alert-success" role="status"><span><?= e($successMsg) ?></span></div>
<?php endif; ?>

<div class="pos-grid">
  <div class="stack-lg">
    <!-- Step 1: Customer & Rx Selection -->
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">1. Customer &amp; Prescription</h2>
        <?php if ($activeSale): ?>
          <span class="badge badge-success">Active Order #<?= (int)$activeSale['sale_id'] ?></span>
        <?php endif; ?>
      </div>

      <form method="post" action="pos1.php">
        <?= csrf_field() ?>
        <div class="form-field" style="margin-block-end: 0.75rem;">
          <label for="cid">Select Customer <span class="req" aria-hidden="true">*</span></label>
          <select id="cid" name="cid" required>
            <option value="">Choose a customer...</option>
            <?php foreach ($customers as $c):
              $isSel = ($activeSale && (int)$activeSale['c_id'] === (int)$c['c_id']) || (!$activeSale && $preselectCid === (int)$c['c_id']);
            ?>
              <option value="<?= (int)$c['c_id'] ?>"<?= $isSel ? ' selected' : '' ?>>
                <?= e($c['c_fname'] . ' ' . $c['c_lname']) ?> (#<?= (int)$c['c_id'] ?> &bull; <?= (int)$c['loyalty_points'] ?> pts)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-field" style="margin-block-end: 0.9rem;">
          <label for="rx_id">Link Verified Prescription (Optional)</label>
          <select id="rx_id" name="rx_id">
            <option value="">Walk-in / No prescription linked</option>
            <?php foreach ($verifiedRxList as $rx):
              $rxSel = ($activeSale && (int)($activeSale['rx_id'] ?? 0) === (int)$rx['rx_id']) || (!$activeSale && $preselectRxId === (int)$rx['rx_id']);
            ?>
              <option value="<?= (int)$rx['rx_id'] ?>"<?= $rxSel ? ' selected' : '' ?>>
                Rx #<?= (int)$rx['rx_id'] ?> &bull; <?= e($rx['doctor_name']) ?> (<?= e($rx['rx_date']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
          <button type="submit" name="custadd" value="1" class="btn btn-primary">
            <?= $activeSale ? 'Start Another Sale' : 'Start New Sale' ?>
          </button>
          <a href="customer-add.php" class="btn btn-secondary">New Customer</a>
        </div>
      </form>
    </section>

    <!-- Step 2: Barcode Scan & Add Medicine -->
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">2. Scan or Add Medicine (FEFO)</h2>
      </div>

      <form method="post" action="pos1.php<?= $sid > 0 ? '?sid=' . $sid : '' ?>" id="pos-med-form" data-validate>
        <?= csrf_field() ?>
        <input type="hidden" name="sid" value="<?= (int)$sid ?>">
        <input type="hidden" id="medid" name="medid" value="<?= e($selectedMed['med_id'] ?? '') ?>">

        <div class="form-field" style="margin-block-end: 0.75rem;">
          <label for="med-quick-filter">Scan Barcode or Filter Medicine</label>
          <div class="scan-bar">
            <div class="search-box">
              <span class="search-icon"><?= icon('scan', 16) ?></span>
              <input type="search" id="med-quick-filter" placeholder="Scan barcode or type name, rack, composition..." data-barcode-input autocomplete="off">
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-barcode-scan-btn="med-quick-filter" title="Scan barcode with camera">
              <?= icon('camera', 15) ?><span>Scan</span>
            </button>
          </div>
        </div>

        <div class="form-field" style="margin-block-end: 0.9rem;">
          <label for="med-select">Medicine <span class="req" aria-hidden="true">*</span></label>
          <select id="med-select" name="med" required>
            <option value="">Choose medicine...</option>
            <?php foreach ($meds as $m):
              $avail = (int)$m['med_qty'];
              $fefo = $fefoMap[(int)$m['med_id']] ?? null;
              $isExpiredOnly = ($avail > 0 && (int)($m['total_batches'] ?? 0) > 0 && !$fefo);
              $batchLabel = $fefo ? ($fefo['batch_no'] . ' (Exp ' . $fefo['exp_date'] . ')') : ($isExpiredOnly ? 'All batches expired' : 'General Stock');
            ?>
              <option value="<?= (int)$m['med_id'] ?>"
                      data-id="<?= (int)$m['med_id'] ?>"
                      data-name="<?= e($m['med_name']) ?>"
                      data-cat="<?= e($m['category']) ?>"
                      data-loc="<?= e($m['location_rack']) ?>"
                      data-qty="<?= $avail ?>"
                      data-expired="<?= $isExpiredOnly ? '1' : '0' ?>"
                      data-storage="<?= e($m['storage_category'] ?? 'Room Temp') ?>"
                      data-price="<?= e($m['med_price']) ?>"
                      data-mrp="<?= e((float)($m['mrp'] ?? 0) > 0 ? $m['mrp'] : $m['med_price']) ?>"
                      data-hsn="<?= e($m['hsn_code'] ?? '') ?>"
                      data-gst="<?= e($m['gst_percent'] ?? '12') ?>"
                      data-barcode="<?= e($m['barcode'] ?? '') ?>"
                      data-batch="<?= e($batchLabel) ?>"
                      data-comp="<?= e($m['composition'] ?? '') ?>"
                      data-contra="<?= e($m['contraindications'] ?? '') ?>"
                      data-schedule="<?= e($m['drug_schedule'] ?? 'OTC') ?>"
                      data-rx="<?= (int)$m['requires_rx'] ?>"
                      <?= ($selectedMed && (int)$selectedMed['med_id'] === (int)$m['med_id']) ? ' selected' : '' ?>>
                <?= e($m['med_name']) ?><?= ($m['drug_schedule'] ?? 'OTC') !== 'OTC' ? (' [' . e($m['drug_schedule']) . ']') : '' ?><?= ($m['storage_category'] ?? '') === 'Cold Chain' ? ' [Cold Chain]' : '' ?> &mdash; <?= $avail <= 0 ? 'Out of stock (view substitutes)' : ($isExpiredOnly ? 'Expired stock (view substitutes)' : ($avail . ' avail • ' . format_currency($m['med_price']) . ' (GST ' . rtrim(rtrim(number_format((float)($m['gst_percent'] ?? 12), 2), '0'), '.') . '%)')) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="med-preview-card" id="med-preview"<?= $selectedMed ? '' : ' hidden' ?>>
          <div class="med-preview-grid">
            <div class="med-preview-stat">
              <small>Rack / Cat</small>
              <strong id="preview-loc"><?= e(($selectedMed['location_rack'] ?? '—') . ' • ' . ($selectedMed['category'] ?? '')) ?></strong>
            </div>
            <div class="med-preview-stat">
              <small>Next FEFO Batch</small>
              <strong id="preview-batch">—</strong>
            </div>
            <div class="med-preview-stat">
              <small>In Stock</small>
              <strong id="preview-qty"><?= e($selectedMed['med_qty'] ?? '0') ?></strong>
            </div>
            <div class="med-preview-stat">
              <small>MRP / GST</small>
              <strong id="preview-price"><?= $selectedMed ? e(format_currency($selectedMed['med_price'])) : e($currencySymbol . '0.00') ?></strong>
            </div>
          </div>
          <div id="preview-clinical" class="field-hint" style="margin-block-start: 0.6rem;"></div>
          <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;margin-block-start:0.65rem;">
            <button type="button" class="btn btn-sm btn-secondary" id="pos-substitutes-btn">
              <?= icon('repeat', 14) ?><span>Substitutes</span>
            </button>
            <a href="#" class="btn btn-sm btn-ghost" id="pos-med-detail-link" target="_blank" rel="noopener">
              <?= icon('eye', 14) ?><span>Clinical Info</span>
            </a>
          </div>
        </div>

        <div class="pos-substitutes-panel" id="pos-substitutes-panel" hidden aria-live="polite">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-block-end:0.5rem;">
            <strong id="pos-subs-heading">In-Stock Substitutes (Cheapest First)</strong>
            <button type="button" class="btn btn-ghost btn-sm" id="pos-subs-close">Hide</button>
          </div>
          <div id="pos-subs-list"></div>
        </div>

        <div class="pos-qty-row">
          <div class="form-field">
            <label for="mcqty">Quantity <span class="req" aria-hidden="true">*</span></label>
            <input type="number" id="mcqty" name="mcqty" min="1" value="1" required>
          </div>
          <div class="line-total-preview" id="line-total-preview" aria-live="polite">
            <span>Line Total (Tax-Incl.):</span>
            <strong id="line-total-value"><?= e($currencySymbol) ?>0.00</strong>
            <small id="line-gst-breakdown" class="field-hint"></small>
          </div>
        </div>

        <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
          <button type="submit" name="add" value="1" class="btn btn-primary"<?= $sid <= 0 ? ' aria-describedby="pos-start-hint"' : '' ?>>
            <?= icon('plus', 16) ?><span>Add to Order</span>
          </button>
          <noscript>
            <button type="submit" name="search" value="1" class="btn btn-secondary">Load Medicine Details</button>
          </noscript>
        </div>
        <?php if ($sid <= 0): ?>
          <p id="pos-start-hint" class="field-hint" style="margin-block-start: 0.5rem;">Start a customer order in Step 1 before adding medicines.</p>
        <?php endif; ?>
      </form>
    </section>
  </div>

  <!-- Live Order Cart Preview + Drug Interaction Warnings -->
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Current Order Summary</h2>
      <?php if ($activeSale): ?>
        <a href="pos2.php?sid=<?= (int)$activeSale['sale_id'] ?>" class="btn btn-primary btn-sm">
          <?= icon('receipt', 16) ?><span><?= ($activeSale['status'] ?? 'Finalized') === 'Finalized' ? 'View Receipt' : 'Checkout & Print' ?></span>
        </a>
      <?php endif; ?>
    </div>

    <?php if (!$activeSale): ?>
      <div class="empty-state">
        Select a customer and click <strong>Start New Sale</strong> to begin building an invoice.
      </div>
    <?php else: ?>
      <div class="invoice-meta">
        <div class="invoice-meta-item">
          <small>Order ID</small>
          <strong>#<?= (int)$activeSale['sale_id'] ?></strong>
        </div>
        <div class="invoice-meta-item">
          <small>Customer</small>
          <strong>
            <a href="patient-history.php?cid=<?= (int)$activeSale['c_id'] ?>" title="View patient medication history"><?= e($activeSale['customer_name'] ?: ('Customer #' . $activeSale['c_id'])) ?></a>
            <?php if (!empty($activeSale['blood_group'])): ?>
              <span class="badge badge-danger"><?= e($activeSale['blood_group']) ?></span>
            <?php endif; ?>
          </strong>
        </div>
        <div class="invoice-meta-item">
          <small>Loyalty Balance</small>
          <strong><?= (int)($activeSale['loyalty_points'] ?? 0) ?> pts</strong>
        </div>
        <div class="invoice-meta-item">
          <small>Prescription</small>
          <strong><?= !empty($activeSale['rx_id']) ? ('Rx #' . (int)$activeSale['rx_id']) : 'None' ?></strong>
        </div>
      </div>

      <?php if (!empty($patientAllergyList) || !empty($activeSale['known_allergies']) || !empty($activeSale['chronic_conditions'])): ?>
        <div class="patient-clinical-strip">
          <?php if (!empty($patientAllergyList)): ?>
            <span><strong>Allergies:</strong>
              <?php foreach ($patientAllergyList as $pal): ?>
                <span class="badge <?= $pal['severity'] === 'Severe' ? 'badge-danger' : 'badge-warning' ?>"><?= e($pal['ingredient']) ?> (<?= e($pal['severity']) ?>)</span>
              <?php endforeach; ?>
            </span>
          <?php elseif (!empty($activeSale['known_allergies'])): ?>
            <span><strong>Allergies:</strong> <span class="badge badge-warning"><?= e($activeSale['known_allergies']) ?></span></span>
          <?php endif; ?>
          <?php if (!empty($activeSale['chronic_conditions'])): ?>
            <span class="field-hint"><strong>Conditions:</strong> <?= e($activeSale['chronic_conditions']) ?></span>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($orderAllergies)): ?>
        <div class="clinical-warning-card is-severe" role="alert">
          <div class="clinical-warning-title">
            <?= icon('shield-alert', 18) ?>
            <span>Allergy Alert: <?= count($orderAllergies) ?> Cart Match<?= count($orderAllergies) === 1 ? '' : 'es' ?></span>
          </div>
          <ul class="clinical-warning-list">
            <?php foreach ($orderAllergies as $oa): ?>
              <li>
                <strong>[<?= e($oa['severity']) ?>] <?= e($oa['med_name']) ?></strong> matches patient allergy to <strong><?= e($oa['ingredient']) ?></strong>
                <?php if (!empty($oa['reaction_notes'])): ?> &mdash; <?= e($oa['reaction_notes']) ?><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
          <p class="field-hint" style="margin: 0.45rem 0 0;">Remove the conflicting medicine or provide an audited clinical override reason at checkout.</p>
        </div>
        <dialog id="allergy-warning-dialog" class="modal-dialog" aria-labelledby="allergy-warn-title" data-auto-open-allergy>
          <div class="modal-card">
            <div class="modal-header">
              <span class="modal-icon-danger"><?= icon('shield-alert', 22) ?></span>
              <div>
                <h2 id="allergy-warn-title" class="modal-title">Patient Allergy Conflict Detected</h2>
                <p class="modal-desc">Cart contains medicine matching <?= e($activeSale['customer_name'] ?: 'this patient') ?>&rsquo;s documented drug allergies.</p>
              </div>
            </div>
            <ul class="clinical-warning-list" style="margin-block: 0.75rem;">
              <?php foreach ($orderAllergies as $oa): ?>
                <li><strong>[<?= e($oa['severity']) ?>] <?= e($oa['med_name']) ?></strong> &rarr; Allergen: <strong><?= e($oa['ingredient']) ?></strong></li>
              <?php endforeach; ?>
            </ul>
            <p class="field-hint">Proceeding to checkout will require a documented clinical override reason logged in the Audit Trail.</p>
            <div class="modal-actions">
              <button type="button" class="btn btn-primary" data-allergy-warn-close>Acknowledge &amp; Review Cart</button>
            </div>
          </div>
        </dialog>
        <script>
          document.addEventListener('DOMContentLoaded', () => {
            const dlg = document.getElementById('allergy-warning-dialog');
            if (!dlg) return;
            const closeBtn = dlg.querySelector('[data-allergy-warn-close]');
            if (closeBtn) closeBtn.addEventListener('click', () => dlg.close());
            if (!dlg.open) dlg.showModal();
          });
        </script>
      <?php endif; ?>

      <?php if (!empty($orderInteractions)):
        $hasSevere = false;
        foreach ($orderInteractions as $oi) {
            if ($oi['severity'] === 'Severe') $hasSevere = true;
        }
      ?>
        <div class="clinical-warning-card<?= $hasSevere ? ' is-severe' : '' ?>" role="alert">
          <div class="clinical-warning-title">
            <?= icon('shield-alert', 18) ?>
            <span>Drug Interaction Alert (<?= count($orderInteractions) ?>)</span>
          </div>
          <ul class="clinical-warning-list">
            <?php foreach ($orderInteractions as $oi): ?>
              <li>
                <strong>[<?= e($oi['severity']) ?>] <?= e($oi['med1_name']) ?> + <?= e($oi['med2_name']) ?>:</strong>
                <?= e($oi['description']) ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php
      $hasVerifiedRx = !empty($activeSale['rx_id']) && in_array((string)($activeSale['rx_status'] ?? ''), ['Verified', 'Dispensed'], true);
      if ($hasRxMed && !$hasVerifiedRx):
      ?>
        <div class="alert alert-error" role="alert">
          <span>
            <strong>Compliance Block:</strong> Scheduled / Rx medicine(s) in cart require a <strong>Verified</strong> prescription before checkout.
            <a href="prescriptions.php">Verify a prescription</a> or link one at checkout.
          </span>
        </div>
      <?php endif; ?>

      <?php if ($hasControlledMed): ?>
        <div class="alert alert-warning" role="status">
          <span>
            <strong>Schedule H1 / X / NDPS Drug in Cart:</strong> Patient name, age, address, doctor name &amp; registration number will be required at checkout and auto-logged in the statutory register.
          </span>
        </div>
      <?php endif; ?>

      <div class="table-wrapper" tabindex="0" role="region" aria-label="Current order items">
        <table class="data-table" style="min-inline-size: 560px;">
          <thead>
            <tr>
              <th scope="col">Medicine, Batch &amp; HSN</th>
              <th scope="col">Qty</th>
              <th scope="col">Taxable</th>
              <th scope="col">GST (C+S)</th>
              <th scope="col">Total</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($orderItems)): ?>
              <tr><td colspan="6" class="empty-state">No medicines added to this order yet.</td></tr>
            <?php else: ?>
              <?php
              $summaryCalc = calculate_invoice_totals($orderItems);
              foreach ($summaryCalc['lines'] as $item):
                $gstLabel = rtrim(rtrim(number_format((float)$item['gst_percent'], 2), '0'), '.');
              ?>
                <tr>
                  <td>
                    <strong><?= e($item['med_name'] ?: ('Med #' . $item['med_id'])) ?></strong>
                    <?= drug_schedule_badge_html((string)($item['drug_schedule'] ?? 'OTC'), (int)$item['requires_rx'] === 1) ?>
                    <div class="field-hint">
                      <?php if (!empty($item['batch_no'])): ?>Batch: <code><?= e($item['batch_no']) ?></code><?php endif; ?>
                      <?php if (!empty($item['hsn_code'])): ?> &bull; HSN: <code><?= e($item['hsn_code']) ?></code><?php endif; ?>
                      &bull; Rate: <?= e(format_currency($item['unit_price'])) ?>
                    </div>
                  </td>
                  <td class="num">
                    <?php if (($activeSale['status'] ?? 'Finalized') !== 'Finalized'): ?>
                      <div class="qty-stepper">
                        <form method="post" action="pos1.php?sid=<?= (int)$activeSale['sale_id'] ?>" style="display:inline;">
                          <?= csrf_field() ?>
                          <input type="hidden" name="sid" value="<?= (int)$activeSale['sale_id'] ?>">
                          <input type="hidden" name="mid" value="<?= (int)$item['med_id'] ?>">
                          <input type="hidden" name="delta" value="-1">
                          <button type="submit" name="step_qty" value="1" class="qty-step-btn" aria-label="Decrease quantity of <?= e($item['med_name']) ?>">&minus;</button>
                        </form>
                        <span><?= (int)$item['sale_qty'] ?></span>
                        <form method="post" action="pos1.php?sid=<?= (int)$activeSale['sale_id'] ?>" style="display:inline;">
                          <?= csrf_field() ?>
                          <input type="hidden" name="sid" value="<?= (int)$activeSale['sale_id'] ?>">
                          <input type="hidden" name="mid" value="<?= (int)$item['med_id'] ?>">
                          <input type="hidden" name="delta" value="1">
                          <button type="submit" name="step_qty" value="1" class="qty-step-btn"<?= (int)$item['stock_left'] <= 0 ? ' disabled' : '' ?> aria-label="Increase quantity of <?= e($item['med_name']) ?>">+</button>
                        </form>
                      </div>
                    <?php else: ?>
                      <?= (int)$item['sale_qty'] ?>
                    <?php endif; ?>
                  </td>
                  <td class="num"><?= e(format_currency($item['taxable_amt'])) ?></td>
                  <td class="num">
                    <div><?= e(format_currency($item['cgst_amt'] + $item['sgst_amt'])) ?></div>
                    <div class="field-hint"><?= e($gstLabel) ?>% (<?= e(format_currency($item['cgst_amt'])) ?> + <?= e(format_currency($item['sgst_amt'])) ?>)</div>
                  </td>
                  <td class="num"><strong><?= e(format_currency($item['tot_price'])) ?></strong></td>
                  <td>
                    <?php if (($activeSale['status'] ?? 'Finalized') !== 'Finalized'): ?>
                      <button type="button"
                              class="btn btn-sm btn-danger-soft"
                              data-delete-action="pos-delete.php"
                              data-delete-label="<?= e($item['med_name'] ?: 'Item') ?> from Order #<?= (int)$activeSale['sale_id'] ?>"
                              data-delete-params="<?= e(json_encode(['slid' => (int)$activeSale['sale_id'], 'mid' => (int)$item['med_id'], 'return' => 'pos1'])) ?>">
                        <?= icon('trash', 14) ?><span>Remove</span>
                      </button>
                    <?php else: ?>
                      <span class="field-hint">Finalized</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <?php if (!empty($orderItems)): ?>
        <div class="invoice-total-bar">
          <div>
            <strong>Estimated Payable (Rounded)</strong>
            <div class="field-hint">
              Taxable: <?= e(format_currency($summaryCalc['taxable_amt'])) ?>
              &bull; CGST: <?= e(format_currency($summaryCalc['cgst_amt'])) ?>
              &bull; SGST: <?= e(format_currency($summaryCalc['sgst_amt'])) ?>
              <?php if (abs($summaryCalc['round_off']) >= 0.005): ?>
                &bull; Round-Off: <?= ($summaryCalc['round_off'] >= 0 ? '+' : '') . e(format_currency($summaryCalc['round_off'])) ?>
              <?php endif; ?>
            </div>
          </div>
          <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
            <div class="invoice-total-amount"><?= e(format_currency($summaryCalc['grand_total'])) ?></div>
            <a href="pos2.php?sid=<?= (int)$activeSale['sale_id'] ?>" class="btn btn-primary">
              <?= icon('check', 16) ?><span>Proceed to Checkout</span>
            </a>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<script>
  (function () {
    const sel = document.getElementById('med-select');
    const filterInput = document.getElementById('med-quick-filter');
    const preview = document.getElementById('med-preview');
    const qtyInput = document.getElementById('mcqty');
    const lineTotalEl = document.getElementById('line-total-value');
    const lineGstEl = document.getElementById('line-gst-breakdown');
    const sym = <?= json_encode($currencySymbol, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (!sel) return;

    const round2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;

    const allOptions = [...sel.options].slice(1).map((opt) => ({
      opt,
      barcode: (opt.dataset.barcode || '').toLowerCase(),
      id: (opt.dataset.id || '').toLowerCase(),
      searchText: `${opt.dataset.name || ''} ${opt.dataset.cat || ''} ${opt.dataset.loc || ''} ${opt.dataset.id || ''} ${opt.dataset.barcode || ''} ${opt.dataset.hsn || ''} ${opt.dataset.comp || ''}`.toLowerCase()
    }));

    const updateLineTotal = () => {
      const opt = sel.options[sel.selectedIndex];
      const price = opt && opt.value ? parseFloat(opt.dataset.price || '0') : 0;
      const gstRate = opt && opt.value ? parseFloat(opt.dataset.gst || '0') : 0;
      const qty = Math.max(0, parseInt(qtyInput?.value || '0', 10) || 0);
      const gross = round2(price * qty);
      const taxable = gstRate > 0 ? round2(gross / (1 + gstRate / 100)) : gross;
      const gstAmt = round2(gross - taxable);
      const cgst = round2(gstAmt / 2);
      const sgst = round2(gstAmt - cgst);
      if (lineTotalEl) {
        lineTotalEl.textContent = sym + gross.toFixed(2);
      }
      if (lineGstEl) {
        lineGstEl.textContent = gross > 0
          ? `Taxable ${sym}${taxable.toFixed(2)} + CGST ${sym}${cgst.toFixed(2)} + SGST ${sym}${sgst.toFixed(2)} (${gstRate}%)`
          : '';
      }
    };

    const fill = () => {
      const opt = sel.options[sel.selectedIndex];
      const medIdInput = document.getElementById('medid');
      if (!opt || !opt.value) {
        if (medIdInput) medIdInput.value = '';
        if (preview) preview.hidden = true;
        updateLineTotal();
        return;
      }
      if (medIdInput) medIdInput.value = opt.dataset.id || '';
      if (preview) preview.hidden = false;
      document.getElementById('preview-loc').textContent = `${opt.dataset.loc || '—'} • ${opt.dataset.cat || ''}`;
      document.getElementById('preview-batch').textContent = opt.dataset.batch || 'General Stock';
      document.getElementById('preview-qty').textContent = `${opt.dataset.qty || '0'} units`;
      const gstTxt = parseFloat(opt.dataset.gst || '0');
      const mrpTxt = parseFloat(opt.dataset.mrp || opt.dataset.price || '0');
      document.getElementById('preview-price').textContent = `${sym}${mrpTxt.toFixed(2)} • ${gstTxt}% GST`;

      const clinEl = document.getElementById('preview-clinical');
      if (clinEl) {
        const parts = [];
        if (opt.dataset.storage === 'Cold Chain') parts.push('Cold Chain (2–8°C)');
        if (opt.dataset.schedule && opt.dataset.schedule !== 'OTC') parts.push('Schedule: ' + opt.dataset.schedule);
        if (opt.dataset.hsn) parts.push('HSN: ' + opt.dataset.hsn);
        if (opt.dataset.rx === '1') parts.push('Rx Required');
        if (opt.dataset.comp) parts.push('Comp: ' + opt.dataset.comp);
        if (opt.dataset.contra) parts.push('Warn: ' + opt.dataset.contra);
        clinEl.textContent = parts.join(' | ');
      }

      const detailLink = document.getElementById('pos-med-detail-link');
      if (detailLink) detailLink.href = 'med-view.php?id=' + encodeURIComponent(opt.dataset.id || '');

      const availNum = parseInt(opt.dataset.qty || '0', 10) || 0;
      const isExpOnly = opt.dataset.expired === '1';
      if (qtyInput) {
        qtyInput.max = availNum > 0 ? String(availNum) : '';
        if (!qtyInput.value || parseInt(qtyInput.value, 10) < 1) qtyInput.value = '1';
      }
      updateLineTotal();

      // Auto-suggest substitutes when selected medicine is out of stock or expired
      if (availNum <= 0 || isExpOnly) {
        loadPosSubstitutes(opt.dataset.id, availNum <= 0 ? 'Out of stock — suggested in-stock substitutes:' : 'Expired batches — suggested in-stock substitutes:');
      } else {
        const subPanel = document.getElementById('pos-substitutes-panel');
        if (subPanel) subPanel.hidden = true;
      }
    };

    const loadPosSubstitutes = async (medId, headingOverride) => {
      const panel = document.getElementById('pos-substitutes-panel');
      const heading = document.getElementById('pos-subs-heading');
      const list = document.getElementById('pos-subs-list');
      const form = document.getElementById('pos-med-form');
      if (!panel || !list || !medId) return;

      panel.hidden = false;
      if (heading) heading.textContent = headingOverride || 'In-Stock Substitutes (Cheapest First)';
      list.textContent = 'Checking alternatives...';

      try {
        const res = await fetch('substitutes-api.php?med_id=' + encodeURIComponent(medId), {
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json' },
        });
        const data = await res.json();
        list.textContent = '';
        if (!res.ok || !data || !data.ok) {
          list.textContent = 'Unable to load substitutes.';
          return;
        }
        const subs = data.substitutes || [];
        if (subs.length === 0) {
          const p = document.createElement('p');
          p.className = 'field-hint';
          p.textContent = 'No in-stock substitutes with the exact same salt & strength.';
          list.appendChild(p);
          return;
        }

        const wrap = document.createElement('div');
        wrap.className = 'alerts-widget-list';
        const activeSid = parseInt(form?.querySelector('input[name="sid"]')?.value || '0', 10) || 0;

        subs.forEach((s) => {
          const item = document.createElement('div');
          item.className = 'alerts-widget-item';

          const info = document.createElement('div');
          info.style.flex = '1';
          const title = document.createElement('strong');
          title.textContent = s.med_name;
          info.appendChild(title);

          const meta = document.createElement('div');
          meta.className = 'field-hint';
          const bits = [`${sym}${Number(s.med_price).toFixed(2)}`, `${s.med_qty} avail`];
          if (s.savings_amount > 0) bits.push(`Save ${sym}${Number(s.savings_amount).toFixed(2)} (${s.savings_pct}%)`);
          if (data.is_admin && s.margin_pct !== null && s.margin_pct !== undefined) bits.push(`Margin ${s.margin_pct}%`);
          meta.textContent = bits.join(' • ');
          info.appendChild(meta);
          item.appendChild(info);

          const addBtn = document.createElement('button');
          addBtn.type = 'button';
          addBtn.className = 'btn btn-sm btn-primary';
          addBtn.textContent = activeSid > 0 ? 'Add to Cart' : 'Select';
          addBtn.addEventListener('click', () => {
            sel.value = String(s.med_id);
            fill();
            if (activeSid > 0 && form) {
              const hiddenAdd = document.createElement('input');
              hiddenAdd.type = 'hidden';
              hiddenAdd.name = 'add';
              hiddenAdd.value = '1';
              form.appendChild(hiddenAdd);
              form.submit();
            }
          });
          item.appendChild(addBtn);
          wrap.appendChild(item);
        });
        list.appendChild(wrap);
      } catch (e) {
        list.textContent = 'Could not load substitutes.';
      }
    };

    const subsBtn = document.getElementById('pos-substitutes-btn');
    if (subsBtn) {
      subsBtn.addEventListener('click', () => {
        const opt = sel.options[sel.selectedIndex];
        if (opt && opt.value) loadPosSubstitutes(opt.value);
      });
    }
    const subsClose = document.getElementById('pos-subs-close');
    if (subsClose) {
      subsClose.addEventListener('click', () => {
        const panel = document.getElementById('pos-substitutes-panel');
        if (panel) panel.hidden = true;
      });
    }

    const matchBarcode = (rawCode) => {
      const code = String(rawCode || '').trim().toLowerCase();
      if (!code) return false;
      const hit = allOptions.find((o) => !o.opt.disabled && (o.barcode === code || o.id === code));
      if (hit) {
        allOptions.forEach((o) => { o.opt.hidden = false; });
        sel.value = hit.opt.value;
        fill();
        if (qtyInput) qtyInput.focus();
        return true;
      }
      return false;
    };

    if (filterInput) {
      filterInput.addEventListener('input', () => {
        const term = filterInput.value.trim().toLowerCase();
        if (!matchBarcode(term)) {
          allOptions.forEach(({ opt, searchText }) => {
            opt.hidden = term !== '' && !searchText.includes(term);
          });
        }
      });
      filterInput.addEventListener('barcode:detected', (e) => {
        matchBarcode(e.detail?.code || filterInput.value);
      });
    }

    sel.addEventListener('change', fill);
    if (qtyInput) qtyInput.addEventListener('input', updateLineTotal);
    fill();
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
