<?php
/**
 * Customer CRM & Retention Helpers (v2.10.0):
 * 1. Credit Sales ("Khata") ledger, limits, FIFO settlement & overdue tracking
 * 2. Chronic Refill schedules + WhatsApp (wa.me) & SMS deep-link builders
 * 3. Coupons & Promotions validator (percent / flat / bogo / free_item + scope & limits)
 * 4. Birthday & Anniversary auto-generated one-time personal coupons
 * 5. Family / Household shared loyalty pool + Tier earn multipliers + 12-month points expiry
 * 6. Cryptographic 32-char expiring public receipt share tokens
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/pharmacy_helpers.php';

// ----------------------------------------------------------------------------
// 1. WhatsApp & SMS Deep Links
// ----------------------------------------------------------------------------
function normalize_phone_digits(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) === 10) {
        return '91' . $digits;
    }
    return $digits;
}

function build_whatsapp_url(string $phone, string $message): string
{
    $digits = normalize_phone_digits($phone);
    if ($digits === '') {
        return 'https://wa.me/?text=' . rawurlencode($message);
    }
    return 'https://wa.me/' . $digits . '?text=' . rawurlencode($message);
}

function build_sms_url(string $phone, string $message): string
{
    $clean = preg_replace('/[^\d+]/', '', $phone) ?? '';
    return 'sms:' . $clean . '?body=' . rawurlencode($message);
}

// ----------------------------------------------------------------------------
// 2. Customer Credit Sales ("Khata")
// ----------------------------------------------------------------------------
function get_customer_credit_summary(mysqli $conn, int $cid, bool $forUpdate = false): array
{
    ensure_customer_crm_schema($conn);
    $lockSql = $forUpdate ? ' FOR UPDATE' : '';
    $stmtC = $conn->prepare('SELECT c_id, c_fname, c_lname, c_phno, credit_limit, credit_due_days FROM customer WHERE c_id = ? LIMIT 1' . $lockSql);
    $stmtC->bind_param('i', $cid);
    $stmtC->execute();
    $cust = $stmtC->get_result()->fetch_assoc();
    $stmtC->close();

    if (!$cust) {
        return [
            'exists' => false,
            'credit_limit' => 0.0,
            'credit_due_days' => 30,
            'current_due' => 0.0,
            'available_credit' => 0.0,
            'overdue_amt' => 0.0,
            'overdue_count' => 0,
        ];
    }

    $stmtSum = $conn->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN entry_type = 'Charge' THEN amount ELSE 0 END), 0.00) AS total_charges,
            COALESCE(SUM(CASE WHEN entry_type IN ('Payment', 'Adjustment') THEN amount ELSE 0 END), 0.00) AS total_payments,
            COALESCE(SUM(CASE WHEN entry_type = 'Charge' AND status IN ('Unpaid','Partial') AND due_date IS NOT NULL AND due_date < CURDATE() THEN GREATEST(0, amount - paid_amt) ELSE 0 END), 0.00) AS overdue_amt,
            COALESCE(SUM(CASE WHEN entry_type = 'Charge' AND status IN ('Unpaid','Partial') AND due_date IS NOT NULL AND due_date < CURDATE() THEN 1 ELSE 0 END), 0) AS overdue_cnt
         FROM customer_credit_entries
         WHERE c_id = ?"
    );
    $stmtSum->bind_param('i', $cid);
    $stmtSum->execute();
    $sRow = $stmtSum->get_result()->fetch_assoc();
    $stmtSum->close();

    $limit = round((float)$cust['credit_limit'], 2);
    $dueDays = max(1, (int)($cust['credit_due_days'] ?? 30));
    $charges = round((float)($sRow['total_charges'] ?? 0), 2);
    $payments = round((float)($sRow['total_payments'] ?? 0), 2);
    $currentDue = max(0.0, round($charges - $payments, 2));
    $avail = max(0.0, round($limit - $currentDue, 2));

    return [
        'exists' => true,
        'customer' => $cust,
        'credit_limit' => $limit,
        'credit_due_days' => $dueDays,
        'total_charges' => $charges,
        'total_payments' => $payments,
        'current_due' => $currentDue,
        'available_credit' => $avail,
        'overdue_amt' => round((float)($sRow['overdue_amt'] ?? 0), 2),
        'overdue_count' => (int)($sRow['overdue_cnt'] ?? 0),
    ];
}

function record_customer_credit_charge_tx(
    mysqli $conn,
    int $cid,
    int $saleId,
    float $amount,
    string $dueDate,
    string $createdBy,
    ?string $notes = null
): int {
    $amount = round($amount, 2);
    $noteVal = $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 255) : ('Credit sale on Invoice #' . $saleId);
    $stmt = $conn->prepare(
        "INSERT INTO customer_credit_entries (c_id, sale_id, entry_type, amount, payment_mode, due_date, paid_amt, status, notes, created_by)
         VALUES (?, ?, 'Charge', ?, 'Credit', ?, 0.00, 'Unpaid', ?, ?)"
    );
    $stmt->bind_param('iidsss', $cid, $saleId, $amount, $dueDate, $noteVal, $createdBy);
    $stmt->execute();
    $entryId = (int)$conn->insert_id;
    $stmt->close();
    return $entryId;
}

/**
 * Record a customer khata payment transactionally and FIFO-settle oldest open credit charges.
 */
