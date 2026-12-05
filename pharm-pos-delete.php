<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_pharmacist();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('pharm-pos2.php', 'error', 'Invalid item removal request.');
}

$slid = (int)($_POST['slid'] ?? 0);
$mid = (int)($_POST['mid'] ?? 0);
$returnTarget = ($_POST['return'] ?? 'pos2') === 'pos1' ? 'pharm-pos1.php' : 'pharm-pos2.php';

if ($slid <= 0 || $mid <= 0) {
    redirect_with_flash($returnTarget, 'error', 'Invalid sale item.');
}

$stmtGet = $conn->prepare('SELECT sale_qty, batch_no FROM sales_items WHERE sale_id = ? AND med_id = ? LIMIT 1');
$stmtGet->bind_param('ii', $slid, $mid);
$stmtGet->execute();
$itemRow = $stmtGet->get_result()->fetch_assoc();
$stmtGet->close();

if ($itemRow) {
    $stmt = $conn->prepare('DELETE FROM sales_items WHERE sale_id = ? AND med_id = ?');
    $stmt->bind_param('ii', $slid, $mid);
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $stmt->close();
        fefo_restore_stock($conn, $mid, (int)$itemRow['sale_qty'], $itemRow['batch_no']);
        $conn->close();
        redirect_with_flash($returnTarget . '?sid=' . $slid, 'success', 'Item removed from order and batch stock restored.');
    }
    $stmt->close();
}

$conn->close();
redirect_with_flash($returnTarget . '?sid=' . $slid, 'error', 'Item not found in order.');
