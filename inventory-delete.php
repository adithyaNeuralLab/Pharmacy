<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    redirect_with_flash('inventory-view.php', 'error', 'Invalid delete request.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('inventory-view.php', 'error', 'Invalid medicine ID.');
}

$oldMed = null;
$stmtOld = $conn->prepare('SELECT med_id, med_name, med_qty, category, med_price, location_rack FROM meds WHERE med_id = ? LIMIT 1');
if ($stmtOld) {
    $stmtOld->bind_param('i', $id);
    $stmtOld->execute();
    $oldMed = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();
}

$stmt = $conn->prepare('DELETE FROM meds WHERE med_id = ?');
$stmt->bind_param('i', $id);
try {
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $stmt->close();
        audit_log('medicine_delete', 'medicine', (string)$id, $oldMed, null, $conn);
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
