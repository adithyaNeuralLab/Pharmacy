<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$error = '';
$id = (int)($_GET['id'] ?? $_POST['cid'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('customer-view.php', 'error', 'Invalid customer ID.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['add_allergy'])) {
        $ingredient = mb_substr(trim((string)($_POST['ingredient'] ?? '')), 0, 120);
        $severity = trim((string)($_POST['severity'] ?? 'Moderate'));
        if (!in_array($severity, ['Mild', 'Moderate', 'Severe'], true)) {
            $severity = 'Moderate';
        }
        $notes = mb_substr(trim((string)($_POST['reaction_notes'] ?? '')), 0, 255);
        $notesParam = $notes !== '' ? $notes : null;

        if (strlen($ingredient) < 2) {
            $error = 'Please enter a valid drug ingredient or composition name.';
        } else {
            $stmtAl = $conn->prepare(
                'INSERT INTO customer_allergies (c_id, ingredient, severity, reaction_notes)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE severity = VALUES(severity), reaction_notes = VALUES(reaction_notes)'
            );
            $stmtAl->bind_param('isss', $id, $ingredient, $severity, $notesParam);
            if ($stmtAl->execute()) {
                $stmtAl->close();
                audit_log('customer_allergy_add', 'customer', (string)$id, null, [
                    'ingredient' => $ingredient,
                    'severity' => $severity,
                    'reaction_notes' => $notesParam,
                ], $conn);
                $conn->close();
                redirect_with_flash('customer-update.php?id=' . $id, 'success', 'Allergy "' . $ingredient . '" (' . $severity . ') saved.');
            }
            $stmtAl->close();
            $error = 'Could not save structured allergy.';
        }
    } elseif (isset($_POST['delete_allergy_id'])) {
        $aid = (int)$_POST['delete_allergy_id'];
        $stmtDel = $conn->prepare('DELETE FROM customer_allergies WHERE allergy_id = ? AND c_id = ?');
        $stmtDel->bind_param('ii', $aid, $id);
        $stmtDel->execute();
        $stmtDel->close();
        audit_log('customer_allergy_delete', 'customer', (string)$id, ['allergy_id' => $aid], null, $conn);
        $conn->close();
        redirect_with_flash('customer-update.php?id=' . $id, 'success', 'Structured allergy removed.');
    } elseif (isset($_POST['update'])) {
        $fname = trim((string)($_POST['cfname'] ?? ''));
        $lname = trim((string)($_POST['clname'] ?? ''));
        $age = (int)($_POST['age'] ?? 0);
        $sex = trim((string)($_POST['sex'] ?? ($_POST['gender'] ?? '')));
        $dob = trim((string)($_POST['date_of_birth'] ?? ''));
        $dobParam = $dob !== '' ? $dob : null;
        $anniv = trim((string)($_POST['anniversary_date'] ?? ''));
        $annivParam = $anniv !== '' ? $anniv : null;
        $creditLimit = max(0.0, round((float)($_POST['credit_limit'] ?? 0), 2));
        $creditDueDays = max(1, min(365, (int)($_POST['credit_due_days'] ?? 30)));
        $bloodGroup = trim((string)($_POST['blood_group'] ?? ''));
        $knownAllergies = trim((string)($_POST['known_allergies'] ?? ''));
        $knownAllergiesParam = $knownAllergies !== '' ? $knownAllergies : null;
        $chronic = trim((string)($_POST['chronic_conditions'] ?? ''));
        $chronicParam = $chronic !== '' ? $chronic : null;
        $emergency = mb_substr(trim((string)($_POST['emergency_contact'] ?? '')), 0, 120);
        $phno = trim((string)($_POST['phno'] ?? ''));
        $mail = trim((string)($_POST['emid'] ?? ''));

        if ($fname === '' || $lname === '' || $age <= 0 || $sex === '' || $phno === '' || $mail === '') {
            $error = 'Please fill in all required customer fields.';
        } elseif ($dobParam !== null && !valid_iso_date($dobParam)) {
            $error = 'Please enter a valid Date of Birth (YYYY-MM-DD).';
        } elseif ($annivParam !== null && !valid_iso_date($annivParam)) {
            $error = 'Please enter a valid Anniversary Date (YYYY-MM-DD).';
        } elseif ($bloodGroup !== '' && !in_array($bloodGroup, allowed_blood_groups(), true)) {
            $error = 'Invalid blood group selected.';
        } else {
            $stmt = $conn->prepare(
                'UPDATE customer
                 SET c_fname = ?, c_lname = ?, c_age = ?, c_sex = ?, date_of_birth = ?, anniversary_date = ?, gender = ?, blood_group = ?,
                     known_allergies = ?, chronic_conditions = ?, emergency_contact = ?, c_phno = ?, c_mail = ?,
                     credit_limit = ?, credit_due_days = ?
                 WHERE c_id = ?'
            );
            $stmt->bind_param(
                'ssissssssssssdii',
                $fname,
                $lname,
                $age,
                $sex,
                $dobParam,
                $annivParam,
                $sex,
                $bloodGroup,
                $knownAllergiesParam,
                $chronicParam,
                $emergency,
                $phno,
                $mail,
                $creditLimit,
                $creditDueDays,
                $id
            );
            if ($stmt->execute()) {
                $stmt->close();
                audit_log('customer_update', 'customer', (string)$id, null, [
                    'name' => $fname . ' ' . $lname,
                    'blood_group' => $bloodGroup,
                    'known_allergies' => $knownAllergiesParam,
                    'chronic_conditions' => $chronicParam,
                ], $conn);
                $conn->close();
                redirect_with_flash('customer-view.php', 'success', 'Customer "' . $fname . ' ' . $lname . '" updated successfully.');
            } else {
                $error = 'Unable to update customer details.';
                $stmt->close();
            }
        }
    }
}

$stmt = $conn->prepare(
    'SELECT c_id, c_fname, c_lname, c_age, c_sex, date_of_birth, anniversary_date, gender, blood_group,
            known_allergies, chronic_conditions, emergency_contact, c_phno, c_mail, credit_limit, credit_due_days
     FROM customer WHERE c_id = ? LIMIT 1'
);
$stmt->bind_param('i', $id);
$stmt->execute();
$cust = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$cust) {
    $conn->close();
    redirect_with_flash('customer-view.php', 'error', 'Customer record not found.');
}

