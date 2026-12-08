<?php

session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

// Supervisor access only
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'supervisor'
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

// ========================================
// RETRIEVE SUPERVISOR PROFILE
// ========================================

$stmt = $db->prepare("
    SELECT
        u.user_id,
        u.full_name,
        u.email,
        u.profile_photo,
        u.account_status,
        s.supervisor_id,
        s.company_id,
        s.position,
        s.contact_number,
        c.company_name,
        c.company_address
    FROM users u
    INNER JOIN supervisors s
        ON s.user_id = u.user_id
    LEFT JOIN companies c
        ON c.company_id = s.company_id
    WHERE u.user_id = ?
      AND u.role = 'supervisor'
    LIMIT 1
");

$stmt->execute([$userId]);

$profile = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$profile) {
    exit('Supervisor profile not found.');
}

$supervisorId = (int) $profile['supervisor_id'];
$companyId = (int) $profile['company_id'];

$supervisorName = $profile['full_name'];

// ========================================
// GENERATE PROFILE INITIALS
// ========================================

$nameParts = preg_split(
    '/\s+/',
    trim($supervisorName)
);

$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

// ========================================
// PROFILE EDIT MODE
// ========================================

$isEditing = ($_GET['edit'] ?? '') === '1';

$successMessage = '';
$errorMessage = '';

// CSRF protection
if (empty($_SESSION['supervisor_profile_csrf'])) {
    $_SESSION['supervisor_profile_csrf'] =
        bin2hex(random_bytes(32));
}

