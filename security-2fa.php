<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/totp.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);

$adminId = (int)($_SESSION['admin_id'] ?? 1);
$error = '';
$freshBackupCodes = [];

$stmt = $conn->prepare('SELECT id, a_username, a_password, totp_secret, totp_enabled, totp_backup_codes FROM admin WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $adminId);
$stmt->execute();
$adminRow = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$adminRow) {
    $conn->close();
    redirect_with_flash('adminmainpage.php', 'error', 'Administrator account not found.');
}

$totpEnabled = !empty($adminRow['totp_enabled']) && !empty($adminRow['totp_secret']);
$backupHashes = [];
if (!empty($adminRow['totp_backup_codes'])) {
    $decoded = json_decode((string)$adminRow['totp_backup_codes'], true);
    if (is_array($decoded)) {
        $backupHashes = $decoded;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please refresh and try again.';
    } elseif (isset($_POST['regen_secret']) && !$totpEnabled) {
        $_SESSION['pending_totp_secret'] = totp_generate_secret(32);
        redirect_with_flash('security-2fa.php', 'info', 'Generated a fresh TOTP secret key.');
    } elseif (isset($_POST['enable_2fa']) && !$totpEnabled) {
        $pwd = (string)($_POST['current_password'] ?? '');
        $code = trim((string)($_POST['totp_code'] ?? ''));
        $pendingSecret = (string)($_SESSION['pending_totp_secret'] ?? '');

        $pwdCheck = verify_user_password($pwd, (string)$adminRow['a_password']);
        if (!$pwdCheck['valid']) {
            $error = 'Current administrator password is incorrect.';
        } elseif ($pendingSecret === '') {
            $error = 'Setup session expired. Please try again with the displayed secret.';
        } elseif (!totp_verify($pendingSecret, $code, 1)) {
            $error = 'Invalid 6-digit verification code. Ensure your device clock is synchronized and try again.';
        } else {
            $backups = totp_generate_backup_codes(8);
            $hashesJson = json_encode($backups['hashes'], JSON_UNESCAPED_SLASHES);
            $upd = $conn->prepare('UPDATE admin SET totp_secret = ?, totp_enabled = 1, totp_backup_codes = ? WHERE id = ?');
            $upd->bind_param('ssi', $pendingSecret, $hashesJson, $adminId);
            if ($upd->execute()) {
                $upd->close();
                unset($_SESSION['pending_totp_secret']);
                $totpEnabled = true;
                $backupHashes = $backups['hashes'];
                $freshBackupCodes = $backups['plain'];
                audit_log('totp_enabled', 'account', (string)$adminId, ['totp_enabled' => 0], ['totp_enabled' => 1, 'backup_codes_issued' => 8], $conn);
            } else {
                $upd->close();
                $error = 'Could not enable Two-Factor Authentication.';
            }
        }
    } elseif (isset($_POST['regen_backups']) && $totpEnabled) {
        $pwd = (string)($_POST['current_password'] ?? '');
        $pwdCheck = verify_user_password($pwd, (string)$adminRow['a_password']);
        if (!$pwdCheck['valid']) {
            $error = 'Current administrator password is incorrect.';
        } else {
            $backups = totp_generate_backup_codes(8);
            $hashesJson = json_encode($backups['hashes'], JSON_UNESCAPED_SLASHES);
            $upd = $conn->prepare('UPDATE admin SET totp_backup_codes = ? WHERE id = ?');
            $upd->bind_param('si', $hashesJson, $adminId);
            if ($upd->execute()) {
                $upd->close();
                $backupHashes = $backups['hashes'];
                $freshBackupCodes = $backups['plain'];
                audit_log('totp_backup_regenerated', 'account', (string)$adminId, null, ['backup_codes_issued' => 8], $conn);
            } else {
                $upd->close();
                $error = 'Could not regenerate backup codes.';
            }
        }
    } elseif (isset($_POST['disable_2fa']) && $totpEnabled) {
        $pwd = (string)($_POST['current_password'] ?? '');
        $code = trim((string)($_POST['totp_code'] ?? ''));
        $pwdCheck = verify_user_password($pwd, (string)$adminRow['a_password']);
        $codeValid = totp_verify((string)$adminRow['totp_secret'], $code, 1);
        if (!$codeValid) {
            $bk = totp_consume_backup_code($code, $backupHashes);
            $codeValid = $bk['valid'];
        }
        if (!$pwdCheck['valid']) {
            $error = 'Current administrator password is incorrect.';
        } elseif (!$codeValid) {
            $error = 'Enter a valid 6-digit TOTP code or unused backup code to disable 2FA.';
        } else {
            $upd = $conn->prepare('UPDATE admin SET totp_secret = NULL, totp_enabled = 0, totp_backup_codes = NULL WHERE id = ?');
            $upd->bind_param('i', $adminId);
            if ($upd->execute()) {
                $upd->close();
                audit_log('totp_disabled', 'account', (string)$adminId, ['totp_enabled' => 1], ['totp_enabled' => 0], $conn);
                $conn->close();
                redirect_with_flash('security-2fa.php', 'success', 'Two-Factor Authentication has been disabled for your account.');
            } else {
                $upd->close();
                $error = 'Could not disable Two-Factor Authentication.';
            }
        }
    }
}

