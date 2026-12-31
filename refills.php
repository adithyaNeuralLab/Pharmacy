<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/customer_helpers.php';

$auth = require_authenticated($conn);
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$pharmName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');

$daysFilter = isset($_GET['days']) ? (int)$_GET['days'] : 7;
if ($daysFilter < 0) {
    $daysFilter = 0;
} elseif ($daysFilter > 90) {
    $daysFilter = 90;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        redirect_with_flash('refills.php?days=' . $daysFilter, 'error', 'Security check failed. Please try again.');
    }

    if (isset($_POST['add_refill'])) {
        $cid = (int)($_POST['c_id'] ?? 0);
        $mid = (int)($_POST['med_id'] ?? 0);
        $qty = max(1, (int)($_POST['qty'] ?? 1));
        $interval = max(7, min(180, (int)($_POST['interval_days'] ?? 30)));
        $nextDue = trim((string)($_POST['next_due_date'] ?? date('Y-m-d', strtotime('+' . $interval . ' days'))));
        $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 255);

        if ($cid <= 0 || $mid <= 0 || !valid_iso_date($nextDue)) {
            redirect_with_flash('refills.php?days=' . $daysFilter, 'error', 'Select a customer, medicine, and valid next due date.');
        }

        $stmtM = $conn->prepare('SELECT med_name FROM meds WHERE med_id = ? LIMIT 1');
        $stmtM->bind_param('i', $mid);
        $stmtM->execute();
        $mRow = $stmtM->get_result()->fetch_assoc();
        $stmtM->close();
        $mName = $mRow ? (string)$mRow['med_name'] : ('Medicine #' . $mid);
        $today = date('Y-m-d');
        $noteParam = $notes !== '' ? $notes : null;

        $ins = $conn->prepare(
            "INSERT INTO chronic_refills (c_id, sale_id, med_id, med_name, qty, interval_days, last_filled_date, next_due_date, status, notes, created_by)
             VALUES (?, NULL, ?, ?, ?, ?, ?, ?, 'Active', ?, ?)"
        );
        $ins->bind_param('iisiissss', $cid, $mid, $mName, $qty, $interval, $today, $nextDue, $noteParam, $auth['label']);
        $ins->execute();
        $newId = (int)$conn->insert_id;
        $ins->close();

        audit_log('chronic_refill_create', 'chronic_refill', (string)$newId, null, [
            'c_id' => $cid, 'med_id' => $mid, 'interval_days' => $interval, 'next_due_date' => $nextDue,
        ], $conn);
        redirect_with_flash('refills.php?days=' . $daysFilter, 'success', 'Chronic refill schedule created for ' . $mName . ' (every ' . $interval . ' days).');
    } elseif (isset($_POST['refill_action'], $_POST['refill_id'])) {
        $rid = (int)$_POST['refill_id'];
        $act = trim((string)$_POST['refill_action']);
        if ($rid > 0) {
            if ($act === 'mark_filled') {
                $stmtR = $conn->prepare('SELECT interval_days FROM chronic_refills WHERE refill_id = ? LIMIT 1');
                $stmtR->bind_param('i', $rid);
                $stmtR->execute();
                $rRow = $stmtR->get_result()->fetch_assoc();
                $stmtR->close();
                if ($rRow) {
                    $intv = max(7, (int)$rRow['interval_days']);
                    $today = date('Y-m-d');
                    $next = date('Y-m-d', strtotime('+' . $intv . ' days'));
                    $upd = $conn->prepare("UPDATE chronic_refills SET last_filled_date = ?, next_due_date = ?, status = 'Active' WHERE refill_id = ?");
                    $upd->bind_param('ssi', $today, $next, $rid);
                    $upd->execute();
                    $upd->close();
                    redirect_with_flash('refills.php?days=' . $daysFilter, 'success', 'Refill #' . $rid . ' marked filled. Next due: ' . $next . '.');
                }
            } elseif ($act === 'mark_reminded') {
                $upd = $conn->prepare('UPDATE chronic_refills SET last_reminded_at = NOW() WHERE refill_id = ?');
                $upd->bind_param('i', $rid);
                $upd->execute();
                $upd->close();
                redirect_with_flash('refills.php?days=' . $daysFilter, 'success', 'Refill #' . $rid . ' marked as reminded.');
            } elseif (in_array($act, ['Paused', 'Active', 'Completed'], true)) {
                $upd = $conn->prepare('UPDATE chronic_refills SET status = ? WHERE refill_id = ?');
                $upd->bind_param('si', $act, $rid);
                $upd->execute();
                $upd->close();
                redirect_with_flash('refills.php?days=' . $daysFilter, 'success', 'Refill #' . $rid . ' status updated to ' . $act . '.');
            }
        }
    }
}

$dueRefills = get_refills_due_window($conn, $daysFilter);

