<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/icons.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/totp.php';

ensure_pharmacy_upgrade_schema($conn);

if (!empty($_SESSION['user']) && ($_SESSION['role'] ?? '') === 'admin') {
    header('Location: adminmainpage.php');
    exit();
}

$error = '';
$usernameValue = '';

// Expire stale pending 2FA challenge after 5 minutes
if (!empty($_SESSION['pending_2fa_admin']) && (time() - (int)($_SESSION['pending_2fa_admin']['created_at'] ?? 0)) > 300) {
    unset($_SESSION['pending_2fa_admin']);
}

function finalize_admin_login(mysqli $conn, int $adminId, string $username, bool $mustChange, string $method): void
{
    clear_login_failures('admin');
    unset($_SESSION['pending_2fa_admin']);
    session_regenerate_id(true);
    rotate_csrf_token();

    $sessionToken = bin2hex(random_bytes(32));
    $updTok = $conn->prepare('UPDATE admin SET session_token = ? WHERE id = ?');
    if ($updTok) {
        $updTok->bind_param('si', $sessionToken, $adminId);
        $updTok->execute();
        $updTok->close();
    }

    $_SESSION['user'] = $username;
    $_SESSION['admin_id'] = $adminId;
    $_SESSION['role'] = 'admin';
    $_SESSION['session_token'] = $sessionToken;
    $_SESSION['last_activity'] = time();
    $_SESSION['must_change_password'] = $mustChange;
    get_session_timeout_seconds($conn);

    audit_log(
        'login_success',
        'auth',
        (string)$adminId,
        null,
        ['username' => $username, 'method' => $method],
        $conn,
        ['user_id' => $adminId, 'role' => 'admin']
    );

    if ($mustChange) {
        set_flash('warning', 'You signed in with a temporary password. Please set a new password now.');
        header('Location: change-password.php');
        exit();
    }

    set_flash('success', 'Welcome back, ' . $username . '!');
    header('Location: adminmainpage.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['psubmit'])) {
        unset($_SESSION['pending_2fa_admin']);
        header('Location: mainpage1.php');
        exit();
    }

    if (isset($_POST['cancel_2fa'])) {
        unset($_SESSION['pending_2fa_admin']);
        header('Location: mainpage.php');
        exit();
    }

    if (isset($_POST['verify_2fa'])) {
        $pending = $_SESSION['pending_2fa_admin'] ?? null;
        $codeInput = trim((string)($_POST['totp_code'] ?? ''));

        if (!verify_csrf()) {
            $error = 'Security check failed. Please refresh the page and try again.';
        } elseif (($rateMsg = check_login_rate_limit('admin')) !== null) {
            $error = $rateMsg;
        } elseif (!$pending || empty($pending['id'])) {
            $error = 'Two-factor session expired. Please sign in again.';
            unset($_SESSION['pending_2fa_admin']);
        } elseif ($codeInput === '') {
            $error = 'Please enter your 6-digit authenticator code or backup code.';
        } else {
            $aid = (int)$pending['id'];
            $stmt = $conn->prepare('SELECT id, a_username, must_change_password, totp_secret, totp_enabled, totp_backup_codes FROM admin WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $aid);
            $stmt->execute();
            $aRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$aRow || empty($aRow['totp_enabled']) || empty($aRow['totp_secret'])) {
                unset($_SESSION['pending_2fa_admin']);
                $error = 'Two-factor configuration changed. Please sign in again.';
            } else {
                $method = '';
                if (totp_verify((string)$aRow['totp_secret'], $codeInput, 1)) {
                    $method = 'password+totp';
                } else {
                    $storedHashes = [];
                    if (!empty($aRow['totp_backup_codes'])) {
                        $dec = json_decode((string)$aRow['totp_backup_codes'], true);
                        if (is_array($dec)) {
                            $storedHashes = $dec;
                        }
                    }
                    $bk = totp_consume_backup_code($codeInput, $storedHashes);
                    if ($bk['valid']) {
                        $method = 'password+backup_code';
                        $remJson = json_encode($bk['remaining_hashes'], JSON_UNESCAPED_SLASHES);
                        $updBk = $conn->prepare('UPDATE admin SET totp_backup_codes = ? WHERE id = ?');
                        if ($updBk) {
                            $updBk->bind_param('si', $remJson, $aid);
                            $updBk->execute();
                            $updBk->close();
                        }
                    }
                }

                if ($method === '') {
                    record_login_failure('admin');
                    audit_log(
                        'login_failed',
                        'auth',
                        (string)$aRow['a_username'],
                        null,
                        ['username' => $aRow['a_username'], 'reason' => 'invalid_2fa'],
                        $conn,
                        ['user_id' => $aid, 'role' => 'admin']
                    );
                    $error = 'Invalid verification code. Please check your authenticator app or use an unused backup code.';
                } else {
                    finalize_admin_login($conn, $aid, (string)$aRow['a_username'], !empty($aRow['must_change_password']), $method);
                }
            }
        }
    } elseif (isset($_POST['submit'])) {
        $usernameValue = trim($_POST['uname'] ?? '');
        $password = $_POST['pwd'] ?? '';

        if (!verify_csrf()) {
            $error = 'Security check failed. Please refresh the page and try again.';
        } elseif (($rateMsg = check_login_rate_limit('admin')) !== null) {
            $error = $rateMsg;
        } elseif ($usernameValue === '' || $password === '') {
            $error = 'Please enter both username and password.';
        } else {
            $stmt = $conn->prepare('SELECT id, a_username, a_password, must_change_password, totp_secret, totp_enabled FROM admin WHERE a_username = ? LIMIT 1');
            $stmt->bind_param('s', $usernameValue);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res->fetch_assoc();
            $stmt->close();

            $check = $row ? verify_user_password($password, (string)$row['a_password']) : ['valid' => false, 'needs_rehash' => false];
            if (!$row || !$check['valid']) {
                record_login_failure('admin');
                audit_log(
                    'login_failed',
                    'auth',
                    $usernameValue,
                    null,
                    ['username' => $usernameValue, 'portal' => 'admin', 'reason' => 'invalid_credentials'],
                    $conn,
                    ['user_id' => null, 'role' => 'guest']
                );
                $error = 'Invalid administrator username or password.';
            } else {
                $aid = (int)$row['id'];
                if ($check['needs_rehash']) {
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $updHash = $conn->prepare('UPDATE admin SET a_password = ? WHERE id = ?');
                    if ($updHash) {
                        $updHash->bind_param('si', $newHash, $aid);
                        $updHash->execute();
                        $updHash->close();
                    }
                }

                if (!empty($row['totp_enabled']) && !empty($row['totp_secret'])) {
                    rotate_csrf_token();
                    $_SESSION['pending_2fa_admin'] = [
                        'id' => $aid,
                        'username' => (string)$row['a_username'],
                        'must_change_password' => !empty($row['must_change_password']),
                        'created_at' => time(),
                    ];
                } else {
                    finalize_admin_login($conn, $aid, (string)$row['a_username'], !empty($row['must_change_password']), 'password');
                }
            }
        }
    }
}

