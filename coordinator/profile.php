<?php

session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

// Coordinator access only
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'coordinator'
) {
    header('Location: ../auth/login.php');
    exit;
}

// Database connection
$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    exit('Database connection error.');
}

// Escape HTML output
function e($value) {
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$userId = (int) $_SESSION['user_id'];

// RETRIEVE COORDINATOR PROFILE

$stmt = $db->prepare("
    SELECT
        user_id,
        full_name,
        email,
        profile_photo,
        role,
        account_status
    FROM users
    WHERE user_id = ?
      AND role = 'coordinator'
    LIMIT 1
");

$stmt->execute([$userId]);

$profile = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$profile) {
    exit('Coordinator profile not found.');
}

$coordinatorName = $profile['full_name'];

// GENERATE PROFILE INITIALS

$nameParts = preg_split(
    '/\s+/',
    trim($coordinatorName)
);

$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

if ($initials === '') {
    $initials = 'CO';
}

// PROFILE EDIT MODE

$isEditing = ($_GET['edit'] ?? '') === '1';

$successMessage = '';
$errorMessage = '';

// CSRF protection

if (empty($_SESSION['coordinator_profile_csrf'])) {
    $_SESSION['coordinator_profile_csrf'] =
        bin2hex(random_bytes(32));
}

// UPDATE COORDINATOR PROFILE

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $isEditing = true;

    if (!hash_equals(
        $_SESSION['coordinator_profile_csrf'],
        (string) ($_POST['csrf_token'] ?? '')
    )) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $fullName = trim($_POST['full_name'] ?? '');

    $removePhoto = ($_POST['remove_photo'] ?? '') === '1';

    if ($fullName === '' || mb_strlen($fullName) > 100) {

        $errorMessage = 'Please enter a valid full name.';

    } else {

        $uploadedPhoto = null;

        try {

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT profile_photo
                FROM users
                WHERE user_id = ?
                  AND role = 'coordinator'
                FOR UPDATE
            ");

            $stmt->execute([$userId]);

            $currentUser = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$currentUser) {
                throw new RuntimeException('User not found.');
            }

            $oldPhoto = $currentUser['profile_photo'];
            $newPhoto = $oldPhoto;

            // Remove current photo
            if ($removePhoto) {
                $newPhoto = null;
            }

            // Upload or replace profile photo
            if (
                isset($_FILES['profile_photo']) &&
                $_FILES['profile_photo']['error'] !== UPLOAD_ERR_NO_FILE
            ) {
                $uploadedPhoto = uploadProfilePhoto(
                    $_FILES['profile_photo']
                );

                $newPhoto = $uploadedPhoto;
            }

            // Update coordinator information
            $stmt = $db->prepare("
                UPDATE users
                SET full_name = ?,
                    profile_photo = ?
                WHERE user_id = ?
                  AND role = 'coordinator'
            ");

            $stmt->execute([
                $fullName,
                $newPhoto,
                $userId
            ]);

            $db->commit();

        } catch (Throwable $exception) {

            if ($db->inTransaction()) {
                $db->rollBack();
            }

            if ($uploadedPhoto !== null) {
                deleteProfilePhoto($uploadedPhoto);
            }

            error_log($exception->getMessage());

            $errorMessage =
                ($exception instanceof RuntimeException &&
                !($exception instanceof PDOException))
                ? $exception->getMessage()
                : 'Unable to update your profile. Please try again.';
        }

        if ($errorMessage === '') {

            if ($oldPhoto !== $newPhoto) {
                deleteProfilePhoto($oldPhoto);
            }

            $_SESSION['full_name'] = $fullName;

            $_SESSION['coordinator_profile_success'] =
                'Profile updated successfully!';

            $_SESSION['coordinator_profile_csrf'] =
                bin2hex(random_bytes(32));

            header('Location: profile.php');
            exit;
        }
    }

    $profile['full_name'] = $fullName;
}