function record_customer_khata_payment_tx(
    mysqli $conn,
    int $cid,
    float $amount,
    string $paymentMode,
    string $referenceNo,
    string $notes,
    string $createdBy
): array {
    $allowedModes = ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'];
    if (!in_array($paymentMode, $allowedModes, true)) {
        throw new RuntimeException('Invalid payment mode.');
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new RuntimeException('Payment amount must be greater than zero.');
    }

    $summary = get_customer_credit_summary($conn, $cid, true);
    if (!$summary['exists']) {
        throw new RuntimeException('Customer not found.');
    }
    if ($summary['current_due'] <= 0.005) {
        throw new RuntimeException('This customer has no outstanding credit dues.');
    }
    if ($amount > ($summary['current_due'] + 0.005)) {
        throw new RuntimeException('Payment amount (' . format_currency($amount) . ') cannot exceed current khata balance (' . format_currency($summary['current_due']) . ').');
    }

    // FIFO settle open charges
    $remaining = $amount;
    $stmtOpen = $conn->prepare(
        "SELECT entry_id, amount, paid_amt
         FROM customer_credit_entries
         WHERE c_id = ? AND entry_type = 'Charge' AND status IN ('Unpaid', 'Partial')
         ORDER BY COALESCE(due_date, DATE(created_at)) ASC, entry_id ASC
         FOR UPDATE"
    );
    $stmtOpen->bind_param('i', $cid);
    $stmtOpen->execute();
    $resOpen = $stmtOpen->get_result();
    $openRows = [];
    while ($r = $resOpen->fetch_assoc()) {
        $openRows[] = $r;
    }
    $stmtOpen->close();

    $stmtUpd = $conn->prepare('UPDATE customer_credit_entries SET paid_amt = ?, status = ? WHERE entry_id = ?');
    $settledCount = 0;
    foreach ($openRows as $or) {
        if ($remaining <= 0.005) {
            break;
        }
        $chAmt = round((float)$or['amount'], 2);
        $chPaid = round((float)$or['paid_amt'], 2);
        $chBal = max(0.0, round($chAmt - $chPaid, 2));
        if ($chBal <= 0.005) {
            continue;
        }
        $apply = min($remaining, $chBal);
        $newPaid = round($chPaid + $apply, 2);
        $newStatus = ($newPaid >= ($chAmt - 0.005)) ? 'Paid' : 'Partial';
        $eid = (int)$or['entry_id'];
        $stmtUpd->bind_param('dsi', $newPaid, $newStatus, $eid);
        $stmtUpd->execute();
        $remaining = round($remaining - $apply, 2);
        $settledCount++;
    }
    $stmtUpd->close();

    $refParam = trim($referenceNo) !== '' ? mb_substr(trim($referenceNo), 0, 100) : null;
    $noteParam = trim($notes) !== '' ? mb_substr(trim($notes), 0, 255) : 'Khata payment received';
    $stmtIns = $conn->prepare(
        "INSERT INTO customer_credit_entries (c_id, sale_id, entry_type, amount, payment_mode, reference_no, due_date, paid_amt, status, notes, created_by)
         VALUES (?, NULL, 'Payment', ?, ?, ?, NULL, ?, 'Settled', ?, ?)"
    );
    $stmtIns->bind_param('idssdss', $cid, $amount, $paymentMode, $refParam, $amount, $noteParam, $createdBy);
    $stmtIns->execute();
    $payEntryId = (int)$conn->insert_id;
    $stmtIns->close();

    $newDue = max(0.0, round($summary['current_due'] - $amount, 2));
    return [
        'entry_id' => $payEntryId,
        'c_id' => $cid,
        'amount' => $amount,
        'settled_charges' => $settledCount,
        'remaining_due' => $newDue,
    ];
}

function build_customer_khata_ledger(mysqli $conn, int $cid): array
{
    ensure_customer_crm_schema($conn);
    $summary = get_customer_credit_summary($conn, $cid);
    if (!$summary['exists']) {
        return ['summary' => $summary, 'entries' => []];
    }
    $stmt = $conn->prepare(
        'SELECT entry_id, c_id, sale_id, entry_type, amount, payment_mode, reference_no, due_date, paid_amt, status, notes, created_by, created_at
         FROM customer_credit_entries
         WHERE c_id = ?
         ORDER BY created_at ASC, entry_id ASC'
    );
    $stmt->bind_param('i', $cid);
    $stmt->execute();
    $res = $stmt->get_result();
    $entries = [];
    $running = 0.0;
    while ($r = $res->fetch_assoc()) {
        $amt = round((float)$r['amount'], 2);
        if ($r['entry_type'] === 'Charge') {
            $running = round($running + $amt, 2);
            $r['debit'] = $amt;
            $r['credit'] = 0.0;
        } else {
            $running = round($running - $amt, 2);
            $r['debit'] = 0.0;
            $r['credit'] = $amt;
        }
        $r['running_balance'] = $running;
        $entries[] = $r;
    }
    $stmt->close();

    return ['summary' => $summary, 'entries' => $entries];
}

