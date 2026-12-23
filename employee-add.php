<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

$error = '';
$form = [
    'eid' => (string)next_id($conn, 'employee', 'e_id', 2),
    'efname' => '',
    'elname' => '',
    'ebdate' => '',
    'eage' => '',
    'esex' => '',
    'etype' => 'Pharmacist',
    'ejdate' => date('Y-m-d'),
    'esal' => '',
    'ephno' => '',
    'e_mail' => '',
    'eadd' => '',
    'e_username' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        foreach ($form as $k => $_) {
            $form[$k] = trim($_POST[$k] ?? '');
        }
        $epass = $_POST['e_pass'] ?? '';

        $id = (int)$form['eid'];
        $age = (int)$form['eage'];
        $sal = (float)$form['esal'];

        if ($id <= 1 || $form['efname'] === '' || $form['elname'] === '' || $form['ebdate'] === '' || $age < 18 || $form['esex'] === '' || $form['etype'] === '' || $form['ejdate'] === '' || $sal < 0 || $form['ephno'] === '' || $form['e_mail'] === '' || $form['eadd'] === '') {
            $error = 'Please complete all required employee fields (ID must be greater than 1 and age at least 18).';
        } elseif (($form['e_username'] !== '' && $epass === '') || ($form['e_username'] === '' && $epass !== '')) {
            $error = 'Provide both username and password to create a pharmacist portal login, or leave both blank.';
        } elseif ($form['e_username'] !== '' && strlen($epass) < 6) {
            $error = 'Portal password must be at least 6 characters long.';
        } else {
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare('INSERT INTO employee (e_id, e_fname, e_lname, bdate, e_age, e_sex, e_type, e_jdate, e_sal, e_phno, e_mail, e_add) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->bind_param('isssisssdsss', $id, $form['efname'], $form['elname'], $form['ebdate'], $age, $form['esex'], $form['etype'], $form['ejdate'], $sal, $form['ephno'], $form['e_mail'], $form['eadd']);
                $stmt->execute();
                $stmt->close();

                if ($form['e_username'] !== '' && $epass !== '') {
                    $passHash = password_hash($epass, PASSWORD_DEFAULT);
                    $stmtLogin = $conn->prepare('INSERT INTO emplogin (e_id, e_username, e_pass) VALUES (?, ?, ?)');
                    $stmtLogin->bind_param('iss', $id, $form['e_username'], $passHash);
                    $stmtLogin->execute();
                    $stmtLogin->close();
                }

                $conn->commit();
                audit_log('employee_create', 'employee', (string)$id, null, [
                    'e_id' => $id,
                    'e_fname' => $form['efname'],
                    'e_lname' => $form['elname'],
                    'e_type' => $form['etype'],
                    'e_sal' => $sal,
                    'e_username' => $form['e_username'] !== '' ? $form['e_username'] : null,
                ], $conn);
                $conn->close();
                redirect_with_flash('employee-view.php', 'success', 'Employee "' . $form['efname'] . ' ' . $form['elname'] . '" added successfully.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Unable to add employee. Employee ID #' . $id . ' or portal username may already exist.';
            }
        }
    }
}

$headerBtn = '<a href="employee-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Employees</span></a>';
render_page_start('Add New Employee', 'admin', (string)$_SESSION['user'], 'Onboard a new pharmacist or manager', $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="employee-add.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="eid">Employee ID <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="eid" name="eid" min="2" value="<?= e($form['eid']) ?>" required>
      </div>

      <div class="form-field">
        <label for="etype">Employee Role <span class="req" aria-hidden="true">*</span></label>
        <select id="etype" name="etype" required>
          <?php foreach (['Pharmacist', 'Manager'] as $roleOpt): ?>
            <option value="<?= e($roleOpt) ?>"<?= $form['etype'] === $roleOpt ? ' selected' : '' ?>><?= e($roleOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="efname">First Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="efname" name="efname" value="<?= e($form['efname']) ?>" required autocomplete="given-name" autofocus>
      </div>

      <div class="form-field">
        <label for="elname">Last Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="elname" name="elname" value="<?= e($form['elname']) ?>" required autocomplete="family-name">
      </div>

      <div class="form-field">
        <label for="ebdate">Date of Birth <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="ebdate" name="ebdate" value="<?= e($form['ebdate']) ?>" required autocomplete="bday">
      </div>

      <div class="form-field">
        <label for="eage">Age <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="eage" name="eage" min="18" max="100" value="<?= e($form['eage']) ?>" required>
      </div>

      <div class="form-field">
        <label for="esex">Sex <span class="req" aria-hidden="true">*</span></label>
        <select id="esex" name="esex" required>
          <option value="">Select...</option>
          <?php foreach (['Female', 'Male', 'Others'] as $sexOpt): ?>
            <option value="<?= e($sexOpt) ?>"<?= $form['esex'] === $sexOpt ? ' selected' : '' ?>><?= e($sexOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="ejdate">Date of Joining <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="ejdate" name="ejdate" value="<?= e($form['ejdate']) ?>" required>
      </div>

      <div class="form-field">
        <label for="esal">Salary (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="esal" name="esal" step="0.01" min="0" value="<?= e($form['esal']) ?>" required>
      </div>

      <div class="form-field">
        <label for="ephno">Phone Number <span class="req" aria-hidden="true">*</span></label>
        <input type="tel" id="ephno" name="ephno" value="<?= e($form['ephno']) ?>" required autocomplete="tel">
      </div>

      <div class="form-field">
        <label for="e_mail">Email Address <span class="req" aria-hidden="true">*</span></label>
        <input type="email" id="e_mail" name="e_mail" value="<?= e($form['e_mail']) ?>" required autocomplete="email">
      </div>

      <div class="form-field">
        <label for="eadd">Home Address <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="eadd" name="eadd" value="<?= e($form['eadd']) ?>" required autocomplete="street-address">
      </div>

      <div class="form-field">
        <label for="e_username">Portal Username (Optional)</label>
        <input type="text" id="e_username" name="e_username" value="<?= e($form['e_username']) ?>" placeholder="Leave blank if no login needed" autocomplete="off">
      </div>

      <div class="form-field">
        <label for="e_pass">Portal Password (Optional)</label>
        <input type="password" id="e_pass" name="e_pass" placeholder="Set password for pharmacist portal" autocomplete="new-password">
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Add Employee</button>
      <a href="employee-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
