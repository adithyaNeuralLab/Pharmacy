<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$error = '';
$form = [
    'cid' => (string)next_id($conn, 'customer', 'c_id', 401),
    'cfname' => '',
    'clname' => '',
    'age' => '',
    'sex' => '',
    'date_of_birth' => '',
    'anniversary_date' => '',
    'blood_group' => '',
    'known_allergies' => '',
    'chronic_conditions' => '',
    'emergency_contact' => '',
    'credit_limit' => '0.00',
    'credit_due_days' => '30',
    'phno' => '',
    'emid' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        foreach ($form as $k => $_) {
            $form[$k] = trim((string)($_POST[$k] ?? ''));
        }
        if ($form['sex'] === '' && !empty($_POST['gender'])) {
            $form['sex'] = trim((string)$_POST['gender']);
        }
        $id = (int)$form['cid'];
        $age = (int)$form['age'];
        $dobParam = $form['date_of_birth'] !== '' ? $form['date_of_birth'] : null;
        $annivParam = $form['anniversary_date'] !== '' ? $form['anniversary_date'] : null;
        $creditLimit = max(0.0, round((float)$form['credit_limit'], 2));
        $creditDueDays = max(1, min(365, (int)($form['credit_due_days'] ?: 30)));
        $allergiesParam = $form['known_allergies'] !== '' ? $form['known_allergies'] : null;
        $chronicParam = $form['chronic_conditions'] !== '' ? $form['chronic_conditions'] : null;

        if ($id <= 0 || $form['cfname'] === '' || $form['clname'] === '' || $age <= 0 || $form['sex'] === '' || $form['phno'] === '' || $form['emid'] === '') {
            $error = 'Please fill in all required customer fields with valid values.';
        } elseif ($dobParam !== null && !valid_iso_date($dobParam)) {
            $error = 'Please enter a valid Date of Birth (YYYY-MM-DD).';
        } elseif ($annivParam !== null && !valid_iso_date($annivParam)) {
            $error = 'Please enter a valid Anniversary Date (YYYY-MM-DD).';
        } elseif ($form['blood_group'] !== '' && !in_array($form['blood_group'], allowed_blood_groups(), true)) {
            $error = 'Invalid blood group selected.';
        } else {
            $genderVal = $form['sex'];
            $stmt = $conn->prepare(
                'INSERT INTO customer (c_id, c_fname, c_lname, c_age, c_sex, date_of_birth, anniversary_date, gender, blood_group, known_allergies, chronic_conditions, emergency_contact, c_phno, c_mail, credit_limit, credit_due_days)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'ississssssssssdi',
                $id,
                $form['cfname'],
                $form['clname'],
                $age,
                $form['sex'],
                $dobParam,
                $annivParam,
                $genderVal,
                $form['blood_group'],
                $allergiesParam,
                $chronicParam,
                $form['emergency_contact'],
                $form['phno'],
                $form['emid'],
                $creditLimit,
                $creditDueDays
            );
            if ($stmt->execute()) {
                $stmt->close();
                // Auto-seed structured allergies from comma-separated known_allergies if provided
                if ($allergiesParam !== null) {
                    $parts = preg_split('/[,;\r\n]+/', $allergiesParam) ?: [];
                    $insAl = $conn->prepare("INSERT IGNORE INTO customer_allergies (c_id, ingredient, severity) VALUES (?, ?, 'Moderate')");
                    if ($insAl) {
                        foreach ($parts as $p) {
                            $ing = mb_substr(trim($p), 0, 120);
                            if (strlen($ing) >= 3) {
                                $insAl->bind_param('is', $id, $ing);
                                $insAl->execute();
                            }
                        }
                        $insAl->close();
                    }
                }
                audit_log('customer_create', 'customer', (string)$id, null, [
                    'name' => $form['cfname'] . ' ' . $form['clname'],
                    'blood_group' => $form['blood_group'],
                    'known_allergies' => $allergiesParam,
                ], $conn);
                $conn->close();
                redirect_with_flash('customer-view.php', 'success', 'Customer "' . $form['cfname'] . ' ' . $form['clname'] . '" added successfully.');
            } else {
                $error = 'Unable to add customer. Customer ID #' . $id . ' may already exist.';
                $stmt->close();
            }
        }
    }
}