function get_overdue_khata_customers(mysqli $conn): array
{
    ensure_customer_crm_schema($conn);
    $rows = [];
    $sql = "SELECT c.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno, c.credit_limit,
                   COUNT(e.entry_id) AS overdue_bills,
                   MIN(e.due_date) AS oldest_due_date,
                   DATEDIFF(CURDATE(), MIN(e.due_date)) AS max_days_overdue,
                   ROUND(SUM(GREATEST(0, e.amount - e.paid_amt)), 2) AS overdue_amount
            FROM customer_credit_entries e
            INNER JOIN customer c ON c.c_id = e.c_id
            WHERE e.entry_type = 'Charge'
              AND e.status IN ('Unpaid', 'Partial')
              AND e.due_date IS NOT NULL
              AND e.due_date < CURDATE()
            GROUP BY c.c_id, c.c_fname, c.c_lname, c.c_phno, c.credit_limit
            HAVING overdue_amount > 0
            ORDER BY max_days_overdue DESC, overdue_amount DESC";
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $res->free();
    }
    return $rows;
}

// ----------------------------------------------------------------------------
// 3. Chronic Refill Reminders
// ----------------------------------------------------------------------------
function create_chronic_refill_schedules_tx(
    mysqli $conn,
    int $cid,
    int $saleId,
    array $items,
    int $intervalDays,
    string $createdBy,
    string $notes = ''
): int {
    $intervalDays = max(7, min(180, $intervalDays));
    $today = date('Y-m-d');
    $nextDue = date('Y-m-d', strtotime('+' . $intervalDays . ' days'));
    $noteParam = trim($notes) !== '' ? mb_substr(trim($notes), 0, 255) : null;

    $stmt = $conn->prepare(
        "INSERT INTO chronic_refills (c_id, sale_id, med_id, med_name, qty, interval_days, last_filled_date, next_due_date, status, notes, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?, ?)"
    );
    $created = 0;
    foreach ($items as $it) {
        $mid = (int)($it['med_id'] ?? 0);
        $qty = max(1, (int)($it['sale_qty'] ?? 1));
        $mname = mb_substr((string)($it['med_name'] ?? ('Medicine #' . $mid)), 0, 120);
        if ($mid <= 0) {
            continue;
        }
        $stmt->bind_param('iiisiissss', $cid, $saleId, $mid, $mname, $qty, $intervalDays, $today, $nextDue, $noteParam, $createdBy);
        $stmt->execute();
        $created++;
    }
    $stmt->close();
    return $created;
}

function get_refills_due_window(mysqli $conn, int $daysAhead = 7): array
{
    ensure_customer_crm_schema($conn);
    $daysAhead = max(0, min(90, $daysAhead));
    $rows = [];
    $stmt = $conn->prepare(
        "SELECT r.*, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno, c.c_mail,
                DATEDIFF(r.next_due_date, CURDATE()) AS days_until_due
         FROM chronic_refills r
         INNER JOIN customer c ON c.c_id = r.c_id
         WHERE r.status = 'Active'
           AND r.next_due_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
         ORDER BY r.next_due_date ASC, r.refill_id ASC"
    );
    if ($stmt) {
        $stmt->bind_param('i', $daysAhead);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
    }
    return $rows;
}

// ----------------------------------------------------------------------------
// 4. Coupons & Promotions Engine
// ----------------------------------------------------------------------------
function allowed_promo_types(): array
{
    return ['percent', 'flat', 'bogo', 'free_item'];
}

function allowed_promo_scopes(): array
{
    return ['all', 'category', 'medicine'];
}

/**
 * Validate and evaluate a coupon code against a customer & cart items.
 * Returns ['ok' => bool, 'error' => string, 'promo' => array, 'discount_amt' => float, 'free_item_note' => ?string, 'summary' => string]
 */
