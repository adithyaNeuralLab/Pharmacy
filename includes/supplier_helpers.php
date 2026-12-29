<?php
/**
 * Supplier Financial Management Domain Helpers:
 * - GRN + Purchase Invoice creation with free qty (scheme), effective cost, margin preview & med_batches sync
 * - Transactional Supplier Payments (Cash/Bank/UPI/Cheque, partial, multi-invoice, advance)
 * - Supplier Ledger (Debit/Credit running balance, outstanding, overdue ageing buckets 0-30/31-60/61-90/90+)
 * - Purchase Price History, Best-Supplier Comparison & Price-Increase Alerts
 * - Data-Driven Supplier Ratings (Delivery Time, Rejection Rate, Price Competitiveness)
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/pharmacy_helpers.php';
require_once __DIR__ . '/stock_helpers.php';

function allowed_supplier_payment_modes(): array
{
    return ['Cash', 'Bank', 'UPI', 'Cheque'];
}

/**
 * Compute GRN line financial metrics including scheme free qty & margin preview against MRP (ex-GST).
 */
function calculate_grn_line_metrics(
    int $acceptedQty,
    int $freeQty,
    float $purchaseRate,
    float $mrp,
    float $gstPercent,
    float $lineDiscount = 0.0
): array {
    $accepted = max(0, $acceptedQty);
    $free = max(0, $freeQty);
    $totalShelfQty = $accepted + $free;
    $rate = max(0.0, round($purchaseRate, 2));
    $mrpVal = max(0.0, round($mrp, 2));
    $gst = max(0.0, round($gstPercent, 2));
    $disc = max(0.0, round($lineDiscount, 2));

    $grossBase = round($accepted * $rate, 2);
    $taxable = max(0.0, round($grossBase - $disc, 2));
    $gstAmt = round(($taxable * $gst) / 100.0, 2);
    $lineTotal = round($taxable + $gstAmt, 2);

    $effectiveUnitCost = $totalShelfQty > 0 ? round($taxable / $totalShelfQty, 2) : $rate;
    $mrpExGst = $gst > 0 ? round($mrpVal / (1.0 + ($gst / 100.0)), 2) : $mrpVal;
    $marginPct = $mrpExGst > 0 ? round((($mrpExGst - $effectiveUnitCost) / $mrpExGst) * 100.0, 2) : 0.0;

    return [
        'total_shelf_qty' => $totalShelfQty,
        'taxable' => $taxable,
        'gst_amt' => $gstAmt,
        'line_total' => $lineTotal,
        'effective_unit_cost' => $effectiveUnitCost,
        'margin_pct' => $marginPct,
    ];
}

/**
 * Recompute `purchase_invoices.paid_amt` and `status` from allocations (call inside tx or standalone).
 */
function refresh_purchase_invoice_status(mysqli $conn, int $invoiceId): array
{
    $stmtSum = $conn->prepare('SELECT COALESCE(SUM(allocated_amt), 0.00) AS paid FROM supplier_payment_allocations WHERE invoice_id = ?');
    $stmtSum->bind_param('i', $invoiceId);
    $stmtSum->execute();
    $paid = round((float)($stmtSum->get_result()->fetch_assoc()['paid'] ?? 0.0), 2);
    $stmtSum->close();

    $stmtInv = $conn->prepare('SELECT total_amt FROM purchase_invoices WHERE invoice_id = ? LIMIT 1');
    $stmtInv->bind_param('i', $invoiceId);
    $stmtInv->execute();
    $total = round((float)($stmtInv->get_result()->fetch_assoc()['total_amt'] ?? 0.0), 2);
    $stmtInv->close();

    $status = 'Unpaid';
    if ($paid >= ($total - 0.005) && $total > 0) {
        $status = 'Paid';
        $paid = min($paid, $total);
    } elseif ($paid > 0.005) {
        $status = 'Partial';
    }

    $upd = $conn->prepare('UPDATE purchase_invoices SET paid_amt = ?, status = ? WHERE invoice_id = ?');
    $upd->bind_param('dsi', $paid, $status, $invoiceId);
    $upd->execute();
    $upd->close();

    return ['paid_amt' => $paid, 'status' => $status, 'balance' => max(0.0, round($total - $paid, 2))];
}

