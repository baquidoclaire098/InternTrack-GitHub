<?php

ob_start();
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

// Only logged-in users can access their profile photo
if (
    empty($_SESSION['user_id']) ||
    !in_array(
        $_SESSION['role'] ?? '',
        ['student', 'supervisor', 'coordinator'],
        true
    )
) {
    http_response_code(403);
    exit;
}

$userId = (int) $_SESSION['user_id'];

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    http_response_code(500);
    exit;
}

// Retrieve the logged-in user's profile photo
$stmt = $db->prepare("
    SELECT profile_photo
    FROM users
    WHERE user_id = ?
      AND account_status = 'active'
    LIMIT 1
");

$stmt->execute([$userId]);

$user = $stmt->fetch(PDO::FETCH_ASSOC);

$filename = $user['profile_photo'] ?? null;

// Check if the profile photo exists
if (!hasProfilePhoto($filename)) {
    http_response_code(404);
    exit;
}

$path = profilePhotoDirectory() . $filename;

// Determine image content type
$extension = pathinfo($filename, PATHINFO_EXTENSION);

$mimeTypes = [
    'jpg'  => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp'
];

if (!isset($mimeTypes[$extension])) {
    http_response_code(415);
    exit;
}

session_write_close();

// Clear unwanted output before displaying the image
while (ob_get_level() > 0) {
    ob_end_clean();
}


// Secure image response
header('Content-Type: ' . $mimeTypes[$extension]);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Disposition: inline');

readfile($path);
exit;