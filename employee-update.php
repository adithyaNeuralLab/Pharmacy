<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

$error = '';
$id = (int)($_GET['id'] ?? $_POST['eid'] ?? 0);
if ($id <= 1) {
    redirect_with_flash('employee-view.php', 'error', 'Invalid employee ID.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $fname = trim($_POST['efname'] ?? '');
        $lname = trim($_POST['elname'] ?? '');
        $bdate = trim($_POST['ebdate'] ?? '');
        $age = (int)($_POST['eage'] ?? 0);
        $sex = trim($_POST['esex'] ?? '');
        $etype = trim($_POST['etype'] ?? '');
        $jdate = trim($_POST['ejdate'] ?? '');
        $sal = (float)($_POST['esal'] ?? 0);
        $phno = trim($_POST['ephno'] ?? '');
        $mail = trim($_POST['e_mail'] ?? '');
        $add = trim($_POST['eadd'] ?? '');
        $newPass = $_POST['e_pass'] ?? '';

        if ($fname === '' || $lname === '' || $bdate === '' || $age < 18 || $sex === '' || $etype === '' || $jdate === '' || $sal < 0 || $phno === '' || $mail === '' || $add === '') {
            $error = 'Please fill in all required employee fields.';
        } elseif ($newPass !== '' && strlen($newPass) < 6) {
            $error = 'New portal password must be at least 6 characters long.';
        } else {
            $oldEmp = null;
            $stmtOld = $conn->prepare('SELECT e_id, e_fname, e_lname, e_type, e_sal, e_phno, e_mail FROM employee WHERE e_id = ? LIMIT 1');
            if ($stmtOld) {
                $stmtOld->bind_param('i', $id);
                $stmtOld->execute();
                $oldEmp = $stmtOld->get_result()->fetch_assoc();
                $stmtOld->close();
            }

            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare('UPDATE employee SET e_fname = ?, e_lname = ?, bdate = ?, e_age = ?, e_sex = ?, e_type = ?, e_jdate = ?, e_sal = ?, e_phno = ?, e_mail = ?, e_add = ? WHERE e_id = ?');
                $stmt->bind_param('sssisssdsssi', $fname, $lname, $bdate, $age, $sex, $etype, $jdate, $sal, $phno, $mail, $add, $id);
                $stmt->execute();
                $stmt->close();

                if ($newPass !== '') {
                    $hash = password_hash($newPass, PASSWORD_DEFAULT);
                    $stmtPwd = $conn->prepare('UPDATE emplogin SET e_pass = ? WHERE e_id = ?');
                    $stmtPwd->bind_param('si', $hash, $id);
                    $stmtPwd->execute();
                    $stmtPwd->close();
                }

                $conn->commit();
                audit_log('employee_update', 'employee', (string)$id, $oldEmp, [
                    'e_id' => $id,
                    'e_fname' => $fname,
                    'e_lname' => $lname,
                    'e_type' => $etype,
                    'e_sal' => $sal,
                    'e_phno' => $phno,
                    'e_mail' => $mail,
                    'password_updated' => $newPass !== '',
                ], $conn);
                $conn->close();
                redirect_with_flash('employee-view.php', 'success', 'Employee "' . $fname . ' ' . $lname . '" updated successfully.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Unable to update employee details.';
            }
        }
    }
}

$stmt = $conn->prepare('SELECT e_id, e_fname, e_lname, bdate, e_age, e_sex, e_type, e_jdate, e_sal, e_phno, e_mail, e_add FROM employee WHERE e_id = ? LIMIT 1');
$stmt->bind_param('i', $id);
$stmt->execute();
$emp = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$emp) {
    $conn->close();
    redirect_with_flash('employee-view.php', 'error', 'Employee record not found.');
}

$headerBtn = '<a href="employee-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Employees</span></a>';
render_page_start('Update Employee', 'admin', (string)$_SESSION['user'], 'Edit profile for ' . $emp['e_fname'] . ' ' . $emp['e_lname'], $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="employee-update.php?id=<?= (int)$emp['e_id'] ?>" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="eid">Employee ID</label>
        <input type="number" id="eid" name="eid" value="<?= (int)$emp['e_id'] ?>" readonly>
      </div>

      <div class="form-field">
        <label for="etype">Employee Role <span class="req" aria-hidden="true">*</span></label>
        <?php $currentRole = $_POST['etype'] ?? $emp['e_type']; ?>
        <select id="etype" name="etype" required>
          <?php foreach (['Pharmacist', 'Manager'] as $roleOpt): ?>
            <option value="<?= e($roleOpt) ?>"<?= $currentRole === $roleOpt ? ' selected' : '' ?>><?= e($roleOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="efname">First Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="efname" name="efname" value="<?= e($_POST['efname'] ?? $emp['e_fname']) ?>" required>
      </div>

      <div class="form-field">
        <label for="elname">Last Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="elname" name="elname" value="<?= e($_POST['elname'] ?? $emp['e_lname']) ?>" required>
      </div>

      <div class="form-field">
        <label for="ebdate">Date of Birth <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="ebdate" name="ebdate" value="<?= e($_POST['ebdate'] ?? $emp['bdate']) ?>" required>
      </div>

      <div class="form-field">
        <label for="eage">Age <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="eage" name="eage" min="18" max="100" value="<?= e($_POST['eage'] ?? $emp['e_age']) ?>" required>
      </div>

      <div class="form-field">
        <label for="esex">Sex <span class="req" aria-hidden="true">*</span></label>
        <?php $currentSex = $_POST['esex'] ?? $emp['e_sex']; ?>
        <select id="esex" name="esex" required>
          <?php foreach (['Female', 'Male', 'Others'] as $sexOpt): ?>
            <option value="<?= e($sexOpt) ?>"<?= $currentSex === $sexOpt ? ' selected' : '' ?>><?= e($sexOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="ejdate">Date of Joining <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="ejdate" name="ejdate" value="<?= e($_POST['ejdate'] ?? $emp['e_jdate']) ?>" required>
      </div>

      <div class="form-field">
        <label for="esal">Salary (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="esal" name="esal" step="0.01" min="0" value="<?= e($_POST['esal'] ?? $emp['e_sal']) ?>" required>
      </div>

      <div class="form-field">
        <label for="ephno">Phone Number <span class="req" aria-hidden="true">*</span></label>
        <input type="tel" id="ephno" name="ephno" value="<?= e($_POST['ephno'] ?? $emp['e_phno']) ?>" required>
      </div>

      <div class="form-field">
        <label for="e_mail">Email Address <span class="req" aria-hidden="true">*</span></label>
        <input type="email" id="e_mail" name="e_mail" value="<?= e($_POST['e_mail'] ?? $emp['e_mail']) ?>" required>
      </div>

      <div class="form-field">
        <label for="eadd">Home Address <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="eadd" name="eadd" value="<?= e($_POST['eadd'] ?? $emp['e_add']) ?>" required>
      </div>

      <div class="form-field span-full">
        <label for="e_pass">Reset Portal Password (Optional)</label>
        <input type="password" id="e_pass" name="e_pass" minlength="6" placeholder="Leave blank to keep current password" autocomplete="new-password">
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
      <a href="employee-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
