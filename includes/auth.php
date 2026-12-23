<?php
/**
 * Shared authentication, security, flash messaging, and formatting helpers.
 */

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(self)');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; object-src 'none'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
}

if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 80) === 443;
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
} elseif (session_status() === PHP_SESSION_NONE) {
    if (!isset($_SESSION)) {
        $_SESSION = [];
    }
}

function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function rotate_csrf_token(): void
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function verify_user_password(string $inputPassword, string $storedPassword): array
{
    $info = password_get_info($storedPassword);
    if (!empty($info['algo'])) {
        $valid = password_verify($inputPassword, $storedPassword);
        $needsRehash = $valid && password_needs_rehash($storedPassword, PASSWORD_DEFAULT);
        return ['valid' => $valid, 'needs_rehash' => $needsRehash];
    }

    // Legacy plaintext fallback: authenticate once and flag for transparent bcrypt upgrade
    $valid = $storedPassword !== '' && hash_equals($storedPassword, $inputPassword);
    return ['valid' => $valid, 'needs_rehash' => $valid];
}

/**
 * Enforce strong password policy: minimum 8 characters, at least 1 uppercase, 1 lowercase, and 1 digit.
 * Returns null if valid, or a human-readable validation error string.
 */
function validate_password_policy(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'Password must contain at least one uppercase letter (A-Z).';
    }
    if (!preg_match('/[a-z]/', $password)) {
        return 'Password must contain at least one lowercase letter (a-z).';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'Password must contain at least one digit (0-9).';
    }
    return null;
}

/**
 * Generate a cryptographically random temporary password that satisfies the password policy.
 */
function generate_temp_password(int $length = 12): string
{
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghjkmnpqrstuvwxyz';
    $digits = '23456789';
    $all = $upper . $lower . $digits;

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
    ];
    for ($i = count($chars); $i < max(8, $length); $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    // Fisher-Yates shuffle with CSPRNG
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

function get_client_ip(): string
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return substr($ip, 0, 45);
}

