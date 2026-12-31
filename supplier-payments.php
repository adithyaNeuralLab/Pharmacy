<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/supplier_helpers.php';

require_admin();
ensure_supplier_finance_schema($conn);

$suppliers = [];
if ($resS = $conn->query('SELECT sup_id, sup_name, sup_phno, sup_mail FROM suppliers ORDER BY sup_name ASC')) {
    while ($r = $resS->fetch_assoc()) {
        $suppliers[] = $r;
    }
    $resS->free();
}

$selectedSupId = max(0, (int)($_REQUEST['sup_id'] ?? 0));
if ($selectedSupId <= 0 && !empty($suppliers)) {
    $selectedSupId = (int)$suppliers[0]['sup_id'];
}
$highlightInvId = max(0, (int)($_GET['invoice_id'] ?? 0));
$modes = allowed_supplier_payment_modes();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_payment'])) {
    if (!verify_csrf()) {
        redirect_with_flash('supplier-payments.php?sup_id=' . $selectedSupId, 'error', 'Security check failed. Please try again.');
    }
    $postSupId = (int)($_POST['sup_id'] ?? 0);
    $payDate = trim((string)($_POST['payment_date'] ?? date('Y-m-d')));
    $payMode = trim((string)($_POST['payment_mode'] ?? 'Bank'));
    $refNo = trim((string)($_POST['reference_no'] ?? ''));
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $notes = trim((string)($_POST['notes'] ?? ''));
    $allocRaw = is_array($_POST['alloc'] ?? null) ? $_POST['alloc'] : [];

    try {
        $conn->begin_transaction();
        $resPay = record_supplier_payment_tx(
            $conn,
            $postSupId,
            $payDate,
            $payMode,
            $refNo,
            $amount,
            $allocRaw,
            $notes,
            (string)$_SESSION['user']
        );
        $conn->commit();

        audit_log('supplier_payment', 'supplier_payment', (string)$resPay['payment_id'], null, $resPay, $conn);

        $msg = 'Payment #' . $resPay['payment_id'] . ' (' . format_currency($resPay['amount']) . ' via ' . $payMode . ') recorded.';
        if ($resPay['invoices_count'] > 0) {
            $msg .= ' Allocated ' . format_currency($resPay['allocated_amt']) . ' across ' . $resPay['invoices_count'] . ' bill(s).';
        }
        if ($resPay['unallocated_amt'] > 0.005) {
            $msg .= ' Unallocated advance credit: ' . format_currency($resPay['unallocated_amt']) . '.';
        }
        set_flash('success', $msg);
        header('Location: supplier-payments.php?sup_id=' . $postSupId);
        exit;
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignore) {
        }
        set_flash('error', $e->getMessage());
        header('Location: supplier-payments.php?sup_id=' . max(0, $postSupId));
        exit;
    }
}

// Fetch open invoices for selected supplier
$openInvoices = [];
$totalOpenOutstanding = 0.0;
if ($selectedSupId > 0) {
    $stmtOpen = $conn->prepare(
        "SELECT invoice_id, supplier_bill_no, bill_date, due_date, total_amt, paid_amt, status, po_id
         FROM purchase_invoices
         WHERE sup_id = ? AND status IN ('Unpaid', 'Partial')
         ORDER BY due_date ASC, invoice_id ASC"
    );
    if ($stmtOpen) {
        $stmtOpen->bind_param('i', $selectedSupId);
        $stmtOpen->execute();
        $resO = $stmtOpen->get_result();
        while ($r = $resO->fetch_assoc()) {
            $r['balance'] = max(0.0, round((float)$r['total_amt'] - (float)$r['paid_amt'], 2));
            $totalOpenOutstanding = round($totalOpenOutstanding + $r['balance'], 2);
            $openInvoices[] = $r;
        }
        $stmtOpen->close();
    }
}