$allergies = get_customer_allergies($conn, $id);

$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;">'
    . '<a href="patient-history.php?cid=' . $id . '" class="btn btn-secondary btn-sm">' . icon('history', 15) . '<span>Medication History</span></a>'
    . '<a href="customer-view.php" class="btn btn-ghost btn-sm">' . icon('arrow-left', 16) . '<span>Back to Customers</span></a>'
    . '</div>';
render_page_start('Update Customer', 'admin', (string)$_SESSION['user'], 'Edit clinical profile & drug allergies for ' . $cust['c_fname'] . ' ' . $cust['c_lname'], $headerBtn);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <section class="card form-card">
    <div class="card-header">
      <h2 class="card-title">Patient Demographics &amp; Clinical Profile</h2>
    </div>

    <form method="post" action="customer-update.php?id=<?= (int)$cust['c_id'] ?>" data-validate>
      <?= csrf_field() ?>
      <div class="form-grid">
        <div class="form-field">
          <label for="cid">Customer ID</label>
          <input type="number" id="cid" name="cid" value="<?= (int)$cust['c_id'] ?>" readonly>
        </div>

        <div class="form-field">
          <label for="cfname">First Name <span class="req" aria-hidden="true">*</span></label>
          <input type="text" id="cfname" name="cfname" value="<?= e($_POST['cfname'] ?? $cust['c_fname']) ?>" required>
        </div>

        <div class="form-field">
          <label for="clname">Last Name <span class="req" aria-hidden="true">*</span></label>
          <input type="text" id="clname" name="clname" value="<?= e($_POST['clname'] ?? $cust['c_lname']) ?>" required>
        </div>

        <div class="form-field">
          <label for="date_of_birth">Date of Birth</label>
          <input type="date" id="date_of_birth" name="date_of_birth" value="<?= e($_POST['date_of_birth'] ?? ($cust['date_of_birth'] ?? '')) ?>">
        </div>

        <div class="form-field">
          <label for="anniversary_date">Anniversary Date</label>
          <input type="date" id="anniversary_date" name="anniversary_date" value="<?= e($_POST['anniversary_date'] ?? ($cust['anniversary_date'] ?? '')) ?>">
        </div>

        <div class="form-field">
          <label for="credit_limit">Credit Limit / Khata (<?= e(get_currency_symbol()) ?>)</label>
          <input type="number" id="credit_limit" name="credit_limit" step="0.01" min="0" value="<?= e($_POST['credit_limit'] ?? number_format((float)($cust['credit_limit'] ?? 0), 2, '.', '')) ?>">
        </div>

        <div class="form-field">
          <label for="credit_due_days">Credit Due Days</label>
          <input type="number" id="credit_due_days" name="credit_due_days" min="1" max="365" value="<?= e($_POST['credit_due_days'] ?? (string)($cust['credit_due_days'] ?? 30)) ?>">
        </div>

        <div class="form-field">
          <label for="age">Age <span class="req" aria-hidden="true">*</span></label>
          <input type="number" id="age" name="age" min="1" max="120" value="<?= e($_POST['age'] ?? $cust['c_age']) ?>" required>
        </div>

        <div class="form-field">
          <label for="sex">Gender <span class="req" aria-hidden="true">*</span></label>
          <?php $currentSex = $_POST['sex'] ?? ($cust['gender'] ?: $cust['c_sex']); ?>
          <select id="sex" name="sex" required>
            <?php foreach (['Female', 'Male', 'Others'] as $sexOpt): ?>
              <option value="<?= e($sexOpt) ?>"<?= $currentSex === $sexOpt ? ' selected' : '' ?>><?= e($sexOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-field">
          <label for="blood_group">Blood Group</label>
          <?php $currentBg = $_POST['blood_group'] ?? ($cust['blood_group'] ?? ''); ?>
          <select id="blood_group" name="blood_group">
            <option value="">Unknown / Not Recorded</option>
            <?php foreach (allowed_blood_groups() as $bg): ?>
              <option value="<?= e($bg) ?>"<?= $currentBg === $bg ? ' selected' : '' ?>><?= e($bg) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-field">
          <label for="phno">Phone Number <span class="req" aria-hidden="true">*</span></label>
          <input type="tel" id="phno" name="phno" value="<?= e($_POST['phno'] ?? $cust['c_phno']) ?>" required>
        </div>

        <div class="form-field">
          <label for="emid">Email Address <span class="req" aria-hidden="true">*</span></label>
          <input type="email" id="emid" name="emid" value="<?= e($_POST['emid'] ?? $cust['c_mail']) ?>" required>
        </div>

        <div class="form-field">
          <label for="emergency_contact">Emergency Contact</label>
          <input type="text" id="emergency_contact" name="emergency_contact" maxlength="120" value="<?= e($_POST['emergency_contact'] ?? ($cust['emergency_contact'] ?? '')) ?>">
        </div>

        <div class="form-field span-full">
          <label for="known_allergies">Known Allergies Summary (Text)</label>
          <textarea id="known_allergies" name="known_allergies" rows="2"><?= e($_POST['known_allergies'] ?? ($cust['known_allergies'] ?? '')) ?></textarea>
        </div>

        <div class="form-field span-full">
          <label for="chronic_conditions">Chronic Conditions</label>
          <textarea id="chronic_conditions" name="chronic_conditions" rows="2"><?= e($_POST['chronic_conditions'] ?? ($cust['chronic_conditions'] ?? '')) ?></textarea>
        </div>
      </div>

      <div class="form-actions">
        <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
        <a href="customer-view.php" class="btn btn-secondary">Cancel</a>
      </div>
    </form>
  </section>

  <!-- Structured Drug Allergies Manager -->
  <section class="card form-card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Structured Drug / Ingredient Allergies (<?= count($allergies) ?>)</h2>
        <p class="page-subtitle">Automatically screened against medicine compositions during POS dispensing.</p>
      </div>
      <span class="badge badge-danger">Active POS Screening</span>
    </div>

    <form method="post" action="customer-update.php?id=<?= $id ?>" style="margin-block-end: 1rem;" data-validate>
      <?= csrf_field() ?>
      <div class="form-grid" style="align-items: end;">
        <div class="form-field">
          <label for="al-ingredient">Drug Ingredient / Composition <span class="req" aria-hidden="true">*</span></label>
          <input type="text" id="al-ingredient" name="ingredient" maxlength="120" placeholder="e.g., Penicillin, Amoxicillin, Ibuprofen, Sulfa" required>
        </div>
        <div class="form-field">
          <label for="al-severity">Severity <span class="req" aria-hidden="true">*</span></label>
          <select id="al-severity" name="severity" required>
            <option value="Mild">Mild</option>
            <option value="Moderate" selected>Moderate</option>
            <option value="Severe">Severe</option>
          </select>
        </div>
        <div class="form-field">
          <label for="al-notes">Reaction Notes</label>
          <input type="text" id="al-notes" name="reaction_notes" maxlength="255" placeholder="e.g., Rash, hives, anaphylaxis">
        </div>
        <div class="form-field">
          <button type="submit" name="add_allergy" value="1" class="btn btn-primary"><?= icon('plus', 15) ?><span>Add Allergy</span></button>
        </div>
      </div>
    </form>

    <div class="table-wrapper">
      <table class="data-table compact-table">
        <thead>
          <tr>
            <th scope="col">Ingredient / Composition</th>
            <th scope="col">Severity</th>
            <th scope="col">Reaction Notes</th>
            <th scope="col">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($allergies)): ?>
            <tr><td colspan="4" class="empty-state">No structured drug allergies recorded for this patient.</td></tr>
          <?php else: ?>
            <?php foreach ($allergies as $al):
              $sevClass = $al['severity'] === 'Severe' ? 'badge-danger' : ($al['severity'] === 'Moderate' ? 'badge-warning' : 'badge-info');
            ?>
              <tr>
                <td><strong><?= e($al['ingredient']) ?></strong></td>
                <td><span class="badge <?= $sevClass ?>"><?= e($al['severity']) ?></span></td>
                <td><?= e($al['reaction_notes'] ?: '—') ?></td>
                <td>
                  <form method="post" action="customer-update.php?id=<?= $id ?>" style="display:inline;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="delete_allergy_id" value="<?= (int)$al['allergy_id'] ?>">
                    <button type="submit" class="btn btn-sm btn-danger-soft"><?= icon('trash', 14) ?><span>Remove</span></button>
                  </form>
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
