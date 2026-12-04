<?php
/**
 * Database connection configuration.
 * Supports environment variables (DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT)
 * with default XAMPP/WAMP/Laragon local settings.
 */

$db_host = getenv('DB_HOST') ?: 'localhost';
$db_user = getenv('DB_USER') ?: 'root';
$db_pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
$db_name = getenv('DB_NAME') ?: 'pharmacy';
$db_port = (int)(getenv('DB_PORT') ?: 3306);

$conn = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, $db_port);

if (!$conn) {
    http_response_code(500);
    die(
        '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:4rem auto;padding:1.5rem;border:1px solid #fecaca;border-radius:12px;background:#fef2f2;color:#991b1b;">'
        . '<h2 style="margin-top:0;">Database Connection Failed</h2>'
        . '<p>Could not connect to MySQL database <strong>' . htmlspecialchars($db_name, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
        . '<p style="margin-bottom:0;font-size:0.9rem;">Please verify MySQL is running, import <code>database/pharmacy.sql</code>, and check <code>config.php</code>.</p>'
        . '</div>'
    );
}

mysqli_set_charset($conn, 'utf8mb4');
