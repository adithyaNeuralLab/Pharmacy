<?php
/**
 * Stock Control Domain Helpers:
 * - Stock adjustment reason codes & transactional approval/application (`meds`, `med_batches`, `batch_location_stock`)
 * - Multi-location stock transfer execution (keeps total stock strictly constant)
 * - Chronological stock ledger builder with running balance reconciling to `meds.med_qty`
 * - Pure-SVG ISO/IEC 15420 EAN-13 barcode generator (zero external dependencies)
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/pharmacy_helpers.php';

function stock_adjustment_reasons(): array
{
    return [
        'damage' => ['label' => 'Damage / Breakage', 'sign' => -1, 'badge' => 'badge-danger'],
        'theft' => ['label' => 'Theft / Shrinkage', 'sign' => -1, 'badge' => 'badge-danger'],
        'expired_writeoff' => ['label' => 'Expired Write-Off', 'sign' => -1, 'badge' => 'badge-warning'],
        'sample' => ['label' => 'Physician / Free Sample', 'sign' => -1, 'badge' => 'badge-info'],
        'found_stock' => ['label' => 'Found Stock (Surplus)', 'sign' => 1, 'badge' => 'badge-success'],
        'stocktake_variance' => ['label' => 'Stocktake Variance', 'sign' => 0, 'badge' => 'badge-neutral'],
    ];
}

function stock_adjustment_reason_label(string $code): string
{
    $reasons = stock_adjustment_reasons();
    return $reasons[$code]['label'] ?? ucfirst(str_replace('_', ' ', $code));
}

function stock_adjustment_reason_badge(string $code): string
{
    $reasons = stock_adjustment_reasons();
    return $reasons[$code]['badge'] ?? 'badge-neutral';
}

/**
 * Resolve default location ID for a medicine (Cold Storage = 3 for Cold Chain, else Main Counter = 1).
 */
function default_location_id_for_med(mysqli $conn, int $medId): int
{
    $stmt = $conn->prepare('SELECT storage_category FROM meds WHERE med_id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $medId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row && ($row['storage_category'] ?? '') === 'Cold Chain') {
            return 3;
        }
    }
    return 1;
}

/**
 * Adjust `batch_location_stock` when a batch's total stock changes (called inside an active transaction).
 */
function sync_batch_location_delta(mysqli $conn, int $batchId, int $medId, int $delta, ?int $preferredLocationId = null): void
{
    if ($batchId <= 0 || $delta === 0) {
        return;
    }

    // Ensure the batch has at least one location row
    $locId = ($preferredLocationId !== null && $preferredLocationId > 0)
        ? $preferredLocationId
        : default_location_id_for_med($conn, $medId);

    if ($delta > 0) {
        $stmtUp = $conn->prepare(
            'INSERT INTO batch_location_stock (batch_id, location_id, qty) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)'
        );
        if ($stmtUp) {
            $stmtUp->bind_param('iii', $batchId, $locId, $delta);
            $stmtUp->execute();
            $stmtUp->close();
        }
        return;
    }

    // Deduct starting from preferred location, spilling over to other locations holding this batch
    $remaining = abs($delta);
    $stmtRows = $conn->prepare(
        'SELECT location_id, qty FROM batch_location_stock
         WHERE batch_id = ? AND qty > 0
         ORDER BY (location_id = ?) DESC, qty DESC
         FOR UPDATE'
    );
    if (!$stmtRows) {
        return;
    }
    $stmtRows->bind_param('ii', $batchId, $locId);
    $stmtRows->execute();
    $res = $stmtRows->get_result();
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $stmtRows->close();

    foreach ($rows as $r) {
        if ($remaining <= 0) {
            break;
        }
        $take = min($remaining, (int)$r['qty']);
        $lid = (int)$r['location_id'];
        $upd = $conn->prepare('UPDATE batch_location_stock SET qty = GREATEST(0, qty - ?) WHERE batch_id = ? AND location_id = ?');
        if ($upd) {
            $upd->bind_param('iii', $take, $batchId, $lid);
            $upd->execute();
            $upd->close();
        }
        $remaining -= $take;
    }
}

