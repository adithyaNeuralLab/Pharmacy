<?php
/**
 * Database connection configuration.
 * Supports environment variables or a local .env file (DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT)
 * with default XAMPP/WAMP/Laragon local settings.
 */

if (getenv('APP_DEBUG') !== '1') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

$envFile = __DIR__ . '/.env';
if (is_file($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($lines)) {
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '#' || strpos($trimmed, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k !== '' && getenv($k) === false) {
                putenv($k . '=' . $v);
                $_ENV[$k] = $v;
            }
        }
    }
}

$db_host = getenv('DB_HOST') ?: '127.0.0.1';
$db_user = getenv('DB_USER') ?: 'root';
$db_pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
$db_name = getenv('DB_NAME') ?: 'pharmacy';
$db_port = (int)(getenv('DB_PORT') ?: 3306);

$conn = null;
try {
    $conn = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, $db_port);
} catch (Throwable $e) {
    $conn = null;
}

if (!$conn) {
    http_response_code(500);
    die(
        '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:4rem auto;padding:1.5rem;border:1px solid #fecaca;border-radius:12px;background:#fef2f2;color:#991b1b;">'
        . '<h2 style="margin-top:0;">Database Connection Failed</h2>'
        . '<p>Could not connect to MySQL database <strong>' . htmlspecialchars($db_name, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
        . '<p style="margin-bottom:0;font-size:0.9rem;">Please verify MySQL/MariaDB is running, import <code>database/pharmacy.sql</code>, and check <code>config.php</code> or <code>.env</code>.</p>'
        . '</div>'
    );
}

mysqli_set_charset($conn, 'utf8mb4');
