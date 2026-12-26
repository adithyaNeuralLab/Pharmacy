<?php
/**
 * Security router for PHP built-in web server (used by standalone Pharmacia Launcher & tests).
 * Blocks direct access to sensitive directories/files and routes static/PHP requests safely.
 */

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$decoded = rawurldecode($uriPath);

// Block path traversal and sensitive directories/files
if (
    strpos($decoded, '..') !== false
    || preg_match('#^/(?:\.git|\.env|uploads/|database/|includes/|installer/|tests/|cron/|router\.php$|config\.php$)#i', $decoded)
    || preg_match('#/\.(?:htaccess|htpasswd|gitkeep|env)#i', $decoded)
    || preg_match('#\.(?:sql|md|ps1|cs|exe|log|bak|ini)$#i', $decoded)
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '403 Forbidden';
    exit();
}

if ($decoded === '/' || $decoded === '') {
    require __DIR__ . '/index.php';
    return true;
}

$target = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $decoded), DIRECTORY_SEPARATOR));
$root = realpath(__DIR__);

if ($target !== false && $root !== false && strpos($target, $root . DIRECTORY_SEPARATOR) === 0 && is_file($target)) {
    $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
    if ($ext === 'php') {
        chdir(dirname($target));
        require $target;
        return true;
    }
    // Serve static files from allowed paths (e.g., assets/)
    return false;
}

http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo '404 Not Found';
return true;