$pendingSecret = '';
$otpauthUri = '';
if (!$totpEnabled) {
    if (empty($_SESSION['pending_totp_secret'])) {
        $_SESSION['pending_totp_secret'] = totp_generate_secret(32);
    }
    $pendingSecret = (string)$_SESSION['pending_totp_secret'];
    $issuer = (string)($settings['pharmacy_name'] ?: 'Pharmacia');
    $otpauthUri = totp_provisioning_uri($issuer, (string)$adminRow['a_username'], $pendingSecret);
}

$headerBtn = '<a href="change-password.php" class="btn btn-secondary btn-sm">' . icon('arrow-left', 16) . '<span>Change Password</span></a>';
render_page_start('Admin Two-Factor Auth (2FA)', 'admin', (string)$_SESSION['user'], 'QR-less RFC 6238 TOTP authenticator setup and single-use backup codes', $headerBtn);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <?php if (!empty($freshBackupCodes)): ?>
    <section class="card" style="max-inline-size: 760px; border-color: var(--success);">
      <div class="card-header">
        <div>
          <h2 class="card-title">Save Your 8 Single-Use Backup Codes</h2>
          <p class="page-subtitle">These codes are shown only once. Store them securely offline in case you lose your authenticator device.</p>
        </div>
        <button type="button" class="btn btn-secondary btn-sm no-print" data-print-page><?= icon('printer', 15) ?><span>Print Codes</span></button>
      </div>
      <div class="backup-codes-grid">
        <?php foreach ($freshBackupCodes as $bc): ?>
          <code class="backup-code-chip"><?= e($bc) ?></code>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <?php if (!$totpEnabled): ?>
    <section class="card form-card" style="max-inline-size: 760px;">
      <div class="card-header">
        <h2 class="card-title">Enable TOTP Two-Factor Authentication (QR-less Setup)</h2>
        <span class="badge badge-neutral">Disabled</span>
      </div>

      <p class="page-subtitle" style="margin-block-end: 1rem;">
        Add a new TOTP account in Google Authenticator, Authy, 1Password, or Bitwarden using the manual secret key or <code>otpauth://</code> URI below (SHA-1, 6 digits, 30s period).
      </p>

      <div class="totp-setup-box">
        <div class="form-field" style="margin-block-end: 0.75rem;">
          <label for="totp-secret-display">Base32 Secret Key</label>
          <input type="text" id="totp-secret-display" value="<?= e($pendingSecret) ?>" readonly data-totp-secret="<?= e($pendingSecret) ?>">
          <span class="field-hint">Formatted: <code><?= e(trim(chunk_split($pendingSecret, 4, ' '))) ?></code></span>
        </div>

        <div class="form-field">
          <label for="totp-uri-display">Provisioning URI (<code>otpauth://</code>)</label>
          <input type="text" id="totp-uri-display" value="<?= e($otpauthUri) ?>" readonly>
        </div>
      </div>

      <form method="post" action="security-2fa.php" style="margin-block-end: 1.15rem;">
        <?= csrf_field() ?>
        <button type="submit" name="regen_secret" value="1" class="btn btn-ghost btn-sm">Generate Different Secret</button>
      </form>

      <form method="post" action="security-2fa.php" data-validate>
        <?= csrf_field() ?>
        <div class="form-grid">
          <div class="form-field">
            <label for="totp_code">6-Digit Code from Authenticator App <span class="req" aria-hidden="true">*</span></label>
            <input type="text" id="totp_code" name="totp_code" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="123456" autocomplete="one-time-code" required>
          </div>
          <div class="form-field">
            <label for="current_password">Confirm Admin Password <span class="req" aria-hidden="true">*</span></label>
            <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
          </div>
        </div>
        <div class="form-actions">
          <button type="submit" name="enable_2fa" value="1" class="btn btn-primary"><?= icon('check', 16) ?><span>Verify &amp; Enable 2FA</span></button>
        </div>
      </form>
    </section>
  <?php else: ?>
    <section class="card form-card" style="max-inline-size: 760px;">
      <div class="card-header">
        <div>
          <h2 class="card-title">Two-Factor Authentication Active</h2>
          <p class="page-subtitle">Your Administrator sign-in requires a 6-digit TOTP code or backup code.</p>
        </div>
        <span class="badge badge-success">Enabled &bull; <?= count($backupHashes) ?> / 8 backup codes left</span>
      </div>

      <form method="post" action="security-2fa.php" style="margin-block-end: 1.5rem; padding-block-end: 1.25rem; border-block-end: 1px solid var(--border-color);" data-validate>
        <?= csrf_field() ?>
        <h3 class="invoice-sub-heading">Regenerate 8 Backup Codes</h3>
        <p class="field-hint" style="margin-block-end: 0.75rem;">Invalidates all previous unused backup codes and generates 8 fresh single-use codes.</p>
        <div class="form-grid" style="align-items: end;">
          <div class="form-field">
            <label for="regen_pwd">Confirm Admin Password <span class="req" aria-hidden="true">*</span></label>
            <input type="password" id="regen_pwd" name="current_password" autocomplete="current-password" required>
          </div>
          <div class="form-field">
            <button type="submit" name="regen_backups" value="1" class="btn btn-secondary">Regenerate Backup Codes</button>
          </div>
        </div>
      </form>

      <form method="post" action="security-2fa.php" data-validate>
        <?= csrf_field() ?>
        <h3 class="invoice-sub-heading" style="color: var(--danger);">Disable Two-Factor Authentication</h3>
        <div class="form-grid">
          <div class="form-field">
            <label for="disable_code">Current 6-Digit Code or Backup Code <span class="req" aria-hidden="true">*</span></label>
            <input type="text" id="disable_code" name="totp_code" maxlength="16" placeholder="123456 or XXXX-XXXX" autocomplete="one-time-code" required>
          </div>
          <div class="form-field">
            <label for="disable_pwd">Confirm Admin Password <span class="req" aria-hidden="true">*</span></label>
            <input type="password" id="disable_pwd" name="current_password" autocomplete="current-password" required>
          </div>
        </div>
        <div class="form-actions">
          <button type="submit" name="disable_2fa" value="1" class="btn btn-danger">Disable 2FA</button>
        </div>
      </form>
    </section>
  <?php endif; ?>
</div>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
