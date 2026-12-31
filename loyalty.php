<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/customer_helpers.php';

$auth = require_authenticated($conn);
$isAdmin = $auth['is_admin'];
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$pharmName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');

// Auto-expire any 12-month-old loyalty lots
$expiredNow = expire_old_loyalty_points($conn);

$error = '';
if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['adjust_points'])) {
        $cid = (int)($_POST['c_id'] ?? 0);
        $delta = (int)($_POST['points_delta'] ?? 0);
        $desc = trim((string)($_POST['description'] ?? 'Manual loyalty adjustment'));
        if ($cid <= 0 || $delta === 0) {
            $error = 'Select a customer and non-zero point adjustment.';
        } else {
            $conn->begin_transaction();
            try {
                $upd = $conn->prepare('UPDATE customer SET loyalty_points = GREATEST(0, loyalty_points + ?) WHERE c_id = ?');
                $upd->bind_param('ii', $delta, $cid);
                $upd->execute();
                $upd->close();

                $remPts = $delta > 0 ? $delta : 0;
                $expAt = $delta > 0 ? date('Y-m-d', strtotime('+12 months')) : null;
                $ins = $conn->prepare(
                    "INSERT INTO loyalty_transactions (c_id, tx_type, points, remaining_points, expires_at, is_expired, description)
                     VALUES (?, 'Adjust', ?, ?, ?, 0, ?)"
                );
                $ins->bind_param('iiiss', $cid, $delta, $remPts, $expAt, $desc);
                $ins->execute();
                $ins->close();

                $conn->commit();
                audit_log('loyalty_adjust', 'customer', (string)$cid, null, ['delta' => $delta, 'description' => $desc], $conn);
                $conn->close();
                redirect_with_flash('loyalty.php', 'success', 'Loyalty points updated.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not update loyalty points.';
            }
        }
    } elseif (isset($_POST['create_family'])) {
        $famName = mb_substr(trim((string)($_POST['family_name'] ?? '')), 0, 120);
        $headCid = (int)($_POST['head_c_id'] ?? 0);
        if ($famName === '' || $headCid <= 0) {
            $error = 'Provide a household name and select a head customer.';
        } else {
            $conn->begin_transaction();
            try {
                $stmtF = $conn->prepare('INSERT INTO family_groups (family_name, head_c_id) VALUES (?, ?)');
                $stmtF->bind_param('si', $famName, $headCid);
                $stmtF->execute();
                $fid = (int)$conn->insert_id;
                $stmtF->close();

                $stmtU = $conn->prepare('UPDATE customer SET family_id = ? WHERE c_id = ?');
                $stmtU->bind_param('ii', $fid, $headCid);
                $stmtU->execute();
                $stmtU->close();

                $conn->commit();
                audit_log('family_create', 'family_group', (string)$fid, null, ['family_name' => $famName, 'head_c_id' => $headCid], $conn);
                $conn->close();
                redirect_with_flash('loyalty.php', 'success', 'Family household "' . $famName . '" created.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not create family group.';
            }
        }
    } elseif (isset($_POST['assign_family'])) {
        $cid = (int)($_POST['member_c_id'] ?? 0);
        $fid = (int)($_POST['family_id'] ?? 0);
        if ($cid <= 0) {
            $error = 'Select a customer to link or unlink.';
        } else {
            $fidParam = $fid > 0 ? $fid : null;
            $upd = $conn->prepare('UPDATE customer SET family_id = ? WHERE c_id = ?');
            $upd->bind_param('ii', $fidParam, $cid);
            $upd->execute();
            $upd->close();
            audit_log('family_assign', 'customer', (string)$cid, null, ['family_id' => $fidParam], $conn);
            $conn->close();
            redirect_with_flash('loyalty.php', 'success', $fid > 0 ? 'Customer linked to family household.' : 'Customer unlinked from family household.');
        }
    }
}

$members = [];
$totalPoints = 0;
$goldCount = 0;
$familyPools = [];
if ($res = $conn->query(
    'SELECT c.c_id, c.c_fname, c.c_lname, c.c_phno, c.loyalty_points, c.family_id, fg.family_name
     FROM customer c
     LEFT JOIN family_groups fg ON fg.family_id = c.family_id
     ORDER BY c.loyalty_points DESC, c.c_fname ASC'
)) {
    while ($r = $res->fetch_assoc()) {
        $pts = max(0, (int)$r['loyalty_points']);
        $totalPoints += $pts;
        if (!empty($r['family_id'])) {
            $fid = (int)$r['family_id'];
            $familyPools[$fid] = ($familyPools[$fid] ?? 0) + $pts;
        }
        $members[] = $r;
    }
    $res->free();
}
foreach ($members as $m) {
    $effPts = !empty($m['family_id']) ? (int)($familyPools[(int)$m['family_id']] ?? (int)$m['loyalty_points']) : (int)$m['loyalty_points'];
    if ($effPts >= 500) {
        $goldCount++;
    }
}

$families = [];
if ($resFam = $conn->query(
    "SELECT fg.family_id, fg.family_name, fg.head_c_id,
            COUNT(c.c_id) AS member_count,
            COALESCE(SUM(c.loyalty_points), 0) AS pooled_points,
            GROUP_CONCAT(CONCAT(c.c_fname, ' ', c.c_lname) ORDER BY c.c_id SEPARATOR ', ') AS member_names
     FROM family_groups fg
     LEFT JOIN customer c ON c.family_id = fg.family_id
     GROUP BY fg.family_id, fg.family_name, fg.head_c_id
     ORDER BY pooled_points DESC, fg.family_name ASC"
)) {
    while ($r = $resFam->fetch_assoc()) {
        $families[] = $r;
    }
    $resFam->free();
}

$expiringSoon = get_loyalty_points_expiring_soon($conn, 60);
$expiringSoonPts = 0;
foreach ($expiringSoon as $ex) {
    $expiringSoonPts += (int)$ex['remaining_points'];
}

$totalRedeemed = (int)($conn->query("SELECT COALESCE(SUM(ABS(points)), 0) AS s FROM loyalty_transactions WHERE tx_type = 'Redeem'")->fetch_assoc()['s'] ?? 0);

$ledger = [];
$sqlL = "SELECT lt.*, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name
         FROM loyalty_transactions lt
         LEFT JOIN customer c ON c.c_id = lt.c_id
         ORDER BY lt.tx_id DESC
         LIMIT 40";
if ($resL = $conn->query($sqlL)) {
    while ($r = $resL->fetch_assoc()) {
        $ledger[] = $r;
    }
    $resL->free();
}

render_page_start('Customer Loyalty & Family Accounts', $auth['role'], $auth['label'], 'Tier multipliers (Bronze 1x, Silver 1.25x, Gold 1.5x) &bull; Shared family pools &bull; 12-month points expiry');
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>
<?php if ($expiredNow > 0): ?>
  <div class="alert alert-warning" role="status"><span>Automatically expired <strong><?= number_format($expiredNow) ?></strong> loyalty point(s) older than 12 months.</span></div>
<?php endif; ?>

<section class="kpi-grid" aria-label="Loyalty summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Active Points Pool</div>
      <div class="kpi-value"><?= number_format($totalPoints) ?></div>
      <div class="kpi-sub">Worth <?= e(format_currency($totalPoints)) ?> &bull; 12-month validity</div>
    </div>
    <span class="kpi-icon"><?= icon('award', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Family Households</div>
      <div class="kpi-value"><?= count($families) ?></div>
      <div class="kpi-sub"><?= $goldCount ?> Gold tier member<?= $goldCount === 1 ? '' : 's' ?> (1.5x earn)</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('users', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Expiring Within 60 Days</div>
      <div class="kpi-value" style="color:<?= $expiringSoonPts > 0 ? 'var(--warning)' : 'var(--success)' ?>;"><?= number_format($expiringSoonPts) ?></div>
      <div class="kpi-sub"><?= count($expiringSoon) ?> lot<?= count($expiringSoon) === 1 ? '' : 's' ?> nearing expiry</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('clock', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Points Redeemed</div>
      <div class="kpi-value"><?= number_format($totalRedeemed) ?></div>
      <div class="kpi-sub"><?= e(format_currency($totalRedeemed)) ?> saved by customers</div>
    </div>
    <span class="kpi-icon"><?= icon('sparkles', 22) ?></span>
  </div>
</section>

<!-- Tier Multipliers Info Strip -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center;justify-content:space-between;">
    <div style="display:flex;gap:0.65rem;flex-wrap:wrap;align-items:center;">
      <strong>Earn Multipliers (Base 1 pt / ₹10):</strong>
      <span class="badge badge-neutral">Bronze (&lt;150 pts): 1.0x</span>
      <span class="badge badge-info">Silver (150–499 pts): 1.25x</span>
      <span class="badge badge-warning">Gold (500+ pts): 1.5x</span>
    </div>
    <span class="field-hint">Earned points expire automatically 12 months from earn date. Linked family members pool points &amp; tier!</span>
  </div>
</section>

<!-- Points Expiring Soon List -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Points Expiring Soon (Next 60 Days)</h2>
      <p class="page-subtitle">Proactively remind customers to redeem their expiring points before they lapse.</p>
    </div>
  </div>
  <?php if (empty($expiringSoon)): ?>
    <p class="empty-state" style="padding:1rem;">No loyalty points expiring within the next 60 days.</p>
  <?php else: ?>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Points expiring soon">
      <table class="data-table compact-table">
        <thead>
          <tr>
            <th>Customer</th>
            <th class="num">Expiring Points</th>
            <th>Expiry Date</th>
            <th class="num">Days Left</th>
            <th>Remind</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($expiringSoon as $ex):
            $msg = 'Hi ' . $ex['customer_name'] . ', you have ' . (int)$ex['remaining_points'] . ' loyalty points (worth ' . format_currency((int)$ex['remaining_points']) . ') at ' . $pharmName . ' expiring on ' . $ex['expires_at'] . '. Visit us soon to redeem them!';
          ?>
            <tr>
              <td><strong><?= e($ex['customer_name']) ?></strong> <span class="field-hint num"><?= e($ex['c_phno']) ?></span></td>
              <td class="num"><strong><?= (int)$ex['remaining_points'] ?> pts</strong> (<?= e(format_currency((int)$ex['remaining_points'])) ?>)</td>
              <td><?= e($ex['expires_at']) ?></td>
              <td class="num"><span class="badge <?= (int)$ex['days_left'] <= 15 ? 'badge-danger' : 'badge-warning' ?>"><?= (int)$ex['days_left'] ?>d left</span></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft" href="<?= e(build_whatsapp_url((string)$ex['c_phno'], $msg)) ?>" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                  <a class="btn btn-sm btn-secondary" href="<?= e(build_sms_url((string)$ex['c_phno'], $msg)) ?>">SMS</a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Family Accounts (Shared Loyalty Pool) -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Family Accounts (Shared Loyalty Households)</h2>
      <p class="page-subtitle">Link household members so they share a combined loyalty balance &amp; tier multiplier at POS.</p>
    </div>
  </div>

  <?php if ($isAdmin): ?>
    <div class="dashboard-split" style="gap:1.25rem;margin-block-end:1rem;">
      <form method="post" action="loyalty.php" data-validate>
        <?= csrf_field() ?>
        <div class="form-grid" style="align-items:end;">
          <div class="form-field">
            <label for="fam-name">New Household Name *</label>
            <input type="text" id="fam-name" name="family_name" maxlength="120" placeholder="e.g., Nair Family" required>
          </div>
          <div class="form-field">
            <label for="fam-head">Head Customer *</label>
            <select id="fam-head" name="head_c_id" required>
              <option value="">Select customer...</option>
              <?php foreach ($members as $m): ?>
                <option value="<?= (int)$m['c_id'] ?>"><?= e($m['c_fname'] . ' ' . $m['c_lname']) ?> (#<?= (int)$m['c_id'] ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-field">
            <button type="submit" name="create_family" value="1" class="btn btn-primary btn-sm">Create Household</button>
          </div>
        </div>
      </form>

      <form method="post" action="loyalty.php" data-validate>
        <?= csrf_field() ?>
        <div class="form-grid" style="align-items:end;">
          <div class="form-field">
            <label for="link-cid">Customer *</label>
            <select id="link-cid" name="member_c_id" required>
              <option value="">Select customer...</option>
              <?php foreach ($members as $m): ?>
                <option value="<?= (int)$m['c_id'] ?>"><?= e($m['c_fname'] . ' ' . $m['c_lname']) ?> (#<?= (int)$m['c_id'] ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-field">
            <label for="link-fid">Household Group</label>
            <select id="link-fid" name="family_id">
              <option value="0">— Unlink (Individual Account) —</option>
              <?php foreach ($families as $fg): ?>
                <option value="<?= (int)$fg['family_id'] ?>"><?= e($fg['family_name']) ?> (<?= (int)$fg['pooled_points'] ?> pts)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-field">
            <button type="submit" name="assign_family" value="1" class="btn btn-secondary btn-sm">Link / Update</button>
          </div>
        </div>
      </form>
    </div>
  <?php endif; ?>

  <div class="table-wrapper">
    <table class="data-table compact-table">
      <thead>
        <tr>
          <th>Household</th>
          <th>Members</th>
          <th>Household Tier</th>
          <th class="num">Pooled Points</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($families)): ?>
          <tr><td colspan="4" class="empty-state">No family households created yet.</td></tr>
        <?php else: ?>
          <?php foreach ($families as $fg):
            $pp = (int)$fg['pooled_points'];
            $ft = loyalty_tier($pp);
          ?>
            <tr>
              <td><strong><?= e($fg['family_name']) ?></strong></td>
              <td><?= e($fg['member_names'] ?: '—') ?> <span class="field-hint">(<?= (int)$fg['member_count'] ?>)</span></td>
              <td><span class="badge <?= e($ft['class']) ?>"><?= e($ft['label']) ?> (<?= e(rtrim(rtrim(number_format((float)$ft['multiplier'], 2), '0'), '.')) ?>x)</span></td>
              <td class="num"><strong><?= number_format($pp) ?> pts</strong> (<?= e(format_currency($pp)) ?>)</td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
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
            <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="loyalty-members-table" command="--sort" aria-description="Sortable"><span>Tier &amp; Mult.</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="loyalty-members-table" command="--sort" aria-description="Sortable"><span>Own / Pool</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
            <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="loyalty-members-table" command="--sort" aria-description="Sortable"><span>Reward Value</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($members)): ?>
            <tr data-empty-row><td colspan="4" class="empty-state">No customers registered yet.</td></tr>
          <?php else: ?>
            <?php foreach ($members as $m):
              $pts = max(0, (int)$m['loyalty_points']);
              $pooled = !empty($m['family_id']) ? (int)($familyPools[(int)$m['family_id']] ?? $pts) : $pts;
              $tier = loyalty_tier($pooled);
              $multStr = rtrim(rtrim(number_format((float)$tier['multiplier'], 2), '0'), '.') . 'x';
            ?>
              <tr>
                <td>
                  <strong><?= e($m['c_fname'] . ' ' . $m['c_lname']) ?></strong>
                  <?php if (!empty($m['family_name'])): ?>
                    <span class="badge badge-info"><?= e($m['family_name']) ?></span>
                  <?php endif; ?>
                  <div class="field-hint num"><?= e($m['c_phno']) ?></div>
                </td>
                <td><span class="badge <?= e($tier['class']) ?>"><?= e($tier['label']) ?> &bull; <?= e($multStr) ?></span></td>
                <td class="num" data-value="<?= $pooled ?>">
                  <strong><?= number_format($pts) ?></strong>
                  <?php if (!empty($m['family_id'])): ?>
                    <div class="field-hint">Pool: <?= number_format($pooled) ?> pts</div>
                  <?php endif; ?>
                </td>
                <td class="num" data-value="<?= $pooled ?>"><?= e(format_currency($pooled)) ?></td>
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
            <th scope="col">Details &amp; Expiry</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($ledger)): ?>
            <tr><td colspan="4" class="empty-state">No loyalty transactions recorded yet.</td></tr>
          <?php else: ?>
            <?php foreach ($ledger as $tx):
              $pts = (int)$tx['points'];
              $txBadge = $tx['tx_type'] === 'Earn' ? 'badge-success' : ($tx['tx_type'] === 'Redeem' ? 'badge-warning' : ($tx['tx_type'] === 'Expire' ? 'badge-danger' : 'badge-info'));
            ?>
              <tr>
                <td><strong><?= e($tx['customer_name'] ?: ('Customer #' . $tx['c_id'])) ?></strong></td>
                <td><span class="badge <?= $txBadge ?>"><?= e($tx['tx_type']) ?></span></td>
                <td class="num"><strong><?= $pts > 0 ? '+' . $pts : $pts ?></strong></td>
                <td>
                  <div class="field-hint"><?= e($tx['description']) ?></div>
                  <?php if (!empty($tx['expires_at']) && $tx['tx_type'] !== 'Expire'): ?>
                    <div class="field-hint">Expires: <?= e($tx['expires_at']) ?> (Rem: <?= (int)($tx['remaining_points'] ?? 0) ?>)</div>
                  <?php endif; ?>
                </td>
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
