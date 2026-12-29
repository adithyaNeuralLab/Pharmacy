<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/stock_helpers.php';
require_once __DIR__ . '/includes/supplier_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$currencySymbol = (string)($settings['currency_symbol'] ?? '₹');
$adminLabel = (string)$_SESSION['user'];

$poIdParam = (int)($_GET['po_id'] ?? $_POST['po_id'] ?? 0);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_grn'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $supId = (int)($_POST['sup_id'] ?? 0);
        $poId = (int)($_POST['po_id'] ?? 0);
        $billNo = mb_substr(trim((string)($_POST['supplier_bill_no'] ?? '')), 0, 60);
        $billDate = trim((string)($_POST['bill_date'] ?? date('Y-m-d')));
        $dueDate = trim((string)($_POST['due_date'] ?? date('Y-m-d', strtotime('+30 days'))));
        $billDiscount = max(0.0, round((float)($_POST['bill_discount'] ?? 0), 2));
        $freightAmt = max(0.0, round((float)($_POST['freight_amt'] ?? 0), 2));
        $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 255);

        $medIds = is_array($_POST['med_id'] ?? null) ? $_POST['med_id'] : [];
        $poItemIds = is_array($_POST['po_item_id'] ?? null) ? $_POST['po_item_id'] : [];
        $batchNos = is_array($_POST['batch_no'] ?? null) ? $_POST['batch_no'] : [];
        $mfgDates = is_array($_POST['mfg_date'] ?? null) ? $_POST['mfg_date'] : [];
        $expDates = is_array($_POST['exp_date'] ?? null) ? $_POST['exp_date'] : [];
        $accQtys = is_array($_POST['accepted_qty'] ?? null) ? $_POST['accepted_qty'] : [];
        $rejQtys = is_array($_POST['rejected_qty'] ?? null) ? $_POST['rejected_qty'] : [];
        $freeQtys = is_array($_POST['free_qty'] ?? null) ? $_POST['free_qty'] : [];
        $rates = is_array($_POST['purchase_rate'] ?? null) ? $_POST['purchase_rate'] : [];
        $mrps = is_array($_POST['mrp'] ?? null) ? $_POST['mrp'] : [];
        $gsts = is_array($_POST['gst_percent'] ?? null) ? $_POST['gst_percent'] : [];

        if ($supId <= 0 || $billNo === '' || !valid_iso_date($billDate) || !valid_iso_date($dueDate)) {
            $error = 'Supplier, Supplier Bill No., Bill Date, and Due Date are required.';
        } else {
            $parsedLines = [];
            $count = count($medIds);
            for ($i = 0; $i < $count; $i++) {
                $mid = (int)($medIds[$i] ?? 0);
                $acc = max(0, (int)($accQtys[$i] ?? 0));
                $rej = max(0, (int)($rejQtys[$i] ?? 0));
                $free = max(0, (int)($freeQtys[$i] ?? 0));
                if ($mid <= 0 || ($acc === 0 && $free === 0 && $rej === 0)) {
                    continue;
                }
                $bno = mb_substr(trim((string)($batchNos[$i] ?? '')), 0, 60);
                if ($bno === '') {
                    $bno = 'GRN-' . date('ymd') . '-' . $mid . '-' . ($i + 1);
                }
                $mfg = trim((string)($mfgDates[$i] ?? '')) ?: $billDate;
                $exp = trim((string)($expDates[$i] ?? '')) ?: date('Y-m-d', strtotime('+365 days'));
                if (!valid_iso_date($mfg) || !valid_iso_date($exp) || $exp <= $mfg) {
                    $error = 'Every GRN line requires valid manufacturing and expiry dates (expiry > mfg).';
                    break;
                }
                $rate = max(0.0, round((float)($rates[$i] ?? 0), 2));
                $mrpVal = max(0.0, round((float)($mrps[$i] ?? 0), 2));
                $gstVal = normalize_gst_rate($gsts[$i] ?? 12);
                $poiId = (int)($poItemIds[$i] ?? 0);

                $metrics = calculate_grn_line_metrics($acc, $free, $rate, $mrpVal, $gstVal, 0.0);
                $parsedLines[] = [
                    'med_id' => $mid,
                    'po_item_id' => $poiId > 0 ? $poiId : null,
                    'batch_no' => $bno,
                    'mfg_date' => $mfg,
                    'exp_date' => $exp,
                    'accepted_qty' => $acc,
                    'rejected_qty' => $rej,
                    'free_qty' => $free,
                    'mrp' => $mrpVal,
                    'purchase_rate' => $rate,
                    'gst_percent' => $gstVal,
                    'metrics' => $metrics,
                ];
            }

            if ($error === '' && empty($parsedLines)) {
                $error = 'Add at least one medicine line with accepted, free, or rejected quantity.';
            }

            if ($error === '') {
                $conn->begin_transaction();
                try {
                    $grnNo = 'GRN-' . date('Ymd-His') . '-' . random_int(100, 999);
                    $poParam = $poId > 0 ? $poId : null;
                    $notesParam = $notes !== '' ? $notes : null;

                    $stmtG = $conn->prepare(
                        'INSERT INTO grns (grn_no, po_id, sup_id, grn_date, notes, created_by)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $stmtG->bind_param('siisss', $grnNo, $poParam, $supId, $billDate, $notesParam, $adminLabel);
                    $stmtG->execute();
                    $grnId = (int)$conn->insert_id;
                    $stmtG->close();

                    $nextPid = next_id($conn, 'purchase', 'p_id', 301);
                    $invSubtotal = 0.0;
                    $invGst = 0.0;

                    $stmtGi = $conn->prepare(
                        'INSERT INTO grn_items
                         (grn_id, po_item_id, med_id, batch_no, mfg_date, exp_date, accepted_qty, rejected_qty, free_qty, mrp, purchase_rate, gst_percent, discount_amt, line_total, effective_unit_cost, margin_pct)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?)'
                    );
                    $stmtPur = $conn->prepare(
                        'INSERT INTO purchase (p_id, sup_id, med_id, p_qty, p_cost, pur_date, mfg_date, exp_date)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmtBatch = $conn->prepare(
                        'INSERT INTO med_batches (med_id, sup_id, batch_no, mfg_date, exp_date, batch_qty, unit_cost)
                         VALUES (?, ?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE batch_qty = batch_qty + VALUES(batch_qty), exp_date = VALUES(exp_date), unit_cost = VALUES(unit_cost)'
                    );
                    $stmtFindB = $conn->prepare('SELECT batch_id FROM med_batches WHERE med_id = ? AND batch_no = ? LIMIT 1');
                    $stmtUpdPoi = $conn->prepare('UPDATE purchase_order_items SET received_qty = received_qty + ?, batch_no = ?, mfg_date = ?, exp_date = ? WHERE po_item_id = ?');

                    foreach ($parsedLines as $ln) {
                        $m = $ln['metrics'];
                        $invSubtotal = round($invSubtotal + $m['taxable'], 2);
                        $invGst = round($invGst + $m['gst_amt'], 2);

                        $stmtGi->bind_param(
                            'iiisssiiidddddd',
                            $grnId,
                            $ln['po_item_id'],
                            $ln['med_id'],
                            $ln['batch_no'],
                            $ln['mfg_date'],
                            $ln['exp_date'],
                            $ln['accepted_qty'],
                            $ln['rejected_qty'],
                            $ln['free_qty'],
                            $ln['mrp'],
                            $ln['purchase_rate'],
                            $ln['gst_percent'],
                            $m['line_total'],
                            $m['effective_unit_cost'],
                            $m['margin_pct']
                        );
                        $stmtGi->execute();

                        $shelfQty = (int)$m['total_shelf_qty'];
                        if ($shelfQty > 0) {
                            // Insert purchase record (trg_purchase_after_insert automatically increments meds.med_qty)
                            $pid = $nextPid++;
                            $stmtPur->bind_param('iiiidsss', $pid, $supId, $ln['med_id'], $shelfQty, $m['taxable'], $billDate, $ln['mfg_date'], $ln['exp_date']);
                            $stmtPur->execute();

                            // Upsert med_batches & sync batch_location_stock
                            $stmtBatch->bind_param('iisssid', $ln['med_id'], $supId, $ln['batch_no'], $ln['mfg_date'], $ln['exp_date'], $shelfQty, $m['effective_unit_cost']);
                            $stmtBatch->execute();

                            $stmtFindB->bind_param('is', $ln['med_id'], $ln['batch_no']);
                            $stmtFindB->execute();
                            $bRow = $stmtFindB->get_result()->fetch_assoc();
                            if ($bRow) {
                                sync_batch_location_delta($conn, (int)$bRow['batch_id'], $ln['med_id'], $shelfQty, null);
                            }

                            if ($ln['mrp'] > 0) {
                                $updMrp = $conn->prepare('UPDATE meds SET mrp = GREATEST(mrp, ?) WHERE med_id = ?');
                                if ($updMrp) {
                                    $updMrp->bind_param('di', $ln['mrp'], $ln['med_id']);
                                    $updMrp->execute();
                                    $updMrp->close();
                                }
                            }
                        }

                        if ($ln['po_item_id'] !== null && $ln['accepted_qty'] > 0) {
                            $stmtUpdPoi->bind_param('isssi', $ln['accepted_qty'], $ln['batch_no'], $ln['mfg_date'], $ln['exp_date'], $ln['po_item_id']);
                            $stmtUpdPoi->execute();
                        }
                    }

                    $stmtGi->close();
                    $stmtPur->close();
                    $stmtBatch->close();
                    $stmtFindB->close();
                    $stmtUpdPoi->close();

                    if ($poParam !== null) {
                        sync_po_receiving_status($conn, $poParam);
                    }

                    $invTotal = max(0.0, round($invSubtotal + $invGst - $billDiscount + $freightAmt, 2));
                    $stmtInv = $conn->prepare(
                        "INSERT INTO purchase_invoices
                         (sup_id, po_id, grn_id, supplier_bill_no, bill_date, due_date, subtotal_amt, gst_amt, discount_amt, freight_amt, total_amt, paid_amt, status, notes, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, 'Unpaid', ?, ?)"
                    );
                    $stmtInv->bind_param(
                        'iiisssdddddss',
                        $supId,
                        $poParam,
                        $grnId,
                        $billNo,
                        $billDate,
                        $dueDate,
                        $invSubtotal,
                        $invGst,
                        $billDiscount,
                        $freightAmt,
                        $invTotal,
                        $notesParam,
                        $adminLabel
                    );
                    $stmtInv->execute();
                    $invoiceId = (int)$conn->insert_id;
                    $stmtInv->close();

                    $conn->commit();
                    audit_log('grn_created', 'grn', (string)$grnId, null, [
                        'grn_no' => $grnNo,
                        'invoice_id' => $invoiceId,
                        'supplier_bill_no' => $billNo,
                        'sup_id' => $supId,
                        'po_id' => $poParam,
                        'lines' => count($parsedLines),
                        'total_amt' => $invTotal,
                    ], $conn);
                    $conn->close();
                    redirect_with_flash('grn.php', 'success', 'GRN ' . $grnNo . ' & Purchase Invoice ' . $billNo . ' (' . format_currency($invTotal) . ') recorded! Batches & stock updated.');
                } catch (Throwable $e) {
                    $conn->rollback();
                    $error = (strpos($e->getMessage(), 'Duplicate') !== false)
                        ? 'Supplier Bill No. "' . $billNo . '" already exists for this supplier.'
                        : ($e->getMessage() ?: 'Could not save GRN & Purchase Invoice.');
                }
            }
        }
    }
}