// Recent supplier payments register
$payments = [];
$sqlReg = "SELECT sp.payment_id, sp.sup_id, s.sup_name, sp.payment_date, sp.payment_mode, sp.reference_no,
                  sp.amount, sp.unallocated_amt, sp.is_advance, sp.notes, sp.created_by,
                  GROUP_CONCAT(CONCAT(pi.supplier_bill_no, ' (', FORMAT(spa.allocated_amt, 2), ')') ORDER BY spa.invoice_id SEPARATOR ', ') AS bills_summary
           FROM supplier_payments sp
           LEFT JOIN suppliers s ON s.sup_id = sp.sup_id
           LEFT JOIN supplier_payment_allocations spa ON spa.payment_id = sp.payment_id
           LEFT JOIN purchase_invoices pi ON pi.invoice_id = spa.invoice_id
           GROUP BY sp.payment_id
           ORDER BY sp.payment_date DESC, sp.payment_id DESC
           LIMIT 200";
if ($resP = $conn->query($sqlReg)) {
    while ($r = $resP->fetch_assoc()) {
        $payments[] = $r;
    }
    $resP->free();
}

$totalPaidAll = 0.0;
$totalAdvanceAll = 0.0;
foreach ($payments as $p) {
    $totalPaidAll = round($totalPaidAll + (float)$p['amount'], 2);
    $totalAdvanceAll = round($totalAdvanceAll + (float)$p['unallocated_amt'], 2);
}

$headerActions = '<a href="supplier-ledger.php?sup_id=' . $selectedSupId . '" class="btn btn-secondary btn-sm">' . icon('history', 15) . '<span>Supplier Ledger</span></a> '
    . '<a href="grn.php" class="btn btn-primary btn-sm">' . icon('package', 15) . '<span>GRN &amp; Bills</span></a>';

render_page_start('Supplier Payments', 'admin', (string)$_SESSION['user'], 'Record full, partial, multi-invoice, or advance payments to suppliers', $headerActions);
?>

<div class="stats-grid" style="margin-bottom:1.25rem;">
  <div class="stat-card">
    <div class="stat-label">Selected Supplier Open Dues</div>
    <div class="stat-value"><?= format_currency($totalOpenOutstanding) ?></div>
    <div class="stat-sub"><?= count($openInvoices) ?> open bill<?= count($openInvoices) === 1 ? '' : 's' ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Total Recorded Payments</div>
    <div class="stat-value"><?= format_currency($totalPaidAll) ?></div>
    <div class="stat-sub"><?= count($payments) ?> payment voucher<?= count($payments) === 1 ? '' : 's' ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Unallocated Advances</div>
    <div class="stat-value"><?= format_currency($totalAdvanceAll) ?></div>
    <div class="stat-sub">Available advance credit</div>
  </div>
</div>

