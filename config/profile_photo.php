<?php

// Shared profile photo storage folder
function profilePhotoDirectory(): string
{
    return dirname(__DIR__) . '/internship_uploads/profile_photos/';
}

// Validate and upload profile photo
function uploadProfilePhoto(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Unable to upload photo.');
    }

    // Maximum file size: 2 MB
    if ($file['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException(
            'Profile photo must not exceed 2 MB.'
        );
    }

    $tmpName = $file['tmp_name'];

    if (!is_uploaded_file($tmpName)) {
        throw new RuntimeException('Invalid uploaded file.');
    }

    // Allowed image formats
    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($tmpName);

    if (!isset($allowedTypes[$mimeType])) {
        throw new RuntimeException(
            'Only JPG, JPEG, PNG, and WEBP images are allowed.'
        );
    }

    // Validate actual image
    $imageInfo = @getimagesize($tmpName);

    if ($imageInfo === false ||
        ($imageInfo['mime'] ?? '') !== $mimeType) {
        throw new RuntimeException('Invalid image file.');
    }

    if ($imageInfo[0] > 4096 || $imageInfo[1] > 4096) {
        throw new RuntimeException(
            'Image dimensions must not exceed 4096 x 4096 pixels.'
        );
    }

    // Generate unique filename
    $filename = bin2hex(random_bytes(16))
        . '.' . $allowedTypes[$mimeType];

    $directory = profilePhotoDirectory();

    if (!is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException(
            'Profile photo storage is unavailable.'
        );
    }

    $destination = $directory . $filename;

    if (!move_uploaded_file($tmpName, $destination)) {
        throw new RuntimeException(
            'Failed to save profile photo.'
        );
    }

    return $filename;
}

// Validate stored profile photo filename
function validProfilePhotoName(?string $filename): bool
{
    return $filename !== null &&
        preg_match(
            '/\A[a-f0-9]{32}\.(jpg|png|webp)\z/',
            $filename
        ) === 1;
}

// Remove old profile photo
function deleteProfilePhoto(?string $filename): void
{
    if (!validProfilePhotoName($filename)) {
        return;
    }

    $path = profilePhotoDirectory() . $filename;

    if (is_file($path) && !is_link($path)) {
        if (!@unlink($path)) {
            error_log('Unable to remove old profile photo.');
        }
    }
}

// Check if profile photo exists
function hasProfilePhoto(?string $filename): bool
{
    if (!validProfilePhotoName($filename)) {
        return false;
    }

    $path = profilePhotoDirectory() . $filename;

    return is_file($path) && !is_link($path);
}