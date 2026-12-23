<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_pharmacist();
ensure_pharmacy_upgrade_schema($conn);
$eid = (int)$_SESSION['user'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('pharm-pos2.php', 'error', 'Invalid item removal request.');
}

$slid = (int)($_POST['slid'] ?? 0);
$mid = (int)($_POST['mid'] ?? 0);
$returnTarget = ($_POST['return'] ?? 'pos2') === 'pos1' ? 'pharm-pos1.php' : 'pharm-pos2.php';

if ($slid <= 0 || $mid <= 0) {
    redirect_with_flash($returnTarget, 'error', 'Invalid sale item.');
}

$conn->begin_transaction();
try {
    $stmtSale = $conn->prepare('SELECT e_id, status FROM sales WHERE sale_id = ? LIMIT 1 FOR UPDATE');
    $stmtSale->bind_param('i', $slid);
    $stmtSale->execute();
    $saleRow = $stmtSale->get_result()->fetch_assoc();
    $stmtSale->close();

    if (!$saleRow || (int)$saleRow['e_id'] !== $eid || ($saleRow['status'] ?? 'Finalized') === 'Finalized') {
        $conn->rollback();
        $conn->close();
        redirect_with_flash($returnTarget . '?sid=' . $slid, 'error', 'Cannot remove items from this order.');
    }

    $stmtGet = $conn->prepare('SELECT sale_qty, batch_no FROM sales_items WHERE sale_id = ? AND med_id = ? LIMIT 1 FOR UPDATE');
    $stmtGet->bind_param('ii', $slid, $mid);
    $stmtGet->execute();
    $itemRow = $stmtGet->get_result()->fetch_assoc();
    $stmtGet->close();

    if ($itemRow) {
        $stmt = $conn->prepare('DELETE FROM sales_items WHERE sale_id = ? AND med_id = ?');
        $stmt->bind_param('ii', $slid, $mid);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        if ($affected > 0) {
            fefo_restore_stock($conn, $mid, (int)$itemRow['sale_qty'], $itemRow['batch_no']);
            $conn->commit();
            recalculate_sale_total($conn, $slid);
            audit_log('pos_item_delete', 'sale_item', $slid . ':' . $mid, [
                'sale_id' => $slid,
                'med_id' => $mid,
                'sale_qty' => (int)$itemRow['sale_qty'],
                'batch_no' => $itemRow['batch_no'],
            ], null, $conn);
            $conn->close();
            redirect_with_flash($returnTarget . '?sid=' . $slid, 'success', 'Item removed from order and batch stock restored.');
        }
    }

    $conn->rollback();
} catch (Throwable $e) {
    $conn->rollback();
}

$conn->close();
redirect_with_flash($returnTarget . '?sid=' . $slid, 'error', 'Item not found in order.');