// ========================================
// UPDATE SUPERVISOR PROFILE
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $isEditing = true;

    // Validate CSRF token
    if (!hash_equals(
        $_SESSION['supervisor_profile_csrf'],
        (string) ($_POST['csrf_token'] ?? '')
    )) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $contactNumber = trim($_POST['contact_number'] ?? '');
    $position = trim($_POST['position'] ?? '');

    $removePhoto = ($_POST['remove_photo'] ?? '') === '1';

    if (
        $contactNumber === '' ||
        strlen($contactNumber) > 20 ||
        !preg_match('/^\+?[0-9][0-9\s\-()]*$/', $contactNumber)
    ) {
        $errorMessage = 'Please enter a valid contact number.';

    } elseif (
        $position === '' ||
        mb_strlen($position) > 100
    ) {
        $errorMessage = 'Please enter a valid position.';

    } else {

        $uploadedPhoto = null;

        try {

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT profile_photo
                FROM users
                WHERE user_id = ?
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

            // Update supervisor information
            $stmt = $db->prepare("
                UPDATE supervisors
                SET contact_number = ?,
                    position = ?
                WHERE supervisor_id = ?
                  AND user_id = ?
            ");

            $stmt->execute([
                $contactNumber,
                $position,
                $supervisorId,
                $userId
            ]);

            // Update profile photo
            $stmt = $db->prepare("
                UPDATE users
                SET profile_photo = ?
                WHERE user_id = ?
            ");

            $stmt->execute([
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

            $_SESSION['supervisor_profile_success'] =
                'Profile updated successfully!';

            $_SESSION['supervisor_profile_csrf'] =
                bin2hex(random_bytes(32));

            header('Location: profile.php');
            exit;
        }
    }

    // Retain entered values if validation fails
    $profile['contact_number'] = $contactNumber;
    $profile['position'] = $position;
}



if (isset($_SESSION['supervisor_profile_success'])) {

    $successMessage =
        $_SESSION['supervisor_profile_success'];

    unset($_SESSION['supervisor_profile_success']);
}

// ========================================
// SIDEBAR NOTIFICATION BADGES
// ========================================

// Count unread assigned interns
$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM internship_assignments ia
    LEFT JOIN supervisor_assignment_views sav
        ON sav.assignment_id = ia.assignment_id
        AND sav.supervisor_id = ia.supervisor_id
    WHERE ia.supervisor_id = ?
      AND ia.status = 'active'
      AND sav.view_id IS NULL
");

$stmt->execute([$supervisorId]);

$unreadInternCount = (int) $stmt->fetchColumn();


// Count unread task submissions
$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM task_submissions ts
    INNER JOIN tasks t
        ON t.task_id = ts.task_id
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = t.assignment_id
    LEFT JOIN supervisor_submission_views ssv
        ON ssv.submission_id = ts.submission_id
        AND ssv.supervisor_id = ia.supervisor_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
      AND ia.status = 'active'
      AND ssv.submission_id IS NULL
");

$stmt->execute([$supervisorId, $companyId]);

$unreadSubmissionCount = (int) $stmt->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>My Profile</title>

    <base href="/Ma'am%20Cindy/internship-management-system/supervisor/">

   <link rel="stylesheet"
      href="/Ma'am%20Cindy/internship-management-system/assets/css/supervisor/supervisor.css?v=9">

<link rel="stylesheet"
      href="/Ma'am%20Cindy/internship-management-system/assets/css/supervisor/profile.css?v=4">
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
                <small>Supervisor</small>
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

            <a href="assigned_interns.php" title="Assigned Interns">
                <span class="nav-icon">👥</span>
                <span class="nav-text">Assigned Interns</span>

                <span
                    class="sidebar-badge"
                    id="assigned-interns-badge"
                    <?= $unreadInternCount === 0 ? 'hidden' : '' ?>
                ><?= $unreadInternCount ?></span>
            </a>

            

            <a href="task_management.php" title="Task Management">
                <span class="nav-icon">📝</span>
                <span class="nav-text">Task Management</span>

                <span
                    class="sidebar-badge"
                    id="task-management-badge"
                    <?= $unreadSubmissionCount === 0 ? 'hidden' : '' ?>
                ><?= $unreadSubmissionCount ?></span>
            </a>

            <a href="attendance_verification.php"
               title="Attendance Verification">

                <span class="nav-icon">🕒</span>
                <span class="nav-text">Attendance Verification</span>
            </a>

            <a href="evaluation_feedback.php"
               title="Evaluation &amp; Feedback">

                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluation &amp; Feedback</span>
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
                        <strong><?= e($supervisorName) ?></strong>
                        <small>Supervisor</small>
                    </span>

                  <span
    class="profile-notification-badge"
    id="profile-notification-badge"
    hidden
></span>

<span class="profile-arrow">▾</span>

                </button>

                <div
                    class="profile-dropdown"
                    id="profileDropdown"
                    hidden
                >

                 <a href="notifications.php">

    <span>🔔 Notifications</span>

    <span
        class="dropdown-notification-badge"
        id="notifications-badge"
        hidden
    ></span>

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

        <div class="dashboard-content supervisor-profile-page">

        <section class="supervisor-profile-banner">

    <div class="profile-banner-text">

        <h2>Your Supervisor Identity</h2>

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

<section class="supervisor-identity-card">

  <div class="supervisor-identity-avatar"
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

<div class="supervisor-identity-info">

        <h2><?= e($profile['full_name']) ?></h2>

        <p>
            <?= e($profile['company_name'] ?? 'Not assigned') ?>
        </p>

        <span class="supervisor-role-label">
            Company Supervisor
        </span>

    </div>

    <?php if (!$isEditing): ?>

        <a href="profile.php?edit=1#editProfile"
           class="supervisor-edit-btn">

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

<section class="supervisor-info-card">

    <div class="supervisor-info-heading">

        <div class="supervisor-info-icon">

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

    <div class="supervisor-info-grid">

        <div class="supervisor-info-field">

            <span>Full Name</span>

            <strong>
                <?= e($profile['full_name']) ?>
            </strong>

        </div>

        <div class="supervisor-info-field">

            <span>Email Address</span>

            <strong>
                <?= e($profile['email']) ?>
            </strong>

        </div>

        <div class="supervisor-info-field">

            <span>Contact Number</span>

            <strong>
                <?= e($profile['contact_number'] ?: 'Not provided') ?>
            </strong>

        </div>

    </div>

</section>

<section class="supervisor-info-card">

    <div class="supervisor-info-heading">

        <div class="supervisor-info-icon">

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
            <h2>Company Information</h2>
            <p>Your assigned company and professional details.</p>
        </div>

    </div>

    <div class="supervisor-info-grid">

        <div class="supervisor-info-field">

            <span>Company Name</span>

            <strong>
                <?= e($profile['company_name'] ?: 'Not assigned') ?>
            </strong>

        </div>

        <div class="supervisor-info-field">

            <span>Position</span>

            <strong>
                <?= e($profile['position'] ?: 'Not provided') ?>
            </strong>

        </div>

        <div class="supervisor-info-field">

            <span>Company Address</span>

            <strong>
                <?= e($profile['company_address'] ?: 'Not provided') ?>
            </strong>

        </div>

        <div class="supervisor-info-field">

            <span>Account Status</span>

            <strong class="supervisor-account-status <?= strtolower($profile['account_status'] ?? '') === 'active' ? 'status-active' : 'status-inactive' ?>">

                <span class="status-dot"></span>

                <?= e(ucfirst($profile['account_status'] ?? 'Unknown')) ?>

            </strong>

        </div>

    </div>

</section>

<?php if ($isEditing): ?>

    <section class="supervisor-info-card" id="editProfile">

        <div class="supervisor-info-heading">

            <div class="supervisor-info-icon">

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
                <p>Update your profile photo, contact number, and position.</p>
            </div>

        </div>

        <form method="POST"
              action="profile.php?edit=1#editProfile"
              enctype="multipart/form-data"
              class="supervisor-edit-form">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['supervisor_profile_csrf']) ?>"
            >

<div class="supervisor-form-field supervisor-photo-field">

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

            <div class="supervisor-form-grid">

                <div class="supervisor-form-field">

                    <label for="contact_number">
                        Contact Number
                    </label>

                    <input
                        type="tel"
                        id="contact_number"
                        name="contact_number"
                        value="<?= e($profile['contact_number']) ?>"
                        placeholder="Enter contact number"
                        maxlength="20"
                        required
                    >

                </div>

                <div class="supervisor-form-field">

                    <label for="position">
                        Position
                    </label>

                    <input
                        type="text"
                        id="position"
                        name="position"
                        value="<?= e($profile['position']) ?>"
                        placeholder="Enter your position"
                        maxlength="100"
                        required
                    >

                </div>

            </div>

            <div class="supervisor-form-note">

                <strong>Note:</strong>

                Your registered name, email address,
                company assignment, and account status
                cannot be changed here.

            </div>

            <div class="supervisor-form-actions">

                <a href="profile.php"
                   class="supervisor-cancel-btn">
                    Cancel
                </a>

                <button type="submit"
                        class="supervisor-save-btn">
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

<script src="/Ma'am%20Cindy/internship-management-system/assets/js/supervisor.js?v=3"></script>

<script>
async function updateSupervisorBadges() {

    try {

        const response = await fetch(
            'dashboard.php?badge_counts=1',
            { cache: 'no-store' }
        );

        if (!response.ok) return;

        const data = await response.json();

        const internBadge = document.getElementById(
            'assigned-interns-badge'
        );

        const taskBadge = document.getElementById(
            'task-management-badge'
        );

        if (internBadge) {

            const count = Number(data.interns) || 0;

            internBadge.textContent = count;
            internBadge.hidden = count === 0;

        }

        if (taskBadge) {

            const count = Number(data.submissions) || 0;

            taskBadge.textContent = count;
            taskBadge.hidden = count === 0;

        }

    } catch (error) {

        console.error('Badge update failed:', error);

    }

}

updateSupervisorBadges();

setInterval(updateSupervisorBadges, 10000);
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const editForm = document.querySelector(
        '.supervisor-edit-form'
    );

    if (editForm) {

        const saveButton = editForm.querySelector(
            '.supervisor-save-btn'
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