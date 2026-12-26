<?php
/**
 * Pharmacia DBMS — Scheduled Daily Alerts & Email Digest (CLI ONLY).
 *
 * Safe to run via Windows Task Scheduler or Linux cron:
 *   Windows: php.exe "C:\xampp\htdocs\PHARMACY\cron\daily_alerts.php"
 *   Linux:   0 8 * * * /usr/bin/php /var/www/html/PHARMACY/cron/daily_alerts.php
 *
 * Optional CLI flags:
 *   --dry-run      Scan and report alerts without writing notifications or sending email
 *   --no-email     Create in-app notifications without sending the daily digest email
 *   --force-email  Send the daily digest email even if one was already sent today
 *   --json         Emit machine-readable JSON summary to stdout
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '403 Forbidden: CLI execution only.';
    exit(1);
}

$args = array_slice($argv ?? [], 1);
$dryRun = in_array('--dry-run', $args, true);
$noEmail = in_array('--no-email', $args, true);
$forceEmail = in_array('--force-email', $args, true);
$jsonOut = in_array('--json', $args, true);

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/pharmacy_helpers.php';
require_once dirname(__DIR__) . '/includes/mailer.php';

ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn, true);

$today = date('Y-m-d');
$defaultLowStock = max(1, (int)($settings['low_stock_threshold'] ?? 50));
$refillDueDays = max(7, min(365, (int)($settings['refill_due_days'] ?? 30)));

// Resolve primary Admin ID for email digest preferences
$adminId = 1;
$resAdm = $conn->query('SELECT id FROM admin ORDER BY id ASC LIMIT 1');
if ($resAdm && $aRow = $resAdm->fetch_assoc()) {
    $adminId = (int)$aRow['id'];
}
$adminPrefs = get_user_notification_preferences($conn, 'admin', $adminId);

$stats = [
    'date' => $today,
    'dry_run' => $dryRun,
    'created' => 0,
    'skipped_duplicate' => 0,
    'by_type' => [
        'low_stock' => 0,
        'near_expiry' => 0,
        'expired_stock' => 0,
        'po_overdue' => 0,
        'rx_pending' => 0,
        'refill_due' => 0,
    ],
    'email_digest' => ['attempted' => false, 'sent' => false, 'reason' => 'not_applicable'],
];

$digestItems = [];

/**
 * Helper to record an alert for one or more roles with per-day deduplication.
 */
$emitAlert = function (
    string $type,
    string $title,
    string $message,
    string $dedupeKey,
    array $roleLinks
) use ($conn, $today, $dryRun, &$stats, &$digestItems, $adminPrefs): void {
    $anyCreated = false;
    foreach ($roleLinks as $role => $link) {
        if ($dryRun) {
            $stats['created']++;
            $anyCreated = true;
            continue;
        }
        $inserted = create_notification_once($conn, $role, null, $type, $title, $message, $link, $dedupeKey, $today);
        if ($inserted) {
            $stats['created']++;
            $anyCreated = true;
        } else {
            $stats['skipped_duplicate']++;
        }
    }
    if ($anyCreated) {
        $stats['by_type'][$type] = ($stats['by_type'][$type] ?? 0) + 1;
    }

    // Collect for Admin daily email digest if Admin enabled email for this type
    if (!empty($adminPrefs[$type]['email'])) {
        $digestItems[$type][] = [
            'title' => $title,
            'message' => $message,
        ];
    }
};

// ---------------------------------------------------------------------------
// 1. Low-Stock Alerts
// ---------------------------------------------------------------------------
$stmtLow = $conn->prepare(
    'SELECT med_id, med_name, med_qty, min_stock, location_rack
     FROM meds
     WHERE med_qty <= CASE WHEN COALESCE(min_stock, 0) > 0 THEN min_stock ELSE ? END
     ORDER BY med_qty ASC, med_name ASC'
);
if ($stmtLow) {
    $stmtLow->bind_param('i', $defaultLowStock);
    $stmtLow->execute();
    $resLow = $stmtLow->get_result();
    while ($m = $resLow->fetch_assoc()) {
        $mid = (int)$m['med_id'];
        $qty = (int)$m['med_qty'];
        $minThreshold = (int)($m['min_stock'] ?? 0) > 0 ? (int)$m['min_stock'] : $defaultLowStock;
        $title = 'Low Stock: ' . $m['med_name'] . ' (' . $qty . ' left)';
        $msg = $m['med_name'] . ' (Rack ' . ($m['location_rack'] ?: 'N/A') . ') has ' . $qty . ' unit(s) remaining (minimum threshold: ' . $minThreshold . ').';
        $emitAlert('low_stock', $title, $msg, 'low_stock:med:' . $mid, [
            'admin' => 'stockreport.php',
            'pharmacist' => 'pharm-inventory.php',
        ]);
    }
    $stmtLow->close();
}

