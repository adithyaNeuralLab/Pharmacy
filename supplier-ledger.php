<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/supplier_helpers.php';

require_admin();
ensure_supplier_finance_schema($conn);

$suppliers = [];
if ($resS = $conn->query('SELECT sup_id, sup_name, sup_add, sup_phno, sup_mail FROM suppliers ORDER BY sup_name ASC')) {
    while ($r = $resS->fetch_assoc()) {
        $suppliers[] = $r;
    }
    $resS->free();
}

$selectedSupId = max(0, (int)($_GET['sup_id'] ?? 0));
if ($selectedSupId <= 0 && !empty($suppliers)) {
    $selectedSupId = (int)$suppliers[0]['sup_id'];
}
$asOfDate = trim((string)($_GET['as_of'] ?? date('Y-m-d')));
if (!valid_iso_date($asOfDate)) {
    $asOfDate = date('Y-m-d');
}

$ledger = $selectedSupId > 0 ? build_supplier_ledger($conn, $selectedSupId, $asOfDate) : ['supplier' => null, 'entries' => [], 'totals' => [], 'ageing' => []];
$supplier = $ledger['supplier'];
$entries = $ledger['entries'];
$totals = $ledger['totals'];
$ageing = $ledger['ageing'];

// Formula-safe CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv' && $supplier) {
    $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$supplier['sup_name']);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="supplier-ledger-' . $safeName . '-' . $asOfDate . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Type', 'Reference', 'Details', 'Debit (Paid / Credit Note)', 'Credit (Invoice)', 'Running Balance']);
    foreach ($entries as $ev) {
        fputcsv($out, [
            csv_safe_cell($ev['date']),
            csv_safe_cell($ev['type']),
            csv_safe_cell($ev['ref']),
            csv_safe_cell($ev['detail']),
            number_format((float)$ev['debit'], 2, '.', ''),
            number_format((float)$ev['credit'], 2, '.', ''),
            number_format((float)$ev['balance'], 2, '.', ''),
        ]);
    }
    fclose($out);
    $conn->close();
    exit;
}

$settings = get_pharmacy_settings($conn);
$headerActions = ($supplier
    ? '<a href="supplier-payments.php?sup_id=' . $selectedSupId . '" class="btn btn-primary btn-sm">' . icon('plus', 15) . '<span>Record Payment</span></a> '
      . '<a href="supplier-ledger.php?sup_id=' . $selectedSupId . '&as_of=' . urlencode($asOfDate) . '&export=csv" class="btn btn-secondary btn-sm">' . icon('download', 15) . '<span>Export CSV</span></a> '
      . '<button type="button" class="btn btn-secondary btn-sm" data-print-page>' . icon('printer', 15) . '<span>Print Statement</span></button>'
    : '');

render_page_start('Supplier Ledger', 'admin', (string)$_SESSION['user'], 'Debit/Credit statement, net outstanding payable, and overdue ageing buckets', $headerActions);
?>

