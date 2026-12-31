<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/customer_helpers.php';
require_once __DIR__ . '/includes/pos_invoice.php';

require_pharmacist();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$ename = get_pharmacist_name($conn);
$eid = (int)$_SESSION['user'];

$sid = (int)($_GET['sid'] ?? $_SESSION['active_pharm_sale_id'] ?? 0);
if ($sid <= 0) {
    $stmtLast = $conn->prepare('SELECT sale_id FROM sales WHERE e_id = ? ORDER BY sale_id DESC LIMIT 1');
    $stmtLast->bind_param('i', $eid);
    $stmtLast->execute();
    if ($r = $stmtLast->get_result()->fetch_assoc()) {
        $sid = (int)$r['sale_id'];
    }
    $stmtLast->close();
}

$checkoutError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_share_token']) && $sid > 0) {
    if (!verify_csrf()) {
        $checkoutError = 'Security check failed. Please refresh and try again.';
    } else {
        $stmtChk = $conn->prepare("SELECT sale_id FROM sales WHERE sale_id = ? AND e_id = ? AND status = 'Finalized' LIMIT 1");
        $stmtChk->bind_param('ii', $sid, $eid);
        $stmtChk->execute();
        $okFin = (bool)$stmtChk->get_result()->fetch_assoc();
        $stmtChk->close();
        if ($okFin) {
            $hrs = max(1, min(24 * 90, (int)($_POST['share_expiry_hours'] ?? 168)));
            $tok = generate_invoice_share_token($conn, $sid, $ename, $hrs);
            audit_log('invoice_share_token_create', 'sale', (string)$sid, null, ['expires_at' => $tok['expires_at']], $conn);
            $conn->close();
            redirect_with_flash('pharm-pos2.php?sid=' . $sid, 'success', 'Shareable receipt link generated (expires ' . $tok['expires_at'] . ').');
        }
        $checkoutError = 'Only finalized invoices in your counter workspace can be shared publicly.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['custadd']) && $sid > 0) {
    if (!verify_csrf()) {
        $checkoutError = 'Security check failed. Please refresh and try again.';
    } else {
        $result = process_pos_checkout($conn, $sid, $eid, $_POST);
        if (!empty($result['ok'])) {
            unset($_SESSION['active_pharm_sale_id']);
            $conn->close();
            $earned = (int)($result['earned'] ?? 0);
            $ptsMsg = $earned > 0 ? (' Earned ' . $earned . ' loyalty pts!') : '';
            redirect_with_flash(
                'pharm-pos2.php?sid=' . $sid,
                'success',
                'Order #' . $sid . ' finalized! Net total: ' . format_currency($result['net_total'] ?? 0) . '.' . $ptsMsg
            );
        } else {
            $checkoutError = (string)($result['error'] ?? 'Could not finalize order.');
        }
    }
}

