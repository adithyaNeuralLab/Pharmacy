<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/icons.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

ensure_pharmacy_upgrade_schema($conn);

$roleHint = ($_GET['role'] ?? $_POST['role'] ?? 'pharmacist') === 'admin' ? 'admin' : 'pharmacist';
$submitted = false;
$error = '';
$usernameVal = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_reset'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please refresh and try again.';
    } else {
        $usernameVal = trim((string)($_POST['username'] ?? ''));
        if ($usernameVal === '') {
            $error = 'Please enter your username.';
        } else {
            // Log request in audit trail without revealing whether account exists (prevents username enumeration)
            audit_log(
                'password_reset_request',
                'auth',
                substr($usernameVal, 0, 64),
                null,
                ['username' => $usernameVal, 'portal' => $roleHint],
                $conn,
                ['user_id' => null, 'role' => 'guest']
            );
            $submitted = true;
        }
    }
}
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light dark">
  <title>Password Reset Assistance | Pharmacia DBMS</title>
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
    <div class="auth-card" style="max-inline-size: 620px; grid-template-columns: 1fr;">
      <section class="auth-panel">
        <div class="role-switcher" role="navigation" aria-label="Return to portal">
          <a href="mainpage.php" class="role-tab<?= $roleHint === 'admin' ? ' is-active' : '' ?>">Admin Login</a>
          <a href="mainpage1.php" class="role-tab<?= $roleHint === 'pharmacist' ? ' is-active' : '' ?>">Pharmacist Login</a>
        </div>

        <h2>Forgot Password / Account Recovery</h2>
        <p class="auth-lead">
          Pharmacia runs locally without external email delivery. Submit your username to log an admin-assisted password reset request.
        </p>

        <?php if ($error !== ''): ?>
          <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <?php if ($submitted): ?>
          <div class="alert alert-success" role="status">
            <span>
              Your reset request has been logged in the Audit Trail. Contact your Pharmacy Administrator to generate a <strong>one-time temporary password</strong> from <em>Employees &rarr; Reset Password</em>. You will be prompted to set a new strong password on next login.
            </span>
          </div>
          <a href="<?= $roleHint === 'admin' ? 'mainpage.php' : 'mainpage1.php' ?>" class="btn btn-primary" style="inline-size: 100%;">Back to Sign In</a>
        <?php else: ?>
          <form method="post" action="forgot-password.php" data-validate>
            <?= csrf_field() ?>
            <input type="hidden" name="role" value="<?= e($roleHint) ?>">
            <div class="form-field" style="margin-block-end: 1rem;">
              <label for="reset-username">Portal Username <span class="req" aria-hidden="true">*</span></label>
              <input type="text" id="reset-username" name="username" value="<?= e($usernameVal) ?>" placeholder="Enter your username" autocomplete="username" required autofocus>
            </div>
            <button type="submit" name="request_reset" value="1" class="btn btn-primary" style="inline-size: 100%;">Log Password Reset Request</button>
          </form>
        <?php endif; ?>
      </section>
    </div>
  </main>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