<section class="card no-print" style="margin-bottom:1.25rem;">
  <form method="get" action="supplier-ledger.php" class="form-grid" style="align-items:end;">
    <div class="form-field">
      <label for="sup_id">Select Supplier</label>
      <select id="sup_id" name="sup_id">
        <?php foreach ($suppliers as $sup): ?>
          <option value="<?= (int)$sup['sup_id'] ?>"<?= (int)$sup['sup_id'] === $selectedSupId ? ' selected' : '' ?>>
            <?= e($sup['sup_name']) ?> (#<?= (int)$sup['sup_id'] ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-field">
      <label for="as_of">Ageing As-Of Date</label>
      <input type="date" id="as_of" name="as_of" value="<?= e($asOfDate) ?>">
    </div>
    <div class="form-field">
      <button type="submit" class="btn btn-primary"><?= icon('search', 15) ?><span>Load Statement</span></button>
    </div>
  </form>
</section>

<?php if (!$supplier): ?>
  <section class="card">
    <p class="empty-state">No supplier selected or available. <a href="supplier-add.php">Add a supplier</a> to track ledger statements.</p>
  </section>
<?php else: ?>
  <?php
  $netOut = (float)($totals['net_outstanding'] ?? 0.0);
  $balLabel = $netOut > 0.005 ? 'Payable (Cr)' : ($netOut < -0.005 ? 'Advance Credit (Dr)' : 'Settled');
  ?>

  <section class="card printable-statement" style="margin-bottom:1.25rem;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;border-bottom:1px solid var(--border);padding-bottom:1rem;margin-bottom:1rem;">
      <div>
        <h2 style="margin:0 0 .25rem 0;"><?= e($settings['pharmacy_name'] ?? 'Pharmacia Pharmacy') ?></h2>
        <div class="text-muted" style="font-size:.875rem;">
          <?= e($settings['pharmacy_address'] ?? '') ?>
          <?php if (!empty($settings['pharmacy_phone'])): ?> &bull; Ph: <?= e($settings['pharmacy_phone']) ?><?php endif; ?>
        </div>
        <?php if (!empty($settings['gstin'])): ?>
          <div class="text-muted" style="font-size:.82rem;">GSTIN: <strong><?= e($settings['gstin']) ?></strong></div>
        <?php endif; ?>
      </div>
      <div style="text-align:right;">
        <span class="badge badge-info">SUPPLIER LEDGER STATEMENT</span>
        <div style="margin-top:.35rem;font-size:.9rem;"><strong><?= e($supplier['sup_name']) ?></strong> (#<?= (int)$supplier['sup_id'] ?>)</div>
        <div class="text-muted" style="font-size:.84rem;"><?= e($supplier['sup_add'] ?: '') ?></div>
        <div class="text-muted" style="font-size:.84rem;"><?= e($supplier['sup_phno'] ?: '') ?><?= $supplier['sup_mail'] ? ' &bull; ' . e($supplier['sup_mail']) : '' ?></div>
        <div class="text-muted" style="font-size:.82rem;">Statement As Of: <strong><?= e($asOfDate) ?></strong></div>
      </div>
    </div>

    <div class="stats-grid" style="margin-bottom:1.25rem;">
      <div class="stat-card">
        <div class="stat-label">Total Invoiced (Credit)</div>
        <div class="stat-value"><?= format_currency((float)($totals['total_credit'] ?? 0.0)) ?></div>
        <div class="stat-sub">Purchase bills raised</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Total Paid / Debit Notes</div>
        <div class="stat-value"><?= format_currency((float)($totals['total_debit'] ?? 0.0)) ?></div>
        <div class="stat-sub">Payments &amp; credited returns</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Net Balance</div>
        <div class="stat-value" style="color:<?= $netOut > 0.005 ? 'var(--warning)' : 'var(--success)' ?>;">
          <?= format_currency(abs($netOut)) ?>
        </div>
        <div class="stat-sub"><?= e($balLabel) ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Unallocated Advance</div>
        <div class="stat-value"><?= format_currency((float)($totals['advance_balance'] ?? 0.0)) ?></div>
        <div class="stat-sub">Available to offset bills</div>
      </div>
    </div>

    <div style="margin-bottom:1.25rem;">
      <h3 style="margin:0 0 .65rem 0;font-size:1rem;">Overdue Ageing Buckets (Open Invoices)</h3>
      <div class="table-wrapper">
        <table class="data-table">
          <thead>
            <tr>
              <th class="num">Not Yet Due</th>
              <th class="num">0–30 Days Overdue</th>
              <th class="num">31–60 Days Overdue</th>
              <th class="num">61–90 Days Overdue</th>
              <th class="num">90+ Days Overdue</th>
              <th class="num">Total Overdue</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td class="num"><?= format_currency((float)($ageing['current'] ?? 0.0)) ?></td>
              <td class="num">
                <?php if ((float)($ageing['0_30'] ?? 0.0) > 0): ?>
                  <span class="badge badge-warning"><?= format_currency((float)$ageing['0_30']) ?></span>
                <?php else: ?>
                  <?= format_currency(0.0) ?>
                <?php endif; ?>
              </td>
              <td class="num">
                <?php if ((float)($ageing['31_60'] ?? 0.0) > 0): ?>
                  <span class="badge badge-warning"><?= format_currency((float)$ageing['31_60']) ?></span>
                <?php else: ?>
                  <?= format_currency(0.0) ?>
                <?php endif; ?>
              </td>
              <td class="num">
                <?php if ((float)($ageing['61_90'] ?? 0.0) > 0): ?>
                  <span class="badge badge-danger"><?= format_currency((float)$ageing['61_90']) ?></span>
                <?php else: ?>
                  <?= format_currency(0.0) ?>
                <?php endif; ?>
              </td>
              <td class="num">
                <?php if ((float)($ageing['90_plus'] ?? 0.0) > 0): ?>
                  <span class="badge badge-danger"><?= format_currency((float)$ageing['90_plus']) ?></span>
                <?php else: ?>
                  <?= format_currency(0.0) ?>
                <?php endif; ?>
              </td>
              <td class="num"><strong><?= format_currency((float)($ageing['total_overdue'] ?? 0.0)) ?></strong></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <h3 style="margin:0 0 .65rem 0;font-size:1rem;">Chronological Ledger Entries</h3>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Supplier chronological ledger">
      <table class="data-table" id="supplier-ledger-table">
        <thead>
          <tr>
            <th>Date</th>
            <th>Transaction Type</th>
            <th>Reference</th>
            <th>Details</th>
            <th class="num">Debit (Dr)</th>
            <th class="num">Credit (Cr)</th>
            <th class="num">Running Balance</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($entries)): ?>
            <tr data-empty-row><td colspan="7" class="empty-state">No invoices, payments, or credited returns recorded for this supplier yet.</td></tr>
          <?php else: ?>
            <?php foreach ($entries as $ev): ?>
              <tr>
                <td><?= e($ev['date']) ?></td>
                <td><span class="badge <?= e($ev['badge']) ?>"><?= e($ev['type']) ?></span></td>
                <td><strong><?= e($ev['ref']) ?></strong></td>
                <td><?= e($ev['detail']) ?></td>
                <td class="num"><?= (float)$ev['debit'] > 0 ? format_currency((float)$ev['debit']) : '—' ?></td>
                <td class="num"><?= (float)$ev['credit'] > 0 ? format_currency((float)$ev['credit']) : '—' ?></td>
                <td class="num">
                  <strong><?= format_currency(abs((float)$ev['balance'])) ?></strong>
                  <small class="text-muted"><?= (float)$ev['balance'] > 0.005 ? 'Cr' : ((float)$ev['balance'] < -0.005 ? 'Dr' : '') ?></small>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
        <?php if (!empty($entries)): ?>
          <tfoot>
            <tr>
              <th colspan="4" style="text-align:right;">Totals / Closing Balance</th>
              <th class="num"><?= format_currency((float)$totals['total_debit']) ?></th>
              <th class="num"><?= format_currency((float)$totals['total_credit']) ?></th>
              <th class="num">
                <?= format_currency(abs($netOut)) ?>
                <?= $netOut > 0.005 ? 'Cr' : ($netOut < -0.005 ? 'Dr' : '') ?>
              </th>
            </tr>
          </tfoot>
        <?php endif; ?>
      </table>
    </div>
  </section>
<?php endif; ?>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