if (isset($_SESSION['coordinator_profile_success'])) {

    $successMessage =
        $_SESSION['coordinator_profile_success'];

    unset($_SESSION['coordinator_profile_success']);
}

// SIDEBAR NOTIFICATION BADGE

$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM users
    WHERE role = 'supervisor'
      AND account_status = 'pending'
");

$stmt->execute();

$unreadSupervisorCount = (int) $stmt->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>My Profile</title>

    <link rel="stylesheet"
          href="../assets/css/coordinator/coordinator.css?v=7">

    <link rel="stylesheet"
          href="../assets/css/coordinator/profile.css?v=3">
</head>

<body>

<div class="dashboard-layout" id="dashboardLayout">

<aside class="sidebar">

    <div class="sidebar-header">

       <div class="sidebar-logo">
    <img src="../assets/images/logo.jfif"
         alt="InternTrack Logo"
         class="sidebar-logo-image">
</div>

        <div class="sidebar-brand">
            <strong>Internship System</strong>
            <small>Coordinator</small>
        </div>

        <button
            type="button"
            class="sidebar-toggle"
            id="sidebarToggle"
            aria-label="Toggle sidebar"
            aria-expanded="true"
        >◀</button>

    </div>

    <p class="menu-label">▸ MAIN MENU</p>

    <nav class="sidebar-nav">

        <a href="dashboard.php" title="Dashboard">
            <span class="nav-icon">🏠</span>
            <span class="nav-text">Dashboard</span>
        </a>

        <a href="students_record.php" title="Student Record">
            <span class="nav-icon">👥</span>
            <span class="nav-text">Student Record</span>
        </a>

        <a href="supervisor_management.php"
           title="Supervisor Management">

            <span class="nav-icon">👨‍💼</span>
            <span class="nav-text">Supervisor Management</span>

            <span
                class="sidebar-badge"
                id="supervisor-management-badge"
                <?= $unreadSupervisorCount === 0 ? 'hidden' : '' ?>
            ><?= $unreadSupervisorCount ?></span>

        </a>

        <a href="attendance_monitoring.php"
           title="Attendance Monitoring">

            <span class="nav-icon">📅</span>
            <span class="nav-text">Attendance Monitoring</span>

        </a>

        <a href="progress_monitoring.php"
           title="Progress Monitoring">

            <span class="nav-icon">📊</span>
            <span class="nav-text">Progress Monitoring</span>

        </a>

        <a href="evaluation_records.php"
           title="Evaluation Records &amp; Feedback">

            <span class="nav-icon">⭐</span>
            <span class="nav-text">
                Evaluation Records &amp; Feedback
            </span>

        </a>

        <a href="report_generation.php"
           title="Report Generation">

            <span class="nav-icon">📄</span>
            <span class="nav-text">Report Generation</span>

        </a>

    </nav>

</aside>

    <main class="main-content">

        <header class="topbar">

            <div>
                <h1>My Profile</h1>

                <p class="topbar-subtitle">
                    Manage your personal and professional information.
                </p>
            </div>

            <div class="profile-wrapper">

                <button
                    type="button"
                    class="profile-button"
                    id="profileToggle"
                    aria-expanded="false"
                    aria-controls="profileDropdown"
                >

                    <span class="profile-avatar">

    <?php if (hasProfilePhoto($profile['profile_photo'] ?? null)): ?>

        <img src="../auth/profile_image.php"
             alt="Profile photo"
             class="profile-avatar-image">

    <?php else: ?>

        <?= e($initials) ?>

    <?php endif; ?>

</span>

                    <span class="profile-details">
                        <strong><?= e($coordinatorName) ?></strong>
                        <small>Coordinator</small>
                    </span>

                  <span
    class="profile-notification-badge"
    id="profile-notification-badge"
    <?= $unreadNotificationCount > 0 ? '' : 'hidden' ?>
>
    <?= $unreadNotificationCount > 0 ? $unreadNotificationCount : '' ?>