function evaluate_promotion_code(
    mysqli $conn,
    string $rawCode,
    int $cid,
    array $items,
    bool $forUpdate = false
): array {
    ensure_customer_crm_schema($conn);
    $code = strtoupper(trim($rawCode));
    if ($code === '') {
        return ['ok' => false, 'error' => 'Please enter a coupon code.'];
    }

    $lockSql = $forUpdate ? ' FOR UPDATE' : '';
    $stmt = $conn->prepare(
        'SELECT p.*, m.med_name AS free_med_name, m.med_price AS free_med_price
         FROM promotions p
         LEFT JOIN meds m ON m.med_id = p.free_med_id
         WHERE UPPER(p.code) = ?
         LIMIT 1' . $lockSql
    );
    $stmt->bind_param('s', $code);
    $stmt->execute();
    $promo = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$promo) {
        return ['ok' => false, 'error' => 'Coupon code "' . $code . '" was not found.'];
    }
    if ((int)$promo['is_active'] !== 1) {
        return ['ok' => false, 'error' => 'Coupon "' . $code . '" is currently inactive.'];
    }
    $today = date('Y-m-d');
    if ($today < (string)$promo['valid_from'] || $today > (string)$promo['valid_to']) {
        return ['ok' => false, 'error' => 'Coupon "' . $code . '" is expired or not valid today (' . $promo['valid_from'] . ' to ' . $promo['valid_to'] . ').'];
    }
    if (!empty($promo['target_customer_id']) && (int)$promo['target_customer_id'] !== $cid) {
        return ['ok' => false, 'error' => 'Coupon "' . $code . '" is a personal offer assigned to another customer.'];
    }
    if ($promo['max_uses'] !== null && (int)$promo['used_count'] >= (int)$promo['max_uses']) {
        return ['ok' => false, 'error' => 'Coupon "' . $code . '" has reached its maximum usage limit.'];
    }

    $perCustLimit = max(1, (int)$promo['per_customer_limit']);
    $stmtUse = $conn->prepare('SELECT COUNT(*) AS cnt FROM promotion_redemptions WHERE promo_id = ? AND c_id = ?');
    $pid = (int)$promo['promo_id'];
    $stmtUse->bind_param('ii', $pid, $cid);
    $stmtUse->execute();
    $custUsed = (int)($stmtUse->get_result()->fetch_assoc()['cnt'] ?? 0);
    $stmtUse->close();
    if ($custUsed >= $perCustLimit) {
        return ['ok' => false, 'error' => 'Customer has already used coupon "' . $code . '" the maximum allowed times (' . $perCustLimit . ').'];
    }

    $cartSubtotal = 0.0;
    $eligibleSubtotal = 0.0;
    $eligibleItems = [];
    $scopeType = (string)$promo['scope_type'];
    $scopeVal = trim((string)$promo['scope_value']);

    // Ensure items have category metadata if scope_type == 'category'
    $medCatMap = [];
    if ($scopeType === 'category' && !empty($items)) {
        $ids = array_values(array_unique(array_map(fn ($it) => (int)($it['med_id'] ?? 0), $items)));
        $ids = array_filter($ids, fn ($x) => $x > 0);
        if (!empty($ids)) {
            $inSql = implode(',', array_map('intval', $ids));
            if ($resCat = $conn->query("SELECT med_id, category FROM meds WHERE med_id IN ($inSql)")) {
                while ($cr = $resCat->fetch_assoc()) {
                    $medCatMap[(int)$cr['med_id']] = (string)$cr['category'];
                }
                $resCat->free();
            }
        }
    }

    foreach ($items as $it) {
        $lineTot = round((float)($it['tot_price'] ?? 0), 2);
        $cartSubtotal = round($cartSubtotal + $lineTot, 2);
        $mid = (int)($it['med_id'] ?? 0);
        $cat = (string)($it['category'] ?? ($medCatMap[$mid] ?? ''));

        $matches = false;
        if ($scopeType === 'all') {
            $matches = true;
        } elseif ($scopeType === 'category') {
            $matches = strcasecmp($cat, $scopeVal) === 0;
        } elseif ($scopeType === 'medicine') {
            $matches = ($mid === (int)$scopeVal);
        }
        if ($matches) {
            $eligibleSubtotal = round($eligibleSubtotal + $lineTot, 2);
            $eligibleItems[] = $it;
        }
    }

    $minCart = round((float)$promo['min_cart_value'], 2);
    if ($cartSubtotal < ($minCart - 0.005)) {
        return ['ok' => false, 'error' => 'Coupon "' . $code . '" requires a minimum cart value of ' . format_currency($minCart) . '.'];
    }
    if (empty($eligibleItems)) {
        return ['ok' => false, 'error' => 'No items in the cart qualify for coupon "' . $code . '" (' . $scopeType . ': ' . $scopeVal . ').'];
    }

    $type = (string)$promo['promo_type'];
    $val = round((float)$promo['discount_value'], 2);
    $discountAmt = 0.0;
    $freeItemNote = null;
    $summary = $promo['code'] . ' — ' . $promo['name'];

    if ($type === 'percent') {
        $pct = max(0.0, min(100.0, $val));
        $discountAmt = min($eligibleSubtotal, round(($eligibleSubtotal * $pct) / 100.0, 2));
        $summary = $promo['code'] . ' (' . rtrim(rtrim(number_format($pct, 2), '0'), '.') . '% off)';
    } elseif ($type === 'flat') {
        $discountAmt = min($eligibleSubtotal, max(0.0, $val));
        $summary = $promo['code'] . ' (Flat ' . format_currency($discountAmt) . ' off)';
    } elseif ($type === 'bogo') {
        $bogoDisc = 0.0;
        foreach ($eligibleItems as $ei) {
            $qty = (int)($ei['sale_qty'] ?? 0);
            if ($qty >= 2) {
                $freeUnits = (int)floor($qty / 2);
                $unitPrice = $qty > 0 ? ((float)$ei['tot_price'] / $qty) : (float)($ei['unit_price'] ?? 0);
                $bogoDisc = round($bogoDisc + ($freeUnits * $unitPrice), 2);
            }
        }
        if ($bogoDisc <= 0.0) {
            return ['ok' => false, 'error' => 'BOGO coupon "' . $code . '" requires at least 2 units of an eligible item in the cart.'];
        }
        $discountAmt = min($eligibleSubtotal, $bogoDisc);
        $summary = $promo['code'] . ' (Buy 1 Get 1 Free — saved ' . format_currency($discountAmt) . ')';
    } elseif ($type === 'free_item') {
        $freeMid = (int)($promo['free_med_id'] ?? 0);
        $freeQty = max(1, (int)($promo['free_qty'] ?? 1));
        $freeName = (string)($promo['free_med_name'] ?? ('Item #' . $freeMid));
        // If free item is already in cart, discount its value; otherwise note complimentary handover
        $matchedInCart = false;
        foreach ($items as $ci) {
            if ($freeMid > 0 && (int)$ci['med_id'] === $freeMid) {
                $qty = max(1, (int)$ci['sale_qty']);
                $unitPrice = (float)$ci['tot_price'] / $qty;
                $unitsToDiscount = min($qty, $freeQty);
                $discountAmt = round($unitsToDiscount * $unitPrice, 2);
                $matchedInCart = true;
                break;
            }
        }
        $freeItemNote = $matchedInCart
            ? ('Free item discounted in bill: ' . $freeName . ' x ' . $freeQty)
            : ('Complimentary free item: ' . $freeName . ' x ' . $freeQty);
        $summary = $promo['code'] . ' (' . $freeItemNote . ')';
    }

    return [
        'ok' => true,
        'promo' => $promo,
        'discount_amt' => round($discountAmt, 2),
        'free_item_note' => $freeItemNote,
        'summary' => mb_substr($summary, 0, 255),
    ];
}