// Load prefill PO if ?po_id= was passed
$prefillPo = null;
$prefillLines = [];
if ($poIdParam > 0) {
    $stmtP = $conn->prepare("SELECT po_id, sup_id, status FROM purchase_orders WHERE po_id = ? AND status IN ('Draft', 'Ordered', 'Partially Received') LIMIT 1");
    if ($stmtP) {
        $stmtP->bind_param('i', $poIdParam);
        $stmtP->execute();
        $prefillPo = $stmtP->get_result()->fetch_assoc();
        $stmtP->close();
    }
    if ($prefillPo) {
        $stmtPi = $conn->prepare(
            'SELECT poi.po_item_id, poi.med_id, poi.ordered_qty, poi.received_qty, poi.unit_cost,
                    m.med_name, m.mrp, m.med_price, m.gst_percent
             FROM purchase_order_items poi
             LEFT JOIN meds m ON m.med_id = poi.med_id
             WHERE poi.po_id = ?
             ORDER BY poi.po_item_id ASC'
        );
        if ($stmtPi) {
            $stmtPi->bind_param('i', $poIdParam);
            $stmtPi->execute();
            $rPi = $stmtPi->get_result();
            while ($row = $rPi->fetch_assoc()) {
                $rem = max(0, (int)$row['ordered_qty'] - (int)$row['received_qty']);
                if ($rem > 0) {
                    $row['remaining_qty'] = $rem;
                    $prefillLines[] = $row;
                }
            }
            $stmtPi->close();
        }
    }
}

