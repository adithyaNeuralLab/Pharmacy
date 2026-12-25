<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$id = (int)($_GET['id'] ?? $_POST['doctor_id'] ?? 0);
if ($id <= 0) {
    redirect_with_flash('doctor-view.php', 'error', 'Invalid doctor ID.');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $name = trim((string)($_POST['name'] ?? ''));
        $spec = trim((string)($_POST['specialization'] ?? ''));
        $regNo = trim((string)($_POST['registration_no'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $clinic = trim((string)($_POST['clinic'] ?? ''));
        $comm = round((float)($_POST['commission_percent'] ?? 0), 2);

        if ($name === '' || $regNo === '') {
            $error = 'Doctor name and registration number are required.';
        } elseif ($comm < 0 || $comm > 100) {
            $error = 'Commission percentage must be between 0 and 100.';
        } else {
            $oldDoc = null;
            $stmtOld = $conn->prepare('SELECT name, specialization, registration_no, phone, clinic, commission_percent FROM doctors WHERE doctor_id = ? LIMIT 1');
            if ($stmtOld) {
                $stmtOld->bind_param('i', $id);
                $stmtOld->execute();
                $oldDoc = $stmtOld->get_result()->fetch_assoc();
                $stmtOld->close();
            }

            $stmt = $conn->prepare(
                'UPDATE doctors
                 SET name = ?, specialization = ?, registration_no = ?, phone = ?, clinic = ?, commission_percent = ?
                 WHERE doctor_id = ?'
            );
            $stmt->bind_param('sssssdi', $name, $spec, $regNo, $phone, $clinic, $comm, $id);
            try {
                if ($stmt->execute()) {
                    $stmt->close();
                    audit_log('doctor_update', 'doctor', (string)$id, $oldDoc, [
                        'name' => $name,
                        'specialization' => $spec,
                        'registration_no' => $regNo,
                        'phone' => $phone,
                        'clinic' => $clinic,
                        'commission_percent' => $comm,
                    ], $conn);
                    $conn->close();
                    redirect_with_flash('doctor-view.php', 'success', 'Doctor "' . $name . '" updated successfully.');
                } else {
                    $error = 'Unable to update doctor. Ensure registration number is unique.';
                    $stmt->close();
                }
            } catch (Throwable $e) {
                $stmt->close();
                $error = 'Unable to update doctor. Ensure registration number is unique.';
            }
        }
    }
}

$stmt = $conn->prepare('SELECT * FROM doctors WHERE doctor_id = ? LIMIT 1');
$stmt->bind_param('i', $id);
$stmt->execute();
$doc = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$doc) {
    $conn->close();
    redirect_with_flash('doctor-view.php', 'error', 'Doctor record not found.');
}

$headerBtn = '<a href="doctor-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Doctors</span></a>';
render_page_start('Update Doctor', 'admin', (string)$_SESSION['user'], 'Edit profile for ' . $doc['name'], $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="doctor-update.php?id=<?= (int)$doc['doctor_id'] ?>" data-validate>
    <?= csrf_field() ?>
    <input type="hidden" name="doctor_id" value="<?= (int)$doc['doctor_id'] ?>">
    <div class="form-grid">
      <div class="form-field">
        <label for="doc-name">Doctor Full Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="doc-name" name="name" maxlength="120" value="<?= e($_POST['name'] ?? $doc['name']) ?>" required>
      </div>

      <div class="form-field">
        <label for="doc-reg">Registration No. <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="doc-reg" name="registration_no" maxlength="60" value="<?= e($_POST['registration_no'] ?? $doc['registration_no']) ?>" required>
      </div>

      <div class="form-field">
        <label for="doc-spec">Specialization</label>
        <input type="text" id="doc-spec" name="specialization" maxlength="100" value="<?= e($_POST['specialization'] ?? $doc['specialization']) ?>">
      </div>

      <div class="form-field">
        <label for="doc-phone">Phone Number</label>
        <input type="tel" id="doc-phone" name="phone" maxlength="25" value="<?= e($_POST['phone'] ?? $doc['phone']) ?>">
      </div>

      <div class="form-field">
        <label for="doc-clinic">Clinic / Hospital</label>
        <input type="text" id="doc-clinic" name="clinic" maxlength="160" value="<?= e($_POST['clinic'] ?? $doc['clinic']) ?>">
      </div>

      <div class="form-field">
        <label for="doc-comm">Commission % (Optional)</label>
        <input type="number" id="doc-comm" name="commission_percent" step="0.01" min="0" max="100" value="<?= e($_POST['commission_percent'] ?? $doc['commission_percent']) ?>">
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="update" value="1" class="btn btn-primary">Save Changes</button>
      <a href="doctor-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