$allSchedules = [];
if ($resAll = $conn->query(
    "SELECT r.*, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno
     FROM chronic_refills r
     INNER JOIN customer c ON c.c_id = r.c_id
     ORDER BY r.status ASC, r.next_due_date ASC
     LIMIT 200"
)) {
    while ($r = $resAll->fetch_assoc()) {
        $allSchedules[] = $r;
    }
    $resAll->free();
}

$customers = [];
if ($resC = $conn->query('SELECT c_id, c_fname, c_lname, c_phno FROM customer ORDER BY c_fname ASC')) {
    while ($r = $resC->fetch_assoc()) {
        $customers[] = $r;
    }
    $resC->free();
}
$meds = [];
if ($resM = $conn->query('SELECT med_id, med_name FROM meds ORDER BY med_name ASC')) {
    while ($r = $resM->fetch_assoc()) {
        $meds[] = $r;
    }
    $resM->free();
}

$overdueCnt = 0;
foreach ($dueRefills as $dr) {
    if ((int)$dr['days_until_due'] < 0) {
        $overdueCnt++;
    }
}

render_page_start('Chronic Refill Reminders', $auth['role'], $auth['label'], 'Daily "Refills due this week" queue with one-click WhatsApp & SMS patient reminders');
?>

<section class="kpi-grid" aria-label="Refills summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Refills Due (Next <?= $daysFilter ?> Days)</div>
      <div class="kpi-value"><?= count($dueRefills) ?></div>
      <div class="kpi-sub"><?= $overdueCnt ?> overdue refill<?= $overdueCnt === 1 ? '' : 's' ?></div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('clock', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Total Active Schedules</div>
      <div class="kpi-value"><?= count(array_filter($allSchedules, fn ($x) => $x['status'] === 'Active')) ?></div>
      <div class="kpi-sub">Tracked chronic patients</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('repeat', 22) ?></span>
  </div>
</section>

<!-- Daily "Refills Due This Week" List -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title">Refills Due <?= $daysFilter === 7 ? 'This Week' : ($daysFilter === 0 ? 'Today / Overdue' : ('Within ' . $daysFilter . ' Days')) ?> (<?= count($dueRefills) ?>)</h2>
      <p class="page-subtitle">Send prefilled WhatsApp or SMS reminders with one click.</p>
    </div>
    <div style="display:flex;gap:0.4rem;flex-wrap:wrap;">
      <?php foreach ([0 => 'Today', 7 => 'This Week (7d)', 14 => '14 Days', 30 => '30 Days'] as $dVal => $dLbl): ?>
        <a href="refills.php?days=<?= $dVal ?>" class="btn btn-sm <?= $daysFilter === $dVal ? 'btn-primary' : 'btn-secondary' ?>"><?= e($dLbl) ?></a>
      <?php endforeach; ?>
    </div>
  </div>

  <?php if (empty($dueRefills)): ?>
    <div class="alert alert-success" style="margin:0;"><span>No chronic refills due within the next <?= $daysFilter ?> day<?= $daysFilter === 1 ? '' : 's' ?>.</span></div>
  <?php else: ?>
    <div class="table-wrapper" tabindex="0" role="region" aria-label="Refills due this week">
      <table class="data-table">
        <thead>
          <tr>
            <th>Patient</th>
            <th>Medicine &amp; Qty</th>
            <th>Cycle</th>
            <th>Next Due</th>
            <th>One-Click Reminder</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($dueRefills as $dr):
            $daysLeft = (int)$dr['days_until_due'];
            $dueBadge = $daysLeft < 0 ? 'badge-danger' : ($daysLeft === 0 ? 'badge-warning' : 'badge-info');
            $dueLabel = $daysLeft < 0 ? (abs($daysLeft) . 'd overdue') : ($daysLeft === 0 ? 'Due Today' : ('In ' . $daysLeft . 'd'));
            $msg = 'Hello ' . $dr['customer_name'] . ', friendly reminder from ' . $pharmName . ': your refill for ' . $dr['med_name'] . ' (Qty: ' . (int)$dr['qty'] . ') is due on ' . $dr['next_due_date'] . '. Reply to reserve or visit our pharmacy counter. Stay healthy!';
            $waHref = build_whatsapp_url((string)$dr['c_phno'], $msg);
            $smsHref = build_sms_url((string)$dr['c_phno'], $msg);
          ?>
            <tr>
              <td>
                <strong><?= e($dr['customer_name']) ?></strong>
                <div class="field-hint num"><?= e($dr['c_phno']) ?></div>
              </td>
              <td>
                <strong><?= e($dr['med_name']) ?></strong> &times; <?= (int)$dr['qty'] ?>
                <?php if (!empty($dr['notes'])): ?><div class="field-hint"><?= e($dr['notes']) ?></div><?php endif; ?>
              </td>
              <td>Every <?= (int)$dr['interval_days'] ?> days</td>
              <td>
                <strong><?= e($dr['next_due_date']) ?></strong>
                <div><span class="badge <?= $dueBadge ?>"><?= e($dueLabel) ?></span></div>
              </td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft" href="<?= e($waHref) ?>" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                  <a class="btn btn-sm btn-secondary" href="<?= e($smsHref) ?>">SMS</a>
                </div>
              </td>
              <td>
                <div class="table-actions">
                  <form method="post" action="refills.php?days=<?= $daysFilter ?>" style="display:inline;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="refill_id" value="<?= (int)$dr['refill_id'] ?>">
                    <button type="submit" name="refill_action" value="mark_filled" class="btn btn-sm btn-primary">Mark Refilled</button>
                  </form>
                  <form method="post" action="refills.php?days=<?= $daysFilter ?>" style="display:inline;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="refill_id" value="<?= (int)$dr['refill_id'] ?>">
                    <button type="submit" name="refill_action" value="Paused" class="btn btn-sm btn-ghost">Pause</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Schedule New Chronic Refill -->
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Schedule Chronic Refill</h2>
    <span class="badge badge-info">Also auto-created from POS checkout</span>
  </div>
  <form method="post" action="refills.php?days=<?= $daysFilter ?>" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid" style="align-items:end;">
      <div class="form-field">
        <label for="rf-cid">Customer *</label>
        <select id="rf-cid" name="c_id" required>
          <option value="">Select patient...</option>
          <?php foreach ($customers as $c): ?>
            <option value="<?= (int)$c['c_id'] ?>"><?= e($c['c_fname'] . ' ' . $c['c_lname']) ?> (<?= e($c['c_phno']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="rf-mid">Medicine *</label>
        <select id="rf-mid" name="med_id" required>
          <option value="">Select medicine...</option>
          <?php foreach ($meds as $m): ?>
            <option value="<?= (int)$m['med_id'] ?>"><?= e($m['med_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="rf-qty">Qty</label>
        <input type="number" id="rf-qty" name="qty" min="1" value="1" required>
      </div>
      <div class="form-field">
        <label for="rf-intv">Repeat Every (Days) *</label>
        <input type="number" id="rf-intv" name="interval_days" min="7" max="180" value="30" required>
      </div>
      <div class="form-field">
        <label for="rf-due">Next Due Date *</label>
        <input type="date" id="rf-due" name="next_due_date" value="<?= e(date('Y-m-d', strtotime('+30 days'))) ?>" required>
      </div>
      <div class="form-field">
        <label for="rf-notes">Notes</label>
        <input type="text" id="rf-notes" name="notes" maxlength="255" placeholder="e.g., BP morning dose">
      </div>
    </div>
    <div class="form-actions" style="margin-block-start:0.85rem;">
      <button type="submit" name="add_refill" value="1" class="btn btn-primary"><?= icon('plus', 15) ?><span>Add Refill Schedule</span></button>
    </div>
  </form>
</section>

<!-- All Chronic Refill Schedules -->
<section class="card">
  <div class="card-header">
    <h2 class="card-title">All Refill Schedules (<?= count($allSchedules) ?>)</h2>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="All chronic refill schedules">
    <table class="data-table" id="all-refills-table" data-sortable>
      <thead>
        <tr>
          <th>Patient</th>
          <th>Medicine</th>
          <th class="num">Qty</th>
          <th>Cycle</th>
          <th>Last Filled</th>
          <th>Next Due</th>
          <th>Status</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($allSchedules)): ?>
          <tr><td colspan="8" class="empty-state">No refill schedules yet.</td></tr>
        <?php else: ?>
          <?php foreach ($allSchedules as $sc):
            $stB = $sc['status'] === 'Active' ? 'badge-success' : ($sc['status'] === 'Paused' ? 'badge-warning' : 'badge-neutral');
          ?>
            <tr>
              <td><strong><?= e($sc['customer_name']) ?></strong></td>
              <td><?= e($sc['med_name']) ?></td>
              <td class="num"><?= (int)$sc['qty'] ?></td>
              <td>Every <?= (int)$sc['interval_days'] ?>d</td>
              <td><?= e($sc['last_filled_date']) ?></td>
              <td><strong><?= e($sc['next_due_date']) ?></strong></td>
              <td><span class="badge <?= $stB ?>"><?= e($sc['status']) ?></span></td>
              <td>
                <form method="post" action="refills.php?days=<?= $daysFilter ?>" style="display:inline;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="refill_id" value="<?= (int)$sc['refill_id'] ?>">
                  <?php if ($sc['status'] === 'Active'): ?>
                    <button type="submit" name="refill_action" value="Completed" class="btn btn-sm btn-ghost">Complete</button>
                  <?php else: ?>
                    <button type="submit" name="refill_action" value="Active" class="btn btn-sm btn-secondary">Reactivate</button>
                  <?php endif; ?>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