/**
 * Apply an adjustment's stock delta to `meds`, `med_batches`, and `batch_location_stock`,
 * marking `stock_adjustments.status = 'Approved'`. Must be called inside an active transaction.
 */
function apply_stock_adjustment_tx(mysqli $conn, int $adjId, string $approverLabel): array
{
    $stmtAdj = $conn->prepare(
        'SELECT adj_id, med_id, batch_id, batch_no, location_id, reason_code, qty_change, unit_cost, value_impact, status
         FROM stock_adjustments
         WHERE adj_id = ?
         LIMIT 1 FOR UPDATE'
    );
    if (!$stmtAdj) {
        throw new RuntimeException('Unable to lock stock adjustment record.');
    }
    $stmtAdj->bind_param('i', $adjId);
    $stmtAdj->execute();
    $adj = $stmtAdj->get_result()->fetch_assoc();
    $stmtAdj->close();

    if (!$adj) {
        throw new RuntimeException('Stock adjustment #' . $adjId . ' was not found.');
    }
    if ((string)$adj['status'] !== 'Pending') {
        throw new RuntimeException('Stock adjustment #' . $adjId . ' is already ' . $adj['status'] . '.');
    }

    $medId = (int)$adj['med_id'];
    $batchId = $adj['batch_id'] !== null ? (int)$adj['batch_id'] : null;
    $locId = $adj['location_id'] !== null ? (int)$adj['location_id'] : null;
    $delta = (int)$adj['qty_change'];

    // Lock medicine row
    $stmtMed = $conn->prepare('SELECT med_id, med_name, med_qty FROM meds WHERE med_id = ? LIMIT 1 FOR UPDATE');
    $stmtMed->bind_param('i', $medId);
    $stmtMed->execute();
    $med = $stmtMed->get_result()->fetch_assoc();
    $stmtMed->close();

    if (!$med) {
        throw new RuntimeException('Medicine #' . $medId . ' no longer exists.');
    }
    $oldMedQty = (int)$med['med_qty'];
    if ($delta < 0 && ($oldMedQty + $delta) < 0) {
        throw new RuntimeException('Insufficient medicine stock (' . $oldMedQty . ') to write off ' . abs($delta) . ' units.');
    }

    // Lock and update batch row if specified
    $oldBatchQty = null;
    if ($batchId !== null && $batchId > 0) {
        $stmtB = $conn->prepare('SELECT batch_id, batch_qty FROM med_batches WHERE batch_id = ? AND med_id = ? LIMIT 1 FOR UPDATE');
        $stmtB->bind_param('ii', $batchId, $medId);
        $stmtB->execute();
        $bRow = $stmtB->get_result()->fetch_assoc();
        $stmtB->close();

        if (!$bRow) {
            throw new RuntimeException('Selected batch was not found for this medicine.');
        }
        $oldBatchQty = (int)$bRow['batch_qty'];
        if ($delta < 0 && ($oldBatchQty + $delta) < 0) {
            throw new RuntimeException('Insufficient batch stock (' . $oldBatchQty . ') to write off ' . abs($delta) . ' units.');
        }

        $newBatchQty = $oldBatchQty + $delta;
        $updB = $conn->prepare('UPDATE med_batches SET batch_qty = ? WHERE batch_id = ?');
        $updB->bind_param('ii', $newBatchQty, $batchId);
        $updB->execute();
        $updB->close();

        sync_batch_location_delta($conn, $batchId, $medId, $delta, $locId);
    }

    // Update total medicine stock
    $newMedQty = $oldMedQty + $delta;
    $updM = $conn->prepare('UPDATE meds SET med_qty = ? WHERE med_id = ?');
    $updM->bind_param('ii', $newMedQty, $medId);
    $updM->execute();
    $updM->close();

    // Mark adjustment Approved
    $updA = $conn->prepare("UPDATE stock_adjustments SET status = 'Approved', approved_by = ?, approved_at = NOW() WHERE adj_id = ?");
    $updA->bind_param('si', $approverLabel, $adjId);
    $updA->execute();
    $updA->close();

    return [
        'adj_id' => $adjId,
        'med_id' => $medId,
        'med_name' => (string)$med['med_name'],
        'batch_id' => $batchId,
        'batch_no' => $adj['batch_no'],
        'reason_code' => (string)$adj['reason_code'],
        'qty_change' => $delta,
        'old_med_qty' => $oldMedQty,
        'new_med_qty' => $newMedQty,
        'old_batch_qty' => $oldBatchQty,
    ];
}