function record_promotion_redemption_tx(
    mysqli $conn,
    int $promoId,
    int $saleId,
    int $cid,
    float $discountAmt,
    ?string $freeItemNote = null
): void {
    $ins = $conn->prepare(
        'INSERT INTO promotion_redemptions (promo_id, sale_id, c_id, discount_amt, free_item_note) VALUES (?, ?, ?, ?, ?)'
    );
    $ins->bind_param('iiids', $promoId, $saleId, $cid, $discountAmt, $freeItemNote);
    $ins->execute();
    $ins->close();

    $upd = $conn->prepare('UPDATE promotions SET used_count = used_count + 1 WHERE promo_id = ?');
    $upd->bind_param('i', $promoId);
    $upd->execute();
    $upd->close();
}

// ----------------------------------------------------------------------------
// 5. Birthday & Anniversary Auto-Generated One-Time Coupons
// ----------------------------------------------------------------------------
function ensure_celebration_coupons(mysqli $conn, int $windowDays = 7): array
{
    ensure_customer_crm_schema($conn);
    $today = new DateTimeImmutable(date('Y-m-d'));
    $year = (int)$today->format('Y');
    $offers = [];

    $res = $conn->query(
        'SELECT c_id, c_fname, c_lname, c_phno, date_of_birth, anniversary_date
         FROM customer
         WHERE date_of_birth IS NOT NULL OR anniversary_date IS NOT NULL'
    );
    if (!$res) {
        return [];
    }

    $stmtFind = $conn->prepare('SELECT promo_id, code, used_count, valid_to, discount_value FROM promotions WHERE code = ? LIMIT 1');
    $stmtIns = $conn->prepare(
        "INSERT IGNORE INTO promotions
         (code, name, promo_type, discount_value, min_cart_value, scope_type, scope_value, valid_from, valid_to, max_uses, per_customer_limit, used_count, is_active, target_customer_id, occasion_type, created_by)
         VALUES (?, ?, 'percent', ?, ?, 'all', '', ?, ?, 1, 1, 0, 1, ?, ?, 'system')"
    );

    while ($c = $res->fetch_assoc()) {
        $cid = (int)$c['c_id'];
        $fullName = trim($c['c_fname'] . ' ' . $c['c_lname']);
        $events = [];
        if (!empty($c['date_of_birth']) && valid_iso_date((string)$c['date_of_birth'])) {
            $events[] = ['type' => 'birthday', 'prefix' => 'BDAY', 'date' => (string)$c['date_of_birth'], 'pct' => 10.0, 'min' => 100.0, 'label' => 'Birthday'];
        }
        if (!empty($c['anniversary_date']) && valid_iso_date((string)$c['anniversary_date'])) {
            $events[] = ['type' => 'anniversary', 'prefix' => 'ANNIV', 'date' => (string)$c['anniversary_date'], 'pct' => 15.0, 'min' => 150.0, 'label' => 'Anniversary'];
        }

        foreach ($events as $ev) {
            $md = substr($ev['date'], 5, 5); // MM-DD
            if ($md === '02-29' && !checkdate(2, 29, $year)) {
                $md = '02-28';
            }
            $occDateStr = sprintf('%04d-%s', $year, $md);
            try {
                $occDate = new DateTimeImmutable($occDateStr);
            } catch (Throwable $e) {
                continue;
            }
            $diffDays = (int)$today->diff($occDate)->format('%r%a');
            // Handle year-end wrap (e.g., Dec 31 -> Jan 2)
            if ($diffDays < -300) {
                $occDate = new DateTimeImmutable(sprintf('%04d-%s', $year + 1, $md));
                $diffDays = (int)$today->diff($occDate)->format('%r%a');
            }
            if ($diffDays < -1 || $diffDays > $windowDays) {
                continue;
            }

            $occYear = (int)$occDate->format('Y');
            $code = $ev['prefix'] . '-' . $cid . '-' . $occYear;
            $validFrom = $today->format('Y-m-d');
            $validTo = $occDate->modify('+14 days')->format('Y-m-d');
            $promoName = $ev['label'] . ' Special (' . (int)$ev['pct'] . '% Off) — ' . $fullName;

            $stmtFind->bind_param('s', $code);
            $stmtFind->execute();
            $existing = $stmtFind->get_result()->fetch_assoc();
            if (!$existing) {
                $stmtIns->bind_param('ssddssis', $code, $promoName, $ev['pct'], $ev['min'], $validFrom, $validTo, $cid, $ev['type']);
                $stmtIns->execute();
                $usedCount = 0;
            } else {
                $usedCount = (int)$existing['used_count'];
                $validTo = (string)$existing['valid_to'];
            }

            $offers[] = [
                'c_id' => $cid,
                'customer_name' => $fullName,
                'c_phno' => (string)$c['c_phno'],
                'occasion' => $ev['label'],
                'occasion_type' => $ev['type'],
                'occasion_date' => $occDate->format('Y-m-d'),
                'days_away' => $diffDays,
                'code' => $code,
                'discount_pct' => $ev['pct'],
                'valid_to' => $validTo,
                'is_used' => $usedCount >= 1,
            ];
        }
    }

    $stmtFind->close();
    $stmtIns->close();
    $res->free();

    usort($offers, fn ($a, $b) => $a['days_away'] <=> $b['days_away']);
    return $offers;
}