$awaiting2fa = !empty($_SESSION['pending_2fa_admin']);
$flash = get_flash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light dark">
  <title>Admin Login | Pharmacia DBMS</title>
  <script>
    (function () {
      try {
        var saved = localStorage.getItem('pharmacia-theme');
        if (saved === 'dark' || saved === 'light') {
          document.documentElement.setAttribute('data-theme', saved);
        } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
          document.documentElement.setAttribute('data-theme', 'dark');
        }
      } catch (e) {}
    })();
  </script>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-page">
  <button type="button" class="icon-btn auth-theme-toggle" id="theme-toggle" aria-label="Toggle color theme" title="Toggle light/dark theme">
    <span class="theme-icon-sun"><?= icon('sun', 18) ?></span>
    <span class="theme-icon-moon"><?= icon('moon', 18) ?></span>
  </button>
  <main class="auth-container">
    <div class="auth-card">
      <section class="auth-hero" aria-label="System overview">
        <div>
          <span class="auth-hero-badge"><?= icon('cross', 16) ?> Pharmacia DBMS</span>
          <h1>Drug Database &amp; Pharmacy Management</h1>
          <p>Streamlined inventory control, GST billing, split payments, supplier procurement, and full security audit logging.</p>
        </div>

        <ul class="auth-feature-list" role="list">
          <li><?= icon('check', 16) ?> Real-time FEFO inventory &amp; expiry alerts</li>
          <li><?= icon('check', 16) ?> GST tax-inclusive POS &amp; GSTR-1 reporting</li>
          <li><?= icon('check', 16) ?> Complete audit trail with JSON diff viewer</li>
          <li><?= icon('check', 16) ?> Optional TOTP 2FA &amp; session security</li>
        </ul>
      </section>

      <section class="auth-panel" aria-labelledby="login-heading">
        <div class="role-switcher" role="navigation" aria-label="Login portal switch">
          <a href="mainpage.php" class="role-tab is-active" aria-current="page">Admin Portal</a>
          <a href="mainpage1.php" class="role-tab">Pharmacist Portal</a>
        </div>

        <?php if ($awaiting2fa): ?>
          <h2 id="login-heading">Two-Factor Verification</h2>
          <p class="auth-lead">Enter the 6-digit code from your authenticator app or an unused 8-character backup code for <strong><?= e($_SESSION['pending_2fa_admin']['username']) ?></strong>.</p>
        <?php else: ?>
          <h2 id="login-heading">Administrator Sign In</h2>
          <p class="auth-lead">Sign in to manage medicines, staff, suppliers, GST reports, and audit logs.</p>
        <?php endif; ?>

        <?php if ($flash): ?>
          <div class="alert alert-<?= e($flash['type']) ?>" role="status">
            <span><?= e($flash['message']) ?></span>
          </div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
          <div class="alert alert-error" role="alert">
            <span><?= e($error) ?></span>
          </div>
        <?php endif; ?>

        <?php if ($awaiting2fa): ?>
          <form method="post" action="mainpage.php" data-validate>
            <?= csrf_field() ?>
            <div class="form-field" style="margin-block-end: 1.15rem;">
              <label for="totp_code">Authenticator or Backup Code <span class="req" aria-hidden="true">*</span></label>
              <input type="text" id="totp_code" name="totp_code" maxlength="16" placeholder="123456 or XXXX-XXXX" autocomplete="one-time-code" required autofocus>
            </div>
            <div style="display:flex;flex-direction:column;gap:0.6rem;">
              <button type="submit" name="verify_2fa" value="1" class="btn btn-primary" style="inline-size: 100%;">Verify &amp; Sign In</button>
              <button type="submit" name="cancel_2fa" value="1" class="btn btn-ghost btn-sm" formnovalidate>Cancel &amp; Back to Login</button>
            </div>
          </form>
        <?php else: ?>
          <form method="post" action="mainpage.php" data-validate>
            <?= csrf_field() ?>
            <div class="form-field" style="margin-block-end: 1rem;">
              <label for="uname">Username <span class="req" aria-hidden="true">*</span></label>
              <input type="text" id="uname" name="uname" value="<?= e($usernameValue) ?>" autocomplete="username" autocorrect="off" autocapitalize="none" spellcheck="false" required autofocus>
            </div>

            <div class="form-field" style="margin-block-end: 1rem;">
              <label for="pwd">Password <span class="req" aria-hidden="true">*</span></label>
              <div class="password-wrap">
                <input type="password" id="pwd" name="pwd" autocomplete="current-password" required>
                <button type="button" class="password-toggle" data-toggle-password="pwd" aria-pressed="false" aria-label="Show password">
                  <?= icon('eye', 18) ?>
                </button>
              </div>
            </div>

            <div style="margin-block-end: 1rem; text-align: end;">
              <a href="forgot-password.php?role=admin" class="field-hint">Forgot password?</a>
            </div>

            <button type="submit" name="submit" value="1" class="btn btn-primary" style="inline-size: 100%;">Sign In as Admin</button>
          </form>

          <div class="demo-hint">
            <span><strong>Demo Admin:</strong> <code>admin</code> / <code>admin123</code></span>
            <button type="button" class="btn btn-secondary btn-sm" data-fill-demo data-demo-user="admin" data-demo-pass="admin123">Fill Demo</button>
          </div>
        <?php endif; ?>
      </section>
    </div>
  </main>

  <footer class="app-footer">
    <p>Developed by Adarsha A P &amp; Adithya M &bull; VCET CSE &bull; Pharmacia DBMS</p>
  </footer>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
