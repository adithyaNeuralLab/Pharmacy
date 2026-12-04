<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('inventory-view.php', 'error', 'Invalid delete request.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('inventory-view.php', 'error', 'Invalid medicine ID.');
}

$stmt = $conn->prepare('DELETE FROM meds WHERE med_id = ?');
$stmt->bind_param('i', $id);
try {
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $stmt->close();
        $conn->close();
        redirect_with_flash('inventory-view.php', 'success', 'Medicine #' . $id . ' deleted.');
    }
    $stmt->close();
    $conn->close();
    redirect_with_flash('inventory-view.php', 'error', 'Medicine not found or already deleted.');
} catch (Throwable $ex) {
    $stmt->close();
    $conn->close();
    redirect_with_flash('inventory-view.php', 'error', 'Cannot delete medicine #' . $id . ' because it is referenced by existing purchase or sales records.');
}