$saleInfo = null;
$items = [];
$payments = [];
$verifiedRxForCust = [];
$controlledEntries = [];
$allergyConflicts = [];
if ($sid > 0) {
    $stmt = $conn->prepare(
        "SELECT s.sale_id, s.c_id, s.rx_id, s.status,
                CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_age, c.c_phno, c.loyalty_points,
                s.s_date, s.s_time, s.subtotal_amt, s.bill_discount_type, s.bill_discount_value,
                s.bill_discount_amt, s.promo_id, s.promo_code, s.promo_discount_amt, s.promo_summary, s.credit_due_date,
                s.taxable_amt, s.cgst_amt, s.sgst_amt, s.round_off,
                s.total_amt, s.discount_amt, s.points_redeemed, s.points_earned,
                CONCAT(e.e_fname, ' ', e.e_lname) AS emp_name,
                rx.status AS rx_status, rx.doctor_name AS rx_doctor_name, rx.doctor_reg_no AS rx_doctor_reg_no
         FROM sales s
         LEFT JOIN customer c ON c.c_id = s.c_id
         LEFT JOIN employee e ON e.e_id = s.e_id
         LEFT JOIN prescriptions rx ON rx.rx_id = s.rx_id
         WHERE s.sale_id = ? AND s.e_id = ? LIMIT 1"
    );
    $stmt->bind_param('ii', $sid, $eid);
    $stmt->execute();
    $saleInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($saleInfo) {
        $stmtItems = $conn->prepare(
            "SELECT si.med_id, m.med_name, m.med_price, COALESCE(m.composition, '') AS composition,
                    COALESCE(m.drug_schedule, 'OTC') AS drug_schedule,
                    COALESCE(m.requires_rx, 0) AS requires_rx,
                    COALESCE(NULLIF(si.unit_price, 0), m.med_price) AS unit_price,
                    COALESCE(NULLIF(si.mrp, 0), NULLIF(m.mrp, 0), m.med_price) AS mrp,
                    COALESCE(NULLIF(si.hsn_code, ''), m.hsn_code, '') AS hsn_code,
                    CASE WHEN si.gst_percent > 0 OR si.taxable_amt > 0 THEN si.gst_percent ELSE COALESCE(m.gst_percent, 0) END AS gst_percent,
                    si.taxable_amt AS saved_taxable_amt, si.cgst_amt AS saved_cgst_amt, si.sgst_amt AS saved_sgst_amt,
                    si.sale_qty, si.tot_price, si.batch_no
             FROM sales_items si
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE si.sale_id = ?"
        );
        $stmtItems->bind_param('i', $sid);
        $stmtItems->execute();
        $resItems = $stmtItems->get_result();
        while ($it = $resItems->fetch_assoc()) {
            $items[] = $it;
        }
        $stmtItems->close();
        $payments = fetch_sale_payments($conn, $sid);
        $allergyConflicts = check_customer_allergies($conn, (int)$saleInfo['c_id'], $items);

        $custId = (int)$saleInfo['c_id'];
        $stmtVrx = $conn->prepare("SELECT rx_id, doctor_name, doctor_reg_no, rx_date FROM prescriptions WHERE c_id = ? AND status = 'Verified' ORDER BY rx_id DESC");
        if ($stmtVrx) {
            $stmtVrx->bind_param('i', $custId);
            $stmtVrx->execute();
            $rVrx = $stmtVrx->get_result();
            while ($vr = $rVrx->fetch_assoc()) {
                $verifiedRxForCust[] = $vr;
            }
            $stmtVrx->close();
        }

        $stmtCr = $conn->prepare(
            'SELECT cr.*, m.med_name
             FROM controlled_register cr
             LEFT JOIN meds m ON m.med_id = cr.med_id
             WHERE cr.sale_id = ?
             ORDER BY cr.reg_id ASC'
        );
        if ($stmtCr) {
            $stmtCr->bind_param('i', $sid);
            $stmtCr->execute();
            $rCr = $stmtCr->get_result();
            while ($crRow = $rCr->fetch_assoc()) {
                $controlledEntries[] = $crRow;
            }
            $stmtCr->close();
        }
    }
}

$headerBtn = '<button type="button" class="btn btn-secondary btn-sm no-print" data-print-page>' . icon('printer', 16) . '<span>Print Receipt</span></button>';
render_page_start('Sales Invoice', 'pharmacist', $ename, $saleInfo ? ('GST Tax Invoice #' . (int)$saleInfo['sale_id']) : 'Order checkout and receipt', $headerBtn);
?>

<?php if (!$saleInfo): ?>
  <section class="card">
    <div class="empty-state">
      No invoice selected. <a href="pharm-pos1.php">Start a new sale</a>.
    </div>
  </section>
<?php else: ?>
  <?php
  render_pos_invoice_view($saleInfo, $items, $payments, $settings, [
      'self_url' => 'pharm-pos2.php',
      'pos1_url' => 'pharm-pos1.php',
      'delete_url' => 'pharm-pos-delete.php',
      'role_label' => 'Pharmacist',
      'fallback_emp' => $ename,
      'error' => $checkoutError,
      'post' => $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [],
      'verified_rx_list' => $verifiedRxForCust,
      'controlled_entries' => $controlledEntries,
      'allergy_conflicts' => $allergyConflicts,
      'is_admin' => false,
      'loyalty_ctx' => get_customer_loyalty_context($conn, (int)$saleInfo['c_id']),
      'credit_summary' => get_customer_credit_summary($conn, (int)$saleInfo['c_id']),
      'share_token' => get_latest_valid_share_token($conn, (int)$saleInfo['sale_id']),
  ]);
  ?>
<?php endif; ?>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
