<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$error = '';
$id = (int)($_GET['id'] ?? $_POST['cid'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('customer-view.php', 'error', 'Invalid customer ID.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $fname = trim($_POST['cfname'] ?? '');
        $lname = trim($_POST['clname'] ?? '');
        $age = (int)($_POST['age'] ?? 0);
        $sex = trim($_POST['sex'] ?? '');
        $phno = trim($_POST['phno'] ?? '');
        $mail = trim($_POST['emid'] ?? '');

        if ($fname === '' || $lname === '' || $age <= 0 || $sex === '' || $phno === '' || $mail === '') {
            $error = 'Please fill in all customer fields.';
        } else {
            $stmt = $conn->prepare('UPDATE customer SET c_fname = ?, c_lname = ?, c_age = ?, c_sex = ?, c_phno = ?, c_mail = ? WHERE c_id = ?');
            $stmt->bind_param('ssisssi', $fname, $lname, $age, $sex, $phno, $mail, $id);
            if ($stmt->execute()) {
                $stmt->close();
                $conn->close();
                redirect_with_flash('customer-view.php', 'success', 'Customer "' . $fname . ' ' . $lname . '" updated successfully.');
            } else {
                $error = 'Unable to update customer details.';
                $stmt->close();
            }
        }
    }
}

$stmt = $conn->prepare('SELECT c_id, c_fname, c_lname, c_age, c_sex, c_phno, c_mail FROM customer WHERE c_id = ? LIMIT 1');
$stmt->bind_param('i', $id);
$stmt->execute();
$cust = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$cust) {
    $conn->close();
    redirect_with_flash('customer-view.php', 'error', 'Customer record not found.');
}

$headerBtn = '<a href="customer-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Customers</span></a>';
render_page_start('Update Customer', 'admin', (string)$_SESSION['user'], 'Edit customer #' . (int)$cust['c_id'], $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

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
        <label for="age">Age <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="age" name="age" min="1" max="120" value="<?= e($_POST['age'] ?? $cust['c_age']) ?>" required>
      </div>

      <div class="form-field">
        <label for="sex">Sex <span class="req" aria-hidden="true">*</span></label>
        <?php $currentSex = $_POST['sex'] ?? $cust['c_sex']; ?>
        <select id="sex" name="sex" required>
          <?php foreach (['Female', 'Male', 'Others'] as $sexOpt): ?>
            <option value="<?= e($sexOpt) ?>"<?= $currentSex === $sexOpt ? ' selected' : '' ?>><?= e($sexOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="phno">Phone Number <span class="req" aria-hidden="true">*</span></label>
        <input type="tel" id="phno" name="phno" value="<?= e($_POST['phno'] ?? $cust['c_phno']) ?>" required>
      </div>

      <div class="form-field span-full">
        <label for="emid">Email Address <span class="req" aria-hidden="true">*</span></label>
        <input type="email" id="emid" name="emid" value="<?= e($_POST['emid'] ?? $cust['c_mail']) ?>" required>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
      <a href="customer-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