// ----------------------------------------------------------------------------
// 6. Family Accounts, Tier Multipliers & 12-Month Points Expiry
// ----------------------------------------------------------------------------
function expire_old_loyalty_points(mysqli $conn): int
{
    ensure_customer_crm_schema($conn);
    $res = $conn->query(
        "SELECT tx_id, c_id, remaining_points, expires_at
         FROM loyalty_transactions
         WHERE tx_type IN ('Earn', 'Adjust')
           AND is_expired = 0
           AND remaining_points > 0
           AND expires_at IS NOT NULL
           AND expires_at < CURDATE()"
    );
    if (!$res) {
        return 0;
    }
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $res->free();
    if (empty($rows)) {
        return 0;
    }

    $totalExpired = 0;
    $conn->begin_transaction();
    try {
        $stmtMark = $conn->prepare('UPDATE loyalty_transactions SET remaining_points = 0, is_expired = 1 WHERE tx_id = ? AND is_expired = 0');
        $stmtCust = $conn->prepare('UPDATE customer SET loyalty_points = GREATEST(0, loyalty_points - ?) WHERE c_id = ?');
        $stmtIns = $conn->prepare(
            "INSERT INTO loyalty_transactions (c_id, sale_id, tx_type, points, remaining_points, expires_at, is_expired, description)
             VALUES (?, NULL, 'Expire', ?, 0, NULL, 1, ?)"
        );
        foreach ($rows as $r) {
            $txId = (int)$r['tx_id'];
            $cid = (int)$r['c_id'];
            $rem = (int)$r['remaining_points'];
            if ($rem <= 0) {
                continue;
            }
            $stmtMark->bind_param('i', $txId);
            $stmtMark->execute();
            if ($stmtMark->affected_rows > 0) {
                $stmtCust->bind_param('ii', $rem, $cid);
                $stmtCust->execute();
                $neg = -$rem;
                $desc = 'Expired 12-month loyalty lot #' . $txId . ' (expired ' . $r['expires_at'] . ')';
                $stmtIns->bind_param('iis', $cid, $neg, $desc);
                $stmtIns->execute();
                $totalExpired += $rem;
            }
        }
        $stmtMark->close();
        $stmtCust->close();
        $stmtIns->close();
        $conn->commit();
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignore) {
        }
        return 0;
    }

    return $totalExpired;
}

