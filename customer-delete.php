<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('customer-view.php', 'error', 'Invalid delete request.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('customer-view.php', 'error', 'Invalid customer ID.');
}

$stmt = $conn->prepare('DELETE FROM customer WHERE c_id = ?');
$stmt->bind_param('i', $id);
try {
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $stmt->close();
        $conn->close();
        redirect_with_flash('customer-view.php', 'success', 'Customer #' . $id . ' deleted.');
    }
    $stmt->close();
    $conn->close();
    redirect_with_flash('customer-view.php', 'error', 'Customer not found.');
} catch (Throwable $ex) {
    $stmt->close();
    $conn->close();
    redirect_with_flash('customer-view.php', 'error', 'Cannot delete customer #' . $id . ' because sales invoices exist for this customer.');
}
