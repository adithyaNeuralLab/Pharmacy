<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_pharmacist();
ensure_sales_status_column($conn);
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['custadd']) && $sid > 0) {
    if (verify_csrf()) {
        $conn->begin_transaction();
        try {
            $stmtLock = $conn->prepare(
                'SELECT s.c_id, s.e_id, s.rx_id, s.status, s.points_earned, s.points_redeemed, s.discount_amt, c.loyalty_points
                 FROM sales s
                 INNER JOIN customer c ON c.c_id = s.c_id
                 WHERE s.sale_id = ? AND s.e_id = ? LIMIT 1 FOR UPDATE'
            );
            $stmtLock->bind_param('ii', $sid, $eid);
            $stmtLock->execute();
            $sRow = $stmtLock->get_result()->fetch_assoc();
            $stmtLock->close();

            $stmtSum = $conn->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(tot_price), 0.00) AS raw_tot FROM sales_items WHERE sale_id = ?');
            $stmtSum->bind_param('i', $sid);
            $stmtSum->execute();
            $sumRow = $stmtSum->get_result()->fetch_assoc();
            $itemCount = (int)($sumRow['cnt'] ?? 0);
            $rawTotal = (float)($sumRow['raw_tot'] ?? 0);
            $stmtSum->close();

            $netTotal = $rawTotal;
            $earned = 0;
            $redeem = 0;

            if ($sRow && $itemCount > 0) {
                $cid = (int)$sRow['c_id'];
                $alreadySettled = (($sRow['status'] ?? 'Finalized') === 'Finalized' || (int)$sRow['points_earned'] > 0 || (int)$sRow['points_redeemed'] > 0);
                if (!$alreadySettled) {
                    $availPts = max(0, (int)$sRow['loyalty_points']);
                    $requestedRedeem = max(0, (int)($_POST['redeem_points'] ?? 0));
                    $redeem = min($requestedRedeem, $availPts, (int)floor($rawTotal));
                    $discountAmt = (float)$redeem;
                    $netTotal = max(0.0, round($rawTotal - $discountAmt, 2));
                    $earned = (int)floor($netTotal / 10);

                    $updSale = $conn->prepare(
                        "UPDATE sales SET status = 'Finalized', total_amt = ?, discount_amt = ?, points_redeemed = ?, points_earned = ? WHERE sale_id = ?"
                    );
                    $updSale->bind_param('ddiii', $netTotal, $discountAmt, $redeem, $earned, $sid);
                    $updSale->execute();
                    $updSale->close();

                    $netPtsDelta = $earned - $redeem;
                    if ($netPtsDelta !== 0) {
                        $updCust = $conn->prepare('UPDATE customer SET loyalty_points = GREATEST(0, loyalty_points + ?) WHERE c_id = ?');
                        $updCust->bind_param('ii', $netPtsDelta, $cid);
                        $updCust->execute();
                        $updCust->close();
                    }

                    if ($redeem > 0) {
                        $negRedeem = -$redeem;
                        $descRed = 'Redeemed on Invoice #' . $sid;
                        $insRed = $conn->prepare("INSERT INTO loyalty_transactions (c_id, sale_id, tx_type, points, description) VALUES (?, ?, 'Redeem', ?, ?)");
                        $insRed->bind_param('iiis', $cid, $sid, $negRedeem, $descRed);
                        $insRed->execute();
                        $insRed->close();
                    }
                    if ($earned > 0) {
                        $descEarn = 'Points earned on Invoice #' . $sid;
                        $insEarn = $conn->prepare("INSERT INTO loyalty_transactions (c_id, sale_id, tx_type, points, description) VALUES (?, ?, 'Earn', ?, ?)");
                        $insEarn->bind_param('iiis', $cid, $sid, $earned, $descEarn);
                        $insEarn->execute();
                        $insEarn->close();
                    }
                }

                if (!empty($sRow['rx_id'])) {
                    $rxId = (int)$sRow['rx_id'];
                    $updRx = $conn->prepare("UPDATE prescriptions SET status = 'Dispensed', sale_id = ? WHERE rx_id = ? AND status = 'Verified'");
                    $updRx->bind_param('ii', $sid, $rxId);
                    $updRx->execute();
                    $updRx->close();
                }
            }

            $conn->commit();
            unset($_SESSION['active_pharm_sale_id']);
            $conn->close();
            $ptsMsg = $earned > 0 ? (' Earned ' . $earned . ' loyalty pts!') : '';
            redirect_with_flash('pharm-pos2.php?sid=' . $sid, 'success', 'Order #' . $sid . ' finalized! Net total: ' . format_currency($netTotal) . '.' . $ptsMsg);
        } catch (Throwable $e) {
            $conn->rollback();
        }
    }
}