/**
 * Update PO status based on `received_qty` vs `ordered_qty` across all line items (auto-closes to 'Received').
 */
function sync_po_receiving_status(mysqli $conn, int $poId): string
{
    if ($poId <= 0) {
        return '';
    }
    $stmt = $conn->prepare(
        'SELECT COALESCE(SUM(ordered_qty), 0) AS ord_tot,
                COALESCE(SUM(LEAST(ordered_qty, received_qty)), 0) AS rec_tot
         FROM purchase_order_items
         WHERE po_id = ?'
    );
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param('i', $poId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $ordTot = (int)($row['ord_tot'] ?? 0);
    $recTot = (int)($row['rec_tot'] ?? 0);
    if ($ordTot <= 0) {
        return '';
    }

    if ($recTot >= $ordTot) {
        $upd = $conn->prepare("UPDATE purchase_orders SET status = 'Received', received_at = COALESCE(received_at, NOW()) WHERE po_id = ?");
        $upd->bind_param('i', $poId);
        $upd->execute();
        $upd->close();
        return 'Received';
    }
    if ($recTot > 0) {
        $upd = $conn->prepare("UPDATE purchase_orders SET status = 'Partially Received' WHERE po_id = ? AND status IN ('Draft', 'Ordered', 'Partially Received')");
        $upd->bind_param('i', $poId);
        $upd->execute();
        $upd->close();
        return 'Partially Received';
    }
    return 'Ordered';
}

/**
 * Record a Supplier Payment transactionally with optional allocations across 0, 1, or many invoices.
 * Any unallocated remainder is saved as an advance payment (`unallocated_amt`, `is_advance = 1`).
 */
function record_supplier_payment_tx(
    mysqli $conn,
    int $supId,
    string $paymentDate,
    string $paymentMode,
    string $referenceNo,
    float $amount,
    array $invoiceAllocations,
    string $notes,
    string $createdBy
): array {
    if ($supId <= 0) {
        throw new RuntimeException('Please select a valid supplier.');
    }
    if (!valid_iso_date($paymentDate)) {
        throw new RuntimeException('Valid payment date (YYYY-MM-DD) is required.');
    }
    if (!in_array($paymentMode, allowed_supplier_payment_modes(), true)) {
        throw new RuntimeException('Invalid payment mode.');
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new RuntimeException('Payment amount must be greater than zero.');
    }

    // Lock and validate each target invoice belongs to this supplier and won't be overpaid
    $cleanAllocs = [];
    $allocSum = 0.0;
    $stmtInvLock = $conn->prepare(
        'SELECT invoice_id, sup_id, supplier_bill_no, total_amt, paid_amt
         FROM purchase_invoices
         WHERE invoice_id = ?
         LIMIT 1 FOR UPDATE'
    );
    foreach ($invoiceAllocations as $invIdRaw => $amtRaw) {
        $invId = (int)$invIdRaw;
        $allocVal = round((float)$amtRaw, 2);
        if ($invId <= 0 || $allocVal <= 0) {
            continue;
        }
        $stmtInvLock->bind_param('i', $invId);
        $stmtInvLock->execute();
        $inv = $stmtInvLock->get_result()->fetch_assoc();
        if (!$inv || (int)$inv['sup_id'] !== $supId) {
            $stmtInvLock->close();
            throw new RuntimeException('Invoice #' . $invId . ' does not belong to the selected supplier.');
        }
        $balance = round((float)$inv['total_amt'] - (float)$inv['paid_amt'], 2);
        if ($allocVal > ($balance + 0.005)) {
            $stmtInvLock->close();
            throw new RuntimeException(
                'Allocation (' . format_currency($allocVal) . ') exceeds outstanding balance (' . format_currency($balance) . ') on bill ' . $inv['supplier_bill_no'] . '.'
            );
        }
        $cleanAllocs[$invId] = $allocVal;
        $allocSum = round($allocSum + $allocVal, 2);
    }
    $stmtInvLock->close();

    if ($allocSum > ($amount + 0.005)) {
        throw new RuntimeException(
            'Total allocated amount (' . format_currency($allocSum) . ') cannot exceed payment amount (' . format_currency($amount) . ').'
        );
    }

    $unallocated = max(0.0, round($amount - $allocSum, 2));
    $isAdvance = $unallocated >= 0.01 ? 1 : 0;
    $refParam = trim($referenceNo) !== '' ? mb_substr(trim($referenceNo), 0, 80) : null;
    $notesParam = trim($notes) !== '' ? mb_substr(trim($notes), 0, 255) : null;

    $stmtPay = $conn->prepare(
        'INSERT INTO supplier_payments (sup_id, payment_date, payment_mode, reference_no, amount, unallocated_amt, is_advance, notes, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmtPay->bind_param('isssddiss', $supId, $paymentDate, $paymentMode, $refParam, $amount, $unallocated, $isAdvance, $notesParam, $createdBy);
    $stmtPay->execute();
    $paymentId = (int)$conn->insert_id;
    $stmtPay->close();

    if (!empty($cleanAllocs)) {
        $stmtAlloc = $conn->prepare(
            'INSERT INTO supplier_payment_allocations (payment_id, invoice_id, allocated_amt) VALUES (?, ?, ?)'
        );
        foreach ($cleanAllocs as $invId => $allocVal) {
            $stmtAlloc->bind_param('iid', $paymentId, $invId, $allocVal);
            $stmtAlloc->execute();
            refresh_purchase_invoice_status($conn, $invId);
        }
        $stmtAlloc->close();
    }

    return [
        'payment_id' => $paymentId,
        'sup_id' => $supId,
        'amount' => $amount,
        'allocated_amt' => $allocSum,
        'unallocated_amt' => $unallocated,
        'is_advance' => $isAdvance === 1,
        'invoices_count' => count($cleanAllocs),
    ];
}

/**
 * Build Supplier Financial Ledger (Debit/Credit running balance, outstanding, advance credit & overdue ageing buckets).
 * Convention: Credit = Supplier Invoice (increases payable), Debit = Payment / Credited Supplier Return (reduces payable).
 */
function build_supplier_ledger(mysqli $conn, int $supId, ?string $asOfDate = null): array
{
    ensure_supplier_finance_schema($conn);
    $today = ($asOfDate && valid_iso_date($asOfDate)) ? $asOfDate : date('Y-m-d');
    $todayTs = strtotime($today);

    $stmtS = $conn->prepare('SELECT sup_id, sup_name, sup_add, sup_phno, sup_mail FROM suppliers WHERE sup_id = ? LIMIT 1');
    $stmtS->bind_param('i', $supId);
    $stmtS->execute();
    $supplier = $stmtS->get_result()->fetch_assoc();
    $stmtS->close();

    if (!$supplier) {
        return ['supplier' => null, 'entries' => [], 'totals' => [], 'ageing' => []];
    }

    $events = [];
    $ageing = [
        'current' => 0.0,
        '0_30' => 0.0,
        '31_60' => 0.0,
        '61_90' => 0.0,
        '90_plus' => 0.0,
        'total_overdue' => 0.0,
        'total_invoice_outstanding' => 0.0,
    ];

    // 1. Purchase Invoices (Credit)
    $stmtInv = $conn->prepare(
        'SELECT invoice_id, supplier_bill_no, bill_date, due_date, total_amt, paid_amt, status, po_id, grn_id, notes
         FROM purchase_invoices
         WHERE sup_id = ?
         ORDER BY bill_date ASC, invoice_id ASC'
    );
    if ($stmtInv) {
        $stmtInv->bind_param('i', $supId);
        $stmtInv->execute();
        $res = $stmtInv->get_result();
        while ($r = $res->fetch_assoc()) {
            $tot = round((float)$r['total_amt'], 2);
            $paid = round((float)$r['paid_amt'], 2);
            $out = max(0.0, round($tot - $paid, 2));

            $events[] = [
                'date' => (string)$r['bill_date'],
                'sort_order' => 1,
                'type' => 'Purchase Invoice',
                'badge' => 'badge-warning',
                'ref' => (string)$r['supplier_bill_no'],
                'detail' => 'Due: ' . $r['due_date'] . ' (' . $r['status'] . ')' . ($r['po_id'] ? ' • PO #' . (int)$r['po_id'] : ''),
                'debit' => 0.0,
                'credit' => $tot,
            ];

            if ($out > 0.005) {
                $ageing['total_invoice_outstanding'] = round($ageing['total_invoice_outstanding'] + $out, 2);
                $dueTs = strtotime((string)$r['due_date']);
                $overdueDays = (int)floor(($todayTs - $dueTs) / 86400);
                if ($overdueDays <= 0) {
                    $ageing['current'] = round($ageing['current'] + $out, 2);
                } elseif ($overdueDays <= 30) {
                    $ageing['0_30'] = round($ageing['0_30'] + $out, 2);
                    $ageing['total_overdue'] = round($ageing['total_overdue'] + $out, 2);
                } elseif ($overdueDays <= 60) {
                    $ageing['31_60'] = round($ageing['31_60'] + $out, 2);
                    $ageing['total_overdue'] = round($ageing['total_overdue'] + $out, 2);
                } elseif ($overdueDays <= 90) {
                    $ageing['61_90'] = round($ageing['61_90'] + $out, 2);
                    $ageing['total_overdue'] = round($ageing['total_overdue'] + $out, 2);
                } else {
                    $ageing['90_plus'] = round($ageing['90_plus'] + $out, 2);
                    $ageing['total_overdue'] = round($ageing['total_overdue'] + $out, 2);
                }
            }
        }
        $stmtInv->close();
    }

    // 2. Supplier Payments (Debit)
    $totalAdvance = 0.0;
    $stmtPay = $conn->prepare(
        'SELECT payment_id, payment_date, payment_mode, reference_no, amount, unallocated_amt, is_advance, notes
         FROM supplier_payments
         WHERE sup_id = ?
         ORDER BY payment_date ASC, payment_id ASC'
    );
    if ($stmtPay) {
        $stmtPay->bind_param('i', $supId);
        $stmtPay->execute();
        $res = $stmtPay->get_result();
        while ($r = $res->fetch_assoc()) {
            $amt = round((float)$r['amount'], 2);
            $unalloc = round((float)$r['unallocated_amt'], 2);
            $totalAdvance = round($totalAdvance + $unalloc, 2);
            $events[] = [
                'date' => (string)$r['payment_date'],
                'sort_order' => 2,
                'type' => $unalloc > 0.005 ? 'Payment / Advance' : 'Supplier Payment',
                'badge' => 'badge-success',
                'ref' => 'PAY #' . (int)$r['payment_id'] . ($r['reference_no'] ? ' (' . $r['reference_no'] . ')' : ''),
                'detail' => $r['payment_mode'] . ($unalloc > 0.005 ? (' • Unallocated Advance: ' . format_currency($unalloc)) : '') . ($r['notes'] ? ' — ' . $r['notes'] : ''),
                'debit' => $amt,
                'credit' => 0.0,
            ];
        }
        $stmtPay->close();
    }

    // 3. Supplier Returns Credited (Debit — Credit Note)
    $stmtRet = $conn->prepare(
        "SELECT return_id, return_date, refund_amount, batch_no, reason
         FROM returns
         WHERE return_type = 'Supplier' AND sup_id = ? AND refund_status = 'Credited'
         ORDER BY return_date ASC, return_id ASC"
    );
    if ($stmtRet) {
        $stmtRet->bind_param('i', $supId);
        $stmtRet->execute();
        $res = $stmtRet->get_result();
        while ($r = $res->fetch_assoc()) {
            $amt = round((float)$r['refund_amount'], 2);
            $events[] = [
                'date' => (string)$r['return_date'],
                'sort_order' => 3,
                'type' => 'Debit Note (Return)',
                'badge' => 'badge-info',
                'ref' => 'RET #' . (int)$r['return_id'],
                'detail' => ($r['batch_no'] ? 'Batch ' . $r['batch_no'] . ': ' : '') . $r['reason'],
                'debit' => $amt,
                'credit' => 0.0,
            ];
        }
        $stmtRet->close();
    }

    usort($events, function (array $a, array $b): int {
        $cmp = strcmp($a['date'], $b['date']);
        return $cmp !== 0 ? $cmp : ($a['sort_order'] <=> $b['sort_order']);
    });

    $running = 0.0;
    $totalCredit = 0.0;
    $totalDebit = 0.0;
    foreach ($events as &$ev) {
        $totalCredit = round($totalCredit + $ev['credit'], 2);
        $totalDebit = round($totalDebit + $ev['debit'], 2);
        $running = round($running + $ev['credit'] - $ev['debit'], 2);
        $ev['balance'] = $running;
    }
    unset($ev);

    return [
        'supplier' => $supplier,
        'entries' => $events,
        'totals' => [
            'total_credit' => $totalCredit,
            'total_debit' => $totalDebit,
            'net_outstanding' => $running,
            'advance_balance' => $totalAdvance,
        ],
        'ageing' => $ageing,
    ];
}

/**
 * Compute Purchase Price History per medicine per supplier, Best Supplier Comparison, and Price-Increase Alerts (>X%).
 */
function compute_purchase_price_intelligence(mysqli $conn, float $alertThresholdPct = 10.0): array
{
    ensure_supplier_finance_schema($conn);
    $threshold = max(0.5, min(200.0, $alertThresholdPct));

    $history = [];

    // 1. From GRN Items (authoritative purchase rates & effective cost)
    $sqlG = 'SELECT g.grn_date AS tx_date, g.sup_id, s.sup_name, gi.med_id, m.med_name,
                    gi.purchase_rate AS unit_rate, gi.effective_unit_cost, gi.accepted_qty AS qty,
                    gi.free_qty, CONCAT(\'GRN \', g.grn_no) AS source_ref
             FROM grn_items gi
             INNER JOIN grns g ON g.grn_id = gi.grn_id
             LEFT JOIN suppliers s ON s.sup_id = g.sup_id
             LEFT JOIN meds m ON m.med_id = gi.med_id
             WHERE gi.purchase_rate > 0
             ORDER BY g.grn_date ASC, gi.grn_item_id ASC';
    if ($resG = $conn->query($sqlG)) {
        while ($r = $resG->fetch_assoc()) {
            $history[] = [
                'tx_date' => (string)$r['tx_date'],
                'sup_id' => (int)$r['sup_id'],
                'sup_name' => (string)($r['sup_name'] ?: ('Supplier #' . $r['sup_id'])),
                'med_id' => (int)$r['med_id'],
                'med_name' => (string)($r['med_name'] ?: ('Med #' . $r['med_id'])),
                'unit_rate' => round((float)$r['unit_rate'], 2),
                'effective_cost' => round((float)$r['effective_unit_cost'], 2),
                'qty' => (int)$r['qty'] + (int)$r['free_qty'],
                'source_ref' => (string)$r['source_ref'],
            ];
        }
        $resG->free();
    }

    // 2. Also include direct `purchase` records (where no GRN exists on same date/med/sup)
    $seenGrnKeys = [];
    foreach ($history as $h) {
        $seenGrnKeys[$h['tx_date'] . '|' . $h['sup_id'] . '|' . $h['med_id']] = true;
    }
    $sqlP = 'SELECT p.p_id, p.pur_date AS tx_date, p.sup_id, s.sup_name, p.med_id, m.med_name,
                    ROUND(p.p_cost / NULLIF(p.p_qty, 0), 2) AS unit_rate, p.p_qty AS qty
             FROM purchase p
             LEFT JOIN suppliers s ON s.sup_id = p.sup_id
             LEFT JOIN meds m ON m.med_id = p.med_id
             WHERE p.p_qty > 0 AND p.p_cost > 0
             ORDER BY p.pur_date ASC, p.p_id ASC';
    if ($resP = $conn->query($sqlP)) {
        while ($r = $resP->fetch_assoc()) {
            $k = $r['tx_date'] . '|' . (int)$r['sup_id'] . '|' . (int)$r['med_id'];
            if (isset($seenGrnKeys[$k])) {
                continue;
            }
            $rate = round((float)$r['unit_rate'], 2);
            $history[] = [
                'tx_date' => (string)$r['tx_date'],
                'sup_id' => (int)$r['sup_id'],
                'sup_name' => (string)($r['sup_name'] ?: ('Supplier #' . $r['sup_id'])),
                'med_id' => (int)$r['med_id'],
                'med_name' => (string)($r['med_name'] ?: ('Med #' . $r['med_id'])),
                'unit_rate' => $rate,
                'effective_cost' => $rate,
                'qty' => (int)$r['qty'],
                'source_ref' => 'Purchase #' . (int)$r['p_id'],
            ];
        }
        $resP->free();
    }

    usort($history, fn ($a, $b) => strcmp($a['tx_date'], $b['tx_date']));

    // Track per (med_id, sup_id) chronological rates -> detect price increases > $threshold %
    $byMedSup = [];
    $priceAlerts = [];
    foreach ($history as $h) {
        $pairKey = $h['med_id'] . ':' . $h['sup_id'];
        if (isset($byMedSup[$pairKey])) {
            $prev = $byMedSup[$pairKey]['latest'];
            if ($prev['unit_rate'] > 0) {
                $pctInc = round((($h['unit_rate'] - $prev['unit_rate']) / $prev['unit_rate']) * 100.0, 1);
                if ($pctInc > $threshold) {
                    $priceAlerts[] = [
                        'med_id' => $h['med_id'],
                        'med_name' => $h['med_name'],
                        'sup_id' => $h['sup_id'],
                        'sup_name' => $h['sup_name'],
                        'old_rate' => $prev['unit_rate'],
                        'new_rate' => $h['unit_rate'],
                        'increase_pct' => $pctInc,
                        'prev_date' => $prev['tx_date'],
                        'new_date' => $h['tx_date'],
                        'source_ref' => $h['source_ref'],
                    ];
                }
            }
        }
        $byMedSup[$pairKey]['latest'] = $h;
    }

    // Best supplier comparison per medicine (using each supplier's latest rate for that medicine)
    $byMed = [];
    foreach ($byMedSup as $entry) {
        $lat = $entry['latest'];
        $byMed[$lat['med_id']]['med_id'] = $lat['med_id'];
        $byMed[$lat['med_id']]['med_name'] = $lat['med_name'];
        $byMed[$lat['med_id']]['offers'][] = $lat;
    }

    $bestSuppliers = [];
    foreach ($byMed as $mid => $info) {
        $offers = $info['offers'];
        usort($offers, fn ($a, $b) => $a['effective_cost'] <=> $b['effective_cost']);
        $best = $offers[0];
        $worst = $offers[count($offers) - 1];
        $spreadPct = $worst['effective_cost'] > 0
            ? round((($worst['effective_cost'] - $best['effective_cost']) / $worst['effective_cost']) * 100.0, 1)
            : 0.0;
        $bestSuppliers[] = [
            'med_id' => $mid,
            'med_name' => $info['med_name'],
            'best_sup_id' => $best['sup_id'],
            'best_sup_name' => $best['sup_name'],
            'best_rate' => $best['effective_cost'],
            'highest_rate' => $worst['effective_cost'],
            'savings_pct' => $spreadPct,
            'supplier_count' => count($offers),
            'offers' => $offers,
        ];
    }
    usort($bestSuppliers, fn ($a, $b) => strcmp($a['med_name'], $b['med_name']));
    usort($priceAlerts, fn ($a, $b) => $b['increase_pct'] <=> $a['increase_pct']);

    return [
        'threshold_pct' => $threshold,
        'best_suppliers' => $bestSuppliers,
        'price_alerts' => $priceAlerts,
        'history' => array_reverse($history),
    ];
}

/**
 * Compute objective 5-star Supplier Ratings from operational data:
 * - Delivery On-Time % (40%): POs received on or before expected_date
 * - Quality / Non-Rejection % (30%): accepted / (accepted + rejected) from GRN items
 * - Price Competitiveness % (30%): ratio of best market cost / supplier's cost across medicines
 */
function compute_supplier_ratings(mysqli $conn): array
{
    ensure_supplier_finance_schema($conn);
    $ratings = [];

    // Initialize all suppliers
    if ($resS = $conn->query('SELECT sup_id FROM suppliers')) {
        while ($r = $resS->fetch_assoc()) {
            $sid = (int)$r['sup_id'];
            $ratings[$sid] = [
                'on_time_pct' => 100.0,
                'po_received_count' => 0,
                'rejection_pct' => 0.0,
                'grn_units' => 0,
                'price_score_pct' => 100.0,
                'overall_stars' => 5.0,
                'outstanding' => 0.0,
            ];
        }
        $resS->free();
    }

    // 1. Delivery Timeliness from POs
    $resPo = $conn->query(
        "SELECT sup_id,
                COUNT(*) AS cnt,
                SUM(CASE WHEN expected_date IS NULL OR DATE(received_at) <= expected_date THEN 1 ELSE 0 END) AS on_time
         FROM purchase_orders
         WHERE status = 'Received' AND received_at IS NOT NULL
         GROUP BY sup_id"
    );
    if ($resPo) {
        while ($r = $resPo->fetch_assoc()) {
            $sid = (int)$r['sup_id'];
            if (isset($ratings[$sid]) && (int)$r['cnt'] > 0) {
                $ratings[$sid]['po_received_count'] = (int)$r['cnt'];
                $ratings[$sid]['on_time_pct'] = round(((int)$r['on_time'] / (int)$r['cnt']) * 100.0, 1);
            }
        }
        $resPo->free();
    }

    // 2. Rejection Rate from GRN Items
    $resGrn = $conn->query(
        'SELECT g.sup_id,
                COALESCE(SUM(gi.accepted_qty), 0) AS acc,
                COALESCE(SUM(gi.rejected_qty), 0) AS rej
         FROM grn_items gi
         INNER JOIN grns g ON g.grn_id = gi.grn_id
         GROUP BY g.sup_id'
    );
    if ($resGrn) {
        while ($r = $resGrn->fetch_assoc()) {
            $sid = (int)$r['sup_id'];
            $tot = (int)$r['acc'] + (int)$r['rej'];
            if (isset($ratings[$sid]) && $tot > 0) {
                $ratings[$sid]['grn_units'] = $tot;
                $ratings[$sid]['rejection_pct'] = round(((int)$r['rej'] / $tot) * 100.0, 1);
            }
        }
        $resGrn->free();
    }

    // 3. Price Competitiveness from price intelligence
    $intel = compute_purchase_price_intelligence($conn, 10.0);
    $supPriceRatios = [];
    foreach ($intel['best_suppliers'] as $bs) {
        $bestRate = (float)$bs['best_rate'];
        if ($bestRate <= 0) {
            continue;
        }
        foreach ($bs['offers'] as $of) {
            $sid = (int)$of['sup_id'];
            $rate = (float)$of['effective_cost'];
            if ($rate > 0) {
                $supPriceRatios[$sid][] = min(1.0, $bestRate / $rate) * 100.0;
            }
        }
    }
    foreach ($supPriceRatios as $sid => $vals) {
        if (isset($ratings[$sid]) && !empty($vals)) {
            $ratings[$sid]['price_score_pct'] = round(array_sum($vals) / count($vals), 1);
        }
    }

    // 4. Outstanding payable per supplier
    $resOut = $conn->query(
        'SELECT sup_id, COALESCE(SUM(GREATEST(0, total_amt - paid_amt)), 0.00) AS out_amt
         FROM purchase_invoices
         GROUP BY sup_id'
    );
    if ($resOut) {
        while ($r = $resOut->fetch_assoc()) {
            $sid = (int)$r['sup_id'];
            if (isset($ratings[$sid])) {
                $ratings[$sid]['outstanding'] = round((float)$r['out_amt'], 2);
            }
        }
        $resOut->free();
    }

    // Composite weighted star rating (0.0 to 5.0)
    foreach ($ratings as $sid => &$rt) {
        $qualityPct = max(0.0, 100.0 - ($rt['rejection_pct'] * 2.0)); // Penalize high rejection rates
        $compositePct = (0.40 * $rt['on_time_pct']) + (0.30 * $qualityPct) + (0.30 * $rt['price_score_pct']);
        $rt['overall_stars'] = round(max(1.0, min(5.0, ($compositePct / 100.0) * 5.0)), 1);
    }
    unset($rt);

    return $ratings;
}
