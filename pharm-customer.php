<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_pharmacist();
$ename = get_pharmacist_name($conn);

$error = '';
$form = [
    'cid' => (string)next_id($conn, 'customer', 'c_id', 401),
    'cfname' => '',
    'clname' => '',
    'age' => '',
    'sex' => '',
    'phno' => '',
    'emid' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        foreach ($form as $k => $_) {
            $form[$k] = trim($_POST[$k] ?? '');
        }
        $id = (int)$form['cid'];
        $age = (int)$form['age'];

        if ($id <= 0 || $form['cfname'] === '' || $form['clname'] === '' || $age <= 0 || $form['sex'] === '' || $form['phno'] === '' || $form['emid'] === '') {
            $error = 'Please fill in all customer fields with valid values.';
        } else {
            $stmt = $conn->prepare('INSERT INTO customer (c_id, c_fname, c_lname, c_age, c_sex, c_phno, c_mail) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('ississs', $id, $form['cfname'], $form['clname'], $age, $form['sex'], $form['phno'], $form['emid']);
            if ($stmt->execute()) {
                $stmt->close();
                $conn->close();
                redirect_with_flash('pharm-customer-view.php', 'success', 'Customer "' . $form['cfname'] . ' ' . $form['clname'] . '" registered.');
            } else {
                $error = 'Unable to add customer. Customer ID #' . $id . ' may already exist.';
                $stmt->close();
            }
        }
    }
}

$headerBtn = '<a href="pharm-customer-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>View Customers</span></a>';
render_page_start('Add New Customer', 'pharmacist', $ename, 'Register a new customer before billing at the counter', $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="pharm-customer.php" data-validate>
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
        <label for="age">Age <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="age" name="age" min="1" max="120" value="<?= e($form['age']) ?>" required>
      </div>

      <div class="form-field">
        <label for="sex">Sex <span class="req" aria-hidden="true">*</span></label>
        <select id="sex" name="sex" required>
          <option value="">Select...</option>
          <?php foreach (['Female', 'Male', 'Others'] as $sexOpt): ?>
            <option value="<?= e($sexOpt) ?>"<?= $form['sex'] === $sexOpt ? ' selected' : '' ?>><?= e($sexOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="phno">Phone Number <span class="req" aria-hidden="true">*</span></label>
        <input type="tel" id="phno" name="phno" value="<?= e($form['phno']) ?>" required autocomplete="tel">
      </div>

      <div class="form-field span-full">
        <label for="emid">Email Address <span class="req" aria-hidden="true">*</span></label>
        <input type="email" id="emid" name="emid" value="<?= e($form['emid']) ?>" required autocomplete="email">
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Add Customer</button>
      <a href="pharm-customer-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
