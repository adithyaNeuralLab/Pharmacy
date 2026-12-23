<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    if (!empty($_SESSION['user']) && ($_SESSION['role'] ?? '') === 'admin') {
        redirect_with_flash('adminmainpage.php', 'warning', 'Invalid logout request.');
    }
    $conn->close();
    header('Location: mainpage.php');
    exit();
}

if (!empty($_SESSION['user']) && ($_SESSION['role'] ?? '') === 'admin') {
    $aid = (int)($_SESSION['admin_id'] ?? 1);
    $uname = (string)$_SESSION['user'];
    ensure_pharmacy_upgrade_schema($conn);
    $stmt = $conn->prepare('UPDATE admin SET session_token = NULL WHERE id = ?');
    if ($stmt) {
        $stmt->bind_param('i', $aid);
        $stmt->execute();
        $stmt->close();
    }
    audit_log('logout', 'auth', (string)$aid, ['username' => $uname, 'role' => 'admin'], null, $conn, ['user_id' => $aid, 'role' => 'admin']);
}

$conn->close();
destroy_current_session();

header('Location: mainpage.php');
exit();
