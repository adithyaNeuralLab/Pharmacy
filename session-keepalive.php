<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

header('Content-Type: application/json; charset=UTF-8');
send_no_cache_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    $conn->close();
    exit();
}

if (empty($_SESSION['user']) || empty($_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'expired' => true, 'error' => 'Not authenticated']);
    $conn->close();
    exit();
}

if (!verify_csrf()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
    $conn->close();
    exit();
}

ensure_pharmacy_upgrade_schema($conn);
$status = enforce_session_security($conn, true);
$conn->close();

if (!$status['ok']) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'expired' => true, 'reason' => $status['reason']]);
    exit();
}

echo json_encode([
    'ok' => true,
    'timeout_seconds' => $status['timeout_seconds'],
    'expires_at' => time() + $status['timeout_seconds'],
]);
exit();
