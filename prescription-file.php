<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

require_authenticated($conn);

$rxId = (int)($_GET['id'] ?? 0);
if ($rxId <= 0) {
    http_response_code(400);
    exit('Invalid prescription ID.');
}

$stmt = $conn->prepare('SELECT file_path FROM prescriptions WHERE rx_id = ? LIMIT 1');
$stmt->bind_param('i', $rxId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
$conn->close();

if (!$row || empty($row['file_path'])) {
    http_response_code(404);
    exit('Prescription attachment not found.');
}

$baseDir = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'prescriptions');
$relPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim((string)$row['file_path'], '/\\'));
$fullPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . $relPath);

if ($baseDir === false || $fullPath === false || strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($fullPath)) {
    http_response_code(404);
    exit('Prescription file unavailable.');
}

$ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
$mimeMap = [
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
    'pdf' => 'application/pdf',
];
if (!isset($mimeMap[$ext])) {
    http_response_code(403);
    exit('Unsupported attachment type.');
}

$safeName = 'rx_' . $rxId . '.' . $ext;
header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mimeMap[$ext]);
header('Content-Length: ' . filesize($fullPath));
header('Content-Disposition: inline; filename="' . $safeName . '"');
readfile($fullPath);
exit();