</span>

                </button>

                <div
                    class="profile-dropdown"
                    id="profileDropdown"
                    hidden
                >
<a href="notifications.php"
   id="notification-link"
   class="<?= $unreadNotificationCount > 0 ? 'has-notifications' : '' ?>">

    <span>🔔 Notifications</span>

    <span
        class="sidebar-badge"
        id="notifications-badge"
        <?= $unreadNotificationCount > 0 ? '' : 'hidden' ?>
    >
        <?= $unreadNotificationCount > 0 ? $unreadNotificationCount : '' ?>
    </span>
</a>

                    <a href="profile.php"
                       class="active"
                       aria-current="page">
                        👤 My Profile
                    </a>

                  

                    <button type="button" id="darkModeToggle">
                        🌙 Dark Mode
                    </button>

                    <div class="dropdown-divider"></div>

                    <a href="../auth/logout.php">
                        ↪ Sign out
                    </a>

                </div>

            </div>

        </header>

       
       <div class="main coordinator-profile-page">

        <section class="coordinator-profile-banner">

    <div class="profile-banner-text">

        <h2>Your Coordinator Identity</h2>

        <p>
            Keep your personal and professional
            information up to date.
        </p>

    </div>

    <div class="profile-banner-icon">

        <svg viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.5"
             stroke-linecap="round"
             stroke-linejoin="round">

            <circle cx="12" cy="8" r="4"/>
            <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>

        </svg>

    </div>

</section>

<?php if ($successMessage !== ''): ?>

    <div class="profile-alert profile-alert-success"
         role="status">

        ✓ <?= e($successMessage) ?>

    </div>

<?php endif; ?>


<?php if ($errorMessage !== ''): ?>

    <div class="profile-alert profile-alert-error"
         role="alert">

        <?= e($errorMessage) ?>

    </div>

<?php endif; ?>

<section class="coordinator-identity-card">

   <div class="coordinator-identity-avatar"
     id="profilePhotoPreview"
     data-initials="<?= e($initials) ?>">

    <?php if (hasProfilePhoto($profile['profile_photo'] ?? null)): ?>

        <img src="../auth/profile_image.php"
             alt="Profile photo"
             class="profile-avatar-image">

    <?php else: ?>

        <?= e($initials) ?>

    <?php endif; ?>

</div>

    <div class="coordinator-identity-info">

        <h2><?= e($profile['full_name']) ?></h2>

       <p>
    Davao Oriental State University
</p>

<span class="coordinator-role-label">
    Internship Coordinator
</span>

    </div>

    <?php if (!$isEditing): ?>

        <a href="profile.php?edit=1#editProfile"
           class="coordinator-edit-btn">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <path d="m16 3 5 5"/>
                <path d="M4 20l5-1L21 7l-5-5L4 14z"/>

            </svg>

            Edit Profile

        </a>

    <?php endif; ?>

</section>

<section class="coordinator-info-card">

    <div class="coordinator-info-heading">

        <div class="coordinator-info-icon">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <circle cx="12" cy="8" r="4"/>
                <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>

            </svg>

        </div>

        <div>
            <h2>Personal Information</h2>
            <p>Your registered personal details.</p>
        </div>

    </div>

    <div class="coordinator-info-grid">
        <div class="coordinator-info-field">

            <span>Full Name</span>

            <strong>
                <?= e($profile['full_name']) ?>
            </strong>

        </div>

        <div class="coordinator-info-field">

            <span>Email Address</span>

            <strong>
                <?= e($profile['email']) ?>
            </strong>

        </div>

    </div>

</section>

<section class="coordinator-info-card">

    <div class="coordinator-info-heading">

        <div class="coordinator-info-icon">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <rect x="4" y="3" width="16" height="18" rx="2"/>
                <path d="M9 21v-4h6v4"/>
                <path d="M9 7h.01M15 7h.01"/>
                <path d="M9 12h.01M15 12h.01"/>

            </svg>

        </div>

        <div>
           <h2>Professional Information</h2>
