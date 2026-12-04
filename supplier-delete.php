<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('supplier-view.php', 'error', 'Invalid delete request.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('supplier-view.php', 'error', 'Invalid supplier ID.');
}

$stmt = $conn->prepare('DELETE FROM suppliers WHERE sup_id = ?');
$stmt->bind_param('i', $id);
try {
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $stmt->close();
        $conn->close();
        redirect_with_flash('supplier-view.php', 'success', 'Supplier #' . $id . ' deleted.');
    }
    $stmt->close();
    $conn->close();
    redirect_with_flash('supplier-view.php', 'error', 'Supplier not found.');
} catch (Throwable $ex) {
    $stmt->close();
    $conn->close();
    redirect_with_flash('supplier-view.php', 'error', 'Cannot delete supplier #' . $id . ' because purchase records depend on it.');
}
