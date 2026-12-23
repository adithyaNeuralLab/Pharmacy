<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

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
        if (!$poCheck || !in_array($poCheck['status'], ['Draft', 'Ordered'], true)) {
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

        if (!$poCheck || !in_array($poCheck['status'], ['Draft', 'Ordered'], true)) {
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
    } elseif (isset($_POST['receive_po'])) {
        $stmtCheck = $conn->prepare('SELECT sup_id, status FROM purchase_orders WHERE po_id = ? LIMIT 1');
        $stmtCheck->bind_param('i', $poId);
        $stmtCheck->execute();
        $poCheck = $stmtCheck->get_result()->fetch_assoc();
        $stmtCheck->close();

        if (!$poCheck || !in_array($poCheck['status'], ['Draft', 'Ordered'], true)) {
            $error = 'Only Draft or Ordered POs can be received.';
        } else {
            $stmtItems = $conn->prepare('SELECT po_item_id, med_id, ordered_qty, unit_cost FROM purchase_order_items WHERE po_id = ?');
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

                $conn->begin_transaction();
                try {
                    $nextPid = next_id($conn, 'purchase', 'p_id', 301);
                    $supId = (int)$poCheck['sup_id'];
                    $today = date('Y-m-d');

                    foreach ($poItems as $idx => $it) {
                        $itemId = (int)$it['po_item_id'];
                        $medId = (int)$it['med_id'];
                        $qty = (int)$it['ordered_qty'];
                        $lineCost = round($qty * (float)$it['unit_cost'], 2);

                        $batchNo = trim($batchInputs[$itemId] ?? '') ?: ('PO' . $poId . '-' . $medId . '-' . ($idx + 1));
                        $mfgDate = trim($mfgInputs[$itemId] ?? '') ?: $today;
                        $expDate = trim($expInputs[$itemId] ?? '') ?: date('Y-m-d', strtotime('+365 days'));
                        if (!valid_iso_date($mfgDate) || !valid_iso_date($expDate) || $expDate <= $mfgDate) {
                            throw new RuntimeException('Valid manufacturing and expiry dates (expiry > mfg) are required for all items.');
                        }

                        $updPoi = $conn->prepare('UPDATE purchase_order_items SET batch_no = ?, mfg_date = ?, exp_date = ? WHERE po_item_id = ?');
                        $updPoi->bind_param('sssi', $batchNo, $mfgDate, $expDate, $itemId);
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
                             ON DUPLICATE KEY UPDATE batch_qty = batch_qty + VALUES(batch_qty), exp_date = VALUES(exp_date)'
                        );
                        $insBatch->bind_param('iisssid', $medId, $supId, $batchNo, $mfgDate, $expDate, $qty, $unitCost);
                        $insBatch->execute();
                        $insBatch->close();
                    }

                    $updPo = $conn->prepare("UPDATE purchase_orders SET status = 'Received', received_at = NOW() WHERE po_id = ?");
                    $updPo->bind_param('i', $poId);
                    $updPo->execute();
                    $updPo->close();

                    $conn->commit();
                    audit_log('po_status_change', 'purchase_order', (string)$poId, ['status' => $poCheck['status']], [
                        'status' => 'Received',
                        'items_received' => count($poItems),
                    ], $conn);
                    $conn->close();
                    redirect_with_flash('po-view.php?id=' . $poId, 'success', 'Purchase Order #' . $poId . ' received! Stock & FEFO batches updated.');
                } catch (Throwable $e) {
                    $conn->rollback();
                    $error = $e->getMessage() ?: 'Could not receive Purchase Order.';
                }
            }
        }
    }
}

$stmtPo = $conn->prepare(
    'SELECT po.*, s.sup_name, s.sup_phno, s.sup_mail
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

$isEditable = in_array($po['status'], ['Draft', 'Ordered'], true);
$headerBtn = '<div style="display:flex;gap:0.5rem;" class="no-print"><button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 16) . '<span>Print PO</span></button><a href="purchase-orders.php" class="btn btn-ghost btn-sm">' . icon('arrow-left', 16) . '<span>All POs</span></a></div>';
render_page_start('Purchase Order #' . $poId, 'admin', (string)$_SESSION['user'], 'Manage PO line items, supplier status, and stock receiving', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">PO #<?= (int)$po['po_id'] ?> &bull; <?= e($po['sup_name'] ?: ('Supplier #' . $po['sup_id'])) ?></h2>
      <p class="page-subtitle"><?= e($po['sup_phno'] ?? '') ?> <?= !empty($po['sup_mail']) ? '&bull; ' . e($po['sup_mail']) : '' ?></p>
    </div>
    <?php
    $st = $po['status'];
    $badge = $st === 'Received' ? 'badge-success' : ($st === 'Ordered' ? 'badge-info' : ($st === 'Cancelled' ? 'badge-danger' : 'badge-warning'));
    ?>
    <span class="badge <?= $badge ?>"><?= e($st) ?></span>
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
            <th scope="col">Qty</th>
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
            <tr><td colspan="<?= $isEditable ? 8 : 7 ?>" class="empty-state">No medicines added to this Purchase Order yet.</td></tr>
          <?php else: ?>
            <?php foreach ($items as $idx => $it):
              $iid = (int)$it['po_item_id'];
              $sub = (int)$it['ordered_qty'] * (float)$it['unit_cost'];
              $defaultBatch = $it['batch_no'] ?: ('PO' . $poId . '-' . (int)$it['med_id'] . '-' . ($idx + 1));
              $defaultMfg = $it['mfg_date'] ?: date('Y-m-d');
              $defaultExp = $it['exp_date'] ?: date('Y-m-d', strtotime('+365 days'));
            ?>
              <tr>
                <td><strong><?= e($it['med_name'] ?: ('Med #' . $it['med_id'])) ?></strong></td>
                <td class="num"><?= (int)$it['ordered_qty'] ?></td>
                <td class="num"><?= e(format_currency($it['unit_cost'])) ?></td>
                <td class="num"><strong><?= e(format_currency($sub)) ?></strong></td>
                <td>
                  <?php if ($isEditable): ?>
                    <input type="text" name="batch_no[<?= $iid ?>]" value="<?= e($defaultBatch) ?>" aria-label="Batch number">
                  <?php else: ?>
                    <code><?= e($it['batch_no'] ?: '—') ?></code>
                  <?php endif; ?>
                </td>
                <td class="num">
                  <?php if ($isEditable): ?>
                    <input type="date" name="mfg_date[<?= $iid ?>]" value="<?= e($defaultMfg) ?>" aria-label="Manufacturing date">
                  <?php else: ?>
                    <?= e($it['mfg_date'] ?: '—') ?>
                  <?php endif; ?>
                </td>
                <td class="num">
                  <?php if ($isEditable): ?>
                    <input type="date" name="exp_date[<?= $iid ?>]" value="<?= e($defaultExp) ?>" aria-label="Expiry date">
                  <?php else: ?>
                    <?= e($it['exp_date'] ?: '—') ?>
                  <?php endif; ?>
                </td>
                <?php if ($isEditable): ?>
                  <td class="no-print">
                    <button type="button"
                            class="btn btn-sm btn-danger-soft"
                            data-delete-action="po-view.php?id=<?= $poId ?>"
                            data-delete-label="<?= e($it['med_name'] ?: 'Item') ?>"
                            data-delete-params="<?= e(json_encode(['remove_item_id' => $iid])) ?>">
                      <?= icon('trash', 14) ?><span>Remove</span>
                    </button>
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
