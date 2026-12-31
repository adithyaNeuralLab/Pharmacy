<?php
/**
 * Authenticated JSON endpoint to live-preview a promotion coupon against a Draft POS sale.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/customer_helpers.php';

header('Content-Type: application/json; charset=UTF-8');

$role = (string)($_SESSION['role'] ?? '');
if (empty($_SESSION['user']) || !in_array($role, ['admin', 'pharmacist'], true)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
    $conn->close();
    exit;
}

ensure_pharmacy_upgrade_schema($conn);
$sid = (int)($_GET['sid'] ?? 0);
$code = trim((string)($_GET['code'] ?? ''));

if ($sid <= 0 || $code === '') {
    echo json_encode(['ok' => false, 'error' => 'Invoice ID and coupon code are required.']);
    $conn->close();
    exit;
}

if ($role === 'pharmacist') {
    $eid = (int)$_SESSION['user'];
    $stmtS = $conn->prepare('SELECT sale_id, c_id, status FROM sales WHERE sale_id = ? AND e_id = ? LIMIT 1');
    $stmtS->bind_param('ii', $sid, $eid);
} else {
    $stmtS = $conn->prepare('SELECT sale_id, c_id, status FROM sales WHERE sale_id = ? LIMIT 1');
    $stmtS->bind_param('i', $sid);
}
$stmtS->execute();
$sale = $stmtS->get_result()->fetch_assoc();
$stmtS->close();

if (!$sale) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Invoice not found.']);
    $conn->close();
    exit;
}

$stmtItems = $conn->prepare(
    'SELECT si.med_id, si.sale_qty, si.tot_price, si.unit_price, m.category, m.med_name
     FROM sales_items si
     LEFT JOIN meds m ON m.med_id = si.med_id
     WHERE si.sale_id = ?'
);
$stmtItems->bind_param('i', $sid);
$stmtItems->execute();
$res = $stmtItems->get_result();
$items = [];
while ($r = $res->fetch_assoc()) {
    $items[] = $r;
}
$stmtItems->close();

$eval = evaluate_promotion_code($conn, $code, (int)$sale['c_id'], $items, false);
$conn->close();

if (!$eval['ok']) {
    echo json_encode(['ok' => false, 'error' => $eval['error']]);
    exit;
}

echo json_encode([
    'ok' => true,
    'code' => $eval['promo']['code'],
    'promo_type' => $eval['promo']['promo_type'],
    'discount_amt' => $eval['discount_amt'],
    'free_item_note' => $eval['free_item_note'],
    'summary' => $eval['summary'],
]);
