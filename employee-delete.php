<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('employee-view.php', 'error', 'Invalid delete request.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 1) {
    redirect_with_flash('employee-view.php', 'error', 'Cannot delete primary admin or invalid employee.');
}

$stmt = $conn->prepare('DELETE FROM employee WHERE e_id = ?');
$stmt->bind_param('i', $id);
try {
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $stmt->close();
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
