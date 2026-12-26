<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/mailer.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$settings = get_pharmacy_settings($conn, true);
$error = '';
$testMailNotice = '';

/**
 * Safely delete a previously uploaded logo inside uploads/logos/.
 */
function remove_stored_logo_file(string $relPath): void
{
    if ($relPath === '') {
        return;
    }
    $baseDir = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logos');
    $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relPath, '/\\'));
    $fullPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . $normalized);
    if ($baseDir !== false && $fullPath !== false && strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) === 0 && is_file($fullPath)) {
        @unlink($fullPath);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please refresh and try again.';
    } elseif (isset($_POST['remove_logo'])) {
        $oldLogo = (string)($settings['logo_path'] ?? '');
        try {
            save_pharmacy_settings($conn, ['logo_path' => '']);
            remove_stored_logo_file($oldLogo);
            audit_log('settings_update', 'settings', 'pharmacy', ['logo_path' => $oldLogo], ['logo_path' => ''], $conn);
            $conn->close();
            redirect_with_flash('settings.php', 'success', 'Pharmacy logo removed.');
        } catch (Throwable $e) {
            $error = 'Could not remove pharmacy logo.';
        }
    } elseif (isset($_POST['send_test_email'])) {
        $toEmail = trim((string)($_POST['test_email_to'] ?? $settings['admin_alert_email'] ?? ''));
        if (!mailer_is_valid_email($toEmail)) {
            $error = 'Please enter a valid recipient email address for the test email.';
        } else {
            $pharmacyName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');
            $subject = '[' . $pharmacyName . '] Test Email from Pharmacia DBMS';
            $textBody = "Hello,\n\nThis is a test email sent from {$pharmacyName} (Pharmacia DBMS) at " . date('Y-m-d H:i:s') . ".\n\nIf you received this message, your scheduled alerts and daily digest email configuration is working properly.\n";
            $htmlBody = '<p>Hello,</p><p>This is a test email sent from <strong>' . htmlspecialchars($pharmacyName, ENT_QUOTES, 'UTF-8') . '</strong> (Pharmacia DBMS) at ' . htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8') . '.</p><p>If you received this message, your scheduled alerts and daily digest email configuration is working properly.</p>';

            $resMail = send_pharmacy_email($conn, $toEmail, $subject, $textBody, $htmlBody, $settings);
            audit_log('test_email_sent', 'settings', 'mail', null, [
                'to' => $toEmail,
                'transport' => $resMail['transport'],
                'ok' => $resMail['ok'],
                'error' => $resMail['ok'] ? '' : $resMail['error'],
            ], $conn);

            if ($resMail['ok']) {
                $conn->close();
                redirect_with_flash('settings.php', 'success', 'Test email sent successfully to ' . $toEmail . ' via ' . strtoupper($resMail['transport']) . '.');
            } else {
                $error = 'Test email failed (' . strtoupper($resMail['transport']) . '): ' . $resMail['error'];
            }
        }
    } elseif (isset($_POST['save_settings'])) {
        $oldSettingsSnapshot = $settings;
        $pharmacyName = trim((string)($_POST['pharmacy_name'] ?? ''));
        $pharmacyAddress = trim((string)($_POST['pharmacy_address'] ?? ''));
        $pharmacyPhone = trim((string)($_POST['pharmacy_phone'] ?? ''));
        $gstin = strtoupper(trim((string)($_POST['gstin'] ?? '')));
        $dlNo20 = trim((string)($_POST['dl_no_20'] ?? ''));
        $dlNo21 = trim((string)($_POST['dl_no_21'] ?? ''));
        $invoiceFooter = trim((string)($_POST['invoice_footer'] ?? ''));
        $currencySymbol = trim((string)($_POST['currency_symbol'] ?? '₹'));
        $lowStockThreshold = (int)($_POST['low_stock_threshold'] ?? 50);
        $expiryAlertDays = (int)($_POST['expiry_alert_days'] ?? 180);
        $sessionTimeoutMinutes = (int)($_POST['session_timeout_minutes'] ?? ($settings['session_timeout_minutes'] ?? 20));
        $singleActiveSession = isset($_POST['single_active_session']) ? '1' : '0';

        // Email & scheduled alerts settings (backward-compatible if form subset submitted)
        $emailSectionPresent = isset($_POST['email_section_present']);
        $mailEnabled = $emailSectionPresent
            ? (isset($_POST['mail_enabled']) ? '1' : '0')
            : (string)($settings['mail_enabled'] ?? '0');
        $mailTransport = strtolower(trim((string)($_POST['mail_transport'] ?? ($settings['mail_transport'] ?? 'mail'))));
        if (!in_array($mailTransport, ['mail', 'smtp'], true)) {
            $mailTransport = 'mail';
        }
        $mailFromEmail = trim((string)($_POST['mail_from_email'] ?? ($settings['mail_from_email'] ?? 'noreply@pharmacia.local')));
        $mailFromName = trim((string)($_POST['mail_from_name'] ?? ($settings['mail_from_name'] ?? 'Pharmacia Alerts')));
        $adminAlertEmail = trim((string)($_POST['admin_alert_email'] ?? ($settings['admin_alert_email'] ?? 'admin@pharmacia.local')));
        $smtpHost = trim((string)($_POST['smtp_host'] ?? ($settings['smtp_host'] ?? '')));
        $smtpPort = (int)($_POST['smtp_port'] ?? ($settings['smtp_port'] ?? 587));
        $smtpEncryption = strtolower(trim((string)($_POST['smtp_encryption'] ?? ($settings['smtp_encryption'] ?? 'tls'))));
        if (!in_array($smtpEncryption, ['none', 'tls', 'ssl'], true)) {
            $smtpEncryption = 'tls';
        }
        $smtpUsername = trim((string)($_POST['smtp_username'] ?? ($settings['smtp_username'] ?? '')));
        $rawSmtpPass = (string)($_POST['smtp_password'] ?? '');
        $clearSmtpPass = isset($_POST['clear_smtp_password']);
        $smtpPassword = $clearSmtpPass
            ? ''
            : ($rawSmtpPass !== '' ? $rawSmtpPass : (string)($settings['smtp_password'] ?? ''));
        $refillDueDays = (int)($_POST['refill_due_days'] ?? ($settings['refill_due_days'] ?? 30));

        // Preserve user input in form on validation failure
        $settings['pharmacy_name'] = $pharmacyName;
        $settings['pharmacy_address'] = $pharmacyAddress;
        $settings['pharmacy_phone'] = $pharmacyPhone;
        $settings['gstin'] = $gstin;
        $settings['dl_no_20'] = $dlNo20;
        $settings['dl_no_21'] = $dlNo21;
        $settings['invoice_footer'] = $invoiceFooter;
        $settings['currency_symbol'] = $currencySymbol;
        $settings['low_stock_threshold'] = (string)$lowStockThreshold;
        $settings['expiry_alert_days'] = (string)$expiryAlertDays;
        $settings['session_timeout_minutes'] = (string)$sessionTimeoutMinutes;
        $settings['single_active_session'] = $singleActiveSession;
        $settings['mail_enabled'] = $mailEnabled;
        $settings['mail_transport'] = $mailTransport;
        $settings['mail_from_email'] = $mailFromEmail;
        $settings['mail_from_name'] = $mailFromName;
        $settings['admin_alert_email'] = $adminAlertEmail;
        $settings['smtp_host'] = $smtpHost;
        $settings['smtp_port'] = (string)$smtpPort;
        $settings['smtp_encryption'] = $smtpEncryption;
        $settings['smtp_username'] = $smtpUsername;
        $settings['refill_due_days'] = (string)$refillDueDays;

        if ($pharmacyName === '' || mb_strlen($pharmacyName) > 120) {
            $error = 'Pharmacy Name is required and must be 120 characters or fewer.';
        } elseif ($gstin !== '' && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin)) {
            $error = 'Invalid GSTIN format. Expected 15-character Indian GSTIN (e.g., 29AABCP1234F1Z5) or leave blank.';
        } elseif ($currencySymbol === '' || mb_strlen($currencySymbol) > 5) {
            $error = 'Currency symbol must be 1 to 5 characters.';
        } elseif ($lowStockThreshold < 1 || $lowStockThreshold > 10000) {
            $error = 'Low-stock default threshold must be between 1 and 10,000 units.';
        } elseif ($expiryAlertDays < 1 || $expiryAlertDays > 3650) {
            $error = 'Expiry-alert days must be between 1 and 3,650 days.';
        } elseif ($sessionTimeoutMinutes < 1 || $sessionTimeoutMinutes > 480) {
            $error = 'Session inactivity timeout must be between 1 and 480 minutes.';
        } elseif ($refillDueDays < 7 || $refillDueDays > 365) {
            $error = 'Customer refill-due reminder interval must be between 7 and 365 days.';
        } elseif ($mailFromEmail !== '' && !mailer_is_valid_email($mailFromEmail)) {
            $error = 'Invalid Sender (From) Email address.';
        } elseif ($adminAlertEmail !== '' && !mailer_is_valid_email($adminAlertEmail)) {
            $error = 'Invalid Admin Digest Email address.';
        } elseif ($smtpPort < 1 || $smtpPort > 65535) {
            $error = 'SMTP Port must be between 1 and 65535.';
        } else {
            $newLogoPath = null;
            $oldLogoPath = (string)($oldSettingsSnapshot['logo_path'] ?? '');
            try {
                if (isset($_FILES['pharmacy_logo']) && ($_FILES['pharmacy_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $newLogoPath = save_logo_upload($_FILES['pharmacy_logo']);
                }

                $toSave = [
                    'pharmacy_name' => $pharmacyName,
                    'pharmacy_address' => mb_substr($pharmacyAddress, 0, 500),
                    'pharmacy_phone' => mb_substr($pharmacyPhone, 0, 40),
                    'gstin' => $gstin,
                    'dl_no_20' => mb_substr($dlNo20, 0, 80),
                    'dl_no_21' => mb_substr($dlNo21, 0, 80),
                    'invoice_footer' => mb_substr($invoiceFooter, 0, 500),
                    'currency_symbol' => $currencySymbol,
                    'low_stock_threshold' => (string)$lowStockThreshold,
                    'expiry_alert_days' => (string)$expiryAlertDays,
                    'session_timeout_minutes' => (string)$sessionTimeoutMinutes,
                    'single_active_session' => $singleActiveSession,
                    'mail_enabled' => $mailEnabled,
                    'mail_transport' => $mailTransport,
                    'mail_from_email' => mb_substr($mailFromEmail, 0, 120),
                    'mail_from_name' => mb_substr($mailFromName, 0, 120),
                    'admin_alert_email' => mb_substr($adminAlertEmail, 0, 120),
                    'smtp_host' => mb_substr($smtpHost, 0, 160),
                    'smtp_port' => (string)$smtpPort,
                    'smtp_encryption' => $smtpEncryption,
                    'smtp_username' => mb_substr($smtpUsername, 0, 160),
                    'smtp_password' => $smtpPassword,
                    'refill_due_days' => (string)$refillDueDays,
                ];
                if ($newLogoPath !== null) {
                    $toSave['logo_path'] = $newLogoPath;
                }

                save_pharmacy_settings($conn, $toSave);
                $_SESSION['session_timeout_seconds'] = $sessionTimeoutMinutes * 60;

                $newSettingsSnapshot = array_merge($oldSettingsSnapshot, $toSave);
                audit_log('settings_update', 'settings', 'pharmacy', $oldSettingsSnapshot, $newSettingsSnapshot, $conn);

                if ($newLogoPath !== null && $oldLogoPath !== '' && $oldLogoPath !== $newLogoPath) {
                    remove_stored_logo_file($oldLogoPath);
                }

                $conn->close();
                redirect_with_flash('settings.php', 'success', 'Pharmacy settings saved successfully.');
            } catch (RuntimeException $e) {
                if ($newLogoPath !== null) {
                    remove_stored_logo_file($newLogoPath);
                }
                $error = $e->getMessage();
            } catch (Throwable $e) {
                if ($newLogoPath !== null) {
                    remove_stored_logo_file($newLogoPath);
                }
                $error = 'Unable to save pharmacy settings. Please try again.';
            }
        }
    }
}

