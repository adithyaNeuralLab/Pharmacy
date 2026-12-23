<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('employee-view.php', 'error', 'Invalid delete request.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 1) {
    redirect_with_flash('employee-view.php', 'error', 'Cannot delete primary admin or invalid employee.');
}

$oldEmp = null;
$stmtOld = $conn->prepare('SELECT e_id, e_fname, e_lname, e_type, e_sal, e_mail FROM employee WHERE e_id = ? LIMIT 1');
if ($stmtOld) {
    $stmtOld->bind_param('i', $id);
    $stmtOld->execute();
    $oldEmp = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();
}

$stmt = $conn->prepare('DELETE FROM employee WHERE e_id = ?');
$stmt->bind_param('i', $id);
try {
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $stmt->close();
        audit_log('employee_delete', 'employee', (string)$id, $oldEmp, null, $conn);
        $conn->close();
        redirect_with_flash('employee-view.php', 'success', 'Employee #' . $id . ' removed.');
    }
    $stmt->close();
    $conn->close();
    redirect_with_flash('employee-view.php', 'error', 'Employee not found.');
} catch (Throwable $ex) {
    $stmt->close();
    $conn->close();
    redirect_with_flash('employee-view.php', 'error', 'Cannot delete employee #' . $id . ' because sales invoices are linked to this staff member.');
}
