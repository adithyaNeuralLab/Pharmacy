<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$error = '';
$form = [
    'sid' => (string)next_id($conn, 'suppliers', 'sup_id', 201),
    'sname' => '',
    'sadd' => '',
    'sphno' => '',
    'smail' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $form['sid'] = trim($_POST['sid'] ?? '');
        $form['sname'] = trim($_POST['sname'] ?? '');
        $form['sadd'] = trim($_POST['sadd'] ?? '');
        $form['sphno'] = trim($_POST['sphno'] ?? '');
        $form['smail'] = trim($_POST['smail'] ?? '');

        $id = (int)$form['sid'];
        if ($id <= 0 || $form['sname'] === '' || $form['sadd'] === '' || $form['sphno'] === '' || $form['smail'] === '') {
            $error = 'Please complete all supplier fields.';
        } else {
            $stmt = $conn->prepare('INSERT INTO suppliers (sup_id, sup_name, sup_add, sup_phno, sup_mail) VALUES (?, ?, ?, ?, ?)');
            $stmt->bind_param('issss', $id, $form['sname'], $form['sadd'], $form['sphno'], $form['smail']);
            if ($stmt->execute()) {
                $stmt->close();
                $conn->close();
                redirect_with_flash('supplier-view.php', 'success', 'Supplier "' . $form['sname'] . '" added successfully.');
            } else {
                $error = 'Unable to add supplier. Supplier ID #' . $id . ' may already exist.';
                $stmt->close();
            }
        }
    }
}

$headerBtn = '<a href="supplier-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Suppliers</span></a>';
render_page_start('Add New Supplier', 'admin', (string)$_SESSION['user'], 'Register a pharmaceutical vendor or distributor', $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="supplier-add.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="sid">Supplier ID <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="sid" name="sid" min="1" value="<?= e($form['sid']) ?>" required>
      </div>

      <div class="form-field">
        <label for="sname">Company Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="sname" name="sname" value="<?= e($form['sname']) ?>" placeholder="e.g., MedCore Distributors" required autofocus>
      </div>

      <div class="form-field">
        <label for="sphno">Phone Number <span class="req" aria-hidden="true">*</span></label>
        <input type="tel" id="sphno" name="sphno" value="<?= e($form['sphno']) ?>" placeholder="10-digit phone number" required autocomplete="tel">
      </div>

      <div class="form-field">
        <label for="smail">Email Address <span class="req" aria-hidden="true">*</span></label>
        <input type="email" id="smail" name="smail" value="<?= e($form['smail']) ?>" placeholder="orders@supplier.com" required autocomplete="email">
      </div>

      <div class="form-field span-full">
        <label for="sadd">Address <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="sadd" name="sadd" value="<?= e($form['sadd']) ?>" placeholder="Street, City, State" required autocomplete="street-address">
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Add Supplier</button>
      <a href="supplier-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