/**
 * Execute a multi-location stock transfer transactionally.
 * Moves quantity between `batch_location_stock` locations while keeping `med_batches.batch_qty`
 * and `meds.med_qty` strictly constant.
 */
function execute_stock_transfer_tx(
    mysqli $conn,
    int $batchId,
    int $fromLocationId,
    int $toLocationId,
    int $qty,
    string $notes,
    array $actor
): array {
    if ($batchId <= 0 || $fromLocationId <= 0 || $toLocationId <= 0 || $qty <= 0) {
        throw new RuntimeException('Batch, source location, destination location, and positive quantity are required.');
    }
    if ($fromLocationId === $toLocationId) {
        throw new RuntimeException('Source and destination locations must be different.');
    }

    // Lock batch and source location stock
    $stmtB = $conn->prepare(
        'SELECT b.batch_id, b.med_id, b.batch_no, b.batch_qty, m.med_name
         FROM med_batches b
         INNER JOIN meds m ON m.med_id = b.med_id
         WHERE b.batch_id = ?
         LIMIT 1 FOR UPDATE'
    );
    $stmtB->bind_param('i', $batchId);
    $stmtB->execute();
    $batch = $stmtB->get_result()->fetch_assoc();
    $stmtB->close();

    if (!$batch) {
        throw new RuntimeException('Selected batch was not found.');
    }

    $stmtFrom = $conn->prepare(
        'SELECT qty FROM batch_location_stock WHERE batch_id = ? AND location_id = ? LIMIT 1 FOR UPDATE'
    );
    $stmtFrom->bind_param('ii', $batchId, $fromLocationId);
    $stmtFrom->execute();
    $fromRow = $stmtFrom->get_result()->fetch_assoc();
    $stmtFrom->close();

    $availAtFrom = $fromRow ? (int)$fromRow['qty'] : 0;
    if ($availAtFrom < $qty) {
        throw new RuntimeException('Only ' . $availAtFrom . ' unit(s) of batch ' . $batch['batch_no'] . ' are available at the source location.');
    }

    // Deduct from source location
    $newFromQty = $availAtFrom - $qty;
    $updFrom = $conn->prepare('UPDATE batch_location_stock SET qty = ? WHERE batch_id = ? AND location_id = ?');
    $updFrom->bind_param('iii', $newFromQty, $batchId, $fromLocationId);
    $updFrom->execute();
    $updFrom->close();

    // Add to destination location
    $updTo = $conn->prepare(
        'INSERT INTO batch_location_stock (batch_id, location_id, qty) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)'
    );
    $updTo->bind_param('iii', $batchId, $toLocationId, $qty);
    $updTo->execute();
    $updTo->close();

    // Create transfer document header + item
    $transferNo = 'TRF-' . date('Ymd-His') . '-' . random_int(100, 999);
    $role = (string)($actor['role'] ?? 'admin');
    $uid = (int)($actor['user_id'] ?? 1);
    $uname = (string)($actor['label'] ?? 'Admin');
    $cleanNotes = $notes !== '' ? mb_substr($notes, 0, 255) : null;

    $stmtTr = $conn->prepare(
        'INSERT INTO stock_transfers (transfer_no, from_location_id, to_location_id, notes, created_by_role, created_by_id, created_by_name)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmtTr->bind_param('siissis', $transferNo, $fromLocationId, $toLocationId, $cleanNotes, $role, $uid, $uname);
    $stmtTr->execute();
    $transferId = (int)$conn->insert_id;
    $stmtTr->close();

    $medId = (int)$batch['med_id'];
    $batchNo = (string)$batch['batch_no'];
    $stmtIt = $conn->prepare(
        'INSERT INTO stock_transfer_items (transfer_id, med_id, batch_id, batch_no, qty)
         VALUES (?, ?, ?, ?, ?)'
    );
    $stmtIt->bind_param('iiisi', $transferId, $medId, $batchId, $batchNo, $qty);
    $stmtIt->execute();
    $stmtIt->close();

    return [
        'transfer_id' => $transferId,
        'transfer_no' => $transferNo,
        'med_id' => $medId,
        'med_name' => (string)$batch['med_name'],
        'batch_id' => $batchId,
        'batch_no' => $batchNo,
        'from_location_id' => $fromLocationId,
        'to_location_id' => $toLocationId,
        'qty' => $qty,
    ];
}

/**
 * Build chronological Stock Ledger for a medicine (and optional batch_no filter).
 * Reconciles running balance accurately to `meds.med_qty` (or `med_batches.batch_qty` when filtered by batch).
 */
function build_stock_ledger(mysqli $conn, int $medId, string $batchFilter = ''): array
{
    ensure_stock_control_schema($conn);

    $stmtM = $conn->prepare('SELECT med_id, med_name, med_qty, category, location_rack FROM meds WHERE med_id = ? LIMIT 1');
    $stmtM->bind_param('i', $medId);
    $stmtM->execute();
    $med = $stmtM->get_result()->fetch_assoc();
    $stmtM->close();
    if (!$med) {
        return ['medicine' => null, 'entries' => [], 'opening_balance' => 0, 'closing_balance' => 0, 'system_qty' => 0];
    }

    $targetSystemQty = (int)$med['med_qty'];
    $batchFilter = trim($batchFilter);
    if ($batchFilter !== '') {
        $stmtBQty = $conn->prepare('SELECT COALESCE(SUM(batch_qty), 0) AS q FROM med_batches WHERE med_id = ? AND batch_no = ?');
        if ($stmtBQty) {
            $stmtBQty->bind_param('is', $medId, $batchFilter);
            $stmtBQty->execute();
            $targetSystemQty = (int)($stmtBQty->get_result()->fetch_assoc()['q'] ?? 0);
            $stmtBQty->close();
        }
    }

    $events = [];

    // 1. Purchases (+) — included when not filtering by a specific batch (purchase table has no batch_no)
    if ($batchFilter === '') {
        $stmtP = $conn->prepare(
            'SELECT p.p_id, p.p_qty, p.p_cost, p.pur_date, s.sup_name
             FROM purchase p
             LEFT JOIN suppliers s ON s.sup_id = p.sup_id
             WHERE p.med_id = ?
             ORDER BY p.pur_date ASC, p.p_id ASC'
        );
        if ($stmtP) {
            $stmtP->bind_param('i', $medId);
            $stmtP->execute();
            $res = $stmtP->get_result();
            while ($r = $res->fetch_assoc()) {
                $events[] = [
                    'ts' => $r['pur_date'] . ' 08:00:00',
                    'sort_order' => 1,
                    'type' => 'Purchase',
                    'badge' => 'badge-success',
                    'ref' => 'Purchase #' . (int)$r['p_id'],
                    'batch_no' => '—',
                    'detail' => 'Supplier: ' . ($r['sup_name'] ?: 'Supplier'),
                    'qty_delta' => (int)$r['p_qty'],
                    'link' => 'purchase-view.php',
                ];
            }
            $stmtP->close();
        }
    }

    // 2. Sales (-)
    $sqlS = "SELECT si.sale_id, si.sale_qty, si.batch_no, s.s_date, s.s_time, s.status,
                    CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name
             FROM sales_items si
             INNER JOIN sales s ON s.sale_id = si.sale_id
             LEFT JOIN customer c ON c.c_id = s.c_id
             WHERE si.med_id = ?";
    if ($batchFilter !== '') {
        $sqlS .= ' AND FIND_IN_SET(?, REPLACE(COALESCE(si.batch_no, \'\'), \', \', \',\')) > 0';
    }
    $stmtS = $conn->prepare($sqlS);
    if ($stmtS) {
        if ($batchFilter !== '') {
            $stmtS->bind_param('is', $medId, $batchFilter);
        } else {
            $stmtS->bind_param('i', $medId);
        }
        $stmtS->execute();
        $res = $stmtS->get_result();
        while ($r = $res->fetch_assoc()) {
            $dt = ($r['s_date'] ?: date('Y-m-d')) . ' ' . ($r['s_time'] ?: '12:00:00');
            $events[] = [
                'ts' => $dt,
                'sort_order' => 2,
                'type' => 'Sale',
                'badge' => 'badge-info',
                'ref' => 'Invoice #' . (int)$r['sale_id'],
                'batch_no' => $r['batch_no'] ?: '—',
                'detail' => ($r['customer_name'] ?: 'Walk-in') . ' (' . $r['status'] . ')',
                'qty_delta' => -((int)$r['sale_qty']),
                'link' => 'pos2.php?sid=' . (int)$r['sale_id'],
            ];
        }
        $stmtS->close();
    }

    // 3. Returns (Customer +, Supplier -)
    $sqlR = 'SELECT return_id, return_type, return_qty, batch_no, return_date, reason, processed_by
             FROM returns WHERE med_id = ?';
    if ($batchFilter !== '') {
        $sqlR .= ' AND batch_no = ?';
    }
    $stmtR = $conn->prepare($sqlR);
    if ($stmtR) {
        if ($batchFilter !== '') {
            $stmtR->bind_param('is', $medId, $batchFilter);
        } else {
            $stmtR->bind_param('i', $medId);
        }
        $stmtR->execute();
        $res = $stmtR->get_result();
        while ($r = $res->fetch_assoc()) {
            $isSup = ($r['return_type'] === 'Supplier');
            $events[] = [
                'ts' => ($r['return_date'] ?: date('Y-m-d')) . ' 15:00:00',
                'sort_order' => 3,
                'type' => $isSup ? 'Supplier Return' : 'Customer Return',
                'badge' => $isSup ? 'badge-warning' : 'badge-success',
                'ref' => 'Return #' . (int)$r['return_id'],
                'batch_no' => $r['batch_no'] ?: '—',
                'detail' => (string)$r['reason'],
                'qty_delta' => $isSup ? -((int)$r['return_qty']) : (int)$r['return_qty'],
                'link' => 'returns.php',
            ];
        }
        $stmtR->close();
    }

    // 4. Approved Stock Adjustments (+/-)
    $sqlA = "SELECT adj_id, batch_no, reason_code, qty_change, notes, approved_by, COALESCE(approved_at, created_at) AS eff_ts
             FROM stock_adjustments
             WHERE med_id = ? AND status = 'Approved'";
    if ($batchFilter !== '') {
        $sqlA .= ' AND batch_no = ?';
    }
    $stmtA = $conn->prepare($sqlA);
    if ($stmtA) {
        if ($batchFilter !== '') {
            $stmtA->bind_param('is', $medId, $batchFilter);
        } else {
            $stmtA->bind_param('i', $medId);
        }
        $stmtA->execute();
        $res = $stmtA->get_result();
        while ($r = $res->fetch_assoc()) {
            $delta = (int)$r['qty_change'];
            $events[] = [
                'ts' => (string)$r['eff_ts'],
                'sort_order' => 4,
                'type' => 'Adjustment',
                'badge' => $delta >= 0 ? 'badge-success' : 'badge-danger',
                'ref' => 'Adj #' . (int)$r['adj_id'] . ' (' . stock_adjustment_reason_label((string)$r['reason_code']) . ')',
                'batch_no' => $r['batch_no'] ?: '—',
                'detail' => trim(($r['notes'] ?: 'Approved adjustment') . ($r['approved_by'] ? ' • By ' . $r['approved_by'] : '')),
                'qty_delta' => $delta,
                'link' => 'stock-adjust.php',
            ];
        }
        $stmtA->close();
    }

    // 5. Stock Transfers (0 net pharmacy total change — logged for location traceability)
    $sqlT = 'SELECT st.transfer_id, st.transfer_no, st.created_at, st.notes,
                    lf.name AS from_name, lt.name AS to_name,
                    sti.batch_no, sti.qty
             FROM stock_transfer_items sti
             INNER JOIN stock_transfers st ON st.transfer_id = sti.transfer_id
             INNER JOIN locations lf ON lf.location_id = st.from_location_id
             INNER JOIN locations lt ON lt.location_id = st.to_location_id
             WHERE sti.med_id = ?';
    if ($batchFilter !== '') {
        $sqlT .= ' AND sti.batch_no = ?';
    }
    $stmtT = $conn->prepare($sqlT);
    if ($stmtT) {
        if ($batchFilter !== '') {
            $stmtT->bind_param('is', $medId, $batchFilter);
        } else {
            $stmtT->bind_param('i', $medId);
        }
        $stmtT->execute();
        $res = $stmtT->get_result();
        while ($r = $res->fetch_assoc()) {
            $events[] = [
                'ts' => (string)$r['created_at'],
                'sort_order' => 5,
                'type' => 'Transfer',
                'badge' => 'badge-neutral',
                'ref' => (string)$r['transfer_no'],
                'batch_no' => $r['batch_no'] ?: '—',
                'detail' => $r['from_name'] . ' → ' . $r['to_name'] . ' (' . (int)$r['qty'] . ' units moved; total stock unchanged)',
                'qty_delta' => 0,
                'transfer_qty' => (int)$r['qty'],
                'link' => 'stock-transfers.php',
            ];
        }
        $stmtT->close();
    }

    usort($events, function (array $a, array $b): int {
        $cmp = strcmp($a['ts'], $b['ts']);
        return $cmp !== 0 ? $cmp : ($a['sort_order'] <=> $b['sort_order']);
    });

    $sumDeltas = 0;
    foreach ($events as $ev) {
        $sumDeltas += (int)$ev['qty_delta'];
    }
    $openingBalance = $targetSystemQty - $sumDeltas;

    $ledger = [];
    $running = $openingBalance;

    if ($openingBalance !== 0 || empty($events)) {
        $ledger[] = [
            'ts' => '—',
            'type' => 'Opening Stock',
            'badge' => 'badge-neutral',
            'ref' => 'Baseline',
            'batch_no' => $batchFilter !== '' ? $batchFilter : 'All',
            'detail' => 'Initial / pre-ledger inventory balance',
            'qty_delta' => $openingBalance,
            'running_balance' => $running,
            'link' => '',
        ];
    }

    foreach ($events as $ev) {
        $running += (int)$ev['qty_delta'];
        $ev['running_balance'] = $running;
        $ledger[] = $ev;
    }

    return [
        'medicine' => $med,
        'entries' => $ledger,
        'opening_balance' => $openingBalance,
        'closing_balance' => $running,
        'system_qty' => $targetSystemQty,
    ];
}

/**
 * Normalize any barcode string or medicine ID into a valid 13-digit EAN-13 code with correct checksum.
 */
function normalize_ean13_code(string $rawCode, int $fallbackMedId = 1): string
{
    $digits = preg_replace('/\D+/', '', $rawCode) ?? '';
    if (strlen($digits) >= 12) {
        $base12 = substr($digits, 0, 12);
    } else {
        $seed = $digits !== '' ? $digits : (string)max(1, $fallbackMedId);
        $base12 = '890' . str_pad(substr($seed, -9), 9, '0', STR_PAD_LEFT);
    }

    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $d = (int)$base12[$i];
        $sum += ($i % 2 === 0) ? $d : ($d * 3);
    }
    $check = (10 - ($sum % 10)) % 10;
    return $base12 . (string)$check;
}