// ---------------------------------------------------------------------------
// 2. Near-Expiry Alerts (30 / 60 / 90 days)
// ---------------------------------------------------------------------------
$resNear = $conn->query(
    'SELECT b.batch_id, b.med_id, b.batch_no, b.batch_qty, b.exp_date,
            DATEDIFF(b.exp_date, CURDATE()) AS days_left, m.med_name
     FROM med_batches b
     INNER JOIN meds m ON m.med_id = b.med_id
     WHERE b.batch_qty > 0
       AND b.exp_date > CURDATE()
       AND b.exp_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
     ORDER BY b.exp_date ASC'
);
if ($resNear) {
    while ($b = $resNear->fetch_assoc()) {
        $bid = (int)$b['batch_id'];
        $daysLeft = (int)$b['days_left'];
        $bucket = $daysLeft <= 30 ? '30d' : ($daysLeft <= 60 ? '60d' : '90d');
        $title = 'Near Expiry (' . $bucket . '): ' . $b['med_name'] . ' [' . $b['batch_no'] . ']';
        $msg = 'Batch ' . $b['batch_no'] . ' (' . (int)$b['batch_qty'] . ' units) expires on ' . $b['exp_date'] . ' (' . $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left).';
        $emitAlert('near_expiry', $title, $msg, 'near_expiry:batch:' . $bid . ':' . $bucket, [
            'admin' => 'batches.php',
            'pharmacist' => 'batches.php',
        ]);
    }
    $resNear->free();
}

// ---------------------------------------------------------------------------
// 3. Expired Stock Still on Shelf
// ---------------------------------------------------------------------------
$resExp = $conn->query(
    'SELECT b.batch_id, b.med_id, b.batch_no, b.batch_qty, b.exp_date, m.med_name
     FROM med_batches b
     INNER JOIN meds m ON m.med_id = b.med_id
     WHERE b.batch_qty > 0 AND b.exp_date <= CURDATE()
     ORDER BY b.exp_date ASC'
);
if ($resExp) {
    while ($b = $resExp->fetch_assoc()) {
        $bid = (int)$b['batch_id'];
        $title = 'Expired Stock on Shelf: ' . $b['med_name'] . ' [' . $b['batch_no'] . ']';
        $msg = 'Batch ' . $b['batch_no'] . ' expired on ' . $b['exp_date'] . ' and still has ' . (int)$b['batch_qty'] . ' unit(s) on shelf. Quarantine immediately.';
        $emitAlert('expired_stock', $title, $msg, 'expired_stock:batch:' . $bid, [
            'admin' => 'batches.php',
            'pharmacist' => 'batches.php',
        ]);
    }
    $resExp->free();
}

// ---------------------------------------------------------------------------
// 4. Purchase Orders Overdue (Admin Only)
// ---------------------------------------------------------------------------
$resPo = $conn->query(
    "SELECT po.po_id, po.expected_date, po.status, po.total_cost, s.sup_name
     FROM purchase_orders po
     LEFT JOIN suppliers s ON s.sup_id = po.sup_id
     WHERE po.status IN ('Draft', 'Ordered')
       AND po.expected_date IS NOT NULL
       AND po.expected_date < CURDATE()
     ORDER BY po.expected_date ASC"
);
if ($resPo) {
    while ($po = $resPo->fetch_assoc()) {
        $poId = (int)$po['po_id'];
        $supName = $po['sup_name'] ?: 'Supplier';
        $title = 'Overdue PO #' . $poId . ' (' . $supName . ')';
        $msg = 'Purchase Order #' . $poId . ' (' . $po['status'] . ', ' . format_currency($po['total_cost']) . ') was expected on ' . $po['expected_date'] . '.';
        $emitAlert('po_overdue', $title, $msg, 'po_overdue:po:' . $poId, [
            'admin' => 'po-view.php?id=' . $poId,
        ]);
    }
    $resPo->free();
}

