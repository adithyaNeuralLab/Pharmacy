<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/icons.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

ensure_pharmacy_upgrade_schema($conn);

if (!empty($_SESSION['user']) && ($_SESSION['role'] ?? '') === 'pharmacist') {
    header('Location: pharmmainpage.php');
    exit();
}

$error = '';
$usernameValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['psubmit'])) {
        header('Location: mainpage.php');
        exit();
    }

    if (isset($_POST['submit'])) {
        $usernameValue = trim($_POST['uname'] ?? '');
        $password = $_POST['pwd'] ?? '';

        if (!verify_csrf()) {
            $error = 'Security check failed. Please refresh the page and try again.';
        } elseif (($rateMsg = check_login_rate_limit('pharmacist')) !== null) {
            $error = $rateMsg;
        } elseif ($usernameValue === '' || $password === '') {
            $error = 'Please enter both username and password.';
        } else {
            $stmt = $conn->prepare('SELECT e_id, e_pass, must_change_password FROM emplogin WHERE e_username = ? LIMIT 1');
            $stmt->bind_param('s', $usernameValue);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res->fetch_assoc();
            $stmt->close();

            $check = $row ? verify_user_password($password, (string)$row['e_pass']) : ['valid' => false, 'needs_rehash' => false];
            if (!$row || !$check['valid']) {
                record_login_failure('pharmacist');
                audit_log(
                    'login_failed',
                    'auth',
                    $usernameValue,
                    null,
                    ['username' => $usernameValue, 'portal' => 'pharmacist', 'reason' => 'invalid_credentials'],
                    $conn,
                    ['user_id' => null, 'role' => 'guest']
                );
                $error = 'Invalid pharmacist username or password.';
            } else {
                $eid = (int)$row['e_id'];
                if ($check['needs_rehash']) {
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $updHash = $conn->prepare('UPDATE emplogin SET e_pass = ? WHERE e_id = ?');
                    if ($updHash) {
                        $updHash->bind_param('si', $newHash, $eid);
                        $updHash->execute();
                        $updHash->close();
                    }
                }
                clear_login_failures('pharmacist');
                session_regenerate_id(true);
                rotate_csrf_token();

                $sessionToken = bin2hex(random_bytes(32));
                $updTok = $conn->prepare('UPDATE emplogin SET session_token = ? WHERE e_id = ?');
                if ($updTok) {
                    $updTok->bind_param('si', $sessionToken, $eid);
                    $updTok->execute();
                    $updTok->close();
                }

                $mustChange = !empty($row['must_change_password']);
                $_SESSION['user'] = $eid;
                $_SESSION['role'] = 'pharmacist';
                $_SESSION['session_token'] = $sessionToken;
                $_SESSION['last_activity'] = time();
                $_SESSION['must_change_password'] = $mustChange;
                get_session_timeout_seconds($conn);

                audit_log(
                    'login_success',
                    'auth',
                    (string)$eid,
                    null,
                    ['username' => $usernameValue, 'must_change_password' => $mustChange],
                    $conn,
                    ['user_id' => $eid, 'role' => 'pharmacist']
                );

                if ($mustChange) {
                    set_flash('warning', 'You signed in with a temporary password. Please set a new strong password to continue.');
                    header('Location: change-password.php');
                    exit();
                }

                $name = get_pharmacist_name($conn);
                set_flash('success', 'Welcome back, ' . $name . '!');
                header('Location: pharmmainpage.php');
                exit();
            }
        }
    }
}

$flash = get_flash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light dark">
  <title>Pharmacist Login | Pharmacia DBMS</title>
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
          <h1>Pharmacist Point of Sale &amp; Dispensing</h1>
          <p>Fast medicine lookup by rack location, FEFO batch dispensing, GST billing, and split-mode receipts.</p>
        </div>

        <ul class="auth-feature-list" role="list">
          <li><?= icon('check', 16) ?> Instant medicine &amp; rack location search</li>
          <li><?= icon('check', 16) ?> Stock-validated GST point-of-sale billing</li>
          <li><?= icon('check', 16) ?> Digital prescription &amp; interaction alerts</li>
          <li><?= icon('check', 16) ?> Print-ready GST tax invoices</li>
        </ul>
      </section>

      <section class="auth-panel" aria-labelledby="login-heading">
        <div class="role-switcher" role="navigation" aria-label="Login portal switch">
          <a href="mainpage.php" class="role-tab">Admin Portal</a>
          <a href="mainpage1.php" class="role-tab is-active" aria-current="page">Pharmacist Portal</a>
        </div>

        <h2 id="login-heading">Pharmacist Sign In</h2>
        <p class="auth-lead">Sign in with your employee credentials to access the counter workspace.</p>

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

        <form method="post" action="mainpage1.php" data-validate>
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
            <a href="forgot-password.php?role=pharmacist" class="field-hint">Forgot password?</a>
          </div>

          <button type="submit" name="submit" value="1" class="btn btn-primary" style="inline-size: 100%;">Sign In as Pharmacist</button>
        </form>

        <div class="demo-hint">
          <span><strong>Demo Pharmacist:</strong> <code>pharmacist</code> / <code>pharma123</code></span>
          <button type="button" class="btn btn-secondary btn-sm" data-fill-demo data-demo-user="pharmacist" data-demo-pass="pharma123">Fill Demo</button>
        </div>
      </section>
    </div>
  </main>

  <footer class="app-footer">
    <p>Developed by Adarsha A P &amp; Adithya M &bull; VCET CSE &bull; Pharmacia DBMS</p>
  </footer>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
