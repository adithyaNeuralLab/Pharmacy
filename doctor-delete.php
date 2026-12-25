<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('doctor-view.php', 'error', 'Invalid delete request.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('doctor-view.php', 'error', 'Invalid doctor ID.');
}

$oldDoc = null;
$stmtOld = $conn->prepare('SELECT doctor_id, name, specialization, registration_no, clinic FROM doctors WHERE doctor_id = ? LIMIT 1');
if ($stmtOld) {
    $stmtOld->bind_param('i', $id);
    $stmtOld->execute();
    $oldDoc = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();
}

$stmt = $conn->prepare('DELETE FROM doctors WHERE doctor_id = ?');
$stmt->bind_param('i', $id);
if ($stmt->execute() && $stmt->affected_rows > 0) {
    $stmt->close();
    audit_log('doctor_delete', 'doctor', (string)$id, $oldDoc, null, $conn);
    $conn->close();
    redirect_with_flash('doctor-view.php', 'success', 'Doctor #' . $id . ' removed from directory.');
}

$stmt->close();
$conn->close();
redirect_with_flash('doctor-view.php', 'error', 'Doctor record not found.');