// ---------------------------------------------------------------------------
// 5. Prescriptions Pending Verification > 24 Hours
// ---------------------------------------------------------------------------
$resRx = $conn->query(
    "SELECT p.rx_id, p.doctor_name, p.rx_date, p.created_at,
            CONCAT(c.c_fname, ' ', c.c_lname) AS patient_name
     FROM prescriptions p
     LEFT JOIN customer c ON c.c_id = p.c_id
     WHERE p.status = 'Pending'
       AND p.created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)
     ORDER BY p.created_at ASC"
);
if ($resRx) {
    while ($rx = $resRx->fetch_assoc()) {
        $rxId = (int)$rx['rx_id'];
        $pat = trim((string)($rx['patient_name'] ?: 'Patient'));
        $title = 'Prescription #' . $rxId . ' Pending > 24h';
        $docClean = trim((string)preg_replace('/^Dr\.?\s*/i', '', (string)$rx['doctor_name']));
        $msg = 'Rx #' . $rxId . ' for ' . $pat . ' (Dr. ' . ($docClean !== '' ? $docClean : 'Unknown') . ', uploaded ' . $rx['created_at'] . ') awaits pharmacist verification.';
        $emitAlert('rx_pending', $title, $msg, 'rx_pending:rx:' . $rxId, [
            'admin' => 'prescriptions.php',
            'pharmacist' => 'prescriptions.php',
        ]);
    }
    $resRx->free();
}

// ---------------------------------------------------------------------------
// 6. Customers With Refill Due
// ---------------------------------------------------------------------------
$stmtRefill = $conn->prepare(
    "SELECT c.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno,
            c.chronic_conditions,
            MAX(s.s_date) AS last_purchase_date,
            COUNT(s.sale_id) AS finalized_orders
     FROM customer c
     INNER JOIN sales s ON s.c_id = c.c_id AND s.status = 'Finalized'
     GROUP BY c.c_id, c.c_fname, c.c_lname, c.c_phno, c.chronic_conditions
     HAVING last_purchase_date <= DATE_SUB(CURDATE(), INTERVAL ? DAY)
        AND last_purchase_date >= DATE_SUB(CURDATE(), INTERVAL 120 DAY)
        AND (COALESCE(NULLIF(TRIM(c.chronic_conditions), ''), '') <> '' OR finalized_orders >= 2)
     ORDER BY last_purchase_date ASC"
);
if ($stmtRefill) {
    $stmtRefill->bind_param('i', $refillDueDays);
    $stmtRefill->execute();
    $resRefill = $stmtRefill->get_result();
    while ($rf = $resRefill->fetch_assoc()) {
        $cid = (int)$rf['c_id'];
        $cName = trim((string)$rf['customer_name']);
        $condNote = trim((string)($rf['chronic_conditions'] ?? ''));
        $title = 'Refill Due: ' . $cName;
        $msg = $cName . ' (' . $rf['c_phno'] . ') last purchased on ' . $rf['last_purchase_date']
            . ($condNote !== '' ? ' — Conditions: ' . $condNote : ' — Repeat customer') . '. Follow up for refill.';
        $emitAlert('refill_due', $title, $msg, 'refill_due:cust:' . $cid, [
            'admin' => 'patient-history.php?cid=' . $cid,
            'pharmacist' => 'patient-history.php?cid=' . $cid,
        ]);
    }
    $stmtRefill->close();
}

// ---------------------------------------------------------------------------
// 7. Daily Digest Email to Admin
// ---------------------------------------------------------------------------
$totalDigestItems = 0;
foreach ($digestItems as $arr) {
    $totalDigestItems += count($arr);
}