<section class="card" style="margin-bottom:1.25rem;">
  <div class="card-header">
    <div>
      <h2>Record Supplier Payment</h2>
      <p class="card-subtitle">Allocate a single payment across one or multiple supplier bills, or leave unallocated to record an advance.</p>
    </div>
    <form method="get" action="supplier-payments.php" class="inline-form" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;">
      <label for="filter-sup-id" style="font-size:.875rem;font-weight:600;">Supplier:</label>
      <select id="filter-sup-id" name="sup_id" onchange="this.form.submit()">
        <?php foreach ($suppliers as $sup): ?>
          <option value="<?= (int)$sup['sup_id'] ?>"<?= (int)$sup['sup_id'] === $selectedSupId ? ' selected' : '' ?>>
            <?= e($sup['sup_name']) ?> (#<?= (int)$sup['sup_id'] ?>)
          </option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="btn btn-secondary btn-sm">Load Bills</button></noscript>
    </form>
  </div>

  <?php if (empty($suppliers)): ?>
    <p class="empty-state">No suppliers registered yet. <a href="supplier-add.php">Add a supplier</a> first.</p>
  <?php else: ?>
    <form method="post" action="supplier-payments.php" id="supplier-payment-form">
      <?= csrf_field() ?>
      <input type="hidden" name="record_payment" value="1">
      <input type="hidden" name="sup_id" value="<?= $selectedSupId ?>">

      <div class="form-grid" style="margin-bottom:1rem;">
        <div class="form-field">
          <label for="payment_date">Payment Date *</label>
          <input type="date" id="payment_date" name="payment_date" value="<?= e(date('Y-m-d')) ?>" required>
        </div>
        <div class="form-field">
          <label for="payment_mode">Payment Mode *</label>
          <select id="payment_mode" name="payment_mode" required>
            <?php foreach ($modes as $m): ?>
              <option value="<?= e($m) ?>"><?= e($m) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-field">
          <label for="amount">Total Payment Amount (<?= e(get_currency_symbol()) ?>) *</label>
          <input type="number" id="amount" name="amount" step="0.01" min="0.01" required placeholder="0.00">
        </div>
        <div class="form-field">
          <label for="reference_no">UTR / Cheque / Reference No.</label>
          <input type="text" id="reference_no" name="reference_no" maxlength="80" placeholder="NEFT / UPI / Cheque #">
        </div>
        <div class="form-field" style="grid-column:1 / -1;">
          <label for="notes">Payment Notes</label>
          <input type="text" id="notes" name="notes" maxlength="255" placeholder="Optional settlement remarks or advance reference">
        </div>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem;margin-bottom:.75rem;">
        <h3 style="margin:0;font-size:1rem;">Open Bills Allocation (Optional — leave 0 for Advance Payment)</h3>
        <?php if (!empty($openInvoices)): ?>
          <div style="display:flex;gap:.5rem;flex-wrap:wrap;">
            <button type="button" class="btn btn-secondary btn-sm" id="btn-auto-alloc">Auto-Allocate (Oldest First)</button>
            <button type="button" class="btn btn-ghost btn-sm" id="btn-clear-alloc">Clear Allocations</button>
          </div>
        <?php endif; ?>
      </div>

      <?php if (empty($openInvoices)): ?>
        <div class="alert alert-info" style="margin-bottom:1rem;">
          <span>This supplier has no unpaid or partial invoices. Submitting this form will record an <strong>Advance Payment</strong> credit on their ledger.</span>
        </div>
      <?php else: ?>
        <div class="table-wrapper" style="margin-bottom:1rem;">
          <table class="data-table">
            <thead>
              <tr>
                <th>Bill No.</th>
                <th>Bill Date</th>
                <th>Due Date</th>
                <th>Status</th>
                <th class="num">Bill Total</th>
                <th class="num">Already Paid</th>
                <th class="num">Outstanding</th>
                <th style="min-width:170px;">Allocate Now (<?= e(get_currency_symbol()) ?>)</th>
              </tr>
            </thead>
            <tbody>
              <?php
              $todayIso = date('Y-m-d');
              foreach ($openInvoices as $inv):
                  $invId = (int)$inv['invoice_id'];
                  $isOverdue = ($inv['due_date'] < $todayIso);
                  $isHi = ($highlightInvId === $invId);
              ?>
                <tr<?= $isHi ? ' style="background:color-mix(in srgb, var(--primary) 10%, transparent);"' : '' ?>>
                  <td><strong><?= e($inv['supplier_bill_no']) ?></strong><?= $inv['po_id'] ? ' <small class="text-muted">(PO #' . (int)$inv['po_id'] . ')</small>' : '' ?></td>
                  <td><?= e($inv['bill_date']) ?></td>
                  <td>
                    <?= e($inv['due_date']) ?>
                    <?php if ($isOverdue): ?>
                      <span class="badge badge-danger">Overdue</span>
                    <?php endif; ?>
                  </td>
                  <td><span class="badge <?= $inv['status'] === 'Partial' ? 'badge-warning' : 'badge-neutral' ?>"><?= e($inv['status']) ?></span></td>
                  <td class="num"><?= format_currency((float)$inv['total_amt']) ?></td>
                  <td class="num"><?= format_currency((float)$inv['paid_amt']) ?></td>
                  <td class="num"><strong><?= format_currency((float)$inv['balance']) ?></strong></td>
                  <td>
                    <div style="display:flex;gap:.35rem;align-items:center;">
                      <input type="number"
                             name="alloc[<?= $invId ?>]"
                             class="alloc-input"
                             data-balance="<?= number_format((float)$inv['balance'], 2, '.', '') ?>"
                             step="0.01"
                             min="0"
                             max="<?= number_format((float)$inv['balance'], 2, '.', '') ?>"
                             value="0.00"
                             aria-label="Allocate to <?= e($inv['supplier_bill_no']) ?>">
                      <button type="button" class="btn btn-ghost btn-sm btn-fill-bill" data-fill-balance="<?= number_format((float)$inv['balance'], 2, '.', '') ?>">Full</button>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <div class="card" style="background:var(--surface-2);padding:.85rem 1rem;margin-bottom:1rem;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;">
        <div>
          <span class="text-muted">Allocated to Bills:</span>
          <strong id="alloc-sum-display"><?= format_currency(0.0) ?></strong>
        </div>
        <div>
          <span class="text-muted">Unallocated Advance:</span>
          <strong id="advance-sum-display"><?= format_currency(0.0) ?></strong>
        </div>
        <div id="alloc-warning" style="color:var(--danger);font-weight:600;" hidden>
          Allocated total exceeds payment amount!
        </div>
      </div>

      <div class="form-actions">
        <button type="submit" class="btn btn-primary" id="btn-submit-payment">
          <?= icon('check', 16) ?><span>Record Supplier Payment</span>
        </button>
      </div>
    </form>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-header">
    <div>
      <h2>Supplier Payments Register</h2>
      <p class="card-subtitle">All supplier settlements, partial payments, and advance vouchers.</p>
    </div>
  </div>

  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="payments-search" placeholder="Filter by supplier, mode, reference, or bill..." aria-label="Filter supplier payments" data-table-filter="supplier-payments-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="supplier-payments-table"><?= count($payments) ?> record<?= count($payments) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="supplier-payments-table" data-export-name="supplier-payments.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Supplier payments register">
    <table class="data-table" id="supplier-payments-table" data-sortable>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="supplier-payments-table" command="--sort"><span>Pay #</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="supplier-payments-table" command="--sort"><span>Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="supplier-payments-table" command="--sort"><span>Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="supplier-payments-table" command="--sort"><span>Mode</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text">Reference</th>
          <th scope="col" data-type="number" class="num"><button type="button" class="sort-btn" commandfor="supplier-payments-table" command="--sort"><span>Amount</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number" class="num">Advance</th>
          <th scope="col">Allocated Bills &amp; Notes</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($payments)): ?>
          <tr data-empty-row><td colspan="8" class="empty-state">No supplier payments recorded yet.</td></tr>
        <?php else: ?>
          <?php foreach ($payments as $p): ?>
            <tr>
              <td class="num" data-value="<?= (int)$p['payment_id'] ?>">#<?= (int)$p['payment_id'] ?></td>
              <td><?= e($p['payment_date']) ?></td>
              <td>
                <a href="supplier-ledger.php?sup_id=<?= (int)$p['sup_id'] ?>"><strong><?= e($p['sup_name'] ?: ('Supplier #' . $p['sup_id'])) ?></strong></a>
              </td>
              <td><span class="badge badge-info"><?= e($p['payment_mode']) ?></span></td>
              <td><?= e($p['reference_no'] ?: '—') ?></td>
              <td class="num" data-value="<?= number_format((float)$p['amount'], 2, '.', '') ?>"><strong><?= format_currency((float)$p['amount']) ?></strong></td>
              <td class="num" data-value="<?= number_format((float)$p['unallocated_amt'], 2, '.', '') ?>">
                <?php if ((float)$p['unallocated_amt'] > 0.005): ?>
                  <span class="badge badge-success"><?= format_currency((float)$p['unallocated_amt']) ?></span>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($p['bills_summary'])): ?>
                  <div><?= e($p['bills_summary']) ?></div>
                <?php else: ?>
                  <span class="badge badge-neutral">Advance Payment</span>
                <?php endif; ?>
                <?php if (!empty($p['notes'])): ?>
                  <small class="text-muted"><?= e($p['notes']) ?></small>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<script>