$hasLogo = !empty($settings['logo_path']);
$headerBtn = '<a href="gstreport.php" class="btn btn-secondary btn-sm">' . icon('file-text', 16) . '<span>GST Summary Report</span></a>';
render_page_start('Pharmacy Settings', 'admin', (string)$_SESSION['user'], 'Configure store identity, GSTIN, drug licences, branding logo, invoice footer, and alert thresholds', $headerBtn);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <section class="card form-card" style="max-inline-size: 980px;">
    <div class="card-header">
      <h2 class="card-title">Store Profile, Compliance &amp; Billing Defaults</h2>
      <span class="badge badge-info">Admin Only</span>
    </div>

    <form method="post" action="settings.php" enctype="multipart/form-data" data-validate>
      <?= csrf_field() ?>
      <div class="form-grid">
        <div class="form-field">
          <label for="pharmacy_name">Pharmacy Name <span class="req" aria-hidden="true">*</span></label>
          <input type="text" id="pharmacy_name" name="pharmacy_name" maxlength="120" value="<?= e($settings['pharmacy_name']) ?>" required>
        </div>

        <div class="form-field">
          <label for="pharmacy_phone">Phone Number</label>
          <input type="text" id="pharmacy_phone" name="pharmacy_phone" maxlength="40" value="<?= e($settings['pharmacy_phone']) ?>" placeholder="+91 98765 00001">
        </div>

        <div class="form-field span-full">
          <label for="pharmacy_address">Registered Address</label>
          <textarea id="pharmacy_address" name="pharmacy_address" rows="2" maxlength="500" placeholder="Street, City, State - PIN"><?= e($settings['pharmacy_address']) ?></textarea>
        </div>

        <div class="form-field">
          <label for="gstin">GSTIN (15-character)</label>
          <input type="text" id="gstin" name="gstin" maxlength="15" value="<?= e($settings['gstin']) ?>" placeholder="29AABCP1234F1Z5" style="text-transform: uppercase;">
          <span class="field-hint">Printed on all customer tax invoices &amp; GST reports.</span>
        </div>

        <div class="form-field">
          <label for="dl_no_20">Drug Licence No. (Form 20)</label>
          <input type="text" id="dl_no_20" name="dl_no_20" maxlength="80" value="<?= e($settings['dl_no_20']) ?>" placeholder="e.g., KA-DK-20-104821">
        </div>

        <div class="form-field">
          <label for="dl_no_21">Drug Licence No. (Form 21)</label>
          <input type="text" id="dl_no_21" name="dl_no_21" maxlength="80" value="<?= e($settings['dl_no_21']) ?>" placeholder="e.g., KA-DK-21-104822">
        </div>

        <div class="form-field">
          <label for="currency_symbol">Currency Symbol <span class="req" aria-hidden="true">*</span></label>
          <input type="text" id="currency_symbol" name="currency_symbol" maxlength="5" value="<?= e($settings['currency_symbol']) ?>" required>
          <span class="field-hint">Used across POS, reports, and printable invoices (default: ₹).</span>
        </div>

        <div class="form-field">
          <label for="low_stock_threshold">Low-Stock Default Threshold <span class="req" aria-hidden="true">*</span></label>
          <input type="number" id="low_stock_threshold" name="low_stock_threshold" min="1" max="10000" value="<?= e($settings['low_stock_threshold']) ?>" required>
          <span class="field-hint">Default minimum stock level when adding new medicines.</span>
        </div>

        <div class="form-field">
          <label for="expiry_alert_days">Expiry-Alert Window (Days) <span class="req" aria-hidden="true">*</span></label>
          <input type="number" id="expiry_alert_days" name="expiry_alert_days" min="1" max="3650" value="<?= e($settings['expiry_alert_days']) ?>" required>
          <span class="field-hint">Number of days ahead to flag expiring stock batches (default: 180).</span>
        </div>

        <div class="form-field">
          <label for="session_timeout_minutes">Session Inactivity Timeout (Minutes) <span class="req" aria-hidden="true">*</span></label>
          <input type="number" id="session_timeout_minutes" name="session_timeout_minutes" min="1" max="480" value="<?= e($settings['session_timeout_minutes'] ?? '20') ?>" required>
          <span class="field-hint">Auto-logout after inactivity with a 1-minute warning dialog (default: 20 min).</span>
        </div>

        <div class="form-field">
          <label class="checkbox-inline" for="single_active_session" style="margin-block-start: 1.35rem;">
            <input type="checkbox" id="single_active_session" name="single_active_session" value="1"<?= ($settings['single_active_session'] ?? '0') === '1' ? ' checked' : '' ?>>
            <span>Enforce Single Active Session per User</span>
          </label>
          <span class="field-hint">Signing in from another browser automatically signs out previous sessions.</span>
        </div>

        <div class="form-field span-full">
          <label for="invoice_footer">Invoice Footer Text</label>
          <textarea id="invoice_footer" name="invoice_footer" rows="2" maxlength="500" placeholder="Terms, return policy, or thank-you message printed at the bottom of invoices..."><?= e($settings['invoice_footer']) ?></textarea>
        </div>

        <div class="form-field span-full">
          <label for="pharmacy_logo">Pharmacy Logo (PNG, JPG, WEBP &mdash; max 2 MB)</label>
          <input type="file" id="pharmacy_logo" name="pharmacy_logo" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp">
          <span class="field-hint">Validated via MIME type &amp; magic-byte inspection. Stored securely outside direct web access.</span>
        </div>
      </div>

      <hr style="border:0;border-block-start:1px solid var(--border-color);margin-block:1.5rem;">
      <input type="hidden" name="email_section_present" value="1">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem;flex-wrap:wrap;margin-block-end:1rem;">
        <div>
          <h3 style="margin:0;font-size:1rem;">Email Alerts &amp; Daily Digest Configuration</h3>
          <p class="field-hint" style="margin:0.2rem 0 0;">Used by <code>cron/daily_alerts.php</code> to send daily digest emails (pure PHP <code>mail()</code> or direct SMTP socket).</p>
        </div>
        <a href="notification-preferences.php" class="btn btn-ghost btn-sm"><?= icon('bell', 15) ?><span>Notification Preferences</span></a>
      </div>

      <div class="form-grid">
        <div class="form-field">
          <label class="checkbox-inline" for="mail_enabled" style="margin-block-start: 1.35rem;">
            <input type="checkbox" id="mail_enabled" name="mail_enabled" value="1"<?= ($settings['mail_enabled'] ?? '0') === '1' ? ' checked' : '' ?>>
            <span>Enable Daily Digest Emails</span>
          </label>
          <span class="field-hint">Master toggle for automated alert emails from scheduled cron runs.</span>
        </div>

        <div class="form-field">
          <label for="mail_transport">Email Transport</label>
          <select id="mail_transport" name="mail_transport">
            <option value="mail"<?= ($settings['mail_transport'] ?? 'mail') === 'mail' ? ' selected' : '' ?>>PHP Built-in mail()</option>
            <option value="smtp"<?= ($settings['mail_transport'] ?? 'mail') === 'smtp' ? ' selected' : '' ?>>Direct SMTP Socket (TLS / SSL / Auth)</option>
          </select>
        </div>

        <div class="form-field">
          <label for="admin_alert_email">Admin Digest Recipient Email</label>
          <input type="email" id="admin_alert_email" name="admin_alert_email" maxlength="120" value="<?= e($settings['admin_alert_email'] ?? '') ?>" placeholder="admin@pharmacy.com">
        </div>

        <div class="form-field">
          <label for="refill_due_days">Refill-Due Reminder Interval (Days)</label>
          <input type="number" id="refill_due_days" name="refill_due_days" min="7" max="365" value="<?= e($settings['refill_due_days'] ?? '30') ?>">
          <span class="field-hint">Flag repeat/chronic patients after this many days since last purchase.</span>
        </div>

        <div class="form-field">
          <label for="mail_from_email">Sender (From) Email</label>
          <input type="email" id="mail_from_email" name="mail_from_email" maxlength="120" value="<?= e($settings['mail_from_email'] ?? '') ?>" placeholder="noreply@pharmacy.com">
        </div>

        <div class="form-field">
          <label for="mail_from_name">Sender (From) Display Name</label>
          <input type="text" id="mail_from_name" name="mail_from_name" maxlength="120" value="<?= e($settings['mail_from_name'] ?? '') ?>" placeholder="Pharmacia Alerts">
        </div>

        <div class="form-field">
          <label for="smtp_host">SMTP Host</label>
          <input type="text" id="smtp_host" name="smtp_host" maxlength="160" value="<?= e($settings['smtp_host'] ?? '') ?>" placeholder="smtp.gmail.com">
        </div>

        <div class="form-field">
          <label for="smtp_port">SMTP Port</label>
          <input type="number" id="smtp_port" name="smtp_port" min="1" max="65535" value="<?= e($settings['smtp_port'] ?? '587') ?>">
          <span class="field-hint">Usually 587 (STARTTLS), 465 (SSL), or 25 (None).</span>
        </div>

        <div class="form-field">
          <label for="smtp_encryption">SMTP Encryption</label>
          <select id="smtp_encryption" name="smtp_encryption">
            <option value="tls"<?= ($settings['smtp_encryption'] ?? 'tls') === 'tls' ? ' selected' : '' ?>>STARTTLS (TLS)</option>
            <option value="ssl"<?= ($settings['smtp_encryption'] ?? 'tls') === 'ssl' ? ' selected' : '' ?>>Implicit SSL / SMTPS</option>
            <option value="none"<?= ($settings['smtp_encryption'] ?? 'tls') === 'none' ? ' selected' : '' ?>>None (Plain / Local Relay)</option>
          </select>
        </div>

        <div class="form-field">
          <label for="smtp_username">SMTP Username</label>
          <input type="text" id="smtp_username" name="smtp_username" maxlength="160" autocomplete="off" value="<?= e($settings['smtp_username'] ?? '') ?>" placeholder="Optional for authenticated SMTP">
        </div>

        <div class="form-field">
          <label for="smtp_password">SMTP Password / App Password</label>
          <input type="password" id="smtp_password" name="smtp_password" maxlength="160" autocomplete="new-password" placeholder="<?= !empty($settings['smtp_password']) ? 'Saved (leave blank to keep)' : 'Enter SMTP password' ?>">
          <?php if (!empty($settings['smtp_password'])): ?>
            <label class="checkbox-inline" style="min-block-size:28px;font-size:0.8rem;">
              <input type="checkbox" name="clear_smtp_password" value="1">
              <span>Clear saved SMTP password</span>
            </label>
          <?php endif; ?>
        </div>
      </div>

      <div class="form-actions">
        <button type="submit" name="save_settings" value="1" class="btn btn-primary">
          <?= icon('check', 16) ?><span>Save Settings</span>
        </button>
        <a href="adminmainpage.php" class="btn btn-secondary">Back to Dashboard</a>
      </div>
    </form>

    <!-- Send Test Email Bar -->
    <div style="margin-block-start:1.25rem;padding-block-start:1.15rem;border-block-start:1px solid var(--border-color);">
      <form method="post" action="settings.php" class="form-grid" style="align-items:end;">
        <?= csrf_field() ?>
        <div class="form-field">
          <label for="test_email_to">Send Test Email To</label>
          <input type="email" id="test_email_to" name="test_email_to" value="<?= e($settings['admin_alert_email'] ?? '') ?>" placeholder="admin@pharmacy.com" required>
          <span class="field-hint">Save settings above first, then send a test email using the saved transport.</span>
        </div>
        <div class="form-field">
          <button type="submit" name="send_test_email" value="1" class="btn btn-secondary">
            <?= icon('mail', 16) ?><span>Send Test Email</span>
          </button>
        </div>
      </form>
    </div>

    <?php if ($hasLogo): ?>
      <div class="settings-logo-bar">
        <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;">
          <img src="logo-file.php?v=<?= (int)time() ?>" alt="Current pharmacy logo" class="settings-logo-preview">
          <div>
            <strong>Current Logo Uploaded</strong>
            <div class="field-hint">Displayed on printable GST tax invoices.</div>
          </div>
        </div>
        <form method="post" action="settings.php">
          <?= csrf_field() ?>
          <button type="submit" name="remove_logo" value="1" class="btn btn-sm btn-danger-soft">
            <?= icon('trash', 14) ?><span>Remove Logo</span>
          </button>
        </form>
      </div>
    <?php endif; ?>
  </section>

  <!-- Live Tax Invoice Header Preview -->
  <section class="card" style="max-inline-size: 980px;">
    <div class="card-header">
      <h2 class="card-title">Tax Invoice Header Preview</h2>
      <span class="badge badge-neutral">Live Preview</span>
    </div>
    <div class="invoice-brand-header">
      <?php if ($hasLogo): ?>
        <img src="logo-file.php?v=<?= (int)time() ?>" alt="<?= e($settings['pharmacy_name']) ?> logo" class="invoice-brand-logo">
      <?php endif; ?>
      <div>
        <strong class="invoice-brand-name"><?= e($settings['pharmacy_name']) ?></strong>
        <?php if ($settings['pharmacy_address'] !== ''): ?>
          <div class="field-hint"><?= e($settings['pharmacy_address']) ?></div>
        <?php endif; ?>
        <div class="invoice-brand-meta">
          <?php if ($settings['pharmacy_phone'] !== ''): ?>
            <span>Phone: <strong><?= e($settings['pharmacy_phone']) ?></strong></span>
          <?php endif; ?>
          <?php if ($settings['gstin'] !== ''): ?>
            <span>GSTIN: <strong><?= e($settings['gstin']) ?></strong></span>
          <?php endif; ?>
          <?php if ($settings['dl_no_20'] !== ''): ?>
            <span>DL No. 20: <strong><?= e($settings['dl_no_20']) ?></strong></span>
          <?php endif; ?>
          <?php if ($settings['dl_no_21'] !== ''): ?>
            <span>DL No. 21: <strong><?= e($settings['dl_no_21']) ?></strong></span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php if ($settings['invoice_footer'] !== ''): ?>
      <p class="field-hint" style="margin-block-start: 0.9rem; padding-block-start: 0.75rem; border-block-start: 1px dashed var(--border-color);">
        Footer: <?= e($settings['invoice_footer']) ?>
      </p>
    <?php endif; ?>
  </section>
</div>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
