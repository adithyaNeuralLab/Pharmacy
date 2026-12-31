<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/customer_helpers.php';

$auth = require_authenticated($conn);
$isAdmin = $auth['is_admin'];
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$pharmName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');

$customers = [];
if ($resC = $conn->query('SELECT c_id, c_fname, c_lname, c_phno, credit_limit, credit_due_days FROM customer ORDER BY c_fname ASC, c_lname ASC')) {
    while ($r = $resC->fetch_assoc()) {
        $customers[] = $r;
    }
    $resC->free();
}

$selectedCid = max(0, (int)($_REQUEST['cid'] ?? 0));
if ($selectedCid <= 0 && !empty($customers)) {
    $selectedCid = (int)$customers[0]['c_id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        redirect_with_flash('customer-khata.php?cid=' . $selectedCid, 'error', 'Security check failed. Please try again.');
    }

    if (isset($_POST['receive_khata_payment'])) {
        $postCid = (int)($_POST['cid'] ?? 0);
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $mode = trim((string)($_POST['payment_mode'] ?? 'Cash'));
        $refNo = trim((string)($_POST['reference_no'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));

        try {
            $conn->begin_transaction();
            $resPay = record_customer_khata_payment_tx($conn, $postCid, $amount, $mode, $refNo, $notes, $auth['label']);
            $conn->commit();
            audit_log('khata_payment', 'customer', (string)$postCid, null, $resPay, $conn);
            redirect_with_flash(
                'customer-khata.php?cid=' . $postCid,
                'success',
                'Received ' . format_currency($resPay['amount']) . ' via ' . $mode . '. Remaining khata due: ' . format_currency($resPay['remaining_due']) . '.'
            );
        } catch (Throwable $e) {
            try {
                $conn->rollback();
            } catch (Throwable $ignore) {
            }
            redirect_with_flash('customer-khata.php?cid=' . max(0, $postCid), 'error', $e->getMessage());
        }
    } elseif (isset($_POST['update_credit_limit'])) {
        if (!$isAdmin) {
            redirect_with_flash('customer-khata.php?cid=' . $selectedCid, 'error', 'Only Administrators can modify customer credit limits.');
        }
        $postCid = (int)($_POST['cid'] ?? 0);
        $newLimit = max(0.0, round((float)($_POST['credit_limit'] ?? 0), 2));
        $newDueDays = max(1, min(365, (int)($_POST['credit_due_days'] ?? 30)));
        if ($postCid > 0) {
            $oldSummary = get_customer_credit_summary($conn, $postCid);
            $upd = $conn->prepare('UPDATE customer SET credit_limit = ?, credit_due_days = ? WHERE c_id = ?');
            $upd->bind_param('dii', $newLimit, $newDueDays, $postCid);
            $upd->execute();
            $upd->close();
            audit_log('customer_credit_limit_update', 'customer', (string)$postCid, [
                'credit_limit' => $oldSummary['credit_limit'],
                'credit_due_days' => $oldSummary['credit_due_days'],
            ], [
                'credit_limit' => $newLimit,
                'credit_due_days' => $newDueDays,
            ], $conn);
            redirect_with_flash('customer-khata.php?cid=' . $postCid, 'success', 'Credit limit updated to ' . format_currency($newLimit) . ' (Net ' . $newDueDays . ' days).');
        }
    }
}

$ledger = $selectedCid > 0 ? build_customer_khata_ledger($conn, $selectedCid) : ['summary' => ['exists' => false], 'entries' => []];
$summary = $ledger['summary'];
$entries = $ledger['entries'];

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv' && !empty($summary['exists'])) {
    $cust = $summary['customer'];
    $safe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $cust['c_fname'] . '_' . $cust['c_lname']);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="khata-ledger-' . $safe . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Type', 'Invoice / Ref', 'Due Date', 'Status', 'Debit (Credit Sale)', 'Credit (Payment)', 'Running Balance', 'Notes']);
    foreach ($entries as $ev) {
        fputcsv($out, [
            csv_safe_cell(substr((string)$ev['created_at'], 0, 10)),
            csv_safe_cell($ev['entry_type']),
            csv_safe_cell($ev['sale_id'] ? ('INV #' . $ev['sale_id']) : ($ev['reference_no'] ?: ('#' . $ev['entry_id']))),
            csv_safe_cell($ev['due_date'] ?: ''),
            csv_safe_cell($ev['status']),
            number_format((float)$ev['debit'], 2, '.', ''),
            number_format((float)$ev['credit'], 2, '.', ''),
            number_format((float)$ev['running_balance'], 2, '.', ''),
            csv_safe_cell($ev['notes'] ?: ''),
        ]);
    }
    fclose($out);
    $conn->close();
    exit;
}

