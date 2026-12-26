<?php
/**
 * Lightweight authenticated JSON endpoint for the topbar Notification Center.
 * - GET: returns unread count and latest notifications for the signed-in user/role
 *   (does not reset session inactivity timer on passive background polls).
 * - POST (CSRF-protected): mark_read (single ID) or mark_all_read.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

header('Content-Type: application/json; charset=UTF-8');
send_no_cache_headers();

$role = (string)($_SESSION['role'] ?? '');
if (empty($_SESSION['user']) || !in_array($role, ['admin', 'pharmacist'], true)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
    $conn->close();
    exit();
}

// Check inactivity timeout without resetting last_activity on passive GET polls
$timeoutSec = get_session_timeout_seconds($conn);
if (!empty($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity']) >= $timeoutSec) {
    destroy_current_session();
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Session expired.']);
    $conn->close();
    exit();
}

$userId = $role === 'admin' ? (int)($_SESSION['admin_id'] ?? 1) : (int)$_SESSION['user'];
ensure_notifications_schema($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Support both form-encoded and JSON payloads
    $payload = $_POST;
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $payload = array_merge($payload, $decoded);
        }
    }

    $token = (string)($payload['csrf_token'] ?? '');
    if ($token === '' || empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token.']);
        $conn->close();
        exit();
    }

    // Active user action refreshes session activity
    $_SESSION['last_activity'] = time();

    $action = trim((string)($payload['action'] ?? ''));
    if ($action === 'mark_read') {
        $nid = (int)($payload['id'] ?? 0);
        $updated = mark_notification_read($conn, $nid, $role, $userId);
        $unread = count_unread_notifications($conn, $role, $userId);
        echo json_encode([
            'ok' => true,
            'updated' => $updated,
            'unread_count' => $unread,
        ]);
        $conn->close();
        exit();
    }

    if ($action === 'mark_all_read') {
        $count = mark_all_notifications_read($conn, $role, $userId);
        $unread = count_unread_notifications($conn, $role, $userId);
        echo json_encode([
            'ok' => true,
            'marked' => $count,
            'unread_count' => $unread,
        ]);
        $conn->close();
        exit();
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown notification action.']);
    $conn->close();
    exit();
}

// GET: return unread count + latest notifications
$limit = max(1, min(30, (int)($_GET['limit'] ?? 15)));
$rows = fetch_user_notifications($conn, $role, $userId, $limit, false);
$unread = count_unread_notifications($conn, $role, $userId);

$items = [];
foreach ($rows as $r) {
    $items[] = [
        'id' => (int)$r['id'],
        'type' => (string)$r['type'],
        'type_label' => notification_type_label((string)$r['type']),
        'badge_class' => notification_type_badge_class((string)$r['type']),
        'title' => (string)$r['title'],
        'message' => (string)$r['message'],
        'link' => (string)($r['link'] ?? ''),
        'is_read' => ((int)$r['is_read'] === 1),
        'created_at' => (string)$r['created_at'],
    ];
}

echo json_encode([
    'ok' => true,
    'unread_count' => $unread,
    'notifications' => $items,
]);
$conn->close();
