<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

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

$stmt = $conn->prepare('DELETE FROM purchase WHERE p_id = ? AND sup_id = ? AND med_id = ?');
$stmt->bind_param('iii', $pid, $sid, $mid);
if ($stmt->execute() && $stmt->affected_rows > 0) {
    $stmt->close();
    $conn->close();
    redirect_with_flash('purchase-view.php', 'success', 'Purchase #' . $pid . ' deleted and stock adjusted.');
}

$stmt->close();
$conn->close();
redirect_with_flash('purchase-view.php', 'error', 'Purchase record not found.');
