<?php
/**
 * Shared POS Checkout Processor & Printable GST Tax Invoice Renderer.
 * Used by both pos2.php (Admin) and pharm-pos2.php (Pharmacist) to keep logic DRY and consistent.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/pharmacy_helpers.php';
require_once __DIR__ . '/customer_helpers.php';

/**
 * Atomically finalize a Draft sale invoice with bill discount, coupon/promotion,
 * family/shared loyalty redemption & tier multipliers, credit limit (Khata) checks,
 * chronic refill scheduling, GST via TOTAL_AMT, round-off, split payment validation, and immutability lock.
 */
function process_pos_checkout(mysqli $conn, int $sid, ?int $restrictEmployeeId, array $post): array
{
    if ($sid <= 0) {
        return ['ok' => false, 'error' => 'Invalid invoice ID.'];
    }

    // Expire any 12-month-old loyalty lots cleanly before locking the transaction
    expire_old_loyalty_points($conn);

    $conn->begin_transaction();
    try {
        if ($restrictEmployeeId !== null) {
            $stmtLock = $conn->prepare(
                'SELECT s.sale_id, s.c_id, s.e_id, s.rx_id, s.s_date, s.status, s.points_earned, s.points_redeemed,
                        c.loyalty_points, c.c_fname, c.c_lname, c.c_age
                 FROM sales s
                 INNER JOIN customer c ON c.c_id = s.c_id
                 WHERE s.sale_id = ? AND s.e_id = ? LIMIT 1 FOR UPDATE'
            );
            $stmtLock->bind_param('ii', $sid, $restrictEmployeeId);
        } else {
            $stmtLock = $conn->prepare(
                'SELECT s.sale_id, s.c_id, s.e_id, s.rx_id, s.s_date, s.status, s.points_earned, s.points_redeemed,
                        c.loyalty_points, c.c_fname, c.c_lname, c.c_age
                 FROM sales s
                 INNER JOIN customer c ON c.c_id = s.c_id
                 WHERE s.sale_id = ? LIMIT 1 FOR UPDATE'
            );
            $stmtLock->bind_param('i', $sid);
        }
        $stmtLock->execute();
        $sRow = $stmtLock->get_result()->fetch_assoc();
        $stmtLock->close();

        if (!$sRow) {
            throw new RuntimeException('Invoice #' . $sid . ' was not found or cannot be accessed.');
        }

        $alreadySettled = (($sRow['status'] ?? 'Finalized') === 'Finalized');
        if ($alreadySettled) {
            throw new RuntimeException('Invoice #' . $sid . ' is already finalized and immutable.');
        }

        $stmtItems = $conn->prepare(
            "SELECT si.med_id, si.sale_qty, si.tot_price, si.batch_no, si.unit_price,
                    COALESCE(si.gst_percent, m.gst_percent, 0) AS gst_percent,
                    m.med_name, m.med_qty, COALESCE(m.category, '') AS category,
                    COALESCE(m.composition, '') AS composition,
                    COALESCE(m.drug_schedule, 'OTC') AS drug_schedule,
                    COALESCE(m.requires_rx, 0) AS requires_rx
             FROM sales_items si
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE si.sale_id = ?
             FOR UPDATE"
        );
        $stmtItems->bind_param('i', $sid);
        $stmtItems->execute();
        $resItems = $stmtItems->get_result();
        $items = [];
        while ($row = $resItems->fetch_assoc()) {
            $items[] = $row;
        }
        $stmtItems->close();

        if (empty($items)) {
            throw new RuntimeException('Cannot finalize an empty invoice. Add at least one medicine first.');
        }

        // Controlled-drug & scheduled Rx compliance checks
        $hasScheduledRx = false;
        $controlledItems = [];
        foreach ($items as $it) {
            $sched = normalize_drug_schedule($it['drug_schedule'] ?? 'OTC');
            if ((int)($it['requires_rx'] ?? 0) === 1 || is_rx_required_schedule($sched)) {
                $hasScheduledRx = true;
            }
            if (is_controlled_register_schedule($sched)) {
                $it['drug_schedule'] = $sched;
                $controlledItems[] = $it;
            }
        }

        $cid = (int)$sRow['c_id'];
        $effectiveRxId = !empty($sRow['rx_id']) ? (int)$sRow['rx_id'] : (int)($post['rx_id'] ?? 0);
        $verifiedRxRow = null;
        if ($effectiveRxId > 0) {
            $stmtRx = $conn->prepare(
                "SELECT rx_id, doctor_name, doctor_reg_no FROM prescriptions WHERE rx_id = ? AND c_id = ? AND status = 'Verified' LIMIT 1 FOR UPDATE"
            );
            $stmtRx->bind_param('ii', $effectiveRxId, $cid);
            $stmtRx->execute();
            $verifiedRxRow = $stmtRx->get_result()->fetch_assoc();
            $stmtRx->close();
        }

        if ($hasScheduledRx && !$verifiedRxRow) {
            throw new RuntimeException('Checkout blocked: Scheduled / prescription medicine requires a Verified prescription linked to this customer.');
        }

        // Patient allergy screening — requires explicit override confirmation & reason
        $allergyConflicts = check_customer_allergies($conn, $cid, $items);
        $allergyOverrideReason = '';
        if (!empty($allergyConflicts)) {
            $allergyOverrideReason = mb_substr(trim((string)($post['allergy_override_reason'] ?? '')), 0, 500);
            $overrideConfirmed = ((string)($post['allergy_override_confirmed'] ?? '') === '1');
            if (!$overrideConfirmed || mb_strlen($allergyOverrideReason) < 5) {
                throw new RuntimeException(
                    'Checkout blocked: Patient allergy conflict detected! A clinical override reason (minimum 5 characters) and explicit confirmation are required.'
                );
            }
        }

        // Schedule H1 / X / NDPS mandatory statutory register details
        $ctrlDetails = null;
        if (!empty($controlledItems)) {
            $patientName = trim((string)($post['ctrl_patient_name'] ?? ''));
            $patientAgeRaw = trim((string)($post['ctrl_patient_age'] ?? ''));
            $patientAge = ctype_digit($patientAgeRaw) ? (int)$patientAgeRaw : 0;
            $patientAddress = trim((string)($post['ctrl_patient_address'] ?? ''));
            $doctorName = trim((string)($post['ctrl_doctor_name'] ?? ''));
            $doctorRegNo = trim((string)($post['ctrl_doctor_reg_no'] ?? ''));

            if ($patientName === '' || $patientAge < 1 || $patientAge > 130 || $patientAddress === '' || $doctorName === '' || $doctorRegNo === '') {
                throw new RuntimeException(
                    'Checkout blocked: Schedule H1/X/NDPS dispensing requires patient name, patient age (1-130), patient address, doctor name, and doctor registration number.'
                );
            }
            foreach ($controlledItems as $ci) {
                if ((int)$ci['sale_qty'] <= 0) {
                    throw new RuntimeException('Checkout blocked: Invalid quantity dispensed for controlled drug.');
                }
            }
            $ctrlDetails = [
                'patient_name' => mb_substr($patientName, 0, 120),
                'patient_age' => $patientAge,
                'patient_address' => mb_substr($patientAddress, 0, 255),
                'doctor_name' => mb_substr($doctorName, 0, 120),
                'doctor_reg_no' => mb_substr($doctorRegNo, 0, 60),
            ];
        }

        // Validate bill-level discount
        $billDiscType = trim((string)($post['bill_discount_type'] ?? 'none'));
        if (!in_array($billDiscType, ['none', 'percent', 'amount'], true)) {
            throw new RuntimeException('Invalid bill discount type.');
        }
        $rawDiscVal = trim((string)($post['bill_discount_value'] ?? '0'));
        if ($rawDiscVal !== '' && !is_numeric($rawDiscVal)) {
            throw new RuntimeException('Bill discount value must be a valid number.');
        }
        $billDiscVal = max(0.0, round((float)$rawDiscVal, 2, PHP_ROUND_HALF_UP));
        if ($billDiscType === 'percent' && $billDiscVal > 100.0) {
            throw new RuntimeException('Percentage bill discount cannot exceed 100%.');
        }
        if ($billDiscType === 'none') {
            $billDiscVal = 0.0;
        }

        // Optional Coupon / Promotion evaluation (locked FOR UPDATE)
        $promoCodeInput = trim((string)($post['promo_code'] ?? ''));
        $promoId = null;
        $promoCodeApplied = null;
        $promoDiscountAmt = 0.0;
        $promoSummary = null;
        $promoFreeNote = null;
        if ($promoCodeInput !== '') {
            $promoEval = evaluate_promotion_code($conn, $promoCodeInput, $cid, $items, true);
            if (!$promoEval['ok']) {
                throw new RuntimeException((string)$promoEval['error']);
            }
            $promoId = (int)$promoEval['promo']['promo_id'];
            $promoCodeApplied = (string)$promoEval['promo']['code'];
            $promoDiscountAmt = (float)$promoEval['discount_amt'];
            $promoSummary = (string)$promoEval['summary'];
            $promoFreeNote = $promoEval['free_item_note'];
        }

        // First pass to know bill subtotal after bill & coupon discounts for capping loyalty redemption
        $preCalc = calculate_invoice_totals($items, $billDiscType, $billDiscVal, 0.0, $promoDiscountAmt);
        $afterCommDisc = max(0.0, round($preCalc['subtotal'] - $preCalc['bill_discount_amt'] - $preCalc['promo_discount_amt'], 2, PHP_ROUND_HALF_UP));

        // Family-pooled loyalty context & tier earn multiplier
        $loyCtx = get_customer_loyalty_context($conn, $cid, false);
        $availPts = max(0, (int)$loyCtx['pooled_points']);
        $requestedRedeem = max(0, (int)($post['redeem_points'] ?? 0));
        $redeem = min($requestedRedeem, $availPts, (int)floor($afterCommDisc));
        $loyaltyDiscountAmt = (float)$redeem;

        $calc = calculate_invoice_totals($items, $billDiscType, $billDiscVal, $loyaltyDiscountAmt, $promoDiscountAmt);
        $netTotal = $calc['grand_total'];

        // Strictly validate split payments sum == invoice grand total before persisting
        $payments = parse_and_validate_split_payments($post, $netTotal);

        // Credit ("Khata") limit enforcement — blocks sales beyond limit unless Admin overrides with reason
        $creditSaleAmt = 0.0;
        foreach ($payments as $p) {
            if (($p['mode'] ?? '') === 'Credit') {
                $creditSaleAmt = round($creditSaleAmt + (float)$p['amount'], 2);
            }
        }
        $creditDueDate = null;
        $creditOverrideLog = null;
        if ($creditSaleAmt > 0.005) {
            $creditSum = get_customer_credit_summary($conn, $cid, true);
            $projectedDue = round($creditSum['current_due'] + $creditSaleAmt, 2);
            $creditLimit = (float)$creditSum['credit_limit'];
            $isAdminActor = ($restrictEmployeeId === null);

            if ($projectedDue > ($creditLimit + 0.005)) {
                if (!$isAdminActor) {
                    throw new RuntimeException(
                        'Checkout blocked: Credit sale (' . format_currency($creditSaleAmt) . ') exceeds customer credit limit (' . format_currency($creditLimit) . '; current due ' . format_currency($creditSum['current_due']) . '). Only an Administrator can override credit limits.'
                    );
                }
                $ovConfirm = ((string)($post['credit_override_confirmed'] ?? '') === '1');
                $ovReason = mb_substr(trim((string)($post['credit_override_reason'] ?? '')), 0, 500);
                if (!$ovConfirm || mb_strlen($ovReason) < 5) {
                    throw new RuntimeException(
                        'Checkout blocked: Credit sale (' . format_currency($creditSaleAmt) . ') exceeds customer credit limit (' . format_currency($creditLimit) . '; current due ' . format_currency($creditSum['current_due']) . '). Confirm Admin override with a reason (min 5 characters) to proceed.'
                    );
                }
                $creditOverrideLog = [
                    'c_id' => $cid,
                    'credit_limit' => $creditLimit,
                    'previous_due' => $creditSum['current_due'],
                    'new_credit_amt' => $creditSaleAmt,
                    'projected_due' => $projectedDue,
                    'override_reason' => $ovReason,
                ];
            }
            $dueDays = max(1, (int)($creditSum['credit_due_days'] ?? 30));
            $creditDueDate = date('Y-m-d', strtotime('+' . $dueDays . ' days'));
        }

        // Tier-based loyalty earn multiplier (Bronze 1x, Silver 1.25x, Gold 1.5x)
        $earnInfo = calculate_loyalty_earn_points($netTotal, $availPts);
        $earned = (int)$earnInfo['points'];

        // Save discount, coupon, credit due date, Rx link & loyalty inputs on Draft sale, then invoke TOTAL_AMT
        $rxParamForSale = ($verifiedRxRow && $effectiveRxId > 0) ? $effectiveRxId : (!empty($sRow['rx_id']) ? (int)$sRow['rx_id'] : null);
        $updDraft = $conn->prepare(
            "UPDATE sales
             SET bill_discount_type = ?, bill_discount_value = ?,
                 promo_id = ?, promo_code = ?, promo_discount_amt = ?, promo_summary = ?,
                 credit_due_date = ?, discount_amt = ?, points_redeemed = ?, points_earned = ?, rx_id = ?
             WHERE sale_id = ? AND status <> 'Finalized'"
        );
        $promoDiscParam = (float)$calc['promo_discount_amt'];
        $updDraft->bind_param(
            'sdisdssdiiii',
            $billDiscType,
            $billDiscVal,
            $promoId,
            $promoCodeApplied,
            $promoDiscParam,
            $promoSummary,
            $creditDueDate,
            $loyaltyDiscountAmt,
            $redeem,
            $earned,
            $rxParamForSale,
            $sid
        );
        $updDraft->execute();
        $updDraft->close();

        // Stored procedure consistently calculates per-line GST, bill & promo discounts, loyalty discount, and round-off
        recalculate_sale_total($conn, $sid);

        // Verify stored procedure output and persist exact finalized header + lock status
        $stmtVerify = $conn->prepare('SELECT total_amt FROM sales WHERE sale_id = ? LIMIT 1');
        $stmtVerify->bind_param('i', $sid);
        $stmtVerify->execute();
        $verRow = $stmtVerify->get_result()->fetch_assoc();
        $stmtVerify->close();
        $spTotal = $verRow ? round((float)$verRow['total_amt'], 2) : $netTotal;

        // If database permissions skipped SP auto-upgrade on legacy install, ensure exact GST columns are written
        if (abs($spTotal - $netTotal) > 0.001) {
            foreach ($calc['lines'] as $line) {
                $stmtLine = $conn->prepare(
                    'UPDATE sales_items SET taxable_amt = ?, cgst_amt = ?, sgst_amt = ? WHERE sale_id = ? AND med_id = ?'
                );
                $lineMedId = (int)$line['med_id'];
                $stmtLine->bind_param('dddii', $line['taxable_amt'], $line['cgst_amt'], $line['sgst_amt'], $sid, $lineMedId);
                $stmtLine->execute();
                $stmtLine->close();
            }
            $updFallback = $conn->prepare(
                "UPDATE sales
                 SET subtotal_amt = ?, bill_discount_amt = ?, promo_discount_amt = ?, taxable_amt = ?, cgst_amt = ?, sgst_amt = ?, round_off = ?, total_amt = ?
                 WHERE sale_id = ? AND status <> 'Finalized'"
            );
            $updFallback->bind_param(
                'ddddddddi',
                $calc['subtotal'],
                $calc['bill_discount_amt'],
                $calc['promo_discount_amt'],
                $calc['taxable_amt'],
                $calc['cgst_amt'],
                $calc['sgst_amt'],
                $calc['round_off'],
                $netTotal,
                $sid
            );
            $updFallback->execute();
            $updFallback->close();
        }

        // Lock invoice permanently as Finalized
        $updLock = $conn->prepare("UPDATE sales SET status = 'Finalized' WHERE sale_id = ? AND status <> 'Finalized'");
        $updLock->bind_param('i', $sid);
        $updLock->execute();
        $updLock->close();

        // Persist split payments
        $delPay = $conn->prepare('DELETE FROM sales_payments WHERE sale_id = ?');
        $delPay->bind_param('i', $sid);
        $delPay->execute();
        $delPay->close();

        if (!empty($payments)) {
            $insPay = $conn->prepare(
                'INSERT INTO sales_payments (sale_id, payment_mode, amount, reference_no) VALUES (?, ?, ?, ?)'
            );
            foreach ($payments as $p) {
                $pMode = (string)$p['mode'];
                $pAmt = (float)$p['amount'];
                $pRef = $p['reference_no'];
                $insPay->bind_param('isds', $sid, $pMode, $pAmt, $pRef);
                $insPay->execute();
            }
            $insPay->close();
        }

        // Record Promotion Redemption (if coupon applied)
        if ($promoId !== null && $promoId > 0) {
            record_promotion_redemption_tx($conn, $promoId, $sid, $cid, $calc['promo_discount_amt'], $promoFreeNote);
        }

        // Record Customer Credit (Khata) Charge entry if paid with Credit mode
        $actorLabel = (string)($_SESSION['user'] ?? 'system');
        if ($creditSaleAmt > 0.005 && $creditDueDate !== null) {
            record_customer_credit_charge_tx(
                $conn,
                $cid,
                $sid,
                $creditSaleAmt,
                $creditDueDate,
                $actorLabel,
                $creditOverrideLog !== null ? ('Credit limit override: ' . $creditOverrideLog['override_reason']) : null
            );
        }

        // Optional Chronic Refill Schedule ("Repeat every N days")
        $refillsCreated = 0;
        if ((string)($post['refill_enabled'] ?? '') === '1') {
            $refillInterval = max(7, min(180, (int)($post['refill_interval_days'] ?? 30)));
            $refillNotes = trim((string)($post['refill_notes'] ?? ''));
            $refillsCreated = create_chronic_refill_schedules_tx($conn, $cid, $sid, $items, $refillInterval, $actorLabel, $refillNotes);
        }

        // Family-pooled FIFO Loyalty Redemption & 12-Month Expiring Tier-Multiplied Earn
        if ($redeem > 0) {
            redeem_loyalty_points_fifo_tx($conn, $cid, $sid, $redeem);
        }
        if ($earned > 0) {
            earn_loyalty_points_tx($conn, $cid, $sid, $earned, $earnInfo['tier_label'], $earnInfo['multiplier']);
        }

        // Auto-write statutory controlled_register rows for every Schedule H1 / X / NDPS drug sold
        $loggedControlled = [];
        if ($ctrlDetails !== null && !empty($controlledItems)) {
            $entryDate = !empty($sRow['s_date']) ? (string)$sRow['s_date'] : date('Y-m-d');
            $pharmId = (int)$sRow['e_id'];
            $insCtrl = $conn->prepare(
                'INSERT INTO controlled_register
                 (entry_date, sale_id, med_id, drug_schedule, batch_no, qty_dispensed, patient_name, patient_age, patient_address, doctor_name, doctor_reg_no, pharmacist_id, balance_after)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($controlledItems as $ci) {
                $cMedId = (int)$ci['med_id'];
                $cSched = (string)$ci['drug_schedule'];
                $cBatch = !empty($ci['batch_no']) ? (string)$ci['batch_no'] : 'General';
                $cQty = (int)$ci['sale_qty'];
                $cBal = max(0, (int)$ci['med_qty']);
                $insCtrl->bind_param(
                    'siissisisssii',
                    $entryDate,
                    $sid,
                    $cMedId,
                    $cSched,
                    $cBatch,
                    $cQty,
                    $ctrlDetails['patient_name'],
                    $ctrlDetails['patient_age'],
                    $ctrlDetails['patient_address'],
                    $ctrlDetails['doctor_name'],
                    $ctrlDetails['doctor_reg_no'],
                    $pharmId,
                    $cBal
                );
                $insCtrl->execute();
                $loggedControlled[] = [
                    'reg_id' => (int)$conn->insert_id,
                    'med_id' => $cMedId,
                    'drug_schedule' => $cSched,
                    'qty_dispensed' => $cQty,
                    'balance_after' => $cBal,
                ];
            }
            $insCtrl->close();
        }

        // Mark linked prescription as Dispensed
        if ($rxParamForSale !== null && $rxParamForSale > 0) {
            $rxId = (int)$rxParamForSale;
            $updRx = $conn->prepare("UPDATE prescriptions SET status = 'Dispensed', sale_id = ? WHERE rx_id = ? AND status = 'Verified'");
            $updRx->bind_param('ii', $sid, $rxId);
            $updRx->execute();
            $updRx->close();
        }

        $conn->commit();
        audit_log('pos_finalize', 'sale', (string)$sid, ['status' => 'Draft'], [
            'status' => 'Finalized',
            'subtotal' => $calc['subtotal'],
            'bill_discount_amt' => $calc['bill_discount_amt'],
            'promo_code' => $promoCodeApplied,
            'promo_discount_amt' => $calc['promo_discount_amt'],
            'loyalty_discount' => $calc['loyalty_discount'],
            'taxable_amt' => $calc['taxable_amt'],
            'cgst_amt' => $calc['cgst_amt'],
            'sgst_amt' => $calc['sgst_amt'],
            'round_off' => $calc['round_off'],
            'total_amt' => $netTotal,
            'payments' => $payments,
            'credit_sale_amt' => $creditSaleAmt,
            'refills_created' => $refillsCreated,
            'controlled_entries' => count($loggedControlled),
        ], $conn);
        if ($creditOverrideLog !== null) {
            audit_log('credit_limit_override', 'sale', (string)$sid, null, $creditOverrideLog, $conn);
        }
        foreach ($loggedControlled as $lc) {
            audit_log('controlled_register_entry', 'controlled_register', (string)$lc['reg_id'], null, array_merge($lc, ['sale_id' => $sid]), $conn);
        }
        if (!empty($allergyConflicts) && $allergyOverrideReason !== '') {
            audit_log('allergy_override', 'sale', (string)$sid, null, [
                'c_id' => $cid,
                'override_reason' => $allergyOverrideReason,
                'conflicts' => $allergyConflicts,
            ], $conn);
        }
        return [
            'ok' => true,
            'net_total' => $netTotal,
            'earned' => $earned,
            'redeemed' => $redeem,
        ];
    } catch (RuntimeException $e) {
        $conn->rollback();
        return ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        $conn->rollback();
        return ['ok' => false, 'error' => 'Could not finalize invoice. Please try again.'];
    }
}

/**
 * Render the complete GST Tax Invoice + Draft Checkout & Split Payment UI.
 */
function render_pos_invoice_view(array $saleInfo, array $items, array $payments, array $settings, array $opts): void
{
    $selfUrl = $opts['self_url'] ?? 'pos2.php';
    $pos1Url = $opts['pos1_url'] ?? 'pos1.php';
    $deleteUrl = $opts['delete_url'] ?? 'pos-delete.php';
    $roleLabel = $opts['role_label'] ?? 'Served by';
    $fallbackEmp = $opts['fallback_emp'] ?? 'Admin';
    $checkoutError = (string)($opts['error'] ?? '');
    $postData = $opts['post'] ?? [];
    $customerVerifiedRx = $opts['verified_rx_list'] ?? [];
    $controlledEntries = $opts['controlled_entries'] ?? [];
    $allergyConflicts = $opts['allergy_conflicts'] ?? [];
    $isAdminActor = !empty($opts['is_admin']);
    $loyaltyCtx = $opts['loyalty_ctx'] ?? null;
    $creditSummary = $opts['credit_summary'] ?? null;
    $shareToken = $opts['share_token'] ?? null;

    $saleId = (int)$saleInfo['sale_id'];
    $isFinalized = (($saleInfo['status'] ?? 'Finalized') === 'Finalized');
    $availPts = $loyaltyCtx ? max(0, (int)$loyaltyCtx['pooled_points']) : max(0, (int)($saleInfo['loyalty_points'] ?? 0));
    $tierInfo = $loyaltyCtx ? $loyaltyCtx['tier'] : loyalty_tier($availPts);
    $currencySymbol = (string)($settings['currency_symbol'] ?? get_currency_symbol());

    $hasScheduledRx = false;
    $controlledCartItems = [];
    foreach ($items as $it) {
        $sched = normalize_drug_schedule($it['drug_schedule'] ?? 'OTC');
        if ((int)($it['requires_rx'] ?? 0) === 1 || is_rx_required_schedule($sched)) {
            $hasScheduledRx = true;
        }
        if (is_controlled_register_schedule($sched)) {
            $it['drug_schedule'] = $sched;
            $controlledCartItems[] = $it;
        }
    }
    $hasControlledDrug = !empty($controlledCartItems);
    $hasVerifiedRxLinked = !empty($saleInfo['rx_id']) && in_array((string)($saleInfo['rx_status'] ?? ''), ['Verified', 'Dispensed'], true);

    $billDiscType = (string)($saleInfo['bill_discount_type'] ?? 'none');
    $billDiscVal = (float)($saleInfo['bill_discount_value'] ?? 0);
    $promoDiscSaved = (float)($saleInfo['promo_discount_amt'] ?? 0);
    $loyaltyDisc = (float)($saleInfo['discount_amt'] ?? 0);

    // Compute live breakdown from items (and reconcile with saved snapshot when Finalized)
    $calc = calculate_invoice_totals($items, $billDiscType, $billDiscVal, $loyaltyDisc, $promoDiscSaved);

    $displaySubtotal = $isFinalized && (float)($saleInfo['subtotal_amt'] ?? 0) > 0
        ? (float)$saleInfo['subtotal_amt']
        : $calc['subtotal'];
    $displayBillDisc = $isFinalized
        ? (float)($saleInfo['bill_discount_amt'] ?? $calc['bill_discount_amt'])
        : $calc['bill_discount_amt'];
    $displayTaxable = $isFinalized && (float)($saleInfo['taxable_amt'] ?? 0) > 0
        ? (float)$saleInfo['taxable_amt']
        : $calc['taxable_amt'];
    $displayCgst = $isFinalized && ((float)($saleInfo['cgst_amt'] ?? 0) > 0 || $calc['cgst_amt'] == 0.0)
        ? (float)($saleInfo['cgst_amt'] ?? $calc['cgst_amt'])
        : $calc['cgst_amt'];
    $displaySgst = $isFinalized && ((float)($saleInfo['sgst_amt'] ?? 0) > 0 || $calc['sgst_amt'] == 0.0)
        ? (float)($saleInfo['sgst_amt'] ?? $calc['sgst_amt'])
        : $calc['sgst_amt'];
    $displayRoundOff = $isFinalized
        ? (float)($saleInfo['round_off'] ?? $calc['round_off'])
        : $calc['round_off'];
    $displayTotal = $isFinalized
        ? (float)$saleInfo['total_amt']
        : $calc['grand_total'];

    $maxRedeem = min($availPts, (int)floor($calc['subtotal']));
    $hasLogo = !empty($settings['logo_path']);

    // Form default values (preserve POST values when validation failed)
    $formDiscType = (string)($postData['bill_discount_type'] ?? $billDiscType);
    $formDiscVal = (string)($postData['bill_discount_value'] ?? ($billDiscVal > 0 ? number_format($billDiscVal, 2, '.', '') : '0'));
    $formRedeem = (string)($postData['redeem_points'] ?? '0');

    $formPayments = [];
    if (!empty($postData['payment_mode']) && is_array($postData['payment_mode'])) {
        $pm = $postData['payment_mode'];
        $pa = is_array($postData['payment_amount'] ?? null) ? $postData['payment_amount'] : [];
        $pr = is_array($postData['payment_ref'] ?? null) ? $postData['payment_ref'] : [];
        for ($i = 0; $i < count($pm); $i++) {
            $formPayments[] = [
                'mode' => (string)($pm[$i] ?? 'Cash'),
                'amount' => (string)($pa[$i] ?? ''),
                'ref' => (string)($pr[$i] ?? ''),
            ];
        }
    }
    if (empty($formPayments)) {
        $formPayments[] = [
            'mode' => 'Cash',
            'amount' => number_format($displayTotal, 2, '.', ''),
            'ref' => '',
        ];
    }

    // Items payload for live JS preview during Draft checkout
    $jsItems = [];
    foreach ($items as $it) {
        $jsItems[] = [
            'tot_price' => round((float)$it['tot_price'], 2),
            'gst_percent' => round((float)($it['gst_percent'] ?? 0), 2),
        ];
    }
    ?>

    <?php if ($checkoutError !== ''): ?>
      <div class="alert alert-error no-print" role="alert"><span><?= e($checkoutError) ?></span></div>
    <?php endif; ?>

    <section class="card invoice-sheet">
      <!-- Pharmacy Header from Settings (Visible on Screen & Print) -->
      <div class="invoice-brand-header">
        <?php if ($hasLogo): ?>
          <img src="logo-file.php" alt="<?= e($settings['pharmacy_name']) ?> logo" class="invoice-brand-logo">
        <?php endif; ?>
        <div class="invoice-brand-info">
          <div class="invoice-title-row">
            <h2 class="invoice-brand-name"><?= e($settings['pharmacy_name']) ?></h2>
            <span class="badge <?= $isFinalized ? 'badge-success' : 'badge-warning' ?>">
              <?= $isFinalized ? 'TAX INVOICE' : 'DRAFT INVOICE' ?> #<?= $saleId ?>
            </span>
          </div>
          <?php if (!empty($settings['pharmacy_address'])): ?>
            <div class="invoice-brand-address"><?= e($settings['pharmacy_address']) ?></div>
          <?php endif; ?>
          <div class="invoice-brand-meta">
            <?php if (!empty($settings['pharmacy_phone'])): ?>
              <span>Phone: <strong><?= e($settings['pharmacy_phone']) ?></strong></span>
            <?php endif; ?>
            <?php if (!empty($settings['gstin'])): ?>
              <span>GSTIN: <strong><?= e($settings['gstin']) ?></strong></span>
            <?php endif; ?>
            <?php if (!empty($settings['dl_no_20'])): ?>
              <span>DL No. 20: <strong><?= e($settings['dl_no_20']) ?></strong></span>
            <?php endif; ?>
            <?php if (!empty($settings['dl_no_21'])): ?>
              <span>DL No. 21: <strong><?= e($settings['dl_no_21']) ?></strong></span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="invoice-meta">
        <div class="invoice-meta-item">
          <small>Customer</small>
          <strong><?= e($saleInfo['customer_name'] ?: ('Customer #' . $saleInfo['c_id'])) ?></strong>
          <div class="field-hint num"><?= e($saleInfo['c_phno'] ?: 'N/A') ?></div>
        </div>
        <div class="invoice-meta-item">
          <small>Date &amp; Time</small>
          <strong class="num"><?= e($saleInfo['s_date']) ?></strong>
          <div class="field-hint num"><?= e($saleInfo['s_time']) ?></div>
        </div>
        <div class="invoice-meta-item">
          <small><?= e($roleLabel) ?></small>
          <strong><?= e($saleInfo['emp_name'] ?: $fallbackEmp) ?></strong>
          <div class="field-hint">
            Loyalty: <?= $availPts ?> pts (<?= e($tierInfo['label']) ?> <?= e(rtrim(rtrim(number_format((float)($tierInfo['multiplier'] ?? 1.0), 2), '0'), '.')) ?>x)
            <?php if (!empty($loyaltyCtx['family_name'])): ?>
              &bull; Family: <?= e($loyaltyCtx['family_name']) ?>
            <?php endif; ?>
          </div>
        </div>
        <div class="invoice-meta-item">
          <small>Invoice Status</small>
          <strong><?= $isFinalized ? 'Finalized (Immutable)' : 'Draft' ?></strong>
          <div class="field-hint"><?= !empty($saleInfo['rx_id']) ? ('Linked Rx #' . (int)$saleInfo['rx_id']) : 'Walk-in / Counter' ?></div>
        </div>
      </div>

      <!-- Line Items with HSN, MRP, Taxable, CGST, SGST -->
      <div class="table-wrapper" tabindex="0" role="region" aria-label="Invoice line items">
        <table class="data-table invoice-items-table">
          <thead>
            <tr>
              <th scope="col">#</th>
              <th scope="col">Medicine &amp; Batch</th>
              <th scope="col">HSN</th>
              <th scope="col">Qty</th>
              <th scope="col">MRP</th>
              <th scope="col">Rate</th>
              <th scope="col">Taxable</th>
              <th scope="col">GST%</th>
              <th scope="col">CGST</th>
              <th scope="col">SGST</th>
              <th scope="col">Total</th>
              <th scope="col" class="no-print">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($calc['lines'])): ?>
              <tr><td colspan="12" class="empty-state">No medicines in this invoice yet.</td></tr>
            <?php else: ?>
              <?php foreach ($calc['lines'] as $idx => $item):
                $lineMrp = (float)($item['mrp'] ?? 0) > 0 ? (float)$item['mrp'] : (float)($item['unit_price'] ?? $item['med_price']);
                $lineRate = (float)($item['unit_price'] ?? 0) > 0 ? (float)$item['unit_price'] : (float)$item['med_price'];
                $lineGst = (float)($item['gst_percent'] ?? 0);
                $lineTaxable = $isFinalized && (float)($item['saved_taxable_amt'] ?? 0) > 0 ? (float)$item['saved_taxable_amt'] : (float)$item['taxable_amt'];
                $lineCgst = $isFinalized && ((float)($item['saved_cgst_amt'] ?? 0) > 0 || $lineGst == 0.0) ? (float)($item['saved_cgst_amt'] ?? $item['cgst_amt']) : (float)$item['cgst_amt'];
                $lineSgst = $isFinalized && ((float)($item['saved_sgst_amt'] ?? 0) > 0 || $lineGst == 0.0) ? (float)($item['saved_sgst_amt'] ?? $item['sgst_amt']) : (float)$item['sgst_amt'];
              ?>
                <tr>
                  <td class="num"><?= $idx + 1 ?></td>
                  <td>
                    <strong><?= e($item['med_name'] ?: ('Medicine #' . $item['med_id'])) ?></strong>
                    <?= drug_schedule_badge_html((string)($item['drug_schedule'] ?? 'OTC'), (int)($item['requires_rx'] ?? 0) === 1) ?>
                    <div class="field-hint">Batch: <code><?= e($item['batch_no'] ?: 'General') ?></code></div>
                  </td>
                  <td><code><?= e(!empty($item['hsn_code']) ? $item['hsn_code'] : '—') ?></code></td>
                  <td class="num"><?= (int)$item['sale_qty'] ?></td>
                  <td class="num"><?= e(format_currency($lineMrp)) ?></td>
                  <td class="num"><?= e(format_currency($lineRate)) ?></td>
                  <td class="num"><?= e(format_currency($lineTaxable)) ?></td>
                  <td class="num"><?= e(rtrim(rtrim(number_format($lineGst, 2), '0'), '.')) ?>%</td>
                  <td class="num"><?= e(format_currency($lineCgst)) ?></td>
                  <td class="num"><?= e(format_currency($lineSgst)) ?></td>
                  <td class="num"><strong><?= e(format_currency($item['tot_price'])) ?></strong></td>
                  <td class="no-print">
                    <?php if (!$isFinalized): ?>
                      <button type="button"
                              class="btn btn-sm btn-danger-soft"
                              data-delete-action="<?= e($deleteUrl) ?>"
                              data-delete-label="<?= e($item['med_name'] ?: 'Item') ?>"
                              data-delete-params="<?= e(json_encode(['slid' => $saleId, 'mid' => (int)$item['med_id'], 'return' => 'pos2'])) ?>">
                        <?= icon('trash', 14) ?><span>Remove</span>
                      </button>
                    <?php else: ?>
                      <span class="field-hint">Locked</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <!-- Per-Rate GST Summary + Totals Breakdown -->
      <?php if (!empty($calc['lines'])): ?>
        <div class="invoice-summary-grid">
          <div>
            <h3 class="invoice-sub-heading">GST Summary by Tax Rate (Intra-State)</h3>
            <div class="table-wrapper" tabindex="0" role="region" aria-label="Per-rate GST summary">
              <table class="data-table compact-table">
                <thead>
                  <tr>
                    <th scope="col">GST Slab</th>
                    <th scope="col">Taxable</th>
                    <th scope="col">CGST</th>
                    <th scope="col">SGST</th>
                    <th scope="col">Total Tax</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($calc['rate_summary'] as $rs):
                    $halfLabel = rtrim(rtrim(number_format($rs['cgst_rate'], 2), '0'), '.');
                    $fullLabel = rtrim(rtrim(number_format($rs['gst_percent'], 2), '0'), '.');
                  ?>
                    <tr>
                      <td><strong><?= e($fullLabel) ?>%</strong> <span class="field-hint">(<?= e($halfLabel) ?>%+<?= e($halfLabel) ?>%)</span></td>
                      <td class="num"><?= e(format_currency($rs['taxable'])) ?></td>
                      <td class="num"><?= e(format_currency($rs['cgst'])) ?></td>
                      <td class="num"><?= e(format_currency($rs['sgst'])) ?></td>
                      <td class="num"><strong><?= e(format_currency($rs['total_tax'])) ?></strong></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
                <tfoot>
                  <tr>
                    <td><strong>Total GST</strong></td>
                    <td class="num"><strong><?= e(format_currency($displayTaxable)) ?></strong></td>
                    <td class="num"><strong><?= e(format_currency($displayCgst)) ?></strong></td>
                    <td class="num"><strong><?= e(format_currency($displaySgst)) ?></strong></td>
                    <td class="num"><strong><?= e(format_currency($displayCgst + $displaySgst)) ?></strong></td>
                  </tr>
                </tfoot>
              </table>
            </div>

            <?php if (!empty($payments)): ?>
              <h3 class="invoice-sub-heading" style="margin-block-start: 1rem;">Payment Breakdown</h3>
              <div class="table-wrapper" tabindex="0" role="region" aria-label="Payment modes">
                <table class="data-table compact-table">
                  <thead>
                    <tr>
                      <th scope="col">Mode</th>
                      <th scope="col">Reference</th>
                      <th scope="col">Amount</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php
                    $paidSum = 0.0;
                    foreach ($payments as $pay):
                      $paidSum += (float)$pay['amount'];
                    ?>
                      <tr>
                        <td><span class="badge badge-info"><?= e($pay['payment_mode']) ?></span></td>
                        <td><?= !empty($pay['reference_no']) ? '<code>' . e($pay['reference_no']) . '</code>' : '<span class="field-hint">—</span>' ?></td>
                        <td class="num"><strong><?= e(format_currency($pay['amount'])) ?></strong></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                  <tfoot>
                    <tr>
                      <td colspan="2"><strong>Total Paid</strong></td>
                      <td class="num"><strong><?= e(format_currency($paidSum)) ?></strong></td>
                    </tr>
                  </tfoot>
                </table>
              </div>
            <?php endif; ?>
          </div>

          <div class="invoice-totals-box">
            <dl class="invoice-totals-list">
              <div class="totals-row">
                <dt>Gross Subtotal (MRP / Tax-Incl.)</dt>
                <dd class="num"><?= e(format_currency($displaySubtotal)) ?></dd>
              </div>
              <?php if ($displayBillDisc > 0): ?>
                <div class="totals-row">
                  <dt>
                    Bill Discount
                    <?php if ($billDiscType === 'percent'): ?>
                      (<?= e(rtrim(rtrim(number_format($billDiscVal, 2), '0'), '.')) ?>%)
                    <?php endif; ?>
                  </dt>
                  <dd class="num">&minus;<?= e(format_currency($displayBillDisc)) ?></dd>
                </div>
              <?php endif; ?>
              <?php if (!empty($saleInfo['promo_code']) || $promoDiscSaved > 0): ?>
                <div class="totals-row">
                  <dt>Coupon Offer (<code><?= e($saleInfo['promo_code'] ?: 'PROMO') ?></code>)</dt>
                  <dd class="num">&minus;<?= e(format_currency($promoDiscSaved)) ?></dd>
                </div>
              <?php endif; ?>
              <div class="totals-row is-subtle">
                <dt>Taxable Value (Incl. in MRP)</dt>
                <dd class="num"><?= e(format_currency($displayTaxable)) ?></dd>
              </div>
              <div class="totals-row is-subtle">
                <dt>CGST + SGST (Incl. in MRP)</dt>
                <dd class="num"><?= e(format_currency($displayCgst)) ?> + <?= e(format_currency($displaySgst)) ?></dd>
              </div>
              <?php if ($loyaltyDisc > 0): ?>
                <div class="totals-row">
                  <dt>Loyalty Discount (<?= (int)$saleInfo['points_redeemed'] ?> pts)</dt>
                  <dd class="num">&minus;<?= e(format_currency($loyaltyDisc)) ?></dd>
                </div>
              <?php endif; ?>
              <div class="totals-row">
                <dt>Round-Off</dt>
                <dd class="num"><?= ($displayRoundOff >= 0 ? '+' : '') . e(format_currency($displayRoundOff)) ?></dd>
              </div>
              <div class="totals-row is-grand">
                <dt>Grand Total</dt>
                <dd class="num"><?= e(format_currency($displayTotal)) ?></dd>
              </div>
            </dl>
            <?php if (!empty($saleInfo['promo_summary'])): ?>
              <div class="alert alert-success" style="margin-block-start:0.55rem;padding:0.45rem 0.65rem;font-size:0.85rem;">
                <span><strong>Applied Offer:</strong> <?= e($saleInfo['promo_summary']) ?></span>
              </div>
            <?php endif; ?>
            <?php if (!empty($saleInfo['credit_due_date'])): ?>
              <div class="field-hint" style="margin-block-start:0.35rem;">
                Khata Credit Due Date: <strong><?= e($saleInfo['credit_due_date']) ?></strong>
              </div>
            <?php endif; ?>
            <div class="invoice-amount-words">
              <strong>Amount in Words:</strong> <?= e(amount_in_words($displayTotal, $currencySymbol)) ?>
            </div>
            <?php if ((int)($saleInfo['points_earned'] ?? 0) > 0): ?>
              <div class="field-hint" style="margin-block-start: 0.45rem;">
                Loyalty Earned: <strong>+<?= (int)$saleInfo['points_earned'] ?> pts</strong>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>

      <!-- Statutory Controlled-Drug Register Recorded Summary (Finalized) -->
      <?php if ($isFinalized && !empty($controlledEntries)): ?>
        <div class="controlled-compliance-box" style="margin-block-start: 1.15rem;">
          <div class="card-header" style="margin-block-end: 0.55rem;">
            <h3 class="invoice-sub-heading" style="margin: 0;">Statutory Controlled-Drug Register Recorded (<?= count($controlledEntries) ?>)</h3>
            <a href="h1-register.php" class="btn btn-secondary btn-sm no-print">View H1 Register</a>
          </div>
          <div class="table-wrapper">
            <table class="data-table compact-table">
              <thead>
                <tr>
                  <th scope="col">Reg #</th>
                  <th scope="col">Drug &amp; Schedule</th>
                  <th scope="col">Patient (Age &amp; Address)</th>
                  <th scope="col">Doctor &amp; Reg. No.</th>
                  <th scope="col">Qty</th>
                  <th scope="col">Balance</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($controlledEntries as $ce): ?>
                  <tr>
                    <td class="num">#<?= (int)$ce['reg_id'] ?></td>
                    <td><strong><?= e($ce['med_name']) ?></strong> <?= drug_schedule_badge_html((string)$ce['drug_schedule'], true) ?></td>
                    <td><?= e($ce['patient_name']) ?> (<?= (int)$ce['patient_age'] ?>y) &mdash; <span class="field-hint"><?= e($ce['patient_address']) ?></span></td>
                    <td><?= e($ce['doctor_name']) ?> <code><?= e($ce['doctor_reg_no']) ?></code></td>
                    <td class="num"><?= (int)$ce['qty_dispensed'] ?></td>
                    <td class="num"><?= (int)$ce['balance_after'] ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>

      <!-- Interactive Draft Checkout Form (Bill Discount, Loyalty, Compliance & Split Payments) -->
      <?php if (!$isFinalized && !empty($items)): ?>
        <form method="post" action="<?= e($selfUrl) ?>?sid=<?= $saleId ?>" id="pos-checkout-form" class="checkout-panel no-print">
          <?= csrf_field() ?>
          <div class="card-header" style="margin-block-end: 0.85rem;">
            <h3 class="card-title">Finalize Bill: Compliance, Discount, Loyalty &amp; Split Payments</h3>
            <span class="badge badge-warning">Draft &mdash; Editable Until Finalized</span>
          </div>

          <?php if (!empty($allergyConflicts)):
            $prevOverrideReason = (string)($postData['allergy_override_reason'] ?? '');
            $prevOverrideChecked = ((string)($postData['allergy_override_confirmed'] ?? '') === '1');
          ?>
            <div class="clinical-warning-card is-severe" style="margin-block-end: 1rem;" role="alert">
              <div class="clinical-warning-title">
                <?= icon('shield-alert', 18) ?>
                <span>Patient Allergy Alert (<?= count($allergyConflicts) ?> Conflict<?= count($allergyConflicts) === 1 ? '' : 's' ?>) &mdash; Blocking Confirmation Required</span>
              </div>
              <ul class="clinical-warning-list">
                <?php foreach ($allergyConflicts as $ac): ?>
                  <li>
                    <strong>[<?= e($ac['severity']) ?>] <?= e($ac['med_name']) ?></strong> matches patient allergy to <strong><?= e($ac['ingredient']) ?></strong>
                    <?php if (!empty($ac['composition'])): ?>(Comp: <?= e($ac['composition']) ?>)<?php endif; ?>
                    <?php if (!empty($ac['reaction_notes'])): ?> &mdash; <?= e($ac['reaction_notes']) ?><?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
              <div class="form-grid" style="margin-block-start: 0.75rem;">
                <div class="form-field span-full">
                  <label for="allergy_override_reason">Clinical Override Reason (Logged to Audit Trail) <span class="req" aria-hidden="true">*</span></label>
                  <input type="text" id="allergy_override_reason" name="allergy_override_reason" maxlength="500" value="<?= e($prevOverrideReason) ?>" placeholder="Explain clinical justification or prescribing doctor confirmation (min 5 chars)...">
                </div>
                <div class="form-field span-full">
                  <label class="checkbox-inline" for="allergy_override_confirmed">
                    <input type="checkbox" id="allergy_override_confirmed" name="allergy_override_confirmed" value="1"<?= $prevOverrideChecked ? ' checked' : '' ?>>
                    <span>I confirm I have reviewed this patient allergy warning and authorize dispensing override.</span>
                  </label>
                </div>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($hasScheduledRx): ?>
            <div class="controlled-compliance-box<?= !$hasVerifiedRxLinked ? ' is-blocked' : '' ?>" style="margin-block-end: 1rem;">
              <div class="card-header" style="margin-block-end: 0.5rem;">
                <h4 class="invoice-sub-heading" style="margin: 0;">
                  <?= icon('shield-alert', 16) ?>
                  <span>Scheduled / Prescription Drug Compliance</span>
                </h4>
                <span class="badge <?= $hasVerifiedRxLinked ? 'badge-success' : 'badge-danger' ?>">
                  <?= $hasVerifiedRxLinked ? ('Verified Rx #' . (int)$saleInfo['rx_id'] . ' Linked') : 'Verified Rx Required' ?>
                </span>
              </div>

              <?php if (!$hasVerifiedRxLinked): ?>
                <?php if (!empty($customerVerifiedRx)): ?>
                  <div class="form-field" style="margin-block-end: 0.75rem;">
                    <label for="checkout_rx_id">Select Verified Prescription for this Customer <span class="req" aria-hidden="true">*</span></label>
                    <select id="checkout_rx_id" name="rx_id" required>
                      <option value="">Choose Verified Rx...</option>
                      <?php foreach ($customerVerifiedRx as $crx): ?>
                        <option value="<?= (int)$crx['rx_id'] ?>"<?= (string)($postData['rx_id'] ?? '') === (string)$crx['rx_id'] ? ' selected' : '' ?>>
                          Rx #<?= (int)$crx['rx_id'] ?> &bull; <?= e($crx['doctor_name']) ?><?= !empty($crx['doctor_reg_no']) ? ' (Reg: ' . e($crx['doctor_reg_no']) . ')' : '' ?> &bull; <?= e($crx['rx_date']) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                <?php else: ?>
                  <div class="alert alert-error" role="alert" style="margin-block-end: 0.75rem;">
                    <span>
                      <strong>Checkout Blocked:</strong> No Verified prescription exists for this customer.
                      <a href="prescriptions.php">Upload &amp; verify a prescription first</a>.
                    </span>
                  </div>
                <?php endif; ?>
              <?php endif; ?>

              <?php if ($hasControlledDrug):
                $defPatName = (string)($postData['ctrl_patient_name'] ?? ($saleInfo['customer_name'] ?? ''));
                $defPatAge = (string)($postData['ctrl_patient_age'] ?? ($saleInfo['c_age'] ?? ''));
                $defPatAddr = (string)($postData['ctrl_patient_address'] ?? '');
                $defDocName = (string)($postData['ctrl_doctor_name'] ?? ($saleInfo['rx_doctor_name'] ?? ''));
                $defDocReg = (string)($postData['ctrl_doctor_reg_no'] ?? ($saleInfo['rx_doctor_reg_no'] ?? ''));
              ?>
                <p class="field-hint" style="margin-block-end: 0.65rem;">
                  <strong>Schedule H1 / X / NDPS Statutory Register Required:</strong> Complete all prescriber and patient details below to automatically record dispensing in the statutory register.
                </p>
                <div class="form-grid" style="margin-block-end: 0.5rem;">
                  <div class="form-field">
                    <label for="ctrl_patient_name">Patient Name <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="ctrl_patient_name" name="ctrl_patient_name" maxlength="120" value="<?= e($defPatName) ?>" required>
                  </div>
                  <div class="form-field">
                    <label for="ctrl_patient_age">Patient Age <span class="req" aria-hidden="true">*</span></label>
                    <input type="number" id="ctrl_patient_age" name="ctrl_patient_age" min="1" max="130" value="<?= e($defPatAge) ?>" required>
                  </div>
                  <div class="form-field span-full">
                    <label for="ctrl_patient_address">Patient Address <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="ctrl_patient_address" name="ctrl_patient_address" maxlength="255" value="<?= e($defPatAddr) ?>" placeholder="House / Street, City, State" required>
                  </div>
                  <div class="form-field">
                    <label for="ctrl_doctor_name">Prescribing Doctor Name <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="ctrl_doctor_name" name="ctrl_doctor_name" maxlength="120" value="<?= e($defDocName) ?>" placeholder="e.g., Dr. Vikram Bhat" required>
                  </div>
                  <div class="form-field">
                    <label for="ctrl_doctor_reg_no">Doctor Registration No. <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="ctrl_doctor_reg_no" name="ctrl_doctor_reg_no" maxlength="60" value="<?= e($defDocReg) ?>" placeholder="e.g., KMC-48210" required>
                  </div>
                </div>
                <div class="field-hint">
                  Controlled items to log:
                  <?php foreach ($controlledCartItems as $ci): ?>
                    <strong><?= e($ci['med_name']) ?></strong> (<?= e($ci['drug_schedule']) ?> &times; <?= (int)$ci['sale_qty'] ?>)
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <div class="form-grid" style="margin-block-end: 1rem;">
            <div class="form-field">
              <label for="bill_discount_type">Bill-Level Discount Type</label>
              <select id="bill_discount_type" name="bill_discount_type">
                <option value="none"<?= $formDiscType === 'none' ? ' selected' : '' ?>>No Bill Discount</option>
                <option value="percent"<?= $formDiscType === 'percent' ? ' selected' : '' ?>>Percentage (%)</option>
                <option value="amount"<?= $formDiscType === 'amount' ? ' selected' : '' ?>>Flat Amount (<?= e($currencySymbol) ?>)</option>
              </select>
            </div>

            <div class="form-field">
              <label for="bill_discount_value">Discount Value</label>
              <input type="number" id="bill_discount_value" name="bill_discount_value" min="0" step="0.01" value="<?= e($formDiscVal) ?>">
            </div>

            <?php if ($maxRedeem > 0): ?>
              <div class="form-field">
                <label for="redeem_points">Redeem Loyalty Points (Max <?= $maxRedeem ?> pts<?= !empty($loyaltyCtx['family_name']) ? ' — Family Pool' : '' ?>)</label>
                <input type="number" id="redeem_points" name="redeem_points" min="0" max="<?= $maxRedeem ?>" value="<?= e($formRedeem) ?>">
              </div>
            <?php else: ?>
              <input type="hidden" id="redeem_points" name="redeem_points" value="0">
            <?php endif; ?>

            <div class="form-field">
              <label for="promo_code">Coupon / Promotion Code</label>
              <div style="display:flex;gap:0.4rem;">
                <input type="text" id="promo_code" name="promo_code" maxlength="40" value="<?= e((string)($postData['promo_code'] ?? '')) ?>" placeholder="e.g., SAVE10, FLAT25, BDAY-..." style="text-transform:uppercase;">
                <button type="button" class="btn btn-secondary btn-sm" id="btn-apply-promo">Apply</button>
              </div>
              <div id="promo-status-hint" class="field-hint"></div>
            </div>
          </div>

          <!-- Chronic Refill Schedule Toggle -->
          <div class="card" style="background:var(--surface-2);padding:0.75rem 0.9rem;margin-block-end:1rem;">
            <div style="display:flex;gap:0.85rem;align-items:center;flex-wrap:wrap;">
              <label class="checkbox-inline" for="refill_enabled" style="margin:0;font-weight:600;">
                <input type="checkbox" id="refill_enabled" name="refill_enabled" value="1"<?= (string)($postData['refill_enabled'] ?? '') === '1' ? ' checked' : '' ?>>
                <span>Chronic Refill Reminder: Repeat every</span>
              </label>
              <input type="number" id="refill_interval_days" name="refill_interval_days" min="7" max="180" value="<?= e((string)($postData['refill_interval_days'] ?? '30')) ?>" style="width:82px;" aria-label="Repeat every N days">
              <span>days</span>
              <input type="text" name="refill_notes" maxlength="255" value="<?= e((string)($postData['refill_notes'] ?? '')) ?>" placeholder="Optional refill reminder note..." style="flex:1;min-width:180px;">
            </div>
          </div>

          <?php if ($creditSummary && !empty($creditSummary['exists'])): ?>
            <div class="card" style="background:var(--surface-2);padding:0.75rem 0.9rem;margin-block-end:1rem;">
              <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;">
                <div style="font-size:0.88rem;">
                  <strong>Customer Credit (Khata):</strong>
                  Limit <strong><?= e(format_currency((float)$creditSummary['credit_limit'])) ?></strong> &bull;
                  Current Due <strong><?= e(format_currency((float)$creditSummary['current_due'])) ?></strong> &bull;
                  Available <strong><?= e(format_currency((float)$creditSummary['available_credit'])) ?></strong>
                </div>
                <a href="customer-khata.php?cid=<?= (int)$saleInfo['c_id'] ?>" class="btn btn-ghost btn-sm">View Khata</a>
              </div>
              <?php if ($isAdminActor): ?>
                <div style="margin-top:0.6rem;padding-top:0.6rem;border-top:1px dashed var(--border);display:flex;gap:0.65rem;align-items:center;flex-wrap:wrap;">
                  <label class="checkbox-inline" for="credit_override_confirmed" style="margin:0;">
                    <input type="checkbox" id="credit_override_confirmed" name="credit_override_confirmed" value="1"<?= (string)($postData['credit_override_confirmed'] ?? '') === '1' ? ' checked' : '' ?>>
                    <span>Admin Override Credit Limit (if exceeded)</span>
                  </label>
                  <input type="text" id="credit_override_reason" name="credit_override_reason" maxlength="500" value="<?= e((string)($postData['credit_override_reason'] ?? '')) ?>" placeholder="Override justification (min 5 chars, logged to Audit Trail)..." style="flex:1;min-width:220px;">
                </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <!-- Live Calculated Payable Preview -->
          <div class="checkout-live-strip" id="checkout-live-strip" aria-live="polite">
            <div><small>Subtotal</small><strong id="co-subtotal"><?= e(format_currency($displaySubtotal)) ?></strong></div>
            <div><small>Bill + Promo Disc.</small><strong id="co-bill-disc">&minus;<?= e(format_currency($displayBillDisc)) ?></strong></div>
            <div><small>Taxable</small><strong id="co-taxable"><?= e(format_currency($displayTaxable)) ?></strong></div>
            <div><small>CGST + SGST</small><strong id="co-gst"><?= e(format_currency($displayCgst + $displaySgst)) ?></strong></div>
            <div><small>Round-Off</small><strong id="co-round"><?= ($displayRoundOff >= 0 ? '+' : '') . e(format_currency($displayRoundOff)) ?></strong></div>
            <div class="is-accent"><small>Net Payable</small><strong id="co-grand"><?= e(format_currency($displayTotal)) ?></strong></div>
          </div>

          <!-- Split Payment Rows -->
          <div class="split-payments-box">
            <div class="card-header" style="margin-block-end: 0.65rem;">
              <h4 class="invoice-sub-heading" style="margin: 0;">Split Payments (Cash / UPI / Card / Credit)</h4>
              <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;">
                <span id="payment-balance-badge" class="badge badge-success">Balanced</span>
                <button type="button" class="btn btn-ghost btn-sm" id="btn-fill-remaining">Fill Remaining</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btn-add-payment">
                  <?= icon('plus', 14) ?><span>Add Payment Mode</span>
                </button>
              </div>
            </div>

            <div id="payment-rows" class="payment-rows">
              <?php foreach ($formPayments as $pIdx => $fp): ?>
                <div class="payment-row" data-payment-row>
                  <div class="form-field">
                    <label>Payment Mode</label>
                    <select name="payment_mode[]" required>
                      <?php foreach (allowed_payment_modes() as $modeOpt): ?>
                        <option value="<?= e($modeOpt) ?>"<?= $fp['mode'] === $modeOpt ? ' selected' : '' ?>><?= e($modeOpt) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="form-field">
                    <label>Amount (<?= e($currencySymbol) ?>)</label>
                    <input type="number" name="payment_amount[]" step="0.01" min="0" value="<?= e($fp['amount']) ?>" data-payment-amount required>
                  </div>
                  <div class="form-field">
                    <label>Reference No. (UTR / Card / Note)</label>
                    <input type="text" name="payment_ref[]" maxlength="100" value="<?= e($fp['ref']) ?>" placeholder="Optional reference">
                  </div>
                  <div class="payment-row-actions">
                    <button type="button" class="btn btn-sm btn-danger-soft" data-remove-payment aria-label="Remove payment row"<?= count($formPayments) === 1 ? ' hidden' : '' ?>>
                      <?= icon('trash', 14) ?>
                    </button>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="form-actions" style="margin-block-start: 1.1rem;">
            <button type="submit" name="custadd" value="1" class="btn btn-primary" id="btn-finalize-order">
              <?= icon('check', 16) ?><span>Complete Order &amp; Award Points</span>
            </button>
            <a href="<?= e($pos1Url) ?>?sid=<?= $saleId ?>" class="btn btn-secondary">
              <?= icon('arrow-left', 16) ?><span>Add More Items</span>
            </a>
            <a href="<?= e($pos1Url) ?>?new=1" class="btn btn-ghost">New Sale</a>
          </div>
        </form>

        <script>
          (function () {
            const items = <?= json_encode($jsItems, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const sym = <?= json_encode($currencySymbol, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const availPts = <?= (int)$availPts ?>;
            const modes = <?= json_encode(allowed_payment_modes(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const discTypeEl = document.getElementById('bill_discount_type');
            const discValEl = document.getElementById('bill_discount_value');
            const redeemEl = document.getElementById('redeem_points');
            const rowsWrap = document.getElementById('payment-rows');
            const addBtn = document.getElementById('btn-add-payment');
            const fillBtn = document.getElementById('btn-fill-remaining');
            const balBadge = document.getElementById('payment-balance-badge');
            const form = document.getElementById('pos-checkout-form');
            if (!rowsWrap || !discTypeEl || !discValEl) return;

            const round2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;
            const fmt = (n) => (n < 0 ? '-' : '') + sym + Math.abs(n).toFixed(2);

            let currentGrand = 0;
            let livePromoDiscount = 0;
            const saleIdJs = <?= (int)$saleId ?>;
            const promoInput = document.getElementById('promo_code');
            const promoBtn = document.getElementById('btn-apply-promo');
            const promoHint = document.getElementById('promo-status-hint');

            const computeTotals = () => {
              const subtotal = round2(items.reduce((s, it) => s + Number(it.tot_price || 0), 0));
              const dType = discTypeEl.value;
              const dVal = Math.max(0, round2(parseFloat(discValEl.value || '0') || 0));
              let billDisc = 0;
              if (dType === 'percent') {
                billDisc = Math.min(subtotal, round2((subtotal * Math.min(100, dVal)) / 100));
              } else if (dType === 'amount') {
                billDisc = Math.min(subtotal, dVal);
              }
              const promoDisc = Math.min(Math.max(0, round2(livePromoDiscount)), Math.max(0, round2(subtotal - billDisc)));
              const totalDisc = Math.min(subtotal, round2(billDisc + promoDisc));
              const ratio = subtotal > 0 ? (subtotal - totalDisc) / subtotal : 1;
              let taxable = 0, cgst = 0, sgst = 0;
              for (const it of items) {
                const eff = round2(Number(it.tot_price || 0) * ratio);
                const r = Number(it.gst_percent || 0);
                const t = r > 0 ? round2(eff / (1 + r / 100)) : eff;
                const g = round2(eff - t);
                const c = round2(g / 2);
                const s = round2(g - c);
                taxable = round2(taxable + t);
                cgst = round2(cgst + c);
                sgst = round2(sgst + s);
              }
              const afterBill = Math.max(0, round2(subtotal - totalDisc));
              const maxPts = Math.min(availPts, Math.floor(afterBill));
              if (redeemEl && redeemEl.type === 'number') {
                redeemEl.max = String(maxPts);
              }
              const redeem = Math.min(Math.max(0, parseInt(redeemEl?.value || '0', 10) || 0), maxPts);
              const netBefore = Math.max(0, round2(afterBill - redeem));
              const grand = Math.round(netBefore);
              const roundOff = round2(grand - netBefore);

              currentGrand = grand;
              document.getElementById('co-subtotal').textContent = fmt(subtotal);
              document.getElementById('co-bill-disc').textContent = '-' + fmt(totalDisc);
              document.getElementById('co-taxable').textContent = fmt(taxable);
              document.getElementById('co-gst').textContent = fmt(round2(cgst + sgst));
              document.getElementById('co-round').textContent = (roundOff >= 0 ? '+' : '') + fmt(roundOff);
              document.getElementById('co-grand').textContent = fmt(grand);

              // Auto-sync when there is only a single payment row
              const amtInputs = [...rowsWrap.querySelectorAll('[data-payment-amount]')];
              if (amtInputs.length === 1) {
                amtInputs[0].value = grand.toFixed(2);
              }
              updatePaymentBalance();
            };

            if (promoBtn && promoInput) {
              promoBtn.addEventListener('click', () => {
                const code = (promoInput.value || '').trim();
                if (!code) {
                  livePromoDiscount = 0;
                  if (promoHint) promoHint.textContent = '';
                  computeTotals();
                  return;
                }
                if (promoHint) promoHint.textContent = 'Validating coupon...';
                fetch('coupon-validate-api.php?sid=' + encodeURIComponent(String(saleIdJs)) + '&code=' + encodeURIComponent(code))
                  .then((r) => r.json())
                  .then((data) => {
                    if (data.ok) {
                      livePromoDiscount = Number(data.discount_amt || 0);
                      if (promoHint) promoHint.textContent = 'Applied: ' + (data.summary || code) + ' (-' + fmt(livePromoDiscount) + ')';
                    } else {
                      livePromoDiscount = 0;
                      if (promoHint) promoHint.textContent = 'Invalid: ' + (data.error || 'Coupon not eligible.');
                    }
                    computeTotals();
                  })
                  .catch(() => {
                    livePromoDiscount = 0;
                    if (promoHint) promoHint.textContent = 'Could not validate coupon right now.';
                    computeTotals();
                  });
              });
            }

            const updateRemoveButtons = () => {
              const rows = rowsWrap.querySelectorAll('[data-payment-row]');
              rows.forEach((row) => {
                const btn = row.querySelector('[data-remove-payment]');
                if (btn) btn.hidden = rows.length <= 1;
              });
            };

            const updatePaymentBalance = () => {
              const amtInputs = [...rowsWrap.querySelectorAll('[data-payment-amount]')];
              const paid = round2(amtInputs.reduce((s, inp) => s + Math.max(0, parseFloat(inp.value || '0') || 0), 0));
              const diff = round2(currentGrand - paid);
              if (!balBadge) return;
              if (Math.abs(diff) <= 0.001) {
                balBadge.className = 'badge badge-success';
                balBadge.textContent = 'Balanced (' + fmt(paid) + ')';
              } else if (diff > 0) {
                balBadge.className = 'badge badge-warning';
                balBadge.textContent = 'Remaining: ' + fmt(diff);
              } else {
                balBadge.className = 'badge badge-danger';
                balBadge.textContent = 'Overpaid by: ' + fmt(Math.abs(diff));
              }
            };

            const addPaymentRow = (defaultMode, defaultAmt) => {
              const row = document.createElement('div');
              row.className = 'payment-row';
              row.setAttribute('data-payment-row', '');
              const optsHtml = modes.map((m) => `<option value="${m}"${m === defaultMode ? ' selected' : ''}>${m}</option>`).join('');
              row.innerHTML =
                `<div class="form-field"><label>Payment Mode</label><select name="payment_mode[]" required>${optsHtml}</select></div>` +
                `<div class="form-field"><label>Amount (${sym})</label><input type="number" name="payment_amount[]" step="0.01" min="0" value="${defaultAmt}" data-payment-amount required></div>` +
                `<div class="form-field"><label>Reference No. (UTR / Card / Note)</label><input type="text" name="payment_ref[]" maxlength="100" value="" placeholder="Optional reference"></div>` +
                `<div class="payment-row-actions"><button type="button" class="btn btn-sm btn-danger-soft" data-remove-payment aria-label="Remove payment row">&times;</button></div>`;
              rowsWrap.appendChild(row);
              updateRemoveButtons();
              updatePaymentBalance();
            };

            rowsWrap.addEventListener('input', (e) => {
              if (e.target.matches('[data-payment-amount]')) updatePaymentBalance();
            });
            rowsWrap.addEventListener('click', (e) => {
              const btn = e.target.closest('[data-remove-payment]');
              if (!btn) return;
              const row = btn.closest('[data-payment-row]');
              if (row && rowsWrap.querySelectorAll('[data-payment-row]').length > 1) {
                row.remove();
                updateRemoveButtons();
                updatePaymentBalance();
              }
            });

            if (addBtn) {
              addBtn.addEventListener('click', () => {
                const amtInputs = [...rowsWrap.querySelectorAll('[data-payment-amount]')];
                const paid = round2(amtInputs.reduce((s, inp) => s + Math.max(0, parseFloat(inp.value || '0') || 0), 0));
                const rem = Math.max(0, round2(currentGrand - paid));
                const nextMode = modes[amtInputs.length % modes.length] || 'UPI';
                addPaymentRow(nextMode, rem.toFixed(2));
              });
            }

            if (fillBtn) {
              fillBtn.addEventListener('click', () => {
                const amtInputs = [...rowsWrap.querySelectorAll('[data-payment-amount]')];
                if (amtInputs.length === 0) return;
                const others = amtInputs.slice(0, -1).reduce((s, inp) => s + Math.max(0, parseFloat(inp.value || '0') || 0), 0);
                const rem = Math.max(0, round2(currentGrand - others));
                amtInputs[amtInputs.length - 1].value = rem.toFixed(2);
                updatePaymentBalance();
              });
            }

            discTypeEl.addEventListener('change', computeTotals);
            discValEl.addEventListener('input', computeTotals);
            if (redeemEl) redeemEl.addEventListener('input', computeTotals);

            if (form) {
              form.addEventListener('submit', (e) => {
                const amtInputs = [...rowsWrap.querySelectorAll('[data-payment-amount]')];
                const paid = round2(amtInputs.reduce((s, inp) => s + Math.max(0, parseFloat(inp.value || '0') || 0), 0));
                if (Math.abs(paid - currentGrand) > 0.001) {
                  e.preventDefault();
                  updatePaymentBalance();
                  amtInputs[amtInputs.length - 1]?.focus();
                  return;
                }

                // Blocking allergy override confirmation modal
                const allergyDialog = document.getElementById('allergy-override-dialog');
                const formReason = document.getElementById('allergy_override_reason');
                const formConfirm = document.getElementById('allergy_override_confirmed');
                if (allergyDialog && formReason && formConfirm) {
                  if (!formConfirm.checked || formReason.value.trim().length < 5) {
                    e.preventDefault();
                    const modalReason = document.getElementById('modal-allergy-reason');
                    const modalConfirm = document.getElementById('modal-allergy-confirm');
                    if (modalReason) modalReason.value = formReason.value;
                    if (modalConfirm) modalConfirm.checked = formConfirm.checked;
                    allergyDialog.showModal();
                  }
                }
              });
            }

            const allergyDialog = document.getElementById('allergy-override-dialog');
            if (allergyDialog) {
              const modalCancel = allergyDialog.querySelector('[data-allergy-cancel]');
              const modalProceed = document.getElementById('modal-allergy-proceed');
              const modalReason = document.getElementById('modal-allergy-reason');
              const modalConfirm = document.getElementById('modal-allergy-confirm');
              const modalErr = document.getElementById('modal-allergy-error');
              if (modalCancel) modalCancel.addEventListener('click', () => allergyDialog.close());
              if (modalProceed) {
                modalProceed.addEventListener('click', () => {
                  const rVal = (modalReason?.value || '').trim();
                  if (rVal.length < 5 || !modalConfirm?.checked) {
                    if (modalErr) {
                      modalErr.textContent = 'Enter a clinical override reason (at least 5 characters) and check the confirmation box.';
                      modalErr.hidden = false;
                    }
                    return;
                  }
                  const formReason = document.getElementById('allergy_override_reason');
                  const formConfirm = document.getElementById('allergy_override_confirmed');
                  if (formReason) formReason.value = rVal;
                  if (formConfirm) formConfirm.checked = true;
                  allergyDialog.close();
                  if (form) form.requestSubmit(document.getElementById('btn-finalize-order'));
                });
              }
            }

            updateRemoveButtons();
            computeTotals();
          })();
        </script>

        <?php if (!empty($allergyConflicts)): ?>
          <dialog id="allergy-override-dialog" class="modal-dialog" aria-labelledby="allergy-override-title">
            <div class="modal-card">
              <div class="modal-header">
                <span class="modal-icon-danger"><?= icon('shield-alert', 22) ?></span>
                <div>
                  <h2 id="allergy-override-title" class="modal-title">Blocking Patient Allergy Warning</h2>
                  <p class="modal-desc">One or more medicines in this invoice match the patient&rsquo;s recorded allergies. Override requires a reason and is permanently recorded in the Audit Trail.</p>
                </div>
              </div>
              <ul class="clinical-warning-list" style="margin-block: 0.75rem;">
                <?php foreach ($allergyConflicts as $ac): ?>
                  <li><strong>[<?= e($ac['severity']) ?>] <?= e($ac['med_name']) ?></strong> &rarr; Allergen: <strong><?= e($ac['ingredient']) ?></strong></li>
                <?php endforeach; ?>
              </ul>
              <div id="modal-allergy-error" class="alert alert-error" hidden></div>
              <div class="form-field" style="margin-block-end: 0.75rem;">
                <label for="modal-allergy-reason">Override Reason <span class="req" aria-hidden="true">*</span></label>
                <textarea id="modal-allergy-reason" rows="2" placeholder="Document physician approval or clinical rationale (min 5 chars)..."></textarea>
              </div>
              <label class="checkbox-inline" for="modal-allergy-confirm">
                <input type="checkbox" id="modal-allergy-confirm" value="1">
                <span>I confirm clinical override and accept logging to the Audit Trail.</span>
              </label>
              <div class="modal-actions">
                <button type="button" class="btn btn-secondary" data-allergy-cancel>Cancel &amp; Review Cart</button>
                <button type="button" class="btn btn-danger" id="modal-allergy-proceed">Confirm Override &amp; Finalize</button>
              </div>
            </div>
          </dialog>
        <?php endif; ?>
      <?php else: ?>
        <?php if ($isFinalized):
          $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
          $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
          $baseDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
          $publicUrl = $shareToken ? ($scheme . '://' . $host . $baseDir . '/receipt-public.php?token=' . $shareToken['token']) : '';
          $waShareMsg = $shareToken
              ? ('Thank you for visiting ' . ($settings['pharmacy_name'] ?? 'Pharmacia') . '! View your digital tax invoice #' . $saleId . ' (' . format_currency($displayTotal) . '): ' . $publicUrl)
              : '';
        ?>
          <div class="card no-print" style="background:var(--surface-2);padding:0.9rem 1rem;margin-block:1rem;">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;">
              <div>
                <strong>Shareable Digital Receipt Link (WhatsApp Ready)</strong>
                <div class="field-hint">Expiring 32-character tokenised read-only public receipt URL (no login needed).</div>
              </div>
              <form method="post" action="<?= e($selfUrl) ?>?sid=<?= $saleId ?>" style="display:inline-flex;gap:0.45rem;align-items:center;">
                <?= csrf_field() ?>
                <select name="share_expiry_hours" aria-label="Link validity" style="width:auto;">
                  <option value="24">24 Hours</option>
                  <option value="168" selected>7 Days</option>
                  <option value="720">30 Days</option>
                </select>
                <button type="submit" name="generate_share_token" value="1" class="btn btn-secondary btn-sm">
                  <?= icon('sparkles', 14) ?><span><?= $shareToken ? 'Regenerate Link' : 'Generate Share Link' ?></span>
                </button>
              </form>
            </div>
            <?php if ($shareToken): ?>
              <div style="margin-top:0.75rem;display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;">
                <input type="text" id="public-receipt-url" value="<?= e($publicUrl) ?>" readonly style="flex:1;min-width:240px;font-family:monospace;font-size:0.85rem;">
                <button type="button" class="btn btn-sm btn-secondary" onclick="var i=document.getElementById('public-receipt-url');i.select();navigator.clipboard&&navigator.clipboard.writeText(i.value);">Copy</button>
                <a href="receipt-public.php?token=<?= e($shareToken['token']) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-secondary">Open</a>
                <a href="<?= e(build_whatsapp_url((string)($saleInfo['c_phno'] ?? ''), $waShareMsg)) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-success-soft">Share on WhatsApp</a>
              </div>
              <div class="field-hint" style="margin-top:0.35rem;">Expires: <strong><?= e($shareToken['expires_at']) ?></strong> &bull; Views: <?= (int)$shareToken['view_count'] ?></div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="form-actions no-print">
          <?php if (!$isFinalized): ?>
            <a href="<?= e($pos1Url) ?>?sid=<?= $saleId ?>" class="btn btn-secondary">
              <?= icon('arrow-left', 16) ?><span>Edit Order</span>
            </a>
          <?php else: ?>
            <a href="returns.php" class="btn btn-secondary">
              <?= icon('repeat', 16) ?><span>Process Return</span>
            </a>
          <?php endif; ?>
          <a href="<?= e($pos1Url) ?>?new=1" class="btn btn-primary">Start New Sale</a>
        </div>
      <?php endif; ?>

      <!-- Invoice Footer from Settings -->
      <?php if (!empty($settings['invoice_footer'])): ?>
        <div class="invoice-footer-note">
          <?= e($settings['invoice_footer']) ?>
        </div>
      <?php endif; ?>
    </section>
    <?php
}