$headerBtn = '<a href="customer-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Customers</span></a>';
render_page_start('Add New Customer', 'admin', (string)$_SESSION['user'], 'Register a patient clinical profile with allergies, chronic conditions, and emergency contact', $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="customer-add.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="cid">Customer ID <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="cid" name="cid" min="1" value="<?= e($form['cid']) ?>" required>
      </div>

      <div class="form-field">
        <label for="cfname">First Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="cfname" name="cfname" value="<?= e($form['cfname']) ?>" required autocomplete="given-name" autofocus>
      </div>

      <div class="form-field">
        <label for="clname">Last Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="clname" name="clname" value="<?= e($form['clname']) ?>" required autocomplete="family-name">
      </div>

      <div class="form-field">
        <label for="date_of_birth">Date of Birth</label>
        <input type="date" id="date_of_birth" name="date_of_birth" value="<?= e($form['date_of_birth']) ?>">
      </div>

      <div class="form-field">
        <label for="anniversary_date">Anniversary Date</label>
        <input type="date" id="anniversary_date" name="anniversary_date" value="<?= e($form['anniversary_date']) ?>">
      </div>

      <div class="form-field">
        <label for="credit_limit">Credit Limit / Khata (<?= e(get_currency_symbol()) ?>)</label>
        <input type="number" id="credit_limit" name="credit_limit" step="0.01" min="0" value="<?= e($form['credit_limit']) ?>">
      </div>

      <div class="form-field">
        <label for="credit_due_days">Credit Due Days</label>
        <input type="number" id="credit_due_days" name="credit_due_days" min="1" max="365" value="<?= e($form['credit_due_days']) ?>">
      </div>

      <div class="form-field">
        <label for="age">Age <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="age" name="age" min="1" max="120" value="<?= e($form['age']) ?>" required>
      </div>

      <div class="form-field">
        <label for="sex">Gender <span class="req" aria-hidden="true">*</span></label>
        <select id="sex" name="sex" required>
          <option value="">Select...</option>
          <?php foreach (['Female', 'Male', 'Others'] as $sexOpt): ?>
            <option value="<?= e($sexOpt) ?>"<?= $form['sex'] === $sexOpt ? ' selected' : '' ?>><?= e($sexOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="blood_group">Blood Group</label>
        <select id="blood_group" name="blood_group">
          <option value="">Unknown / Not Recorded</option>
          <?php foreach (allowed_blood_groups() as $bg): ?>
            <option value="<?= e($bg) ?>"<?= $form['blood_group'] === $bg ? ' selected' : '' ?>><?= e($bg) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="phno">Phone Number <span class="req" aria-hidden="true">*</span></label>
        <input type="tel" id="phno" name="phno" value="<?= e($form['phno']) ?>" required autocomplete="tel">
      </div>

      <div class="form-field">
        <label for="emid">Email Address <span class="req" aria-hidden="true">*</span></label>
        <input type="email" id="emid" name="emid" value="<?= e($form['emid']) ?>" required autocomplete="email">
      </div>

      <div class="form-field">
        <label for="emergency_contact">Emergency Contact</label>
        <input type="text" id="emergency_contact" name="emergency_contact" maxlength="120" value="<?= e($form['emergency_contact']) ?>" placeholder="Name & phone number">
      </div>

      <div class="form-field span-full">
        <label for="known_allergies">Known Drug Allergies (comma-separated)</label>
        <textarea id="known_allergies" name="known_allergies" rows="2" placeholder="e.g., Penicillin, Amoxicillin, Ibuprofen (auto-added to structured allergy screening)"><?= e($form['known_allergies']) ?></textarea>
      </div>

      <div class="form-field span-full">
        <label for="chronic_conditions">Chronic Conditions</label>
        <textarea id="chronic_conditions" name="chronic_conditions" rows="2" placeholder="e.g., Hypertension, Type 2 Diabetes, Asthma"><?= e($form['chronic_conditions']) ?></textarea>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Add Customer</button>
      <a href="customer-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
