<?php
/**
 * Shared authentication, security, flash messaging, and formatting helpers.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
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

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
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

function require_admin(): void
{
    if (empty($_SESSION['user']) || ($_SESSION['role'] ?? '') !== 'admin') {
        set_flash('warning', 'Please sign in as an Administrator to continue.');
        header('Location: mainpage.php');
        exit();
    }
}

function require_pharmacist(): void
{
    if (empty($_SESSION['user']) || ($_SESSION['role'] ?? '') !== 'pharmacist') {
        set_flash('warning', 'Please sign in as a Pharmacist to continue.');
        header('Location: mainpage1.php');
        exit();
    }
}

function require_authenticated(mysqli $conn): array
{
    $role = $_SESSION['role'] ?? '';
    if (!empty($_SESSION['user']) && $role === 'admin') {
        return ['role' => 'admin', 'label' => (string)$_SESSION['user'], 'is_admin' => true];
    }
    if (!empty($_SESSION['user']) && $role === 'pharmacist') {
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

function format_currency($amount): string
{
    return '₹' . number_format((float)$amount, 2);
}

function redirect_with_flash(string $location, string $type, string $message): void
{
    set_flash($type, $message);
    header('Location: ' . $location);
    exit();
}