(function () {
  var sym = <?= json_encode(get_currency_symbol()) ?>;
  var amountEl = document.getElementById('amount');
  var allocInputs = Array.prototype.slice.call(document.querySelectorAll('.alloc-input'));
  var sumDisplay = document.getElementById('alloc-sum-display');
  var advDisplay = document.getElementById('advance-sum-display');
  var warnEl = document.getElementById('alloc-warning');
  var submitBtn = document.getElementById('btn-submit-payment');

  function fmt(v) {
    return sym + (Number(v) || 0).toFixed(2);
  }

  function recalc() {
    var totalPay = parseFloat(amountEl && amountEl.value ? amountEl.value : '0') || 0;
    var allocSum = 0;
    allocInputs.forEach(function (inp) {
      var val = parseFloat(inp.value || '0') || 0;
      if (val < 0) val = 0;
      allocSum += val;
    });
    allocSum = Math.round(allocSum * 100) / 100;
    var adv = Math.round((totalPay - allocSum) * 100) / 100;
    if (sumDisplay) sumDisplay.textContent = fmt(allocSum);
    if (advDisplay) advDisplay.textContent = fmt(adv > 0 ? adv : 0);
    var invalid = allocSum > (totalPay + 0.005);
    if (warnEl) warnEl.hidden = !invalid;
    if (submitBtn) submitBtn.disabled = invalid;
  }

  if (amountEl) {
    amountEl.addEventListener('input', recalc);
  }
  allocInputs.forEach(function (inp) {
    inp.addEventListener('input', recalc);
  });

  document.querySelectorAll('.btn-fill-bill').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var bal = parseFloat(btn.getAttribute('data-fill-balance') || '0') || 0;
      var inp = btn.parentElement.querySelector('.alloc-input');
      if (inp) {
        inp.value = bal.toFixed(2);
        var currentPay = parseFloat(amountEl.value || '0') || 0;
        var sum = 0;
        allocInputs.forEach(function (i) { sum += parseFloat(i.value || '0') || 0; });
        if (currentPay < sum) {
          amountEl.value = sum.toFixed(2);
        }
        recalc();
      }
    });
  });

  var autoBtn = document.getElementById('btn-auto-alloc');
  if (autoBtn) {
    autoBtn.addEventListener('click', function () {
      var budget = parseFloat(amountEl.value || '0') || 0;
      if (budget <= 0) {
        var totalDue = 0;
        allocInputs.forEach(function (inp) {
          var bal = parseFloat(inp.getAttribute('data-balance') || '0') || 0;
          inp.value = bal.toFixed(2);
          totalDue += bal;
        });
        amountEl.value = totalDue.toFixed(2);
      } else {
        var rem = budget;
        allocInputs.forEach(function (inp) {
          var bal = parseFloat(inp.getAttribute('data-balance') || '0') || 0;
          var take = Math.min(rem, bal);
          take = Math.round(take * 100) / 100;
          inp.value = take.toFixed(2);
          rem = Math.max(0, Math.round((rem - take) * 100) / 100);
        });
      }
      recalc();
    });
  }

  var clearBtn = document.getElementById('btn-clear-alloc');
  if (clearBtn) {
    clearBtn.addEventListener('click', function () {
      allocInputs.forEach(function (inp) { inp.value = '0.00'; });
      recalc();
    });
  }

  recalc();
})();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
