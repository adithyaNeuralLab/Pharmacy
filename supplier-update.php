<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$error = '';
$id = (int)($_GET['id'] ?? $_POST['sid'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('supplier-view.php', 'error', 'Invalid supplier ID.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $name = trim($_POST['sname'] ?? '');
        $add = trim($_POST['sadd'] ?? '');
        $phno = trim($_POST['sphno'] ?? '');
        $mail = trim($_POST['smail'] ?? '');

        if ($name === '' || $add === '' || $phno === '' || $mail === '') {
            $error = 'All supplier fields are required.';
        } else {
            $stmt = $conn->prepare('UPDATE suppliers SET sup_name = ?, sup_add = ?, sup_phno = ?, sup_mail = ? WHERE sup_id = ?');
            $stmt->bind_param('ssssi', $name, $add, $phno, $mail, $id);
            if ($stmt->execute()) {
                $stmt->close();
                $conn->close();
                redirect_with_flash('supplier-view.php', 'success', 'Supplier "' . $name . '" updated successfully.');
            } else {
                $error = 'Unable to update supplier details.';
                $stmt->close();
            }
        }
    }
}

$stmt = $conn->prepare('SELECT sup_id, sup_name, sup_add, sup_phno, sup_mail FROM suppliers WHERE sup_id = ? LIMIT 1');
$stmt->bind_param('i', $id);
$stmt->execute();
$sup = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$sup) {
    $conn->close();
    redirect_with_flash('supplier-view.php', 'error', 'Supplier record not found.');
}

$headerBtn = '<a href="supplier-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Suppliers</span></a>';
render_page_start('Update Supplier', 'admin', (string)$_SESSION['user'], 'Edit supplier #' . (int)$sup['sup_id'], $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="supplier-update.php?id=<?= (int)$sup['sup_id'] ?>" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="sid">Supplier ID</label>
        <input type="number" id="sid" name="sid" value="<?= (int)$sup['sup_id'] ?>" readonly>
      </div>

      <div class="form-field">
        <label for="sname">Company Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="sname" name="sname" value="<?= e($_POST['sname'] ?? $sup['sup_name']) ?>" required>
      </div>

      <div class="form-field">
        <label for="sphno">Phone Number <span class="req" aria-hidden="true">*</span></label>
        <input type="tel" id="sphno" name="sphno" value="<?= e($_POST['sphno'] ?? $sup['sup_phno']) ?>" required autocomplete="tel">
      </div>

      <div class="form-field">
        <label for="smail">Email Address <span class="req" aria-hidden="true">*</span></label>
        <input type="email" id="smail" name="smail" value="<?= e($_POST['smail'] ?? $sup['sup_mail']) ?>" required autocomplete="email">
      </div>

      <div class="form-field span-full">
        <label for="sadd">Address <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="sadd" name="sadd" value="<?= e($_POST['sadd'] ?? $sup['sup_add']) ?>" required autocomplete="street-address">
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
      <a href="supplier-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
