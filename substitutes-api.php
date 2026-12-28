<?php
/**
 * Authenticated JSON endpoint returning exact-match in-stock generic/brand substitutes
 * (identical normalized salt + strength pairs), sorted cheapest-first with savings & margin.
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

$sec = enforce_session_security($conn, true);
if (!$sec['ok']) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Session expired.']);
    $conn->close();
    exit();
}

ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$isAdmin = ($role === 'admin');
$medId = (int)($_GET['med_id'] ?? 0);

if ($medId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Valid med_id is required.']);
    $conn->close();
    exit();
}

$stmtMed = $conn->prepare(
    'SELECT med_id, med_name, med_qty, med_price, mrp, composition, storage_category, drug_schedule, requires_rx
     FROM meds WHERE med_id = ? LIMIT 1'
);
$stmtMed->bind_param('i', $medId);
$stmtMed->execute();
$med = $stmtMed->get_result()->fetch_assoc();
$stmtMed->close();

if (!$med) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Medicine not found.']);
    $conn->close();
    exit();
}

$salts = get_med_salts($conn, $medId);
$avail = medicine_availability_status($conn, $medId);
$subs = find_medicine_substitutes($conn, $medId, true);

// Scope cost/margin fields strictly to Administrators
if (!$isAdmin) {
    foreach ($subs as &$s) {
        $s['unit_cost'] = null;
        $s['margin_pct'] = null;
    }
    unset($s);
}

echo json_encode([
    'ok' => true,
    'is_admin' => $isAdmin,
    'currency' => (string)($settings['currency_symbol'] ?? '₹'),
    'medicine' => [
        'med_id' => (int)$med['med_id'],
        'med_name' => (string)$med['med_name'],
        'med_qty' => (int)$med['med_qty'],
        'med_price' => round((float)$med['med_price'], 2),
        'composition' => (string)$med['composition'],
        'storage_category' => (string)($med['storage_category'] ?? 'Room Temp'),
    ],
    'availability' => $avail,
    'salts' => $salts,
    'substitutes' => $subs,
]);
$conn->close();