function get_customer_loyalty_context(mysqli $conn, int $cid, bool $runExpiry = true): array
{
    ensure_customer_crm_schema($conn);
    if ($runExpiry) {
        expire_old_loyalty_points($conn);
    }

    $stmt = $conn->prepare(
        'SELECT c.c_id, c.loyalty_points, c.family_id, fg.family_name
         FROM customer c
         LEFT JOIN family_groups fg ON fg.family_id = c.family_id
         WHERE c.c_id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $cid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return [
            'individual_points' => 0,
            'pooled_points' => 0,
            'family_id' => null,
            'family_name' => null,
            'member_ids' => [$cid],
            'tier' => loyalty_tier(0),
        ];
    }

    $indivPts = max(0, (int)$row['loyalty_points']);
    $familyId = !empty($row['family_id']) ? (int)$row['family_id'] : null;
    $familyName = $row['family_name'] ? (string)$row['family_name'] : null;
    $memberIds = [$cid];
    $pooledPts = $indivPts;

    if ($familyId !== null) {
        $stmtFam = $conn->prepare('SELECT c_id, loyalty_points FROM customer WHERE family_id = ? ORDER BY c_id ASC');
        $stmtFam->bind_param('i', $familyId);
        $stmtFam->execute();
        $resF = $stmtFam->get_result();
        $memberIds = [];
        $pooledPts = 0;
        while ($fr = $resF->fetch_assoc()) {
            $memberIds[] = (int)$fr['c_id'];
            $pooledPts += max(0, (int)$fr['loyalty_points']);
        }
        $stmtFam->close();
    }

    return [
        'individual_points' => $indivPts,
        'pooled_points' => $pooledPts,
        'family_id' => $familyId,
        'family_name' => $familyName,
        'member_ids' => $memberIds,
        'tier' => loyalty_tier($pooledPts),
    ];
}

/**
 * Redeem points FIFO across the customer's (or shared family household's) unexpired lots.
 * Call inside an active transaction.
 */
function redeem_loyalty_points_fifo_tx(mysqli $conn, int $cid, int $saleId, int $pointsToRedeem): void
{
    if ($pointsToRedeem <= 0) {
        return;
    }
    $ctx = get_customer_loyalty_context($conn, $cid, false);
    $memberIds = $ctx['member_ids'];
    if (empty($memberIds)) {
        $memberIds = [$cid];
    }
    $inSql = implode(',', array_map('intval', $memberIds));

    // Lock member balances
    $conn->query("SELECT c_id, loyalty_points FROM customer WHERE c_id IN ($inSql) FOR UPDATE");

    // Deduct FIFO from oldest unexpired Earn/Adjust lots
    $resLots = $conn->query(
        "SELECT tx_id, c_id, remaining_points
         FROM loyalty_transactions
         WHERE c_id IN ($inSql)
           AND tx_type IN ('Earn', 'Adjust')
           AND is_expired = 0
           AND remaining_points > 0
           AND (expires_at IS NULL OR expires_at >= CURDATE())
         ORDER BY COALESCE(expires_at, '9999-12-31') ASC, tx_id ASC
         FOR UPDATE"
    );

    $remToTake = $pointsToRedeem;
    $deductPerMember = [];
    $stmtUpdLot = $conn->prepare('UPDATE loyalty_transactions SET remaining_points = ? WHERE tx_id = ?');
    if ($resLots) {
        while ($lot = $resLots->fetch_assoc()) {
            if ($remToTake <= 0) {
                break;
            }
            $lotRem = (int)$lot['remaining_points'];
            $take = min($remToTake, $lotRem);
            $newRem = $lotRem - $take;
            $lotTxId = (int)$lot['tx_id'];
            $stmtUpdLot->bind_param('ii', $newRem, $lotTxId);
            $stmtUpdLot->execute();

            $mcid = (int)$lot['c_id'];
            $deductPerMember[$mcid] = ($deductPerMember[$mcid] ?? 0) + $take;
            $remToTake -= $take;
        }
        $resLots->free();
    }
    $stmtUpdLot->close();

    // If legacy customer points exist without lot rows, deduct remaining directly from members starting with $cid
    if ($remToTake > 0) {
        $orderedMembers = array_values(array_unique(array_merge([$cid], $memberIds)));
        foreach ($orderedMembers as $mcid) {
            if ($remToTake <= 0) {
                break;
            }
            $stmtBal = $conn->prepare('SELECT loyalty_points FROM customer WHERE c_id = ? LIMIT 1');
            $stmtBal->bind_param('i', $mcid);
            $stmtBal->execute();
            $bal = (int)($stmtBal->get_result()->fetch_assoc()['loyalty_points'] ?? 0);
            $stmtBal->close();
            $already = (int)($deductPerMember[$mcid] ?? 0);
            $avail = max(0, $bal - $already);
            if ($avail > 0) {
                $take = min($remToTake, $avail);
                $deductPerMember[$mcid] = $already + $take;
                $remToTake -= $take;
            }
        }
    }

    $stmtUpdCust = $conn->prepare('UPDATE customer SET loyalty_points = GREATEST(0, loyalty_points - ?) WHERE c_id = ?');
    $stmtInsRed = $conn->prepare(
        "INSERT INTO loyalty_transactions (c_id, sale_id, tx_type, points, remaining_points, expires_at, is_expired, description)
         VALUES (?, ?, 'Redeem', ?, 0, NULL, 0, ?)"
    );
    foreach ($deductPerMember as $mcid => $taken) {
        if ($taken <= 0) {
            continue;
        }
        $stmtUpdCust->bind_param('ii', $taken, $mcid);
        $stmtUpdCust->execute();
        $neg = -$taken;
        $desc = ($mcid === $cid)
            ? ('Redeemed on Invoice #' . $saleId)
            : ('Family pool redeemed on Invoice #' . $saleId . ' by Customer #' . $cid);
        $stmtInsRed->bind_param('iiis', $mcid, $saleId, $neg, $desc);
        $stmtInsRed->execute();
    }
    $stmtUpdCust->close();
    $stmtInsRed->close();
}