$saleInfo = null;
$items = [];
if ($sid > 0) {
    $stmt = $conn->prepare(
        "SELECT s.sale_id, s.c_id, s.rx_id, s.status, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno, c.loyalty_points,
                s.s_date, s.s_time, s.total_amt, s.discount_amt, s.points_redeemed, s.points_earned,
                CONCAT(e.e_fname, ' ', e.e_lname) AS emp_name
         FROM sales s
         LEFT JOIN customer c ON c.c_id = s.c_id
         LEFT JOIN employee e ON e.e_id = s.e_id
         WHERE s.sale_id = ? AND s.e_id = ? LIMIT 1"
    );
    $stmt->bind_param('ii', $sid, $eid);
    $stmt->execute();
    $saleInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($saleInfo) {
        $stmtItems = $conn->prepare(
            'SELECT si.med_id, m.med_name, m.med_price, si.sale_qty, si.tot_price, si.batch_no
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
<?php else:
  $calcTotal = 0.0;
  foreach ($items as $item) {
      $calcTotal += (float)$item['tot_price'];
  }
  $discountAmt = (float)($saleInfo['discount_amt'] ?? 0);
  $displayTotal = (float)$saleInfo['total_amt'] > 0 ? (float)$saleInfo['total_amt'] : max(0.0, $calcTotal - $discountAmt);
  $isFinalized = (($saleInfo['status'] ?? 'Finalized') === 'Finalized');
  $availPts = max(0, (int)($saleInfo['loyalty_points'] ?? 0));
  $maxRedeem = min($availPts, (int)floor($calcTotal));
?>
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
        <small>Loyalty Balance</small>
        <strong class="num"><?= $availPts ?> pts</strong>
      </div>
      <div class="invoice-meta-item">
        <small>Invoice Status</small>
        <strong><?= $isFinalized ? 'Finalized' : 'Draft' ?><?= !empty($saleInfo['rx_id']) ? ' &bull; Rx #' . (int)$saleInfo['rx_id'] : '' ?></strong>
      </div>
    </div>

    <div class="table-wrapper" tabindex="0" role="region" aria-label="Invoice items">
      <table class="data-table">
        <thead>
          <tr>
            <th scope="col">Med ID</th>
            <th scope="col">Medicine Name</th>
            <th scope="col">FEFO Batch</th>
            <th scope="col">Quantity</th>
            <th scope="col">Unit Price</th>
            <th scope="col">Line Total</th>
            <th scope="col" class="no-print">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($items)): ?>
            <tr><td colspan="7" class="empty-state">No medicines in this invoice yet.</td></tr>
          <?php else: ?>
            <?php foreach ($items as $item): ?>
              <tr>
                <td class="num">#<?= (int)$item['med_id'] ?></td>
                <td><strong><?= e($item['med_name'] ?: ('Medicine #' . $item['med_id'])) ?></strong></td>
                <td><code><?= e($item['batch_no'] ?: 'General') ?></code></td>
                <td class="num"><?= (int)$item['sale_qty'] ?></td>
                <td class="num"><?= e(format_currency($item['med_price'])) ?></td>
                <td class="num"><strong><?= e(format_currency($item['tot_price'])) ?></strong></td>
                <td class="no-print">
                  <?php if (!$isFinalized): ?>
                    <button type="button"
                            class="btn btn-sm btn-danger-soft"
                            data-delete-action="pharm-pos-delete.php"
                            data-delete-label="<?= e($item['med_name'] ?: 'Item') ?>"
                            data-delete-params="<?= e(json_encode(['slid' => (int)$saleInfo['sale_id'], 'mid' => (int)$item['med_id'], 'return' => 'pos2'])) ?>">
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

    <div class="invoice-total-bar">
      <div>
        <strong>Grand Total</strong>
        <div class="field-hint">
          Subtotal: <?= e(format_currency($calcTotal)) ?>
          <?php if ($discountAmt > 0): ?>
            &bull; Loyalty Discount: &minus;<?= e(format_currency($discountAmt)) ?> (<?= (int)$saleInfo['points_redeemed'] ?> pts)
          <?php endif; ?>
          <?php if ((int)$saleInfo['points_earned'] > 0): ?>
            &bull; Earned: +<?= (int)$saleInfo['points_earned'] ?> pts
          <?php endif; ?>
        </div>
      </div>
      <div class="invoice-total-amount"><?= e(format_currency($displayTotal)) ?></div>
    </div>

    <?php if (!$isFinalized && !empty($items)): ?>
      <form method="post" action="pharm-pos2.php?sid=<?= (int)$saleInfo['sale_id'] ?>" class="no-print" style="margin-block-start: 1.15rem;">
        <?= csrf_field() ?>
        <div class="form-grid" style="align-items: end;">
          <?php if ($maxRedeem > 0): ?>
            <div class="form-field">
              <label for="redeem_points">Redeem Loyalty Points (Max <?= $maxRedeem ?> pts = <?= e(format_currency($maxRedeem)) ?>)</label>
              <input type="number" id="redeem_points" name="redeem_points" min="0" max="<?= $maxRedeem ?>" value="0">
            </div>
          <?php else: ?>
            <input type="hidden" name="redeem_points" value="0">
          <?php endif; ?>
          <div class="form-field" style="flex-direction: row; gap: 0.65rem; flex-wrap: wrap;">
            <button type="submit" name="custadd" value="1" class="btn btn-primary">
              <?= icon('check', 16) ?><span>Complete Order &amp; Award Points</span>
            </button>
            <a href="pharm-pos1.php?sid=<?= (int)$saleInfo['sale_id'] ?>" class="btn btn-secondary">
              <?= icon('arrow-left', 16) ?><span>Add More Items</span>
            </a>
            <a href="pharm-pos1.php?new=1" class="btn btn-ghost">New Sale</a>
          </div>
        </div>
      </form>
    <?php else: ?>
      <div class="form-actions no-print">
        <?php if (!$isFinalized): ?>
          <a href="pharm-pos1.php?sid=<?= (int)$saleInfo['sale_id'] ?>" class="btn btn-secondary">
            <?= icon('arrow-left', 16) ?><span>Edit Order</span>
          </a>
        <?php else: ?>
          <a href="returns.php" class="btn btn-secondary">
            <?= icon('repeat', 16) ?><span>Process Return</span>
          </a>
        <?php endif; ?>
        <a href="pharm-pos1.php?new=1" class="btn btn-primary">Start New Sale</a>
      </div>
    <?php endif; ?>

    <div class="print-only" style="margin-block-start: 1.5rem; text-align: center; font-size: 0.85rem; color: #475569;">
      Thank you for choosing Pharmacia. Get well soon!
    </div>
  </section>
<?php endif; ?>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
