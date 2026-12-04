<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$error = '';
$id = (int)($_GET['id'] ?? $_POST['medid'] ?? 0);

if ($id <= 0) {
    redirect_with_flash('inventory-view.php', 'error', 'Invalid medicine ID specified.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $name = trim($_POST['medname'] ?? '');
        $qty = (int)($_POST['qty'] ?? 0);
        $cat = trim($_POST['cat'] ?? '');
        $price = (float)($_POST['sp'] ?? 0);
        $loc = trim($_POST['loc'] ?? '');

        if ($name === '' || $qty < 0 || $cat === '' || $price < 0 || $loc === '') {
            $error = 'All fields are required and numeric values cannot be negative.';
        } else {
            $stmt = $conn->prepare('UPDATE meds SET med_name = ?, med_qty = ?, category = ?, med_price = ?, location_rack = ? WHERE med_id = ?');
            $stmt->bind_param('sisdsi', $name, $qty, $cat, $price, $loc, $id);
            if ($stmt->execute()) {
                $stmt->close();
                $conn->close();
                redirect_with_flash('inventory-view.php', 'success', 'Medicine "' . $name . '" updated successfully.');
            } else {
                $error = 'Unable to update medicine details.';
                $stmt->close();
            }
        }
    }
}

$stmt = $conn->prepare('SELECT med_id, med_name, med_qty, category, med_price, location_rack FROM meds WHERE med_id = ? LIMIT 1');
$stmt->bind_param('i', $id);
$stmt->execute();
$med = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$med) {
    $conn->close();
    redirect_with_flash('inventory-view.php', 'error', 'Medicine record not found.');
}

$headerBtn = '<a href="inventory-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Inventory</span></a>';
render_page_start('Update Medicine', 'admin', (string)$_SESSION['user'], 'Edit medicine details for #' . (int)$med['med_id'], $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="inventory-update.php?id=<?= (int)$med['med_id'] ?>" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="medid">Medicine ID</label>
        <input type="number" id="medid" name="medid" value="<?= (int)$med['med_id'] ?>" readonly>
      </div>

      <div class="form-field">
        <label for="medname">Medicine Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="medname" name="medname" value="<?= e($_POST['medname'] ?? $med['med_name']) ?>" required>
      </div>

      <div class="form-field">
        <label for="qty">Quantity <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="qty" name="qty" min="0" value="<?= e($_POST['qty'] ?? $med['med_qty']) ?>" required>
      </div>

      <div class="form-field">
        <label for="cat">Category <span class="req" aria-hidden="true">*</span></label>
        <?php $currentCat = $_POST['cat'] ?? $med['category']; ?>
        <select id="cat" name="cat" required>
          <?php
          $categories = ['Tablet', 'Capsule', 'Syrup', 'Injection', 'Ointment', 'Drops', 'Other'];
          if (!in_array($currentCat, $categories, true) && $currentCat !== '') {
              $categories[] = $currentCat;
          }
          foreach ($categories as $catOption):
          ?>
            <option value="<?= e($catOption) ?>"<?= $currentCat === $catOption ? ' selected' : '' ?>><?= e($catOption) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="sp">Unit Price (₹) <span class="req" aria-hidden="true">*</span></label>
        <input type="number" id="sp" name="sp" step="0.01" min="0" value="<?= e($_POST['sp'] ?? $med['med_price']) ?>" required>
      </div>

      <div class="form-field">
        <label for="loc">Rack Location <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="loc" name="loc" value="<?= e($_POST['loc'] ?? $med['location_rack']) ?>" required>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
      <a href="inventory-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
