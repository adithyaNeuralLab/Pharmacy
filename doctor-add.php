<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$error = '';
$form = [
    'name' => '',
    'specialization' => '',
    'registration_no' => '',
    'phone' => '',
    'clinic' => '',
    'commission_percent' => '0.00',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        foreach ($form as $k => $_) {
            $form[$k] = trim((string)($_POST[$k] ?? ''));
        }
        $comm = $form['commission_percent'] !== '' ? round((float)$form['commission_percent'], 2) : 0.0;
        if ($form['name'] === '' || $form['registration_no'] === '') {
            $error = 'Doctor name and medical registration number are required.';
        } elseif ($comm < 0 || $comm > 100) {
            $error = 'Commission percentage must be between 0 and 100.';
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO doctors (name, specialization, registration_no, phone, clinic, commission_percent)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'sssssd',
                $form['name'],
                $form['specialization'],
                $form['registration_no'],
                $form['phone'],
                $form['clinic'],
                $comm
            );
            try {
                if ($stmt->execute()) {
                    $newId = (int)$conn->insert_id;
                    $stmt->close();
                    audit_log('doctor_create', 'doctor', (string)$newId, null, [
                        'name' => $form['name'],
                        'specialization' => $form['specialization'],
                        'registration_no' => $form['registration_no'],
                        'clinic' => $form['clinic'],
                        'commission_percent' => $comm,
                    ], $conn);
                    $conn->close();
                    redirect_with_flash('doctor-view.php', 'success', 'Doctor "' . $form['name'] . '" added to directory.');
                } else {
                    $error = 'Unable to add doctor. Registration number "' . $form['registration_no'] . '" may already exist.';
                    $stmt->close();
                }
            } catch (Throwable $e) {
                $stmt->close();
                $error = 'Unable to add doctor. Registration number "' . $form['registration_no'] . '" must be unique.';
            }
        }
    }
}

$headerBtn = '<a href="doctor-view.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Back to Doctors</span></a>';
render_page_start('Add Doctor', 'admin', (string)$_SESSION['user'], 'Register a prescribing physician for digital prescriptions and referral analytics', $headerBtn);
?>

<section class="card form-card">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <form method="post" action="doctor-add.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="doc-name">Doctor Full Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="doc-name" name="name" maxlength="120" value="<?= e($form['name']) ?>" placeholder="e.g., Dr. Vikram Bhat (MD)" required autofocus>
      </div>

      <div class="form-field">
        <label for="doc-reg">Registration No. <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="doc-reg" name="registration_no" maxlength="60" value="<?= e($form['registration_no']) ?>" placeholder="e.g., KMC-48210" required>
      </div>

      <div class="form-field">
        <label for="doc-spec">Specialization</label>
        <input type="text" id="doc-spec" name="specialization" maxlength="100" value="<?= e($form['specialization']) ?>" placeholder="e.g., Internal Medicine, ENT, Pediatrics">
      </div>

      <div class="form-field">
        <label for="doc-phone">Phone Number</label>
        <input type="tel" id="doc-phone" name="phone" maxlength="25" value="<?= e($form['phone']) ?>" placeholder="+91 98451 00101">
      </div>

      <div class="form-field">
        <label for="doc-clinic">Clinic / Hospital</label>
        <input type="text" id="doc-clinic" name="clinic" maxlength="160" value="<?= e($form['clinic']) ?>" placeholder="e.g., City Care Clinic, Puttur">
      </div>

      <div class="form-field">
        <label for="doc-comm">Commission % (Optional)</label>
        <input type="number" id="doc-comm" name="commission_percent" step="0.01" min="0" max="100" value="<?= e($form['commission_percent']) ?>">
        <span class="field-hint">Used for optional referral analytics on Doctor Sales Report.</span>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" name="add" value="1" class="btn btn-primary">Add Doctor</button>
      <a href="doctor-view.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