if ($dryRun || $noEmail) {
    $stats['email_digest']['reason'] = $dryRun ? 'dry_run' : 'disabled_by_flag';
} elseif (($settings['mail_enabled'] ?? '0') !== '1') {
    $stats['email_digest']['reason'] = 'mail_disabled_in_settings';
} elseif ($totalDigestItems === 0) {
    $stats['email_digest']['reason'] = 'no_email_enabled_alerts';
} else {
    $alreadySentToday = false;
    if (!$forceEmail) {
        $stmtChkDig = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = 'last_digest_sent_date' LIMIT 1");
        if ($stmtChkDig) {
            $stmtChkDig->execute();
            $dRow = $stmtChkDig->get_result()->fetch_assoc();
            $stmtChkDig->close();
            if ($dRow && (string)$dRow['setting_value'] === $today) {
                $alreadySentToday = true;
            }
        }
    }

    if ($alreadySentToday) {
        $stats['email_digest']['reason'] = 'already_sent_today';
    } else {
        $recipient = trim((string)($settings['admin_alert_email'] ?? ''));
        $pharmacyName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');
        $subject = '[' . $pharmacyName . '] Daily Alerts Digest (' . $today . ') — ' . $totalDigestItems . ' alert' . ($totalDigestItems === 1 ? '' : 's');

        $textLines = [
            $pharmacyName . ' — Daily Pharmacy Alerts Digest (' . $today . ')',
            str_repeat('=', 60),
            '',
        ];
        $htmlParts = [
            '<div style="font-family:system-ui,Segoe UI,Arial,sans-serif;max-width:680px;color:#0f172a;">',
            '<h2 style="margin:0 0 8px;">' . htmlspecialchars($pharmacyName, ENT_QUOTES, 'UTF-8') . ' — Daily Alerts Digest</h2>',
            '<p style="margin:0 0 16px;color:#475569;">Date: ' . htmlspecialchars($today, ENT_QUOTES, 'UTF-8') . ' &bull; Total active alerts: <strong>' . $totalDigestItems . '</strong></p>',
        ];

        $catalog = notification_alert_types('all');
        foreach ($digestItems as $type => $items) {
            $heading = $catalog[$type]['label'] ?? notification_type_label($type);
            $textLines[] = strtoupper($heading) . ' (' . count($items) . ')';
            $textLines[] = str_repeat('-', 40);
            $htmlParts[] = '<h3 style="margin:16px 0 6px;font-size:15px;">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . ' (' . count($items) . ')</h3><ul style="margin:0 0 12px;padding-left:20px;">';

            foreach ($items as $it) {
                $textLines[] = ' * ' . $it['title'] . ' — ' . $it['message'];
                $htmlParts[] = '<li style="margin-bottom:4px;"><strong>' . htmlspecialchars($it['title'], ENT_QUOTES, 'UTF-8') . '</strong>: '
                    . htmlspecialchars($it['message'], ENT_QUOTES, 'UTF-8') . '</li>';
            }
            $textLines[] = '';
            $htmlParts[] = '</ul>';
        }
        $htmlParts[] = '<p style="margin-top:20px;font-size:12px;color:#64748b;">Sent automatically by Pharmacia DBMS scheduled alerts.</p></div>';

        $stats['email_digest']['attempted'] = true;
        $mailRes = send_pharmacy_email($conn, $recipient, $subject, implode("\n", $textLines), implode('', $htmlParts), $settings);
        $stats['email_digest']['sent'] = (bool)$mailRes['ok'];
        $stats['email_digest']['transport'] = (string)$mailRes['transport'];
        $stats['email_digest']['reason'] = $mailRes['ok'] ? 'sent' : (string)$mailRes['error'];

        if ($mailRes['ok']) {
            $stmtMarkDig = $conn->prepare(
                "INSERT INTO settings (setting_key, setting_value) VALUES ('last_digest_sent_date', ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            );
            if ($stmtMarkDig) {
                $stmtMarkDig->bind_param('s', $today);
                $stmtMarkDig->execute();
                $stmtMarkDig->close();
            }
        }
    }
}

$conn->close();

if ($jsonOut) {
    echo json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} else {
    echo "Pharmacia Daily Alerts ({$stats['date']})" . ($dryRun ? ' [DRY-RUN]' : '') . PHP_EOL;
    echo "  Created: {$stats['created']} | Skipped (deduplicated): {$stats['skipped_duplicate']}" . PHP_EOL;
    echo '  Breakdown: ' . json_encode($stats['by_type']) . PHP_EOL;
    echo '  Email Digest: ' . ($stats['email_digest']['sent'] ? 'SENT' : ('SKIPPED/FAILED (' . $stats['email_digest']['reason'] . ')')) . PHP_EOL;
}
exit(0);