$suppliers = [];
if ($sRes = $conn->query('SELECT sup_id, sup_name FROM suppliers ORDER BY sup_name ASC')) {
    while ($s = $sRes->fetch_assoc()) {
        $suppliers[] = $s;
    }
}
$meds = [];
if ($mRes = $conn->query('SELECT med_id, med_name, mrp, med_price, gst_percent FROM meds ORDER BY med_name ASC')) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
    }
}
$openPos = [];
if ($pRes = $conn->query("SELECT po.po_id, po.sup_id, s.sup_name, po.status FROM purchase_orders po LEFT JOIN suppliers s ON s.sup_id = po.sup_id WHERE po.status IN ('Draft', 'Ordered', 'Partially Received') ORDER BY po.po_id DESC")) {
    while ($p = $pRes->fetch_assoc()) {
        $openPos[] = $p;
    }
}

// Recent Purchase Invoices & GRNs
$invoices = [];
$sqlInv = 'SELECT pi.*, s.sup_name, g.grn_no
           FROM purchase_invoices pi
           LEFT JOIN suppliers s ON s.sup_id = pi.sup_id
           LEFT JOIN grns g ON g.grn_id = pi.grn_id
           ORDER BY pi.invoice_id DESC
           LIMIT 100';
if ($iRes = $conn->query($sqlInv)) {
    while ($ir = $iRes->fetch_assoc()) {
        $invoices[] = $ir;
    }
}

