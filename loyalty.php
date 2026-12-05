<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
$isAdmin = $auth['is_admin'];

$error = '';
if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_points'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $cid = (int)($_POST['c_id'] ?? 0);
        $delta = (int)($_POST['points_delta'] ?? 0);
        $desc = trim($_POST['description'] ?? 'Manual loyalty adjustment');
        if ($cid <= 0 || $delta === 0) {
            $error = 'Select a customer and non-zero point adjustment.';
        } else {
            $conn->begin_transaction();
            try {
                $upd = $conn->prepare('UPDATE customer SET loyalty_points = GREATEST(0, loyalty_points + ?) WHERE c_id = ?');
                $upd->bind_param('ii', $delta, $cid);
                $upd->execute();
                $upd->close();

                $ins = $conn->prepare("INSERT INTO loyalty_transactions (c_id, tx_type, points, description) VALUES (?, 'Adjust', ?, ?)");
                $ins->bind_param('iis', $cid, $delta, $desc);
                $ins->execute();
                $ins->close();

                $conn->commit();
                $conn->close();
                redirect_with_flash('loyalty.php', 'success', 'Loyalty points updated.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not update loyalty points.';
            }
        }
    }
}

$members = [];
$totalPoints = 0;
$goldCount = 0;
if ($res = $conn->query('SELECT c_id, c_fname, c_lname, c_phno, loyalty_points FROM customer ORDER BY loyalty_points DESC, c_fname ASC')) {
    while ($r = $res->fetch_assoc()) {
        $pts = (int)$r['loyalty_points'];
        $totalPoints += $pts;
        if ($pts >= 500) $goldCount++;
        $members[] = $r;
    }
}

$totalRedeemed = (int)($conn->query("SELECT COALESCE(SUM(ABS(points)), 0) AS s FROM loyalty_transactions WHERE tx_type = 'Redeem'")->fetch_assoc()['s'] ?? 0);

$ledger = [];
$sqlL = "SELECT lt.*, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name
         FROM loyalty_transactions lt
         LEFT JOIN customer c ON c.c_id = lt.c_id
         ORDER BY lt.tx_id DESC
         LIMIT 30";
if ($resL = $conn->query($sqlL)) {
    while ($r = $resL->fetch_assoc()) {
        $ledger[] = $r;
    }
}

render_page_start('Customer Loyalty Program', $auth['role'], $auth['label'], 'Earn 1 point per ₹10 spent &bull; Redeem 1 point = ₹1.00 discount at POS checkout');
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="kpi-grid" aria-label="Loyalty summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Active Points Pool</div>
      <div class="kpi-value"><?= number_format($totalPoints) ?></div>
      <div class="kpi-sub">Worth <?= e(format_currency($totalPoints)) ?> in rewards</div>
    </div>
    <span class="kpi-icon"><?= icon('award', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total Members</div>
      <div class="kpi-value"><?= count($members) ?></div>
      <div class="kpi-sub"><?= $goldCount ?> Gold tier (500+ pts)</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('users', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Points Redeemed</div>
      <div class="kpi-value"><?= number_format($totalRedeemed) ?></div>
      <div class="kpi-sub"><?= e(format_currency($totalRedeemed)) ?> saved by customers</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('sparkles', 22) ?></span>
  </div>
</section>

<?php if ($isAdmin): ?>
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Adjust Customer Points</h2>
  </div>
  <form method="post" action="loyalty.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid" style="align-items: end;">
      <div class="form-field">
        <label for="loy-cust">Customer <span class="req" aria-hidden="true">*</span></label>
        <select id="loy-cust" name="c_id" required>
          <option value="">Select customer...</option>
          <?php foreach ($members as $m): ?>
            <option value="<?= (int)$m['c_id'] ?>"><?= e($m['c_fname'] . ' ' . $m['c_lname']) ?> (<?= (int)$m['loyalty_points'] ?> pts)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="loy-delta">Points (+/-) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="loy-delta" name="points_delta" placeholder="e.g., 50 or -20" required>
      </div>
      <div class="form-field">
        <label for="loy-desc">Reason</label>
        <input type="text" id="loy-desc" name="description" value="Promotional bonus">
      </div>
      <div class="form-field">
        <button type="submit" name="adjust_points" value="1" class="btn btn-primary">Apply Adjustment</button>
      </div>
    </div>
  </form>
</section>
<?php endif; ?>

<div class="dashboard-split">
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Member Balances &amp; Tiers</h2>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="loyalty-members-table" data-export-name="loyalty-members.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Customer loyalty balances">
      <table class="data-table" id="loyalty-members-table" data-sortable style="min-inline-size: 420px;">
        <thead>
          <tr>
            <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="loyalty-members-table" command="--sort" aria-description="Sortable"><span>Customer</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="loyalty-members-table" command="--sort" aria-description="Sortable"><span>Tier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="loyalty-members-table" command="--sort" aria-description="Sortable"><span>Points</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="loyalty-members-table" command="--sort" aria-description="Sortable"><span>Reward Value</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($members)): ?>
            <tr data-empty-row><td colspan="4" class="empty-state">No customers registered yet.</td></tr>
          <?php else: ?>
            <?php foreach ($members as $m):
              $pts = (int)$m['loyalty_points'];
              $tier = loyalty_tier($pts);
            ?>
              <tr>
                <td>
                  <strong><?= e($m['c_fname'] . ' ' . $m['c_lname']) ?></strong>
                  <div class="field-hint num"><?= e($m['c_phno']) ?></div>
                </td>
                <td><span class="badge <?= e($tier['class']) ?>"><?= e($tier['label']) ?></span></td>
                <td class="num" data-value="<?= $pts ?>"><strong><?= number_format($pts) ?></strong> pts</td>
                <td class="num" data-value="<?= $pts ?>"><?= e(format_currency($pts)) ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Recent Points Ledger</h2>
    </div>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Loyalty transaction history">
      <table class="data-table" style="min-inline-size: 420px;">
        <thead>
          <tr>
            <th scope="col">Customer</th>
            <th scope="col">Type</th>
            <th scope="col">Points</th>
            <th scope="col">Details</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($ledger)): ?>
            <tr><td colspan="4" class="empty-state">No loyalty transactions recorded yet.</td></tr>
          <?php else: ?>
            <?php foreach ($ledger as $tx):
              $pts = (int)$tx['points'];
              $txBadge = $tx['tx_type'] === 'Earn' ? 'badge-success' : ($tx['tx_type'] === 'Redeem' ? 'badge-warning' : 'badge-info');
            ?>
              <tr>
                <td><strong><?= e($tx['customer_name'] ?: ('Customer #' . $tx['c_id'])) ?></strong></td>
                <td><span class="badge <?= $txBadge ?>"><?= e($tx['tx_type']) ?></span></td>
                <td class="num"><strong><?= $pts > 0 ? '+' . $pts : $pts ?></strong></td>
                <td><div class="field-hint"><?= e($tx['description']) ?></div></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
