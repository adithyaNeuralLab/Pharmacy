<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$settings = get_pharmacy_settings($conn, true);
$error = '';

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

      <div class="form-actions">
        <button type="submit" name="save_settings" value="1" class="btn btn-primary">
          <?= icon('check', 16) ?><span>Save Settings</span>
        </button>
        <a href="adminmainpage.php" class="btn btn-secondary">Back to Dashboard</a>
      </div>
    </form>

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
