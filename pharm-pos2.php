<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_pharmacist();
$ename = get_pharmacist_name($conn);

$sid = (int)($_GET['sid'] ?? $_SESSION['active_pharm_sale_id'] ?? 0);
if ($sid <= 0) {
    $resLast = $conn->query('SELECT sale_id FROM sales ORDER BY sale_id DESC LIMIT 1');
    if ($resLast && $r = $resLast->fetch_assoc()) {
        $sid = (int)$r['sale_id'];
    }
}

$completedTotal = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['custadd']) && $sid > 0) {
    if (verify_csrf()) {
        $conn->query("SET @p0 = $sid");
        $conn->query('CALL `TOTAL_AMT`(@p0, @p1)');
        $resTot = $conn->query('SELECT @p1 AS TOTAL');
        if ($resTot && $rTot = $resTot->fetch_assoc()) {
            $completedTotal = (float)$rTot['TOTAL'];
        }
        unset($_SESSION['active_pharm_sale_id']);
        $conn->close();
        redirect_with_flash('pharm-pos2.php?sid=' . $sid, 'success', 'Order #' . $sid . ' finalized! Total amount: ' . format_currency($completedTotal ?? 0));
    }
}

$saleInfo = null;
$items = [];
if ($sid > 0) {
    $stmt = $conn->prepare(
        "SELECT s.sale_id, s.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno,
                s.s_date, s.s_time, s.total_amt, CONCAT(e.e_fname, ' ', e.e_lname) AS emp_name
         FROM sales s
         LEFT JOIN customer c ON c.c_id = s.c_id
         LEFT JOIN employee e ON e.e_id = s.e_id
         WHERE s.sale_id = ? LIMIT 1"
    );
    $stmt->bind_param('i', $sid);
    $stmt->execute();
    $saleInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($saleInfo) {
        $stmtItems = $conn->prepare(
            'SELECT si.med_id, m.med_name, m.med_price, si.sale_qty, si.tot_price
             FROM sales_items si
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE si.sale_id = ?'
        );
        $stmtItems->bind_param('i', $sid);
        $stmtItems->execute();
        $resItems = $stmtItems->get_result();
        while ($it = $resItems->fetch_assoc()) {
            $items[] = $it;
        }
        $stmtItems->close();
    }
}

$headerBtn = '<button type="button" class="btn btn-secondary btn-sm no-print" data-print-page>' . icon('printer', 16) . '<span>Print Receipt</span></button>';
render_page_start('Sales Invoice', 'pharmacist', $ename, $saleInfo ? ('Invoice #' . (int)$saleInfo['sale_id']) : 'Order checkout and receipt', $headerBtn);
?>

<?php if (!$saleInfo): ?>
  <section class="card">
    <div class="empty-state">
      No invoice selected. <a href="pharm-pos1.php">Start a new sale</a>.
    </div>
  </section>
<?php else: ?>
  <section class="card">
    <div class="print-only" style="margin-block-end: 1rem; border-block-end: 1px solid #cbd5e1; padding-block-end: 0.75rem;">
      <strong style="font-size: 1.25rem;">Pharmacia Pharmacy &amp; Drug Store</strong>
      <div style="font-size: 0.85rem; color: #475569;">Customer Tax &amp; Dispensing Receipt</div>
    </div>

    <div class="card-header">
      <div>
        <h2 class="card-title">Pharmacia Pharmacy &bull; Invoice #<?= (int)$saleInfo['sale_id'] ?></h2>
        <p class="page-subtitle">Issued on <?= e($saleInfo['s_date']) ?> at <?= e($saleInfo['s_time']) ?></p>
      </div>
      <span class="badge badge-info">Pharmacist: <?= e($saleInfo['emp_name'] ?: $ename) ?></span>
    </div>

    <div class="invoice-meta">
      <div class="invoice-meta-item">
        <small>Customer</small>
        <strong><?= e($saleInfo['customer_name'] ?: ('Customer #' . $saleInfo['c_id'])) ?></strong>
      </div>
      <div class="invoice-meta-item">
        <small>Phone</small>
        <strong class="num"><?= e($saleInfo['c_phno'] ?: 'N/A') ?></strong>
      </div>
      <div class="invoice-meta-item">
        <small>Invoice Status</small>
        <strong><?= ((float)$saleInfo['total_amt'] > 0 || $completedTotal !== null) ? 'Finalized' : 'Draft' ?></strong>
      </div>
    </div>

    <div class="table-wrapper" tabindex="0" role="region" aria-label="Invoice items">
      <table class="data-table">
        <thead>
          <tr>
            <th scope="col">Med ID</th>
            <th scope="col">Medicine Name</th>
            <th scope="col">Quantity</th>
            <th scope="col">Unit Price</th>
            <th scope="col">Line Total</th>
            <th scope="col" class="no-print">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($items)): ?>
            <tr><td colspan="6" class="empty-state">No medicines in this invoice yet.</td></tr>
          <?php else: ?>
            <?php
            $calcTotal = 0.0;
            foreach ($items as $item):
              $calcTotal += (float)$item['tot_price'];
            ?>
              <tr>
                <td class="num">#<?= (int)$item['med_id'] ?></td>
                <td><strong><?= e($item['med_name'] ?: ('Medicine #' . $item['med_id'])) ?></strong></td>
                <td class="num"><?= (int)$item['sale_qty'] ?></td>
                <td class="num"><?= e(format_currency($item['med_price'])) ?></td>
                <td class="num"><strong><?= e(format_currency($item['tot_price'])) ?></strong></td>
                <td class="no-print">
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="pharm-pos-delete.php"
                          data-delete-label="<?= e($item['med_name'] ?: 'Item') ?>"
                          data-delete-params="<?= e(json_encode(['slid' => (int)$saleInfo['sale_id'], 'mid' => (int)$item['med_id'], 'return' => 'pos2'])) ?>">
                    <?= icon('trash', 14) ?><span>Remove</span>
                  </button>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php
    $displayTotal = $completedTotal ?? ((float)$saleInfo['total_amt'] > 0 ? (float)$saleInfo['total_amt'] : ($calcTotal ?? 0.0));
    ?>
    <div class="invoice-total-bar">
      <div>
        <strong>Grand Total</strong>
        <div class="field-hint">Includes all <?= count($items) ?> dispensed item<?= count($items) === 1 ? '' : 's' ?></div>
      </div>
      <div class="invoice-total-amount"><?= e(format_currency($displayTotal)) ?></div>
    </div>

    <div class="print-only" style="margin-block-start: 1.5rem; text-align: center; font-size: 0.85rem; color: #475569;">
      Thank you for choosing Pharmacia. Get well soon!
    </div>

    <div class="form-actions no-print">
      <a href="pharm-pos1.php?sid=<?= (int)$saleInfo['sale_id'] ?>" class="btn btn-secondary">
        <?= icon('arrow-left', 16) ?><span>Add More Items</span>
      </a>
      <form method="post" action="pharm-pos2.php?sid=<?= (int)$saleInfo['sale_id'] ?>" style="display:inline;">
        <?= csrf_field() ?>
        <button type="submit" name="custadd" value="1" class="btn btn-primary">
          <?= icon('check', 16) ?><span>Complete Order</span>
        </button>
      </form>
      <a href="pharm-pos1.php?new=1" class="btn btn-ghost">New Sale</a>
    </div>
  </section>
<?php endif; ?>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
