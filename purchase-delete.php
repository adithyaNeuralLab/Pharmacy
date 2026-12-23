<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('purchase-view.php', 'error', 'Invalid delete request.');
}

$pid = (int)($_POST['pid'] ?? 0);
$sid = (int)($_POST['sid'] ?? 0);
$mid = (int)($_POST['mid'] ?? 0);

if ($pid <= 0 || $sid <= 0 || $mid <= 0) {
    redirect_with_flash('purchase-view.php', 'error', 'Invalid purchase identifier.');
}

$oldPur = null;
$stmtOld = $conn->prepare('SELECT p_id, sup_id, med_id, p_qty, p_cost, pur_date FROM purchase WHERE p_id = ? AND sup_id = ? AND med_id = ? LIMIT 1');
if ($stmtOld) {
    $stmtOld->bind_param('iii', $pid, $sid, $mid);
    $stmtOld->execute();
    $oldPur = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();
}

$stmt = $conn->prepare('DELETE FROM purchase WHERE p_id = ? AND sup_id = ? AND med_id = ?');
$stmt->bind_param('iii', $pid, $sid, $mid);
if ($stmt->execute() && $stmt->affected_rows > 0) {
    $stmt->close();
    audit_log('stock_adjust', 'purchase', (string)$pid, $oldPur, ['delta' => $oldPur ? -(int)$oldPur['p_qty'] : 0, 'source' => 'purchase_delete'], $conn);
    $conn->close();
    redirect_with_flash('purchase-view.php', 'success', 'Purchase #' . $pid . ' deleted and stock adjusted.');
}

$stmt->close();
$conn->close();
redirect_with_flash('purchase-view.php', 'error', 'Purchase record not found.');