/**
 * Generate a standards-compliant pure-SVG EAN-13 barcode (ISO/IEC 15420, 95 modules).
 */
function generate_ean13_svg(string $rawCode, int $fallbackMedId = 1): string
{
    $ean = normalize_ean13_code($rawCode, $fallbackMedId);

    $L = [
        '0' => '0001101', '1' => '0011001', '2' => '0010011', '3' => '0111101', '4' => '0100011',
        '5' => '0110001', '6' => '0101111', '7' => '0111011', '8' => '0110111', '9' => '0001011',
    ];
    $G = [
        '0' => '0100111', '1' => '0110011', '2' => '0011011', '3' => '0100001', '4' => '0011101',
        '5' => '0111001', '6' => '0000101', '7' => '0010001', '8' => '0001001', '9' => '0010111',
    ];
    $R = [
        '0' => '1110010', '1' => '1100110', '2' => '1101100', '3' => '1000010', '4' => '1011100',
        '5' => '1001110', '6' => '1010000', '7' => '1000100', '8' => '1001000', '9' => '1110100',
    ];
    $parity = [
        '0' => 'LLLLLL', '1' => 'LLGLGG', '2' => 'LLGGLG', '3' => 'LLGGGL', '4' => 'LGLLGG',
        '5' => 'LGGLLG', '6' => 'LGGGLL', '7' => 'LGLGLG', '8' => 'LGLGGL', '9' => 'LGGLGL',
    ];

    $first = $ean[0];
    $pat = $parity[$first];
    $bits = '101'; // Left guard
    for ($i = 1; $i <= 6; $i++) {
        $d = $ean[$i];
        $bits .= ($pat[$i - 1] === 'L') ? $L[$d] : $G[$d];
    }
    $bits .= '01010'; // Center guard
    for ($i = 7; $i <= 12; $i++) {
        $bits .= $R[$ean[$i]];
    }
    $bits .= '101'; // Right guard

    $quietL = 11;
    $quietR = 7;
    $totalW = $quietL + 95 + $quietR;
    $barH = 34;
    $guardH = 39;
    $totalH = 48;

    $rects = [];
    $len = strlen($bits);
    for ($i = 0; $i < $len; $i++) {
        if ($bits[$i] === '1') {
            $isGuard = ($i < 3) || ($i >= 45 && $i < 50) || ($i >= 92);
            $h = $isGuard ? $guardH : $barH;
            $x = $quietL + $i;
            $rects[] = '<rect x="' . $x . '" y="2" width="1.05" height="' . $h . '" fill="#000000"/>';
        }
    }

    $g1 = substr($ean, 1, 6);
    $g2 = substr($ean, 7, 6);

    return '<svg class="ean13-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $totalW . ' ' . $totalH . '" role="img" aria-label="EAN-13 barcode ' . e($ean) . '">'
        . '<rect width="' . $totalW . '" height="' . $totalH . '" fill="#ffffff"/>'
        . implode('', $rects)
        . '<text x="5" y="45" font-family="ui-monospace,monospace" font-size="8.5" text-anchor="middle" fill="#000000">' . e($first) . '</text>'
        . '<text x="35" y="45" font-family="ui-monospace,monospace" font-size="8.5" text-anchor="middle" letter-spacing="1.2" fill="#000000">' . e($g1) . '</text>'
        . '<text x="82" y="45" font-family="ui-monospace,monospace" font-size="8.5" text-anchor="middle" letter-spacing="1.2" fill="#000000">' . e($g2) . '</text>'
        . '</svg>';
}
