<?php
require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    if (!empty($_SESSION['user']) && ($_SESSION['role'] ?? '') === 'pharmacist') {
        redirect_with_flash('pharmmainpage.php', 'warning', 'Invalid logout request.');
    }
    header('Location: mainpage1.php');
    exit();
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();

header('Location: mainpage1.php');
exit();