function earn_loyalty_points_tx(mysqli $conn, int $cid, int $saleId, int $pointsEarned, string $tierLabel, float $multiplier): void
{
    if ($pointsEarned <= 0) {
        return;
    }
    $upd = $conn->prepare('UPDATE customer SET loyalty_points = loyalty_points + ? WHERE c_id = ?');
    $upd->bind_param('ii', $pointsEarned, $cid);
    $upd->execute();
    $upd->close();

    $expDate = date('Y-m-d', strtotime('+12 months'));
    $desc = 'Points earned on Invoice #' . $saleId . ' (' . $tierLabel . ' ' . rtrim(rtrim(number_format($multiplier, 2), '0'), '.') . 'x)';
    $ins = $conn->prepare(
        "INSERT INTO loyalty_transactions (c_id, sale_id, tx_type, points, remaining_points, expires_at, is_expired, description)
         VALUES (?, ?, 'Earn', ?, ?, ?, 0, ?)"
    );
    $ins->bind_param('iiiiss', $cid, $saleId, $pointsEarned, $pointsEarned, $expDate, $desc);
    $ins->execute();
    $ins->close();
}

function get_loyalty_points_expiring_soon(mysqli $conn, int $daysAhead = 60): array
{
    ensure_customer_crm_schema($conn);
    $daysAhead = max(1, min(365, $daysAhead));
    $rows = [];
    $stmt = $conn->prepare(
        "SELECT lt.tx_id, lt.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno,
                lt.remaining_points, lt.expires_at, DATEDIFF(lt.expires_at, CURDATE()) AS days_left, lt.description
         FROM loyalty_transactions lt
         INNER JOIN customer c ON c.c_id = lt.c_id
         WHERE lt.tx_type IN ('Earn', 'Adjust')
           AND lt.is_expired = 0
           AND lt.remaining_points > 0
           AND lt.expires_at IS NOT NULL
           AND lt.expires_at >= CURDATE()
           AND lt.expires_at <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
         ORDER BY lt.expires_at ASC, lt.tx_id ASC"
    );
    if ($stmt) {
        $stmt->bind_param('i', $daysAhead);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $stmt->close();
    }
    return $rows;
}

// ----------------------------------------------------------------------------
// 7. Shareable Public Invoice Receipt Tokens (32-char CSPRNG hex, expiring)
// ----------------------------------------------------------------------------
function generate_invoice_share_token(mysqli $conn, int $saleId, string $createdBy, int $expiryHours = 168): array
{
    ensure_customer_crm_schema($conn);
    $expiryHours = max(1, min(24 * 90, $expiryHours));
    $token = bin2hex(random_bytes(16)); // 32-char hex string
    $expiresAt = date('Y-m-d H:i:s', time() + ($expiryHours * 3600));

    $stmt = $conn->prepare(
        'INSERT INTO invoice_share_tokens (sale_id, token, expires_at, created_by) VALUES (?, ?, ?, ?)'
    );
    $stmt->bind_param('isss', $saleId, $token, $expiresAt, $createdBy);
    $stmt->execute();
    $tokenId = (int)$conn->insert_id;
    $stmt->close();

    return [
        'token_id' => $tokenId,
        'sale_id' => $saleId,
        'token' => $token,
        'expires_at' => $expiresAt,
    ];
}

function get_latest_valid_share_token(mysqli $conn, int $saleId): ?array
{
    ensure_customer_crm_schema($conn);
    $stmt = $conn->prepare(
        'SELECT token_id, sale_id, token, expires_at, view_count, created_at
         FROM invoice_share_tokens
         WHERE sale_id = ? AND expires_at > NOW()
         ORDER BY token_id DESC
         LIMIT 1'
    );
    $stmt->bind_param('i', $saleId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function lookup_public_receipt_token(mysqli $conn, string $rawToken): array
{
    ensure_customer_crm_schema($conn);
    $token = trim($rawToken);
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return ['status' => 'invalid', 'row' => null];
    }

    $stmt = $conn->prepare(
        'SELECT token_id, sale_id, token, expires_at, view_count
         FROM invoice_share_tokens
         WHERE token = ?
         LIMIT 1'
    );
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || !hash_equals((string)$row['token'], $token)) {
        return ['status' => 'invalid', 'row' => null];
    }

    if (strtotime((string)$row['expires_at']) <= time()) {
        return ['status' => 'expired', 'row' => $row];
    }

    return ['status' => 'valid', 'row' => $row];
}
