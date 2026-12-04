<?php
require_once __DIR__ . '/includes/auth.php';

if (!empty($_SESSION['user'])) {
    if (($_SESSION['role'] ?? '') === 'admin') {
        header('Location: adminmainpage.php');
        exit();
    }
    if (($_SESSION['role'] ?? '') === 'pharmacist') {
        header('Location: pharmmainpage.php');
        exit();
    }
}

header('Location: mainpage.php');
exit();
