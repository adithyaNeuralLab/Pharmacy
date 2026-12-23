<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    if (!empty($_SESSION['user']) && ($_SESSION['role'] ?? '') === 'pharmacist') {
        redirect_with_flash('pharmmainpage.php', 'warning', 'Invalid logout request.');
    }
    $conn->close();
    header('Location: mainpage1.php');
    exit();
}

if (!empty($_SESSION['user']) && ($_SESSION['role'] ?? '') === 'pharmacist') {
    $eid = (int)$_SESSION['user'];
    ensure_pharmacy_upgrade_schema($conn);
    $stmt = $conn->prepare('UPDATE emplogin SET session_token = NULL WHERE e_id = ?');
    if ($stmt) {
        $stmt->bind_param('i', $eid);
        $stmt->execute();
        $stmt->close();
    }
    audit_log('logout', 'auth', (string)$eid, ['role' => 'pharmacist'], null, $conn, ['user_id' => $eid, 'role' => 'pharmacist']);
}

$conn->close();
destroy_current_session();

header('Location: mainpage1.php');
exit();