$headerActions = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;">'
    . '<a href="supplier-payments.php" class="btn btn-primary btn-sm">' . icon('receipt', 15) . '<span>Supplier Payments</span></a>'
    . '<a href="supplier-ledger.php" class="btn btn-secondary btn-sm">' . icon('history', 15) . '<span>Supplier Ledger</span></a>'
    . '</div>';

render_page_start(
    'GRN & Purchase Invoices',
    'admin',
    $adminLabel,
    'Record Goods Received Notes (accepted, rejected, scheme free qty, batch/expiry & margin preview) and supplier bills',
    $headerActions
);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Receive Goods (GRN) &amp; Record Purchase Invoice</h2>
        <p class="card-subtitle">Accepted + Free scheme quantities are added to <code>med_batches</code> and <code>meds</code>; rejected units are tracked for supplier quality ratings.</p>
      </div>
      <?php if (!empty($openPos)): ?>
        <form method="get" action="grn.php" style="display:flex;gap:0.4rem;align-items:center;">
          <select name="po_id" aria-label="Load items from Purchase Order" style="min-block-size:36px;padding:0.25rem 0.6rem;">
            <option value="0">Load from Open PO...</option>
            <?php foreach ($openPos as $op): ?>
              <option value="<?= (int)$op['po_id'] ?>"<?= (int)$op['po_id'] === $poIdParam ? ' selected' : '' ?>>
                PO #<?= (int)$op['po_id'] ?> — <?= e($op['sup_name']) ?> (<?= e($op['status']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="btn btn-secondary btn-sm">Load PO</button>
        </form>
      <?php endif; ?>
    </div>

    <form method="post" action="grn.php" id="grn-form" data-validate>
      <?= csrf_field() ?>
      <input type="hidden" name="po_id" value="<?= (int)($prefillPo['po_id'] ?? 0) ?>">

      <div class="form-grid" style="margin-block-end: 1.15rem;">
        <div class="form-field">
          <label for="grn-sup">Supplier <span class="req" aria-hidden="true">*</span></label>
          <select id="grn-sup" name="sup_id" required>
            <option value="">Select supplier...</option>
            <?php foreach ($suppliers as $s): ?>
              <option value="<?= (int)$s['sup_id'] ?>"<?= ($prefillPo && (int)$prefillPo['sup_id'] === (int)$s['sup_id']) ? ' selected' : '' ?>>
                <?= e($s['sup_name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-field">
          <label for="grn-bill-no">Supplier Bill / Invoice No. <span class="req" aria-hidden="true">*</span></label>
          <input type="text" id="grn-bill-no" name="supplier_bill_no" maxlength="60" required placeholder="e.g., INV-2026-4410">
        </div>

        <div class="form-field">
          <label for="grn-bill-date">Bill / GRN Date <span class="req" aria-hidden="true">*</span></label>
          <input type="date" id="grn-bill-date" name="bill_date" value="<?= e(date('Y-m-d')) ?>" required>
        </div>

        <div class="form-field">
          <label for="grn-due-date">Payment Due Date <span class="req" aria-hidden="true">*</span></label>
          <input type="date" id="grn-due-date" name="due_date" value="<?= e(date('Y-m-d', strtotime('+30 days'))) ?>" required>
        </div>

        <div class="form-field">
          <label for="grn-disc">Bill Discount (<?= e($currencySymbol) ?>)</label>
          <input type="number" id="grn-disc" name="bill_discount" step="0.01" min="0" value="0.00">
        </div>

        <div class="form-field">
          <label for="grn-freight">Freight / Shipping (<?= e($currencySymbol) ?>)</label>
          <input type="number" id="grn-freight" name="freight_amt" step="0.01" min="0" value="0.00">
        </div>

        <div class="form-field span-full">
          <label for="grn-notes">GRN / Invoice Remarks</label>
          <input type="text" id="grn-notes" name="notes" maxlength="255" placeholder="Challan number, temperature check notes, scheme reference...">
        </div>
      </div>

      <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-block-end:0.6rem;">
        <strong style="font-size:0.95rem;">GRN Line Items (with Scheme Free Qty &amp; Live Margin Preview)</strong>
        <button type="button" class="btn btn-secondary btn-sm" id="grn-add-row-btn"><?= icon('plus', 14) ?><span>Add Line</span></button>
      </div>

      <div class="table-wrapper" tabindex="0">
        <table class="data-table" id="grn-lines-table" style="min-inline-size: 980px;">
          <thead>
            <tr>
              <th scope="col">Medicine</th>
              <th scope="col">Batch No.</th>
              <th scope="col">MFG / EXP</th>
              <th scope="col">Accepted</th>
              <th scope="col">Rejected</th>
              <th scope="col">Free (Scheme)</th>
              <th scope="col">Rate / MRP</th>
              <th scope="col">GST %</th>
              <th scope="col">Margin Preview</th>
            </tr>
          </thead>
          <tbody id="grn-lines-body">
            <?php
            $initialRows = !empty($prefillLines) ? $prefillLines : [[
                'po_item_id' => 0, 'med_id' => 0, 'remaining_qty' => 10,
                'unit_cost' => 0.00, 'mrp' => 0.00, 'med_price' => 0.00, 'gst_percent' => 12,
            ]];
            foreach ($initialRows as $idx => $ir):
              $mrpDef = (float)($ir['mrp'] ?? 0) > 0 ? (float)$ir['mrp'] : (float)($ir['med_price'] ?? 0);
            ?>
              <tr class="grn-line-row">
                <td>
                  <input type="hidden" name="po_item_id[]" value="<?= (int)($ir['po_item_id'] ?? 0) ?>">
                  <select name="med_id[]" class="grn-med-sel" required>
                    <option value="">Select medicine...</option>
                    <?php foreach ($meds as $m):
                      $mMrp = (float)$m['mrp'] > 0 ? (float)$m['mrp'] : (float)$m['med_price'];
                    ?>
                      <option value="<?= (int)$m['med_id'] ?>"
                              data-mrp="<?= e($mMrp) ?>"
                              data-gst="<?= e((int)round((float)$m['gst_percent'])) ?>"
                              <?= (int)($ir['med_id'] ?? 0) === (int)$m['med_id'] ? ' selected' : '' ?>>
                        <?= e($m['med_name']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </td>
                <td><input type="text" name="batch_no[]" placeholder="Batch #" value="" style="min-inline-size:105px;"></td>
                <td>
                  <div style="display:grid;gap:0.25rem;">
                    <input type="date" name="mfg_date[]" value="<?= e(date('Y-m-d')) ?>" aria-label="MFG date" style="min-block-size:34px;">
                    <input type="date" name="exp_date[]" value="<?= e(date('Y-m-d', strtotime('+365 days'))) ?>" aria-label="Expiry date" style="min-block-size:34px;">
                  </div>
                </td>
                <td><input type="number" name="accepted_qty[]" class="grn-acc" min="0" value="<?= (int)($ir['remaining_qty'] ?? 10) ?>" style="max-inline-size:80px;"></td>
                <td><input type="number" name="rejected_qty[]" class="grn-rej" min="0" value="0" style="max-inline-size:74px;"></td>
                <td><input type="number" name="free_qty[]" class="grn-free" min="0" value="0" style="max-inline-size:74px;"></td>
                <td>
                  <div style="display:grid;gap:0.25rem;">
                    <input type="number" name="purchase_rate[]" class="grn-rate" step="0.01" min="0" value="<?= e(number_format((float)($ir['unit_cost'] ?? 0), 2, '.', '')) ?>" placeholder="Rate" aria-label="Purchase rate" style="min-block-size:34px;max-inline-size:96px;">
                    <input type="number" name="mrp[]" class="grn-mrp" step="0.01" min="0" value="<?= e(number_format($mrpDef, 2, '.', '')) ?>" placeholder="MRP" aria-label="MRP" style="min-block-size:34px;max-inline-size:96px;">
                  </div>
                </td>
                <td>
                  <select name="gst_percent[]" class="grn-gst" style="min-inline-size:76px;">
                    <?php foreach (allowed_gst_rates() as $gr): $gi = (int)$gr; ?>
                      <option value="<?= $gi ?>"<?= (int)round((float)($ir['gst_percent'] ?? 12)) === $gi ? ' selected' : '' ?>><?= $gi ?>%</option>
                    <?php endforeach; ?>
                  </select>
                </td>
                <td class="num">
                  <div class="grn-margin-badge"><span class="badge badge-neutral">—</span></div>
                  <div class="field-hint grn-eff-cost"></div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="invoice-total-bar" style="margin-block-start: 1rem;">
        <div>
          <strong>Estimated Purchase Invoice Total</strong>
          <div class="field-hint" id="grn-summary-breakdown">Subtotal + GST − Discount + Freight</div>
        </div>
        <div class="invoice-total-amount" id="grn-grand-total"><?= e($currencySymbol) ?>0.00</div>
      </div>

      <div class="form-actions">
        <button type="submit" name="save_grn" value="1" class="btn btn-primary">
          <?= icon('check', 16) ?><span>Post GRN &amp; Purchase Invoice</span>
        </button>
      </div>
    </form>
  </section>

  <!-- Purchase Invoices Register -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Purchase Invoices &amp; GRNs (<?= count($invoices) ?>)</h2>
        <p class="card-subtitle">All supplier bills linked to GRNs and Purchase Orders with live payment status.</p>
      </div>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="pinv-table" data-export-name="purchase-invoices.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>

    <div class="table-wrapper" tabindex="0">
      <table class="data-table" id="pinv-table" data-sortable>
        <thead>
          <tr>
            <th scope="col" data-type="text">Bill No. / GRN</th>
            <th scope="col" data-type="text">Supplier</th>
            <th scope="col" data-type="text">Bill / Due Date</th>
            <th scope="col" data-type="number">GST / Freight</th>
            <th scope="col" data-type="number">Total</th>
            <th scope="col" data-type="number">Paid / Balance</th>
            <th scope="col" data-type="text">Status</th>
            <th scope="col">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($invoices)): ?>
            <tr><td colspan="8" class="empty-state">No purchase invoices recorded yet.</td></tr>
          <?php else:
            $todayIso = date('Y-m-d');
            foreach ($invoices as $inv):
              $bal = max(0.0, round((float)$inv['total_amt'] - (float)$inv['paid_amt'], 2));
              $isOverdue = ($bal > 0.005 && $inv['due_date'] < $todayIso);
              $stCls = $inv['status'] === 'Paid' ? 'badge-success' : ($isOverdue ? 'badge-danger' : ($inv['status'] === 'Partial' ? 'badge-warning' : 'badge-info'));
          ?>
            <tr>
              <td>
                <strong><?= e($inv['supplier_bill_no']) ?></strong>
                <div class="field-hint">
                  <?= !empty($inv['grn_no']) ? e($inv['grn_no']) : ('Inv #' . (int)$inv['invoice_id']) ?>
                  <?= !empty($inv['po_id']) ? (' • PO #' . (int)$inv['po_id']) : '' ?>
                </div>
              </td>
              <td><a href="supplier-ledger.php?sup_id=<?= (int)$inv['sup_id'] ?>"><strong><?= e($inv['sup_name']) ?></strong></a></td>
              <td class="num">
                <div><?= e($inv['bill_date']) ?></div>
                <div class="field-hint">Due: <?= e($inv['due_date']) ?></div>
              </td>
              <td class="num">
                <div>GST: <?= e(format_currency($inv['gst_amt'])) ?></div>
                <div class="field-hint">Freight: <?= e(format_currency($inv['freight_amt'])) ?></div>
              </td>
              <td class="num"><strong><?= e(format_currency($inv['total_amt'])) ?></strong></td>
              <td class="num">
                <div>Paid: <?= e(format_currency($inv['paid_amt'])) ?></div>
                <div class="field-hint">Bal: <strong><?= e(format_currency($bal)) ?></strong></div>
              </td>
              <td><span class="badge <?= e($stCls) ?>"><?= e($isOverdue ? ($inv['status'] . ' • Overdue') : $inv['status']) ?></span></td>
              <td>
                <?php if ($bal > 0.005): ?>
                  <a href="supplier-payments.php?sup_id=<?= (int)$inv['sup_id'] ?>" class="btn btn-sm btn-primary">Pay</a>
                <?php else: ?>
                  <a href="supplier-ledger.php?sup_id=<?= (int)$inv['sup_id'] ?>" class="btn btn-sm btn-ghost">Ledger</a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<script>
  (function () {
    const body = document.getElementById('grn-lines-body');
    const addBtn = document.getElementById('grn-add-row-btn');
    const discIn = document.getElementById('grn-disc');
    const freightIn = document.getElementById('grn-freight');
    const totalEl = document.getElementById('grn-grand-total');
    const breakEl = document.getElementById('grn-summary-breakdown');
    const sym = <?= json_encode($currencySymbol, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (!body) return;

    const recalc = () => {
      let sub = 0;
      let gstTot = 0;
      body.querySelectorAll('.grn-line-row').forEach((tr) => {
        const acc = Math.max(0, parseInt(tr.querySelector('.grn-acc')?.value || '0', 10) || 0);
        const free = Math.max(0, parseInt(tr.querySelector('.grn-free')?.value || '0', 10) || 0);
        const rate = Math.max(0, parseFloat(tr.querySelector('.grn-rate')?.value || '0') || 0);
        const mrp = Math.max(0, parseFloat(tr.querySelector('.grn-mrp')?.value || '0') || 0);
        const gst = Math.max(0, parseFloat(tr.querySelector('.grn-gst')?.value || '0') || 0);

        const lineBase = acc * rate;
        const lineGst = lineBase * (gst / 100);
        sub += lineBase;
        gstTot += lineGst;

        const shelf = acc + free;
        const effCost = shelf > 0 ? (lineBase / shelf) : rate;
        const mrpEx = gst > 0 ? (mrp / (1 + gst / 100)) : mrp;
        const margin = mrpEx > 0 ? ((mrpEx - effCost) / mrpEx) * 100 : 0;

        const badgeWrap = tr.querySelector('.grn-margin-badge');
        const effWrap = tr.querySelector('.grn-eff-cost');
        if (badgeWrap) {
          const cls = margin >= 20 ? 'badge-success' : (margin >= 10 ? 'badge-warning' : 'badge-danger');
          badgeWrap.textContent = '';
          const sp = document.createElement('span');
          sp.className = 'badge ' + cls;
          sp.textContent = mrpEx > 0 ? (margin.toFixed(1) + '%') : '—';
          badgeWrap.appendChild(sp);
        }
        if (effWrap) {
          effWrap.textContent = shelf > 0 ? (`Eff: ${sym}${effCost.toFixed(2)}/u`) : '';
        }
      });

      const disc = Math.max(0, parseFloat(discIn?.value || '0') || 0);
      const frt = Math.max(0, parseFloat(freightIn?.value || '0') || 0);
      const grand = Math.max(0, sub + gstTot - disc + frt);
      if (totalEl) totalEl.textContent = sym + grand.toFixed(2);
      if (breakEl) {
        breakEl.textContent = `Subtotal ${sym}${sub.toFixed(2)} + GST ${sym}${gstTot.toFixed(2)} − Disc ${sym}${disc.toFixed(2)} + Freight ${sym}${frt.toFixed(2)}`;
      }
    };

    const bindRow = (tr) => {
      const sel = tr.querySelector('.grn-med-sel');
      if (sel) {
        sel.addEventListener('change', () => {
          const opt = sel.options[sel.selectedIndex];
          if (opt && opt.value) {
            const mrpIn = tr.querySelector('.grn-mrp');
            const gstSel = tr.querySelector('.grn-gst');
            if (mrpIn && (!mrpIn.value || parseFloat(mrpIn.value) === 0)) mrpIn.value = Number(opt.dataset.mrp || 0).toFixed(2);
            if (gstSel && opt.dataset.gst) gstSel.value = opt.dataset.gst;
          }
          recalc();
        });
      }
      tr.querySelectorAll('input, select').forEach((el) => el.addEventListener('input', recalc));
    };

    body.querySelectorAll('.grn-line-row').forEach(bindRow);
    if (discIn) discIn.addEventListener('input', recalc);
    if (freightIn) freightIn.addEventListener('input', recalc);

    if (addBtn) {
      addBtn.addEventListener('click', () => {
        const first = body.querySelector('.grn-line-row');
        if (!first) return;
        const clone = first.cloneNode(true);
        clone.querySelectorAll('input[type="text"]').forEach((i) => { i.value = ''; });
        const poiIn = clone.querySelector('input[name="po_item_id[]"]');
        if (poiIn) poiIn.value = '0';
        const sel = clone.querySelector('.grn-med-sel');
        if (sel) sel.value = '';
        const acc = clone.querySelector('.grn-acc');
        if (acc) acc.value = '10';
        const rej = clone.querySelector('.grn-rej');
        if (rej) rej.value = '0';
        const free = clone.querySelector('.grn-free');
        if (free) free.value = '0';
        const rate = clone.querySelector('.grn-rate');
        if (rate) rate.value = '0.00';
        const mrp = clone.querySelector('.grn-mrp');
        if (mrp) mrp.value = '0.00';
        body.appendChild(clone);
        bindRow(clone);
        recalc();
      });
    }
    recalc();
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