$overdueList = get_overdue_khata_customers($conn);
$totalOverdueAmt = 0.0;
foreach ($overdueList as $od) {
    $totalOverdueAmt = round($totalOverdueAmt + (float)$od['overdue_amount'], 2);
}

$allOpenSummary = $conn->query(
    "SELECT
        COALESCE(SUM(CASE WHEN entry_type = 'Charge' THEN amount ELSE 0 END), 0.00) -
        COALESCE(SUM(CASE WHEN entry_type IN ('Payment','Adjustment') THEN amount ELSE 0 END), 0.00) AS total_receivable,
        COUNT(DISTINCT CASE WHEN entry_type = 'Charge' AND status IN ('Unpaid','Partial') THEN c_id END) AS open_customers
     FROM customer_credit_entries"
)->fetch_assoc();
$totalReceivable = max(0.0, round((float)($allOpenSummary['total_receivable'] ?? 0), 2));
$openCustomersCount = (int)($allOpenSummary['open_customers'] ?? 0);

$headerActions = !empty($summary['exists'])
    ? '<a href="customer-khata.php?cid=' . $selectedCid . '&export=csv" class="btn btn-secondary btn-sm no-print">' . icon('download', 15) . '<span>Export CSV</span></a> '
      . '<button type="button" class="btn btn-secondary btn-sm no-print" data-print-page>' . icon('printer', 15) . '<span>Print Statement</span></button>'
    : '';

render_page_start('Customer Credit (Khata)', $auth['role'], $auth['label'], 'Customer credit limits, dues ledger, payment collections, and overdue accounts', $headerActions);
?>

