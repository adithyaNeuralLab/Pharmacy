<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/stock_helpers.php';
require_once __DIR__ . '/includes/supplier_helpers.php';
require_once __DIR__ . '/includes/mailer.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);

$poId = (int)($_GET['id'] ?? $_POST['po_id'] ?? 0);
if ($poId <= 0) {
    redirect_with_flash('purchase-orders.php', 'error', 'Invalid Purchase Order ID.');
}

function recalculate_po_total(mysqli $conn, int $poId): void
{
    $stmt = $conn->prepare('SELECT COALESCE(SUM(ordered_qty * unit_cost), 0.00) AS tot FROM purchase_order_items WHERE po_id = ?');
    $stmt->bind_param('i', $poId);
    $stmt->execute();
    $tot = (float)($stmt->get_result()->fetch_assoc()['tot'] ?? 0);
    $stmt->close();

    $upd = $conn->prepare('UPDATE purchase_orders SET total_cost = ? WHERE po_id = ?');
    $upd->bind_param('di', $tot, $poId);
    $upd->execute();
    $upd->close();
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['add_item'])) {
        $stmtCheck = $conn->prepare('SELECT status FROM purchase_orders WHERE po_id = ? LIMIT 1');
        $stmtCheck->bind_param('i', $poId);
        $stmtCheck->execute();
        $poCheck = $stmtCheck->get_result()->fetch_assoc();
        $stmtCheck->close();

        $medId = (int)($_POST['med_id'] ?? 0);
        $qty = (int)($_POST['ordered_qty'] ?? 0);
        $unitCost = (float)($_POST['unit_cost'] ?? 0);
        if (!$poCheck || !in_array($poCheck['status'], ['Draft', 'Ordered', 'Partially Received'], true)) {
            $error = 'Items can only be added to Draft or Ordered Purchase Orders.';
        } elseif ($medId <= 0 || $qty <= 0 || $unitCost < 0) {
            $error = 'Select a medicine with valid quantity and unit cost.';
        } else {
            $stmt = $conn->prepare('INSERT INTO purchase_order_items (po_id, med_id, ordered_qty, unit_cost) VALUES (?, ?, ?, ?)');
            $stmt->bind_param('iiid', $poId, $medId, $qty, $unitCost);
            $stmt->execute();
            $stmt->close();
            recalculate_po_total($conn, $poId);
            $conn->close();
            redirect_with_flash('po-view.php?id=' . $poId, 'success', 'Line item added to PO #' . $poId . '.');
        }
    } elseif (isset($_POST['remove_item_id'])) {
        $stmtCheck = $conn->prepare('SELECT status FROM purchase_orders WHERE po_id = ? LIMIT 1');
        $stmtCheck->bind_param('i', $poId);
        $stmtCheck->execute();
        $poCheck = $stmtCheck->get_result()->fetch_assoc();
        $stmtCheck->close();

        if (!$poCheck || !in_array($poCheck['status'], ['Draft', 'Ordered', 'Partially Received'], true)) {
            $error = 'Items cannot be removed from a Received or Cancelled Purchase Order.';
        } else {
            $itemId = (int)$_POST['remove_item_id'];
            $stmt = $conn->prepare('DELETE FROM purchase_order_items WHERE po_item_id = ? AND po_id = ?');
            $stmt->bind_param('ii', $itemId, $poId);
            $stmt->execute();
            $stmt->close();
            recalculate_po_total($conn, $poId);
            $conn->close();
            redirect_with_flash('po-view.php?id=' . $poId, 'success', 'Line item removed from PO #' . $poId . '.');
        }
    } elseif (isset($_POST['set_status'])) {
        $newStatus = $_POST['set_status'];
        if (in_array($newStatus, ['Ordered', 'Cancelled'], true)) {
            $oldStatus = '';
            $stmtOld = $conn->prepare('SELECT status FROM purchase_orders WHERE po_id = ? LIMIT 1');
            if ($stmtOld) {
                $stmtOld->bind_param('i', $poId);
                $stmtOld->execute();
                if ($rOld = $stmtOld->get_result()->fetch_assoc()) {
                    $oldStatus = (string)$rOld['status'];
                }
                $stmtOld->close();
            }
            $stmt = $conn->prepare("UPDATE purchase_orders SET status = ? WHERE po_id = ? AND status IN ('Draft', 'Ordered')");
            $stmt->bind_param('si', $newStatus, $poId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected > 0) {
                audit_log('po_status_change', 'purchase_order', (string)$poId, ['status' => $oldStatus], ['status' => $newStatus], $conn);
            }
            $conn->close();
            redirect_with_flash('po-view.php?id=' . $poId, 'success', 'PO #' . $poId . ' marked as ' . $newStatus . '.');
        }
    } elseif (isset($_POST['email_po'])) {
        $stmtP = $conn->prepare(
            'SELECT po.*, s.sup_name, s.sup_add, s.sup_phno, s.sup_mail
             FROM purchase_orders po
             LEFT JOIN suppliers s ON s.sup_id = po.sup_id
             WHERE po.po_id = ? LIMIT 1'
        );
        $stmtP->bind_param('i', $poId);
        $stmtP->execute();
        $poData = $stmtP->get_result()->fetch_assoc();
        $stmtP->close();

        $toEmail = trim((string)($_POST['supplier_email'] ?? ($poData['sup_mail'] ?? '')));
        if (!$poData || !mailer_is_valid_email($toEmail)) {
            $error = 'A valid supplier email address is required to email this Purchase Order.';
        } else {
            $poLines = [];
            $stmtL = $conn->prepare('SELECT poi.ordered_qty, poi.unit_cost, m.med_name FROM purchase_order_items poi LEFT JOIN meds m ON m.med_id = poi.med_id WHERE poi.po_id = ? ORDER BY poi.po_item_id ASC');
            $stmtL->bind_param('i', $poId);
            $stmtL->execute();
            $rL = $stmtL->get_result();
            while ($lr = $rL->fetch_assoc()) {
                $poLines[] = $lr;
            }
            $stmtL->close();

            $phName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');
            $subject = '[' . $phName . '] Purchase Order #' . $poId;
            $text = [$phName . ' — Purchase Order #' . $poId, 'Supplier: ' . ($poData['sup_name'] ?? ''), 'Order Date: ' . $poData['order_date'] . ' | Expected: ' . ($poData['expected_date'] ?: 'TBD'), ''];
            $htmlRows = [];
            foreach ($poLines as $pl) {
                $sub = round((int)$pl['ordered_qty'] * (float)$pl['unit_cost'], 2);
                $text[] = sprintf(' - %s | Qty: %d | Rate: %s | Subtotal: %s', $pl['med_name'], (int)$pl['ordered_qty'], format_currency($pl['unit_cost']), format_currency($sub));
                $htmlRows[] = '<tr><td style="padding:6px;border:1px solid #cbd5e1;">' . htmlspecialchars((string)$pl['med_name'], ENT_QUOTES, 'UTF-8') . '</td><td style="padding:6px;border:1px solid #cbd5e1;text-align:right;">' . (int)$pl['ordered_qty'] . '</td><td style="padding:6px;border:1px solid #cbd5e1;text-align:right;">' . htmlspecialchars(format_currency($pl['unit_cost']), ENT_QUOTES, 'UTF-8') . '</td><td style="padding:6px;border:1px solid #cbd5e1;text-align:right;">' . htmlspecialchars(format_currency($sub), ENT_QUOTES, 'UTF-8') . '</td></tr>';
            }
            $text[] = '';
            $text[] = 'Total Order Value: ' . format_currency($poData['total_cost']);
            $html = '<div style="font-family:system-ui,Arial,sans-serif;color:#0f172a;">'
                . '<h2>' . htmlspecialchars($phName, ENT_QUOTES, 'UTF-8') . ' — Purchase Order #' . $poId . '</h2>'
                . '<p><strong>Supplier:</strong> ' . htmlspecialchars((string)($poData['sup_name'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
                . '<strong>Order Date:</strong> ' . htmlspecialchars((string)$poData['order_date'], ENT_QUOTES, 'UTF-8') . ' &bull; <strong>Expected Delivery:</strong> ' . htmlspecialchars((string)($poData['expected_date'] ?: 'TBD'), ENT_QUOTES, 'UTF-8') . '</p>'
                . '<table style="border-collapse:collapse;width:100%;max-width:640px;"><thead><tr><th style="padding:6px;border:1px solid #cbd5e1;text-align:left;">Medicine</th><th style="padding:6px;border:1px solid #cbd5e1;text-align:right;">Qty</th><th style="padding:6px;border:1px solid #cbd5e1;text-align:right;">Unit Cost</th><th style="padding:6px;border:1px solid #cbd5e1;text-align:right;">Subtotal</th></tr></thead><tbody>'
                . implode('', $htmlRows)
                . '</tbody></table><p style="margin-top:12px;"><strong>Total Order Cost: ' . htmlspecialchars(format_currency($poData['total_cost']), ENT_QUOTES, 'UTF-8') . '</strong></p></div>';

            $mailRes = send_pharmacy_email($conn, $toEmail, $subject, implode("\n", $text), $html, $settings);
            audit_log('po_emailed', 'purchase_order', (string)$poId, null, [
                'to' => $toEmail,
                'ok' => $mailRes['ok'],
                'transport' => $mailRes['transport'],
            ], $conn);
            if ($mailRes['ok']) {
                $conn->close();
                redirect_with_flash('po-view.php?id=' . $poId, 'success', 'Purchase Order #' . $poId . ' emailed to ' . $toEmail . '.');
            } else {
                $error = 'Could not email Purchase Order (' . strtoupper($mailRes['transport']) . '): ' . $mailRes['error'];
            }
        }
    } elseif (isset($_POST['receive_po'])) {
        $stmtCheck = $conn->prepare('SELECT sup_id, status FROM purchase_orders WHERE po_id = ? LIMIT 1');
        $stmtCheck->bind_param('i', $poId);
        $stmtCheck->execute();
        $poCheck = $stmtCheck->get_result()->fetch_assoc();
        $stmtCheck->close();

        if (!$poCheck || !in_array($poCheck['status'], ['Draft', 'Ordered', 'Partially Received'], true)) {
            $error = 'Only Draft, Ordered, or Partially Received POs can be received.';
        } else {
            $stmtItems = $conn->prepare('SELECT po_item_id, med_id, ordered_qty, received_qty, unit_cost FROM purchase_order_items WHERE po_id = ?');
            $stmtItems->bind_param('i', $poId);
            $stmtItems->execute();
            $resItems = $stmtItems->get_result();
            $poItems = [];
            while ($it = $resItems->fetch_assoc()) {
                $poItems[] = $it;
            }
            $stmtItems->close();

            if (empty($poItems)) {
                $error = 'Add at least one medicine before receiving this PO.';
            } else {
                $batchInputs = $_POST['batch_no'] ?? [];
                $mfgInputs = $_POST['mfg_date'] ?? [];
                $expInputs = $_POST['exp_date'] ?? [];
                $recvQtyInputs = is_array($_POST['receive_qty'] ?? null) ? $_POST['receive_qty'] : null;

                $conn->begin_transaction();
                try {
                    $nextPid = next_id($conn, 'purchase', 'p_id', 301);
                    $supId = (int)$poCheck['sup_id'];
                    $today = date('Y-m-d');
                    $linesReceived = 0;

                    foreach ($poItems as $idx => $it) {
                        $itemId = (int)$it['po_item_id'];
                        $medId = (int)$it['med_id'];
                        $orderedQty = (int)$it['ordered_qty'];
                        $alreadyRec = (int)($it['received_qty'] ?? 0);
                        $remaining = max(0, $orderedQty - $alreadyRec);
                        if ($remaining <= 0) {
                            continue;
                        }

                        // Support partial receiving; default to full remaining qty if receive_qty omitted
                        $qty = ($recvQtyInputs !== null && isset($recvQtyInputs[$itemId]) && $recvQtyInputs[$itemId] !== '')
                            ? min($remaining, max(0, (int)$recvQtyInputs[$itemId]))
                            : $remaining;
                        if ($qty <= 0) {
                            continue;
                        }

                        $lineCost = round($qty * (float)$it['unit_cost'], 2);
                        $batchNo = trim($batchInputs[$itemId] ?? '') ?: ('PO' . $poId . '-' . $medId . '-' . ($idx + 1));
                        $mfgDate = trim($mfgInputs[$itemId] ?? '') ?: $today;
                        $expDate = trim($expInputs[$itemId] ?? '') ?: date('Y-m-d', strtotime('+365 days'));
                        if (!valid_iso_date($mfgDate) || !valid_iso_date($expDate) || $expDate <= $mfgDate) {
                            throw new RuntimeException('Valid manufacturing and expiry dates (expiry > mfg) are required for all received items.');
                        }

                        $updPoi = $conn->prepare('UPDATE purchase_order_items SET received_qty = received_qty + ?, batch_no = ?, mfg_date = ?, exp_date = ? WHERE po_item_id = ?');
                        $updPoi->bind_param('isssi', $qty, $batchNo, $mfgDate, $expDate, $itemId);
                        $updPoi->execute();
                        $updPoi->close();

                        $pid = $nextPid++;
                        $insPur = $conn->prepare('INSERT INTO purchase (p_id, sup_id, med_id, p_qty, p_cost, pur_date, mfg_date, exp_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                        $insPur->bind_param('iiiidsss', $pid, $supId, $medId, $qty, $lineCost, $today, $mfgDate, $expDate);
                        $insPur->execute();
                        $insPur->close();

                        $unitCost = (float)$it['unit_cost'];
                        $insBatch = $conn->prepare(
                            'INSERT INTO med_batches (med_id, sup_id, batch_no, mfg_date, exp_date, batch_qty, unit_cost)
                             VALUES (?, ?, ?, ?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE batch_qty = batch_qty + VALUES(batch_qty), exp_date = VALUES(exp_date), unit_cost = VALUES(unit_cost)'
                        );
                        $insBatch->bind_param('iisssid', $medId, $supId, $batchNo, $mfgDate, $expDate, $qty, $unitCost);
                        $insBatch->execute();
                        $insBatch->close();

                        $stmtFindB = $conn->prepare('SELECT batch_id FROM med_batches WHERE med_id = ? AND batch_no = ? LIMIT 1');
                        $stmtFindB->bind_param('is', $medId, $batchNo);
                        $stmtFindB->execute();
                        if ($bRow = $stmtFindB->get_result()->fetch_assoc()) {
                            sync_batch_location_delta($conn, (int)$bRow['batch_id'], $medId, $qty, null);
                        }
                        $stmtFindB->close();
                        $linesReceived++;
                    }

                    if ($linesReceived === 0) {
                        throw new RuntimeException('Enter a positive Receive Qty for at least one open line item.');
                    }

                    $newPoStatus = sync_po_receiving_status($conn, $poId);
                    $conn->commit();
                    audit_log('po_status_change', 'purchase_order', (string)$poId, ['status' => $poCheck['status']], [
                        'status' => $newPoStatus,
                        'lines_received' => $linesReceived,
                    ], $conn);
                    $conn->close();
                    $msg = $newPoStatus === 'Received'
                        ? 'Purchase Order #' . $poId . ' fully received and auto-closed! Stock & FEFO batches updated.'
                        : 'Partial receipt recorded for PO #' . $poId . ' (status: Partially Received). Remaining balance stays open.';
                    redirect_with_flash('po-view.php?id=' . $poId, 'success', $msg);
                } catch (Throwable $e) {
                    $conn->rollback();
                    $error = $e->getMessage() ?: 'Could not receive Purchase Order.';
                }
            }
        }
    }
}

$stmtPo = $conn->prepare(
    'SELECT po.*, s.sup_name, s.sup_add, s.sup_phno, s.sup_mail
     FROM purchase_orders po
     LEFT JOIN suppliers s ON s.sup_id = po.sup_id
     WHERE po.po_id = ? LIMIT 1'
);
$stmtPo->bind_param('i', $poId);
$stmtPo->execute();
$po = $stmtPo->get_result()->fetch_assoc();
$stmtPo->close();

if (!$po) {
    $conn->close();
    redirect_with_flash('purchase-orders.php', 'error', 'Purchase Order not found.');
}

$items = [];
$stmtItems = $conn->prepare(
    'SELECT poi.*, m.med_name, m.med_price
     FROM purchase_order_items poi
     LEFT JOIN meds m ON m.med_id = poi.med_id
     WHERE poi.po_id = ? ORDER BY poi.po_item_id ASC'
);
$stmtItems->bind_param('i', $poId);
$stmtItems->execute();
$resItems = $stmtItems->get_result();
while ($r = $resItems->fetch_assoc()) {
    $items[] = $r;
}
$stmtItems->close();

$meds = [];
if ($mRes = $conn->query('SELECT med_id, med_name, med_price FROM meds ORDER BY med_name ASC')) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
    }
}

$isEditable = in_array($po['status'], ['Draft', 'Ordered', 'Partially Received'], true);
$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;" class="no-print">'
    . ($isEditable ? '<a href="grn.php?po_id=' . $poId . '" class="btn btn-primary btn-sm">' . icon('package', 15) . '<span>Receive via GRN + Bill</span></a>' : '')
    . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 16) . '<span>Print / PDF PO</span></button>'
    . '<a href="purchase-orders.php" class="btn btn-ghost btn-sm">' . icon('arrow-left', 16) . '<span>All POs</span></a>'
    . '</div>';
render_page_start('Purchase Order #' . $poId, 'admin', (string)$_SESSION['user'], 'Manage PO line items, email supplier, partial receiving, and printable PDF layout', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error no-print" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="card" style="margin-block-end: 1.25rem;">
  <!-- Printable PDF-like Purchase Order Brand Header -->
  <div class="invoice-brand-header" style="margin-block-end: 1rem; padding-block-end: 0.9rem; border-block-end: 2px solid var(--border-color);">
    <?php if (!empty($settings['logo_path'])): ?>
      <img src="logo-file.php" alt="<?= e($settings['pharmacy_name']) ?> logo" class="invoice-brand-logo">
    <?php endif; ?>
    <div style="flex:1;">
      <strong class="invoice-brand-name"><?= e($settings['pharmacy_name']) ?></strong>
      <?php if (!empty($settings['pharmacy_address'])): ?><div class="field-hint"><?= e($settings['pharmacy_address']) ?></div><?php endif; ?>
      <div class="invoice-brand-meta">
        <?php if (!empty($settings['gstin'])): ?><span>GSTIN: <strong><?= e($settings['gstin']) ?></strong></span><?php endif; ?>
        <?php if (!empty($settings['dl_no_20'])): ?><span>DL 20: <strong><?= e($settings['dl_no_20']) ?></strong></span><?php endif; ?>
        <?php if (!empty($settings['pharmacy_phone'])): ?><span>Ph: <strong><?= e($settings['pharmacy_phone']) ?></strong></span><?php endif; ?>
      </div>
    </div>
    <div style="text-align:end;">
      <strong style="font-size:1.1rem;letter-spacing:0.04em;">PURCHASE ORDER</strong>
      <div class="field-hint">PO #<?= (int)$po['po_id'] ?></div>
      <?php
      $st = $po['status'];
      $badge = $st === 'Received' ? 'badge-success' : ($st === 'Partially Received' ? 'badge-info' : ($st === 'Ordered' ? 'badge-info' : ($st === 'Cancelled' ? 'badge-danger' : 'badge-warning')));
      ?>
      <span class="badge <?= $badge ?>"><?= e($st) ?></span>
    </div>
  </div>

  <div class="card-header">
    <div>
      <h2 class="card-title">Vendor: <?= e($po['sup_name'] ?: ('Supplier #' . $po['sup_id'])) ?></h2>
      <p class="page-subtitle">
        <?= e($po['sup_add'] ?? '') ?>
        <?= !empty($po['sup_phno']) ? ' &bull; ' . e($po['sup_phno']) : '' ?>
        <?= !empty($po['sup_mail']) ? ' &bull; ' . e($po['sup_mail']) : '' ?>
      </p>
    </div>
    <form method="post" action="po-view.php?id=<?= $poId ?>" class="no-print" style="display:flex;gap:0.4rem;align-items:center;">
      <?= csrf_field() ?>
      <input type="hidden" name="supplier_email" value="<?= e($po['sup_mail'] ?? '') ?>">
      <button type="submit" name="email_po" value="1" class="btn btn-secondary btn-sm">
        <?= icon('mail', 15) ?><span>Email to Supplier</span>
      </button>
    </form>
  </div>

  <div class="invoice-meta">
    <div class="invoice-meta-item">
      <small>Order Date</small>
      <strong class="num"><?= e($po['order_date']) ?></strong>
    </div>
    <div class="invoice-meta-item">
      <small>Expected Delivery</small>
      <strong class="num"><?= e($po['expected_date'] ?: 'TBD') ?></strong>
    </div>
    <div class="invoice-meta-item">
      <small>Total Order Cost</small>
      <strong class="num"><?= e(format_currency($po['total_cost'])) ?></strong>
    </div>
  </div>

  <?php if ($isEditable): ?>
    <form method="post" action="po-view.php?id=<?= $poId ?>" class="no-print" style="margin-block-end: 1.25rem;" data-validate>
      <?= csrf_field() ?>
      <div class="form-grid" style="align-items: end;">
        <div class="form-field">
          <label for="poi-med">Add Medicine <span class="req" aria-hidden="true">*</span></label>
          <select id="poi-med" name="med_id" required>
            <option value="">Select medicine...</option>
            <?php foreach ($meds as $m): ?>
              <option value="<?= (int)$m['med_id'] ?>"><?= e($m['med_name']) ?> (Retail: <?= e(format_currency($m['med_price'])) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-field">
          <label for="poi-qty">Order Qty <span class="req" aria-hidden="true">*</span></label>
          <input type="number" id="poi-qty" name="ordered_qty" min="1" value="50" required>
        </div>
        <div class="form-field">
          <label for="poi-cost">Unit Cost (₹) <span class="req" aria-hidden="true">*</span></label>
          <input type="number" id="poi-cost" name="unit_cost" step="0.01" min="0" value="0.00" required>
        </div>
        <div class="form-field">
          <button type="submit" name="add_item" value="1" class="btn btn-primary"><?= icon('plus', 16) ?><span>Add Item</span></button>
        </div>
      </div>
    </form>
  <?php endif; ?>

  <form method="post" action="po-view.php?id=<?= $poId ?>" id="receive-po-form">
    <?= csrf_field() ?>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Purchase order line items">
      <table class="data-table">
        <thead>
          <tr>
            <th scope="col">Medicine</th>
            <th scope="col">Ordered / Recv</th>
            <?php if ($isEditable): ?>
              <th scope="col" class="no-print">Receive Now</th>
            <?php endif; ?>
            <th scope="col">Unit Cost</th>
            <th scope="col">Subtotal</th>
            <th scope="col">Batch No</th>
            <th scope="col">Mfg Date</th>
            <th scope="col">Expiry Date</th>
            <?php if ($isEditable): ?>
              <th scope="col" class="no-print">Action</th>
            <?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($items)): ?>
            <tr><td colspan="<?= $isEditable ? 9 : 7 ?>" class="empty-state">No medicines added to this Purchase Order yet.</td></tr>
          <?php else: ?>
            <?php foreach ($items as $idx => $it):
              $iid = (int)$it['po_item_id'];
              $ordQty = (int)$it['ordered_qty'];
              $recQty = (int)($it['received_qty'] ?? 0);
              $remQty = max(0, $ordQty - $recQty);
              $sub = $ordQty * (float)$it['unit_cost'];
              $defaultBatch = $it['batch_no'] ?: ('PO' . $poId . '-' . (int)$it['med_id'] . '-' . ($idx + 1));
              $defaultMfg = $it['mfg_date'] ?: date('Y-m-d');
              $defaultExp = $it['exp_date'] ?: date('Y-m-d', strtotime('+365 days'));
            ?>
              <tr>
                <td><strong><?= e($it['med_name'] ?: ('Med #' . $it['med_id'])) ?></strong></td>
                <td class="num">
                  <strong><?= $ordQty ?></strong>
                  <div class="field-hint">Recv: <?= $recQty ?> &bull; Rem: <?= $remQty ?></div>
                </td>
                <?php if ($isEditable): ?>
                  <td class="num no-print">
                    <input type="number" name="receive_qty[<?= $iid ?>]" min="0" max="<?= $remQty ?>" value="<?= $remQty ?>" aria-label="Receive quantity now" style="max-inline-size:84px;">
                  </td>
                <?php endif; ?>
                <td class="num"><?= e(format_currency($it['unit_cost'])) ?></td>
                <td class="num"><strong><?= e(format_currency($sub)) ?></strong></td>
                <td>
                  <?php if ($isEditable && $remQty > 0): ?>
                    <input type="text" name="batch_no[<?= $iid ?>]" value="<?= e($defaultBatch) ?>" aria-label="Batch number">
                  <?php else: ?>
                    <code><?= e($it['batch_no'] ?: '—') ?></code>
                  <?php endif; ?>
                </td>
                <td class="num">
                  <?php if ($isEditable && $remQty > 0): ?>
                    <input type="date" name="mfg_date[<?= $iid ?>]" value="<?= e($defaultMfg) ?>" aria-label="Manufacturing date">
                  <?php else: ?>
                    <?= e($it['mfg_date'] ?: '—') ?>
                  <?php endif; ?>
                </td>
                <td class="num">
                  <?php if ($isEditable && $remQty > 0): ?>
                    <input type="date" name="exp_date[<?= $iid ?>]" value="<?= e($defaultExp) ?>" aria-label="Expiry date">
                  <?php else: ?>
                    <?= e($it['exp_date'] ?: '—') ?>
                  <?php endif; ?>
                </td>
                <?php if ($isEditable): ?>
                  <td class="no-print">
                    <?php if ($recQty === 0): ?>
                      <button type="button"
                              class="btn btn-sm btn-danger-soft"
                              data-delete-action="po-view.php?id=<?= $poId ?>"
                              data-delete-label="<?= e($it['med_name'] ?: 'Item') ?>"
                              data-delete-params="<?= e(json_encode(['remove_item_id' => $iid])) ?>">
                        <?= icon('trash', 14) ?><span>Remove</span>
                      </button>
                    <?php else: ?>
                      <span class="badge badge-info">Partial</span>
                    <?php endif; ?>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if ($isEditable && !empty($items)): ?>
      <div class="form-actions no-print">
        <?php if ($po['status'] === 'Draft'): ?>
          <button type="submit" name="set_status" value="Ordered" class="btn btn-secondary">Mark as Ordered</button>
        <?php endif; ?>
        <button type="submit" name="receive_po" value="1" class="btn btn-primary"><?= icon('check', 16) ?><span>Receive Stock &amp; Create Batches</span></button>
        <button type="submit" name="set_status" value="Cancelled" class="btn btn-danger-soft">Cancel PO</button>
      </div>
    <?php endif; ?>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