<p>Your institutional and account details.</p>
        </div>

    </div>

    <div class="coordinator-info-grid">

    <div class="coordinator-info-field">

        <span>Institution</span>

        <strong>
            Davao Oriental State University
        </strong>

    </div>

    <div class="coordinator-info-field">

        <span>Program</span>

        <strong>
            BS Information Technology
        </strong>

    </div>

    <div class="coordinator-info-field">

        <span>Account Role</span>

        <strong>
            <?= e(ucfirst($profile['role'])) ?>
        </strong>

    </div>

    <div class="coordinator-info-field">

        <span>Account Status</span>

        <strong class="coordinator-account-status <?= strtolower($profile['account_status'] ?? '') === 'active' ? 'status-active' : 'status-inactive' ?>">

            <span class="status-dot"></span>

            <?= e(ucfirst($profile['account_status'] ?? 'Unknown')) ?>

        </strong>

    </div>

</div>

</section>

<?php if ($isEditing): ?>

    <section class="coordinator-info-card" id="editProfile">

        <div class="coordinator-info-heading">

            <div class="coordinator-info-icon">

                <svg viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">

                    <path d="m16 3 5 5"/>
                    <path d="M4 20l5-1L21 7l-5-5L4 14z"/>

                </svg>

            </div>

            <div>
                <h2>Edit Profile</h2>
               <p>Update your profile photo and personal information.</p>
            </div>

        </div>

        <form method="POST"
              action="profile.php?edit=1#editProfile"
               enctype="multipart/form-data"
              class="coordinator-edit-form">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['coordinator_profile_csrf']) ?>"
            >

            <div class="coordinator-form-field coordinator-photo-field">

    <label for="profilePhoto">
        Profile Photo (Optional)
    </label>

    <input type="file"
           id="profilePhoto"
           name="profile_photo"
           accept="image/jpeg,image/png,image/webp">

    <small class="profile-photo-hint">
        JPG, JPEG, PNG, or WEBP. Maximum size: 2 MB.
    </small>

    <?php if (hasProfilePhoto($profile['profile_photo'] ?? null)): ?>

        <label class="profile-remove-photo">

            <input type="checkbox"
                   id="removePhoto"
                   name="remove_photo"
                   value="1">

            Remove current profile photo

        </label>

    <?php endif; ?>

</div>

           <div class="coordinator-form-grid">

    <div class="coordinator-form-field">

        <label for="full_name">
            Full Name
        </label>

        <input
            type="text"
            id="full_name"
            name="full_name"
            value="<?= e($profile['full_name']) ?>"
            placeholder="Enter your full name"
            maxlength="100"
            required
        >

    </div>

</div>


            <div class="coordinator-form-note">

    <strong>Note:</strong>

    Your registered email address, account role,
    and account status cannot be changed here.

</div>

            <div class="coordinator-form-actions">

                <a href="profile.php"
                   class="coordinator-cancel-btn">
                    Cancel
                </a>

                <button type="submit"
                        class="coordinator-save-btn">
                    Save Changes
                </button>

            </div>

        </form>

    </section>

<?php endif; ?>

        </div>

<footer class="dashboard-footer">
    <span class="footer-left">
        <strong>InternTrack</strong> · Internship Management and Monitoring System
    </span>

    <span class="footer-right">
        DOrSU · BS Information Technology
    </span>
</footer>

</main>

</div>

<script src="../assets/js/coordinator.js?v=2"></script>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const editForm = document.querySelector(
        '.coordinator-edit-form'
    );

    if (editForm) {

        const saveButton = editForm.querySelector(
            '.coordinator-save-btn'
        );

        editForm.addEventListener('submit', function (event) {

            if (saveButton.disabled) {
                event.preventDefault();
                return;
            }

            saveButton.disabled = true;
            saveButton.textContent = 'Saving...';

        });

    }

});
</script>

<script src="../assets/js/profile-photo.js?v=1"></script>

</body>
</html>