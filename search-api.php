<?php
/**
 * Fast Global Quick-Search (Ctrl+K) JSON Endpoint.
 * Combines FULLTEXT (BOOLEAN MODE) + parameterized LIKE queries across:
 * - Medicines (Admin & Pharmacist -> med-view.php)
 * - Customers (Admin & Pharmacist -> patient-history.php)
 * - Invoices (Admin: all -> pos2.php; Pharmacist: own e_id only -> pharm-pos2.php)
 * - Suppliers (Admin only -> supplier-update.php)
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
$userId = $isAdmin ? (int)($_SESSION['admin_id'] ?? 1) : (int)$_SESSION['user'];

$rawQ = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($rawQ) > 100) {
    $rawQ = mb_substr($rawQ, 0, 100);
}

if ($rawQ === '') {
    echo json_encode([
        'ok' => true,
        'query' => '',
        'groups' => [],
    ]);
    $conn->close();
    exit();
}

// Escape LIKE wildcards so literal % / _ never broaden search unexpectedly
$likeEscaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $rawQ);
$likeTerm = '%' . $likeEscaped . '%';

// Build safe FULLTEXT boolean query (strip all MySQL boolean operators)
$words = preg_split('/[^a-zA-Z0-9]+/', $rawQ) ?: [];
$ftTokens = [];
foreach ($words as $w) {
    $w = trim($w);
    if (strlen($w) >= 3) {
        $ftTokens[] = '+' . $w . '*';
    }
    if (count($ftTokens) >= 4) {
        break;
    }
}
$ftQuery = implode(' ', $ftTokens);
$numericId = ctype_digit(ltrim($rawQ, '#')) ? (int)ltrim($rawQ, '#') : 0;

$groups = [];

// ---------------------------------------------------------------------------
// 1. Medicines (LIKE + FULLTEXT)
// ---------------------------------------------------------------------------
$medResults = [];
try {
    if ($ftQuery !== '') {
        $stmtM = $conn->prepare(
            "SELECT m.med_id, m.med_name, m.composition, m.category, m.med_qty, m.med_price,
                    m.location_rack, m.storage_category, COALESCE(m.drug_schedule, 'OTC') AS drug_schedule,
                    MATCH(m.med_name, m.composition, m.category, m.manufacturer) AGAINST(? IN BOOLEAN MODE) AS score
             FROM meds m
             WHERE MATCH(m.med_name, m.composition, m.category, m.manufacturer) AGAINST(? IN BOOLEAN MODE)
                OR m.med_name LIKE ? ESCAPE '\\\\'
                OR m.composition LIKE ? ESCAPE '\\\\'
                OR m.barcode LIKE ? ESCAPE '\\\\'
                OR m.hsn_code LIKE ? ESCAPE '\\\\'
                OR m.manufacturer LIKE ? ESCAPE '\\\\'
                OR (? > 0 AND m.med_id = ?)
             ORDER BY score DESC, m.med_qty DESC, m.med_name ASC
             LIMIT 6"
        );
        if ($stmtM) {
            $stmtM->bind_param('sssssssii', $ftQuery, $ftQuery, $likeTerm, $likeTerm, $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId);
            $stmtM->execute();
            $res = $stmtM->get_result();
            while ($r = $res->fetch_assoc()) {
                $medResults[] = $r;
            }
            $stmtM->close();
        }
    } else {
        throw new RuntimeException('short_query');
    }
} catch (Throwable $e) {
    $stmtM = $conn->prepare(
        "SELECT m.med_id, m.med_name, m.composition, m.category, m.med_qty, m.med_price,
                m.location_rack, m.storage_category, COALESCE(m.drug_schedule, 'OTC') AS drug_schedule
         FROM meds m
         WHERE m.med_name LIKE ? ESCAPE '\\\\'
            OR m.composition LIKE ? ESCAPE '\\\\'
            OR m.barcode LIKE ? ESCAPE '\\\\'
            OR m.hsn_code LIKE ? ESCAPE '\\\\'
            OR m.manufacturer LIKE ? ESCAPE '\\\\'
            OR (? > 0 AND m.med_id = ?)
         ORDER BY m.med_qty DESC, m.med_name ASC
         LIMIT 6"
    );
    if ($stmtM) {
        $stmtM->bind_param('sssssii', $likeTerm, $likeTerm, $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId);
        $stmtM->execute();
        $res = $stmtM->get_result();
        while ($r = $res->fetch_assoc()) {
            $medResults[] = $r;
        }
        $stmtM->close();
    }
}

if (!empty($medResults)) {
    $items = [];
    foreach ($medResults as $m) {
        $badge = ((int)$m['med_qty'] <= 0 ? 'Out of Stock' : ((int)$m['med_qty'] . ' in stock'));
        if (($m['storage_category'] ?? '') === 'Cold Chain') {
            $badge .= ' • Cold Chain';
        }
        $items[] = [
            'title' => (string)$m['med_name'],
            'subtitle' => trim(($m['composition'] ?: $m['category']) . ' • ' . format_currency($m['med_price']) . ' • ' . $m['location_rack']),
            'badge' => $badge,
            'href' => 'med-view.php?id=' . (int)$m['med_id'],
        ];
    }
    $groups[] = ['label' => 'Medicines', 'key' => 'medicines', 'items' => $items];
}

// ---------------------------------------------------------------------------
// 2. Customers (LIKE + FULLTEXT)
// ---------------------------------------------------------------------------
$custResults = [];
try {
    if ($ftQuery !== '') {
        $stmtC = $conn->prepare(
            "SELECT c.c_id, c.c_fname, c.c_lname, c.c_phno, c.c_mail, c.blood_group,
                    MATCH(c.c_fname, c.c_lname, c.c_phno, c.c_mail) AGAINST(? IN BOOLEAN MODE) AS score
             FROM customer c
             WHERE MATCH(c.c_fname, c.c_lname, c.c_phno, c.c_mail) AGAINST(? IN BOOLEAN MODE)
                OR CONCAT(c.c_fname, ' ', c.c_lname) LIKE ? ESCAPE '\\\\'
                OR c.c_phno LIKE ? ESCAPE '\\\\'
                OR c.c_mail LIKE ? ESCAPE '\\\\'
                OR (? > 0 AND c.c_id = ?)
             ORDER BY score DESC, c.c_fname ASC
             LIMIT 5"
        );
        if ($stmtC) {
            $stmtC->bind_param('sssssii', $ftQuery, $ftQuery, $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId);
            $stmtC->execute();
            $res = $stmtC->get_result();
            while ($r = $res->fetch_assoc()) {
                $custResults[] = $r;
            }
            $stmtC->close();
        }
    } else {
        throw new RuntimeException('short_query');
    }
} catch (Throwable $e) {
    $stmtC = $conn->prepare(
        "SELECT c.c_id, c.c_fname, c.c_lname, c.c_phno, c.c_mail, c.blood_group
         FROM customer c
         WHERE CONCAT(c.c_fname, ' ', c.c_lname) LIKE ? ESCAPE '\\\\'
            OR c.c_phno LIKE ? ESCAPE '\\\\'
            OR c.c_mail LIKE ? ESCAPE '\\\\'
            OR (? > 0 AND c.c_id = ?)
         ORDER BY c.c_fname ASC
         LIMIT 5"
    );
    if ($stmtC) {
        $stmtC->bind_param('sssii', $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId);
        $stmtC->execute();
        $res = $stmtC->get_result();
        while ($r = $res->fetch_assoc()) {
            $custResults[] = $r;
        }
        $stmtC->close();
    }
}

if (!empty($custResults)) {
    $items = [];
    foreach ($custResults as $c) {
        $fullName = trim($c['c_fname'] . ' ' . $c['c_lname']);
        $items[] = [
            'title' => $fullName . ' (#' . (int)$c['c_id'] . ')',
            'subtitle' => trim($c['c_phno'] . ($c['c_mail'] ? ' • ' . $c['c_mail'] : '')),
            'badge' => $c['blood_group'] !== '' ? $c['blood_group'] : 'Patient',
            'href' => 'patient-history.php?cid=' . (int)$c['c_id'],
        ];
    }
    $groups[] = ['label' => 'Customers', 'key' => 'customers', 'items' => $items];
}

// ---------------------------------------------------------------------------
// 3. Invoices (Admin: all; Pharmacist: strictly own e_id to prevent IDOR)
// ---------------------------------------------------------------------------
$invResults = [];
$invWhereOwner = $isAdmin ? '' : ' AND s.e_id = ?';
$invSql = "SELECT s.sale_id, s.s_date, s.total_amt, s.status,
                  CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name
           FROM sales s
           LEFT JOIN customer c ON c.c_id = s.c_id
           WHERE (CAST(s.sale_id AS CHAR) LIKE ? ESCAPE '\\\\'
                  OR CONCAT(c.c_fname, ' ', c.c_lname) LIKE ? ESCAPE '\\\\'
                  OR s.s_date LIKE ? ESCAPE '\\\\'
                  OR (? > 0 AND s.sale_id = ?))
                 $invWhereOwner
           ORDER BY s.sale_id DESC
           LIMIT 5";
$stmtI = $conn->prepare($invSql);
if ($stmtI) {
    if ($isAdmin) {
        $stmtI->bind_param('sssii', $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId);
    } else {
        $stmtI->bind_param('sssiii', $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId, $userId);
    }
    $stmtI->execute();
    $res = $stmtI->get_result();
    while ($r = $res->fetch_assoc()) {
        $invResults[] = $r;
    }
    $stmtI->close();
}

if (!empty($invResults)) {
    $items = [];
    foreach ($invResults as $inv) {
        $items[] = [
            'title' => 'Invoice #' . (int)$inv['sale_id'] . ' — ' . ($inv['customer_name'] ?: 'Walk-in'),
            'subtitle' => ($inv['s_date'] ?: 'Draft') . ' • ' . format_currency($inv['total_amt']),
            'badge' => (string)$inv['status'],
            'href' => ($isAdmin ? 'pos2.php?sid=' : 'pharm-pos2.php?sid=') . (int)$inv['sale_id'],
        ];
    }
    $groups[] = ['label' => 'Invoices', 'key' => 'invoices', 'items' => $items];
}

// ---------------------------------------------------------------------------
// 4. Suppliers (Admin ONLY — RBAC enforced)
// ---------------------------------------------------------------------------
if ($isAdmin) {
    $supResults = [];
    try {
        if ($ftQuery !== '') {
            $stmtS = $conn->prepare(
                "SELECT sup_id, sup_name, sup_add, sup_phno, sup_mail,
                        MATCH(sup_name, sup_add, sup_mail) AGAINST(? IN BOOLEAN MODE) AS score
                 FROM suppliers
                 WHERE MATCH(sup_name, sup_add, sup_mail) AGAINST(? IN BOOLEAN MODE)
                    OR sup_name LIKE ? ESCAPE '\\\\'
                    OR sup_add LIKE ? ESCAPE '\\\\'
                    OR sup_phno LIKE ? ESCAPE '\\\\'
                    OR sup_mail LIKE ? ESCAPE '\\\\'
                    OR (? > 0 AND sup_id = ?)
                 ORDER BY score DESC, sup_name ASC
                 LIMIT 5"
            );
            if ($stmtS) {
                $stmtS->bind_param('ssssssii', $ftQuery, $ftQuery, $likeTerm, $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId);
                $stmtS->execute();
                $res = $stmtS->get_result();
                while ($r = $res->fetch_assoc()) {
                    $supResults[] = $r;
                }
                $stmtS->close();
            }
        } else {
            throw new RuntimeException('short_query');
        }
    } catch (Throwable $e) {
        $stmtS = $conn->prepare(
            "SELECT sup_id, sup_name, sup_add, sup_phno, sup_mail
             FROM suppliers
             WHERE sup_name LIKE ? ESCAPE '\\\\'
                OR sup_add LIKE ? ESCAPE '\\\\'
                OR sup_phno LIKE ? ESCAPE '\\\\'
                OR sup_mail LIKE ? ESCAPE '\\\\'
                OR (? > 0 AND sup_id = ?)
             ORDER BY sup_name ASC
             LIMIT 5"
        );
        if ($stmtS) {
            $stmtS->bind_param('ssssii', $likeTerm, $likeTerm, $likeTerm, $likeTerm, $numericId, $numericId);
            $stmtS->execute();
            $res = $stmtS->get_result();
            while ($r = $res->fetch_assoc()) {
                $supResults[] = $r;
            }
            $stmtS->close();
        }
    }

    if (!empty($supResults)) {
        $items = [];
        foreach ($supResults as $sup) {
            $items[] = [
                'title' => (string)$sup['sup_name'] . ' (#' . (int)$sup['sup_id'] . ')',
                'subtitle' => trim($sup['sup_phno'] . ' • ' . $sup['sup_add']),
                'badge' => 'Supplier',
                'href' => 'supplier-update.php?id=' . (int)$sup['sup_id'],
            ];
        }
        $groups[] = ['label' => 'Suppliers', 'key' => 'suppliers', 'items' => $items];
    }
}

echo json_encode([
    'ok' => true,
    'query' => $rawQ,
    'groups' => $groups,
]);
$conn->close();