function destroy_current_session(): void
{
    $_SESSION = [];
    if (PHP_SAPI !== 'cli' && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Resolve configured inactivity timeout in seconds (default 20 minutes = 1200 seconds).
 */
function get_session_timeout_seconds(?mysqli $conn = null): int
{
    $minutes = 20;
    $db = $conn ?? ($GLOBALS['conn'] ?? null);
    if ($db instanceof mysqli && function_exists('get_pharmacy_settings')) {
        $s = get_pharmacy_settings($db);
        $cfg = (int)($s['session_timeout_minutes'] ?? 20);
        if ($cfg >= 1 && $cfg <= 480) {
            $minutes = $cfg;
        }
    } elseif (!empty($_SESSION['session_timeout_seconds'])) {
        return max(60, (int)$_SESSION['session_timeout_seconds']);
    }
    $seconds = $minutes * 60;
    $_SESSION['session_timeout_seconds'] = $seconds;
    return $seconds;
}

/**
 * Enforce session inactivity timeout, optional single-active-session token check,
 * and forced temporary-password change redirect.
 * When $returnStatusOnly is true, returns ['ok' => bool, 'reason' => string, 'timeout_seconds' => int]
 * instead of redirecting/exiting (useful for keepalive endpoint & unit tests).
 */
function enforce_session_security(?mysqli $conn = null, bool $returnStatusOnly = false): array
{
    $db = $conn ?? ($GLOBALS['conn'] ?? null);
    $role = (string)($_SESSION['role'] ?? '');
    $loginUrl = $role === 'pharmacist' ? 'mainpage1.php' : 'mainpage.php';
    $timeoutSec = get_session_timeout_seconds($db);
    $now = time();

    // 1. Inactivity timeout check
    if (!empty($_SESSION['last_activity']) && ($now - (int)$_SESSION['last_activity']) >= $timeoutSec) {
        if ($db instanceof mysqli && function_exists('audit_log')) {
            audit_log('session_timeout', 'auth', $role === 'admin' ? (string)($_SESSION['admin_id'] ?? 1) : (string)($_SESSION['user'] ?? ''), null, ['timeout_seconds' => $timeoutSec], $db);
        }
        destroy_current_session();
        if ($returnStatusOnly) {
            return ['ok' => false, 'reason' => 'timeout', 'timeout_seconds' => $timeoutSec];
        }
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        set_flash('warning', 'Your session expired due to inactivity. Please sign in again.');
        header('Location: ' . $loginUrl);
        exit();
    }

    // 2. Optional single-active-session enforcement
    if ($db instanceof mysqli && function_exists('get_pharmacy_settings')) {
        $settings = get_pharmacy_settings($db);
        if (($settings['single_active_session'] ?? '0') === '1' && !empty($_SESSION['session_token'])) {
            $sessionToken = (string)$_SESSION['session_token'];
            $dbToken = null;
            try {
                if ($role === 'admin') {
                    $aid = (int)($_SESSION['admin_id'] ?? 1);
                    $stmt = $db->prepare('SELECT session_token FROM admin WHERE id = ? LIMIT 1');
                    if ($stmt) {
                        $stmt->bind_param('i', $aid);
                        $stmt->execute();
                        $row = $stmt->get_result()->fetch_assoc();
                        $dbToken = $row ? ($row['session_token'] ?? null) : null;
                        $stmt->close();
                    }
                } elseif ($role === 'pharmacist') {
                    $eid = (int)($_SESSION['user'] ?? 0);
                    $stmt = $db->prepare('SELECT session_token FROM emplogin WHERE e_id = ? LIMIT 1');
                    if ($stmt) {
                        $stmt->bind_param('i', $eid);
                        $stmt->execute();
                        $row = $stmt->get_result()->fetch_assoc();
                        $dbToken = $row ? ($row['session_token'] ?? null) : null;
                        $stmt->close();
                    }
                }
            } catch (Throwable $e) {
                $dbToken = $sessionToken; // Fail open only if schema column not yet upgraded
            }

            if ($dbToken !== null && $dbToken !== '' && !hash_equals((string)$dbToken, $sessionToken)) {
                if (function_exists('audit_log')) {
                    audit_log('session_revoked', 'auth', $role === 'admin' ? (string)($_SESSION['admin_id'] ?? 1) : (string)($_SESSION['user'] ?? ''), null, ['reason' => 'single_active_session'], $db);
                }
                destroy_current_session();
                if ($returnStatusOnly) {
                    return ['ok' => false, 'reason' => 'revoked', 'timeout_seconds' => $timeoutSec];
                }
                if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
                    session_start();
                }
                set_flash('warning', 'You were signed out because your account was logged in from another session.');
                header('Location: ' . $loginUrl);
                exit();
            }
        }
    }

    // Refresh activity timestamp
    $_SESSION['last_activity'] = $now;

    // 3. Forced password change check (after admin temporary password reset)
    if (!$returnStatusOnly && !empty($_SESSION['must_change_password'])) {
        $currentScript = basename((string)($_SERVER['PHP_SELF'] ?? ''));
        $allowedPages = ['change-password.php', 'logout.php', 'logout1.php', 'session-keepalive.php'];
        if (!in_array($currentScript, $allowedPages, true)) {
            set_flash('warning', 'You signed in with a temporary password. Please set a new strong password to continue.');
            header('Location: change-password.php');
            exit();
        }
    }

    return ['ok' => true, 'reason' => 'active', 'timeout_seconds' => $timeoutSec];
}

function check_login_rate_limit(string $portalKey): ?string
{
    $now = time();
    $bucket = $_SESSION['login_attempts'][$portalKey] ?? ['fails' => 0, 'first_at' => $now, 'locked_until' => 0];
    if (($bucket['locked_until'] ?? 0) > $now) {
        $wait = (int)$bucket['locked_until'] - $now;
        return 'Too many failed sign-in attempts. Please wait ' . $wait . ' seconds and try again.';
    }
    if ($now - (int)($bucket['first_at'] ?? $now) > 300) {
        $_SESSION['login_attempts'][$portalKey] = ['fails' => 0, 'first_at' => $now, 'locked_until' => 0];
    }
    return null;
}

function record_login_failure(string $portalKey): void
{
    $now = time();
    $bucket = $_SESSION['login_attempts'][$portalKey] ?? ['fails' => 0, 'first_at' => $now, 'locked_until' => 0];
    if ($now - (int)($bucket['first_at'] ?? $now) > 300) {
        $bucket = ['fails' => 0, 'first_at' => $now, 'locked_until' => 0];
    }
    $bucket['fails'] = (int)$bucket['fails'] + 1;
    if ($bucket['fails'] >= 5) {
        $bucket['locked_until'] = $now + 60;
        $bucket['fails'] = 0;
    }
    $_SESSION['login_attempts'][$portalKey] = $bucket;
}

function clear_login_failures(string $portalKey): void
{
    unset($_SESSION['login_attempts'][$portalKey]);
}

function valid_iso_date(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    return $dt !== false && $dt->format('Y-m-d') === $date;
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function get_flash(): ?array
{
    if (empty($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function send_no_cache_headers(): void
{
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
}

function require_admin(): void
{
    if (empty($_SESSION['user']) || ($_SESSION['role'] ?? '') !== 'admin') {
        set_flash('warning', 'Please sign in as an Administrator to continue.');
        header('Location: mainpage.php');
        exit();
    }
    enforce_session_security($GLOBALS['conn'] ?? null);
    send_no_cache_headers();
}

function require_pharmacist(): void
{
    if (empty($_SESSION['user']) || ($_SESSION['role'] ?? '') !== 'pharmacist') {
        set_flash('warning', 'Please sign in as a Pharmacist to continue.');
        header('Location: mainpage1.php');
        exit();
    }
    enforce_session_security($GLOBALS['conn'] ?? null);
    send_no_cache_headers();
}

function require_authenticated(mysqli $conn): array
{
    $role = $_SESSION['role'] ?? '';
    if (!empty($_SESSION['user']) && $role === 'admin') {
        enforce_session_security($conn);
        send_no_cache_headers();
        return ['role' => 'admin', 'label' => (string)$_SESSION['user'], 'is_admin' => true, 'user_id' => (int)($_SESSION['admin_id'] ?? 1)];
    }
    if (!empty($_SESSION['user']) && $role === 'pharmacist') {
        enforce_session_security($conn);
        send_no_cache_headers();
        return ['role' => 'pharmacist', 'label' => get_pharmacist_name($conn), 'is_admin' => false, 'user_id' => (int)$_SESSION['user']];
    }
    set_flash('warning', 'Please sign in to continue.');
    header('Location: mainpage.php');
    exit();
}

function get_pharmacist_name(mysqli $conn): string
{
    $eid = (int)($_SESSION['user'] ?? 0);
    $stmt = $conn->prepare('SELECT e_fname, e_lname FROM employee WHERE e_id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $eid);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $stmt->close();
            return trim($row['e_fname'] . ' ' . $row['e_lname']);
        }
        $stmt->close();
    }
    return 'Pharmacist';
}

function next_id(mysqli $conn, string $table, string $column, int $defaultStart = 1): int
{
    $allowed = [
        'meds' => 'med_id',
        'suppliers' => 'sup_id',
        'purchase' => 'p_id',
        'employee' => 'e_id',
        'customer' => 'c_id',
    ];
    if (!isset($allowed[$table]) || $allowed[$table] !== $column) {
        return $defaultStart;
    }
    $res = $conn->query("SELECT COALESCE(MAX(`$column`), 0) + 1 AS next_val FROM `$table`");
    if ($res && $row = $res->fetch_assoc()) {
        $val = (int)$row['next_val'];
        return max($val, $defaultStart);
    }
    return $defaultStart;
}

function set_currency_symbol(string $symbol): void
{
    $clean = trim($symbol);
    $GLOBALS['PHARMACIA_CURRENCY_SYMBOL'] = $clean !== '' ? $clean : '₹';
}

function get_currency_symbol(): string
{
    $sym = $GLOBALS['PHARMACIA_CURRENCY_SYMBOL'] ?? '₹';
    return is_string($sym) && $sym !== '' ? $sym : '₹';
}

function format_currency($amount, ?string $symbol = null): string
{
    $val = (float)$amount;
    $sym = ($symbol !== null && $symbol !== '') ? $symbol : get_currency_symbol();
    if ($val < 0) {
        return '-' . $sym . number_format(abs($val), 2);
    }
    return $sym . number_format($val, 2);
}

/**
 * Sanitize a single CSV cell against spreadsheet formula injection (=, +, -, @, TAB, CR).
 */
function csv_safe_cell($value): string
{
    $s = (string)($value ?? '');
    if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s) && !preg_match('/^-\d+(\.\d+)?$/', $s)) {
        $s = "'" . $s;
    }
    return $s;
}

function redirect_with_flash(string $location, string $type, string $message): void
{
    set_flash($type, $message);
    header('Location: ' . $location);
    exit();
}
