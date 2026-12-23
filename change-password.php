<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
ensure_pharmacy_upgrade_schema($conn);

$isAdmin = $auth['is_admin'];
$actorId = (int)$auth['user_id'];
$mustChange = !empty($_SESSION['must_change_password']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please refresh and try again.';
    } else {
        $currentPwd = (string)($_POST['current_password'] ?? '');
        $newPwd = (string)($_POST['new_password'] ?? '');
        $confirmPwd = (string)($_POST['confirm_password'] ?? '');

        if ($currentPwd === '' || $newPwd === '' || $confirmPwd === '') {
            $error = 'Please fill in your current password, new password, and confirmation.';
        } elseif ($newPwd !== $confirmPwd) {
            $error = 'New password and confirmation do not match.';
        } elseif ($newPwd === $currentPwd) {
            $error = 'New password must be different from your current password.';
        } elseif (($policyErr = validate_password_policy($newPwd)) !== null) {
            $error = $policyErr;
        } else {
            if ($isAdmin) {
                $stmt = $conn->prepare('SELECT a_password FROM admin WHERE id = ? LIMIT 1');
                $stmt->bind_param('i', $actorId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $storedHash = $row ? (string)$row['a_password'] : '';
            } else {
                $stmt = $conn->prepare('SELECT e_pass FROM emplogin WHERE e_id = ? LIMIT 1');
                $stmt->bind_param('i', $actorId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $storedHash = $row ? (string)$row['e_pass'] : '';
            }

            $check = verify_user_password($currentPwd, $storedHash);
            if (!$check['valid']) {
                $error = 'Current password is incorrect.';
                audit_log('password_change_failed', 'account', (string)$actorId, null, ['reason' => 'wrong_current_password'], $conn);
            } else {
                $newHash = password_hash($newPwd, PASSWORD_DEFAULT);
                $newToken = bin2hex(random_bytes(32));
                if ($isAdmin) {
                    $upd = $conn->prepare('UPDATE admin SET a_password = ?, must_change_password = 0, session_token = ? WHERE id = ?');
                    $upd->bind_param('ssi', $newHash, $newToken, $actorId);
                } else {
                    $upd = $conn->prepare('UPDATE emplogin SET e_pass = ?, must_change_password = 0, session_token = ? WHERE e_id = ?');
                    $upd->bind_param('ssi', $newHash, $newToken, $actorId);
                }
                if ($upd && $upd->execute()) {
                    $upd->close();
                    $_SESSION['must_change_password'] = false;
                    $_SESSION['session_token'] = $newToken;
                    rotate_csrf_token();
                    audit_log('password_change', 'account', (string)$actorId, ['forced' => $mustChange], ['forced' => false, 'status' => 'updated'], $conn);
                    $conn->close();
                    $dest = $isAdmin ? 'adminmainpage.php' : 'pharmmainpage.php';
                    redirect_with_flash($dest, 'success', 'Your password has been updated successfully.');
                } else {
                    if ($upd) {
                        $upd->close();
                    }
                    $error = 'Could not update your password. Please try again.';
                }
            }
        }
    }
}

$totpEnabled = false;
if ($isAdmin) {
    $stmt2 = $conn->prepare('SELECT totp_enabled FROM admin WHERE id = ? LIMIT 1');
    if ($stmt2) {
        $stmt2->bind_param('i', $actorId);
        $stmt2->execute();
        $r2 = $stmt2->get_result()->fetch_assoc();
        $totpEnabled = !empty($r2['totp_enabled']);
        $stmt2->close();
    }
}

$headerBtn = $isAdmin
    ? '<a href="security-2fa.php" class="btn btn-secondary btn-sm">' . icon('shield-alert', 16) . '<span>Two-Factor Auth (2FA)</span></a>'
    : '';
render_page_start(
    'Change Password',
    $auth['role'],
    $auth['label'],
    'Update your account password and review security requirements',
    $headerBtn
);
?>

<div class="stack-lg">
  <?php if ($mustChange): ?>
    <div class="alert alert-warning" role="alert">
      <span><strong>Temporary Password Active:</strong> You must change your password now before accessing other pages.</span>
    </div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <section class="card form-card" style="max-inline-size: 680px;">
    <div class="card-header">
      <h2 class="card-title">Update Account Password</h2>
      <span class="badge badge-info"><?= $isAdmin ? 'Administrator' : 'Pharmacist' ?></span>
    </div>

    <form method="post" action="change-password.php" data-validate>
      <?= csrf_field() ?>
      <div class="form-grid">
        <div class="form-field span-full">
          <label for="current_password">Current Password <span class="req" aria-hidden="true">*</span></label>
          <div class="password-wrap">
            <input type="password" id="current_password" name="current_password" autocomplete="current-password" required autofocus>
            <button type="button" class="password-toggle" data-toggle-password="current_password" aria-pressed="false" aria-label="Show current password">
              <?= icon('eye', 18) ?>
            </button>
          </div>
        </div>

        <div class="form-field span-full">
          <label for="new_password">New Password <span class="req" aria-hidden="true">*</span></label>
          <div class="password-wrap">
            <input type="password" id="new_password" name="new_password" minlength="8" autocomplete="new-password" required>
            <button type="button" class="password-toggle" data-toggle-password="new_password" aria-pressed="false" aria-label="Show new password">
              <?= icon('eye', 18) ?>
            </button>
          </div>
          <span class="field-hint">Policy: minimum 8 characters, with at least 1 uppercase letter, 1 lowercase letter, and 1 digit.</span>
        </div>

        <div class="form-field span-full">
          <label for="confirm_password">Confirm New Password <span class="req" aria-hidden="true">*</span></label>
          <div class="password-wrap">
            <input type="password" id="confirm_password" name="confirm_password" minlength="8" autocomplete="new-password" required>
            <button type="button" class="password-toggle" data-toggle-password="confirm_password" aria-pressed="false" aria-label="Show confirm password">
              <?= icon('eye', 18) ?>
            </button>
          </div>
        </div>
      </div>

      <div class="form-actions">
        <button type="submit" name="change_password" value="1" class="btn btn-primary">
          <?= icon('check', 16) ?><span>Update Password</span>
        </button>
        <?php if (!$mustChange): ?>
          <a href="<?= $isAdmin ? 'adminmainpage.php' : 'pharmmainpage.php' ?>" class="btn btn-secondary">Cancel</a>
        <?php endif; ?>
      </div>
    </form>
  </section>

  <?php if ($isAdmin): ?>
    <section class="card" style="max-inline-size: 680px;">
      <div class="card-header">
        <div>
          <h2 class="card-title">Two-Factor Authentication (TOTP 2FA)</h2>
          <p class="page-subtitle">Protect the Administrator account with RFC 6238 authenticator codes and 8 single-use backup codes.</p>
        </div>
        <span class="badge <?= $totpEnabled ? 'badge-success' : 'badge-neutral' ?>">
          <?= $totpEnabled ? 'Enabled' : 'Disabled' ?>
        </span>
      </div>
      <div class="form-actions" style="margin-block-start: 0;">
        <a href="security-2fa.php" class="btn btn-secondary">
          <?= icon('lock', 16) ?><span><?= $totpEnabled ? 'Manage 2FA & Backup Codes' : 'Set Up TOTP 2FA' ?></span>
        </a>
      </div>
    </section>
  <?php endif; ?>
</div>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