<section class="kpi-grid no-print" aria-label="Khata summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total Khata Receivables</div>
      <div class="kpi-value"><?= e(format_currency($totalReceivable)) ?></div>
      <div class="kpi-sub"><?= $openCustomersCount ?> customer<?= $openCustomersCount === 1 ? '' : 's' ?> with open dues</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('receipt', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Overdue Amount</div>
      <div class="kpi-value" style="color:<?= $totalOverdueAmt > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= e(format_currency($totalOverdueAmt)) ?></div>
      <div class="kpi-sub"><?= count($overdueList) ?> overdue account<?= count($overdueList) === 1 ? '' : 's' ?></div>
    </div>
    <span class="kpi-icon is-danger"><?= icon('alert', 22) ?></span>
  </div>
  <?php if (!empty($summary['exists'])): ?>
    <div class="kpi-card">
      <div>
        <div class="kpi-label">Selected Customer Due</div>
        <div class="kpi-value"><?= e(format_currency($summary['current_due'])) ?></div>
        <div class="kpi-sub">Limit: <?= e(format_currency($summary['credit_limit'])) ?> &bull; Avail: <?= e(format_currency($summary['available_credit'])) ?></div>
      </div>
      <span class="kpi-icon is-info"><?= icon('user-check', 22) ?></span>
    </div>
  <?php endif; ?>
</section>

<!-- Overdue Customers List -->
<section class="card no-print" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Overdue Credit Accounts (<?= count($overdueList) ?>)</h2>
      <p class="page-subtitle">Customers with unpaid credit bills past their due date.</p>
    </div>
  </div>
  <?php if (empty($overdueList)): ?>
    <div class="alert alert-success" style="margin:0;"><span>No overdue customer khata accounts right now.</span></div>
  <?php else: ?>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Overdue credit accounts">
      <table class="data-table">
        <thead>
          <tr>
            <th>Customer</th>
            <th>Phone</th>
            <th class="num">Overdue Bills</th>
            <th>Oldest Due</th>
            <th class="num">Days Overdue</th>
            <th class="num">Overdue Amount</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($overdueList as $od):
            $waMsg = 'Hello ' . $od['customer_name'] . ', gentle reminder from ' . $pharmName . ': your pharmacy credit balance of ' . format_currency((float)$od['overdue_amount']) . ' has been due since ' . $od['oldest_due_date'] . '. Please settle at your convenience. Thank you!';
            $waUrl = build_whatsapp_url((string)$od['c_phno'], $waMsg);
            $smsUrl = build_sms_url((string)$od['c_phno'], $waMsg);
          ?>
            <tr>
              <td><strong><?= e($od['customer_name']) ?></strong></td>
              <td class="num"><?= e($od['c_phno']) ?></td>
              <td class="num"><?= (int)$od['overdue_bills'] ?></td>
              <td><?= e($od['oldest_due_date']) ?></td>
              <td class="num"><span class="badge badge-danger"><?= (int)$od['max_days_overdue'] ?> days</span></td>
              <td class="num"><strong><?= e(format_currency((float)$od['overdue_amount'])) ?></strong></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-primary" href="customer-khata.php?cid=<?= (int)$od['c_id'] ?>">Collect</a>
                  <a class="btn btn-sm btn-success-soft" href="<?= e($waUrl) ?>" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                  <a class="btn btn-sm btn-secondary" href="<?= e($smsUrl) ?>">SMS</a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Customer Selector + Receive Payment + Admin Limit Controls -->
<section class="card no-print" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Customer Dues &amp; Receive Payment</h2>
      <p class="page-subtitle">Select a customer to view their khata ledger or record a settlement payment.</p>
    </div>
    <form method="get" action="customer-khata.php" style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;">
      <label for="khata-cid" style="font-size:.875rem;font-weight:600;">Customer:</label>
      <select id="khata-cid" name="cid" onchange="this.form.submit()">
        <?php foreach ($customers as $c): ?>
          <option value="<?= (int)$c['c_id'] ?>"<?= (int)$c['c_id'] === $selectedCid ? ' selected' : '' ?>>
            <?= e($c['c_fname'] . ' ' . $c['c_lname']) ?> (#<?= (int)$c['c_id'] ?>) — Limit <?= e(format_currency((float)$c['credit_limit'])) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="btn btn-secondary btn-sm">Load</button></noscript>
    </form>
  </div>

  <?php if (!empty($summary['exists'])):
    $cust = $summary['customer'];
  ?>
    <div class="dashboard-split" style="gap:1.25rem;">
      <div>
        <h3 style="margin:0 0 0.65rem 0;font-size:1rem;">Receive Payment (FIFO Settlement)</h3>
        <?php if ($summary['current_due'] <= 0.005): ?>
          <div class="alert alert-success"><span><?= e($cust['c_fname'] . ' ' . $cust['c_lname']) ?> has no pending credit balance.</span></div>
        <?php else: ?>
          <form method="post" action="customer-khata.php?cid=<?= $selectedCid ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="cid" value="<?= $selectedCid ?>">
            <div class="form-grid">
              <div class="form-field">
                <label for="khata-pay-amt">Amount Received (<?= e(get_currency_symbol()) ?>) *</label>
                <input type="number" id="khata-pay-amt" name="amount" step="0.01" min="0.01" max="<?= number_format((float)$summary['current_due'], 2, '.', '') ?>" value="<?= number_format((float)$summary['current_due'], 2, '.', '') ?>" required>
              </div>
              <div class="form-field">
                <label for="khata-pay-mode">Payment Mode *</label>
                <select id="khata-pay-mode" name="payment_mode" required>
                  <?php foreach (['Cash', 'UPI', 'Card', 'Bank', 'Cheque'] as $m): ?>
                    <option value="<?= e($m) ?>"><?= e($m) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-field">
                <label for="khata-pay-ref">Reference / UTR No.</label>
                <input type="text" id="khata-pay-ref" name="reference_no" maxlength="100" placeholder="Optional UTR / receipt #">
              </div>
              <div class="form-field">
                <label for="khata-pay-notes">Notes</label>
                <input type="text" id="khata-pay-notes" name="notes" maxlength="255" placeholder="Part or full khata settlement">
              </div>
            </div>
            <div class="form-actions" style="margin-block-start:0.85rem;">
              <button type="submit" name="receive_khata_payment" value="1" class="btn btn-primary"><?= icon('check', 15) ?><span>Record Payment</span></button>
            </div>
          </form>
        <?php endif; ?>
      </div>

      <div>
        <h3 style="margin:0 0 0.65rem 0;font-size:1rem;">Credit Limit Settings</h3>
        <?php if ($isAdmin): ?>
          <form method="post" action="customer-khata.php?cid=<?= $selectedCid ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="cid" value="<?= $selectedCid ?>">
            <div class="form-grid">
              <div class="form-field">
                <label for="credit_limit">Credit Limit (<?= e(get_currency_symbol()) ?>)</label>
                <input type="number" id="credit_limit" name="credit_limit" step="0.01" min="0" value="<?= number_format((float)$summary['credit_limit'], 2, '.', '') ?>" required>
              </div>
              <div class="form-field">
                <label for="credit_due_days">Default Due Days</label>
                <input type="number" id="credit_due_days" name="credit_due_days" min="1" max="365" value="<?= (int)$summary['credit_due_days'] ?>" required>
              </div>
            </div>
            <div class="form-actions" style="margin-block-start:0.85rem;">
              <button type="submit" name="update_credit_limit" value="1" class="btn btn-secondary">Update Limit</button>
            </div>
          </form>
        <?php else: ?>
          <div class="alert alert-info">
            <span>
              Credit Limit: <strong><?= e(format_currency($summary['credit_limit'])) ?></strong> &bull;
              Available: <strong><?= e(format_currency($summary['available_credit'])) ?></strong> &bull;
              Due Terms: <strong>Net <?= (int)$summary['credit_due_days'] ?> days</strong>.
              Contact an Administrator to adjust limits.
            </span>
          </div>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</section>

<!-- Printable Khata Ledger Statement -->
<?php if (!empty($summary['exists'])):
  $cust = $summary['customer'];
?>
<section class="card printable-statement">
  <div class="card-header">
    <div>
      <h2 class="card-title">Khata Ledger &mdash; <?= e($cust['c_fname'] . ' ' . $cust['c_lname']) ?></h2>
      <p class="page-subtitle">Phone: <?= e($cust['c_phno']) ?> &bull; Credit Limit: <?= e(format_currency($summary['credit_limit'])) ?> &bull; Current Balance: <strong><?= e(format_currency($summary['current_due'])) ?></strong></p>
    </div>
    <span class="badge <?= $summary['current_due'] > 0 ? 'badge-warning' : 'badge-success' ?>">
      <?= $summary['current_due'] > 0 ? ('Due: ' . format_currency($summary['current_due'])) : 'Settled' ?>
    </span>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Customer khata ledger">
    <table class="data-table">
      <thead>
        <tr>
          <th>Date</th>
          <th>Type</th>
          <th>Invoice / Ref</th>
          <th>Due Date</th>
          <th>Status</th>
          <th class="num">Debit (Credit Sale)</th>
          <th class="num">Credit (Payment)</th>
          <th class="num">Running Balance</th>
          <th>Notes</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($entries)): ?>
          <tr><td colspan="9" class="empty-state">No credit transactions recorded for this customer yet.</td></tr>
        <?php else: ?>
          <?php foreach ($entries as $ev):
            $typeBadge = $ev['entry_type'] === 'Charge' ? 'badge-warning' : 'badge-success';
            $stBadge = $ev['status'] === 'Paid' || $ev['status'] === 'Settled' ? 'badge-success' : ($ev['status'] === 'Partial' ? 'badge-info' : 'badge-danger');
          ?>
            <tr>
              <td><?= e(substr((string)$ev['created_at'], 0, 10)) ?></td>
              <td><span class="badge <?= $typeBadge ?>"><?= e($ev['entry_type']) ?></span></td>
              <td>
                <?php if (!empty($ev['sale_id'])): ?>
                  <a href="<?= $isAdmin ? 'pos2.php' : 'pharm-pos2.php' ?>?sid=<?= (int)$ev['sale_id'] ?>"><strong>INV #<?= (int)$ev['sale_id'] ?></strong></a>
                <?php else: ?>
                  <?= e($ev['reference_no'] ?: ('#' . (int)$ev['entry_id'])) ?>
                <?php endif; ?>
              </td>
              <td><?= e($ev['due_date'] ?: '—') ?></td>
              <td><span class="badge <?= $stBadge ?>"><?= e($ev['status']) ?></span></td>
              <td class="num"><?= (float)$ev['debit'] > 0 ? e(format_currency((float)$ev['debit'])) : '—' ?></td>
              <td class="num"><?= (float)$ev['credit'] > 0 ? e(format_currency((float)$ev['credit'])) : '—' ?></td>
              <td class="num"><strong><?= e(format_currency((float)$ev['running_balance'])) ?></strong></td>
              <td><?= e($ev['notes'] ?: '—') ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
