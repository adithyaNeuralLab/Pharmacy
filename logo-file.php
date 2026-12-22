<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_authenticated($conn);
$settings = get_pharmacy_settings($conn);
$logoRel = (string)($settings['logo_path'] ?? '');
$conn->close();

if ($logoRel === '') {
    http_response_code(404);
    exit('Pharmacy logo not configured.');
}

$baseDir = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logos');
$relPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($logoRel, '/\\'));
$fullPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . $relPath);

if ($baseDir === false || $fullPath === false || strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($fullPath)) {
    http_response_code(404);
    exit('Pharmacy logo file unavailable.');
}

$ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
$mimeMap = [
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
];
if (!isset($mimeMap[$ext])) {
    http_response_code(403);
    exit('Unsupported logo type.');
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mimeMap[$ext]);
header('Content-Length: ' . filesize($fullPath));
header('Content-Disposition: inline; filename="pharmacy-logo.' . $ext . '"');
readfile($fullPath);
exit();
