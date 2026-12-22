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
    send_no_cache_headers();
}

function require_pharmacist(): void
{
    if (empty($_SESSION['user']) || ($_SESSION['role'] ?? '') !== 'pharmacist') {
        set_flash('warning', 'Please sign in as a Pharmacist to continue.');
        header('Location: mainpage1.php');
        exit();
    }
    send_no_cache_headers();
}

function require_authenticated(mysqli $conn): array
{
    $role = $_SESSION['role'] ?? '';
    if (!empty($_SESSION['user']) && $role === 'admin') {
        send_no_cache_headers();
        return ['role' => 'admin', 'label' => (string)$_SESSION['user'], 'is_admin' => true];
    }
    if (!empty($_SESSION['user']) && $role === 'pharmacist') {
        send_no_cache_headers();
        return ['role' => 'pharmacist', 'label' => get_pharmacist_name($conn), 'is_admin' => false];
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
