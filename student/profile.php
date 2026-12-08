
<?php

session_start();
require_once '../config/database.php';
require_once '../config/profile_photo.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    header('Location: ../auth/login.php');
    exit;
}

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    die('Database connection must be a PDO instance.');
}

$userId = (int) $_SESSION['user_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$error = '';
$success = isset($_GET['updated']) ? 'Profile updated successfully!' : '';

// Update student contact information and profile photo
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';
    $contactNumber = trim($_POST['contact_number'] ?? '');
    $address = trim($_POST['address'] ?? '');

    $removePhoto = ($_POST['remove_photo'] ?? '') === '1';

    if (!is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)) {

        $error = 'Invalid request. Please refresh the page.';

    } elseif (strlen($contactNumber) > 20) {

        $error = 'Contact number must not exceed 20 characters.';

    } elseif (strlen($address) > 1000) {

        $error = 'Address is too long.';

    } else {

        $uploadedPhoto = null;

        try {

            $db->beginTransaction();

            // Get current profile photo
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

            // Remove existing photo
            if ($removePhoto) {
                $newPhoto = null;
            }

            // Upload a new profile photo
            if (
                isset($_FILES['profile_photo']) &&
                $_FILES['profile_photo']['error'] !== UPLOAD_ERR_NO_FILE
            ) {

                $uploadedPhoto = uploadProfilePhoto(
                    $_FILES['profile_photo']
                );

                $newPhoto = $uploadedPhoto;
            }

            // Update student contact information
            $stmt = $db->prepare("
                UPDATE students
                SET contact_number = ?, address = ?
                WHERE user_id = ?
            ");

            $stmt->execute([
                $contactNumber,
                $address,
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

        } catch (Throwable $e) {

            if ($db->inTransaction()) {
                $db->rollBack();
            }

            if ($uploadedPhoto !== null) {
                deleteProfilePhoto($uploadedPhoto);
            }

            error_log('Profile update failed: ' . $e->getMessage());

            $error = ($e instanceof RuntimeException &&
                      !($e instanceof PDOException))
                ? $e->getMessage()
                : 'Unable to update profile. Please try again.';
        }

        if ($error === '') {

            // Remove old photo after successful update
            if ($oldPhoto !== $newPhoto) {
                deleteProfilePhoto($oldPhoto);
            }

            header('Location: profile.php?updated=1');
            exit;
        }
    }
}
$stmt = $db->prepare("
    SELECT
        u.full_name,
        u.email,
        u.profile_photo,
        s.school_id,
        s.program,
        s.year_level,
        s.contact_number,
        s.address
    FROM students s
    JOIN users u ON s.user_id = u.user_id
    WHERE s.user_id = ?
");
$stmt->execute([$userId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    die('Student record not found.');
}

// Get internship assignment
$stmt = $db->prepare("
    SELECT
        c.company_name,
        su.full_name AS supervisor_name,
        ia.status
    FROM internship_assignments ia
    JOIN students s ON ia.student_id = s.student_id
    JOIN companies c ON ia.company_id = c.company_id
    JOIN supervisors sp ON ia.supervisor_id = sp.supervisor_id
    JOIN users su ON sp.user_id = su.user_id
    WHERE s.user_id = ?
      AND ia.status = 'active'
    ORDER BY ia.assignment_id DESC
    LIMIT 1
");
$stmt->execute([$userId]);
$assignment = $stmt->fetch(PDO::FETCH_ASSOC);

$editMode = isset($_GET['edit']);
?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Profile | InternTrack</title>

    <link rel="stylesheet" href="../assets/css/student/student.css?v=26">
    <link rel="stylesheet" href="../assets/css/student/student-profile.css?v=9">
</head>

<body>

<?php
$studentName = $student['full_name'];

$nameParts = preg_split('/\s+/', trim($studentName));
$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}
?>

<div class="dashboard-layout" id="dashboardLayout">

    <!-- SIDEBAR -->
    <aside class="sidebar">

        <div class="sidebar-header">
           <div class="sidebar-logo">
    <img src="../assets/images/logo.jfif"
         alt="InternTrack Logo"
         class="sidebar-logo-image">
</div>
            <div class="sidebar-brand">
                <strong>InternTrack</strong>
                <small>Student Intern</small>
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

        <nav class="sidebar-nav" aria-label="Student navigation">

            <a href="dashboard.php" title="Dashboard">
                <span class="nav-icon">🏠</span>
                <span class="nav-text">Dashboard</span>
            </a>

           

            <a href="tasks.php" title="My Tasks">
                <span class="nav-icon">📝</span>
                <span class="nav-text">My Tasks</span>
                <span
                    class="sidebar-badge"
                    id="tasks-badge"
                    hidden
                ></span>
            </a>

            <a href="attendance.php" title="Attendance">
                <span class="nav-icon">🕒</span>
                <span class="nav-text">Attendance</span>
            </a>

            <a href="progress.php" title="My Progress">
                <span class="nav-icon">📈</span>
                <span class="nav-text">My Progress</span>
            </a>

            <a href="evaluation.php" title="Evaluations">
                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluations</span>
                <span
                    class="sidebar-badge"
                    id="evaluation-badge"
                    hidden
                ></span>
            </a>

        </nav>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <!-- TOP HEADER -->
        <header class="topbar">

            <div>
                <p class="topbar-eyebrow">
                    INTERNTRACK WORKSPACE
                </p>

                <h1>My Profile</h1>

                <p class="topbar-subtitle">
                    View and manage your personal information.
                </p>
            </div>

            <!-- PROFILE DROPDOWN -->
            <div class="profile-wrapper">

                <button
                    type="button"
                    class="profile-button"
                    id="profileToggle"
                    aria-expanded="false"
                    aria-controls="profileDropdown"
                >
                    <span class="profile-avatar">
    <?php if (hasProfilePhoto($student['profile_photo'])): ?>

        <img src="../auth/profile_image.php"
             alt="Profile photo"
             class="profile-avatar-image">

    <?php else: ?>

        <?= e($initials) ?>

    <?php endif; ?>
</span>

                    <span class="profile-details">
                        <strong><?= e($studentName) ?></strong>
                        <small>
                            Student Intern · <?= e($student['school_id']) ?>
                        </small>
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

                    <a
                        href="notifications.php"
                        id="notification-link"
                    >
                        <span>🔔 Notifications</span>

                        <span
                            class="sidebar-badge"
                            id="notifications-badge"
                            hidden
                        ></span>
                    </a>

                    <a href="profile.php">
                        👤 My Profile
                    </a>

                    <button
                        type="button"
                        id="darkModeToggle"
                    >
                        🌙 Dark Mode
                    </button>

                    <div class="dropdown-divider"></div>

                    <a href="../auth/logout.php">
                        ↪ Sign Out
                    </a>

                </div>
            </div>

        </header>

        <!-- DASHBOARD CONTENT -->
        <div class="dashboard-content">
          

    <!-- PROFILE BANNER -->
<div class="profile-cover-banner">

    <div class="profile-banner-icon">
        <svg width="36" height="36"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.8"
             stroke-linecap="round"
             stroke-linejoin="round">

            <circle cx="12" cy="8" r="4"/>
            <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>

        </svg>
    </div>

    <div class="profile-banner-text">

        <h2>My Profile</h2>

        <p>
            Keep your personal and internship information up to date.
        </p>

    </div>

    <div class="profile-banner-decoration" aria-hidden="true">

        <svg width="130" height="130"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="0.9"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="3" y="3" width="18" height="18" rx="3"/>
            <circle cx="12" cy="9" r="3"/>
            <path d="M6 18a6 6 0 0 1 12 0"/>

        </svg>

    </div>

</div>

    <section class="profile-cover-card">

    <div class="profile-cover-body">

      <div class="profile-large-avatar"
     id="profilePhotoPreview"
     data-initials="<?= e($initials) ?>">

    <?php if (hasProfilePhoto($student['profile_photo'])): ?>

        <img src="../auth/profile_image.php"
             alt="Profile photo"
             class="profile-avatar-image">

    <?php else: ?>

        <?= e($initials) ?>

    <?php endif; ?>

</div>

        <div class="profile-cover-info">

            <h2><?= e($student['full_name']) ?></h2>

            <p>
                <?= e($student['program']) ?>
                · Year <?= e($student['year_level']) ?>
            </p>

            <span class="profile-role-label">
                Student Intern
            </span>

        </div>

        <?php if (!$editMode && !$error): ?>

    <a href="profile.php?edit=1#contactInformation"
       class="profile-edit-button">

                <svg width="18" height="18"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <path d="m16 3 5 5L8 21H3v-5Z"/>
                    <path d="m13 6 5 5"/>
                </svg>

                Edit Profile

            </a>

        <?php endif; ?>

    </div>

</section>

          
           

            <!-- SUCCESS MESSAGE -->
            <?php if ($success): ?>
                <div class="profile-alert success">
                    <?= e($success) ?>
                </div>
            <?php endif; ?>

            <!-- ERROR MESSAGE -->
            <?php if ($error): ?>
                <div class="profile-alert error">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

           <!-- STUDENT INFORMATION -->
<section class="profile-info-card">

    <h2 class="profile-section-heading">

        <span class="profile-heading-icon">
            <svg width="22" height="22"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">
                <circle cx="12" cy="8" r="4"/>
                <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
            </svg>
        </span>

        Student Information

    </h2>

    <div class="profile-info-grid">

        <!-- Student ID -->
        <div class="profile-info-item">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <rect x="2" y="4" width="20"
                          height="16" rx="3"/>
                    <circle cx="8" cy="10" r="2"/>
                    <path d="M4 16a4 4 0 0 1 8 0M15 9h4M15 13h4"/>
                </svg>
            </span>

            <div class="profile-info-text">
                <span>Student ID</span>
                <strong><?= e($student['school_id']) ?></strong>
            </div>

        </div>

        <!-- Full Name -->
        <div class="profile-info-item">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
                </svg>
            </span>

            <div class="profile-info-text">
                <span>Full Name</span>
                <strong><?= e($student['full_name']) ?></strong>
            </div>

        </div>

        <!-- Email Address -->
        <div class="profile-info-item">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <rect x="2" y="4" width="20"
                          height="16" rx="3"/>
                    <path d="m2 7 10 6 10-6"/>
                </svg>
            </span>

            <div class="profile-info-text">
                <span>Email Address</span>
                <strong><?= e($student['email']) ?></strong>
            </div>

        </div>

        <!-- Program -->
        <div class="profile-info-item">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <path d="m2 9 10-5 10 5-10 5Z"/>
                    <path d="M6 11v6c4 3 8 3 12 0v-6M22 9v8"/>
                </svg>
            </span>

            <div class="profile-info-text">
                <span>Program</span>
                <strong><?= e($student['program']) ?></strong>
            </div>

        </div>

        <!-- Year Level -->
        <div class="profile-info-item profile-full-width">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <path d="M12 7v14M12 7C9 4 5 4 2 5v14c4-1 7 0 10 2 3-2 6-3 10-2V5c-3-1-7-1-10 2Z"/>
                </svg>
            </span>

            <div class="profile-info-text">
                <span>Year Level</span>
                <strong>Year <?= e($student['year_level']) ?></strong>
            </div>

        </div>

    </div>

</section>


           <!-- CONTACT INFORMATION -->
<section class="profile-info-card" id="contactInformation">

    <h2 class="profile-section-heading">

        <span class="profile-heading-icon">
            <svg width="22" height="22"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">
                <rect x="3" y="3" width="18"
                      height="18" rx="3"/>
                <circle cx="12" cy="9" r="3"/>
                <path d="M6 18a6 6 0 0 1 12 0"/>
            </svg>
        </span>

        Contact Information

    </h2>

    <?php if ($editMode || $error): ?>

       <form method="POST"
      action="profile.php"
      enctype="multipart/form-data"
      class="profile-edit-form">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['csrf_token']) ?>">

            <div class="profile-form-description">
    Update your profile photo, contact number,
    and address below.
</div>

<!-- Profile Photo -->
<div class="profile-form-group">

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

    <?php if (hasProfilePhoto($student['profile_photo'])): ?>

        <label class="profile-remove-photo">
            <input type="checkbox"
                   id="removePhoto"
                   name="remove_photo"
                   value="1">

            Remove current profile photo
        </label>

    <?php endif; ?>

</div>

            <!-- Contact Number -->
            <div class="profile-form-group">

                <label for="contactNumber">

                    <svg width="18" height="18"
                         viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="1.8"
                         stroke-linecap="round"
                         stroke-linejoin="round">
                        <path d="M5 3h4l2 5-3 2a15 15 0 0 0 6 6l2-3 5 2v4c0 2-2 3-4 2C9 19 5 15 3 7c-1-2 0-4 2-4Z"/>
                    </svg>

                    Contact Number

                </label>

                <input type="tel"
                       id="contactNumber"
                       name="contact_number"
                       maxlength="20"
                       placeholder="Enter your contact number"
                       value="<?= e($student['contact_number'] ?? '') ?>">

            </div>

            <!-- Address -->
            <div class="profile-form-group">

                <label for="studentAddress">

                    <svg width="18" height="18"
                         viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="1.8"
                         stroke-linecap="round"
                         stroke-linejoin="round">
                        <path d="M20 10c0 6-8 11-8 11S4 16 4 10a8 8 0 0 1 16 0Z"/>
                        <circle cx="12" cy="10" r="3"/>
                    </svg>

                    Address

                </label>

                <textarea id="studentAddress"
                          name="address"
                          rows="4"
                          maxlength="1000"
                          placeholder="Enter your complete address"><?= e($student['address'] ?? '') ?></textarea>

            </div>

            <div class="profile-form-actions">

                <a href="profile.php"
                   class="profile-cancel-button">
                    Cancel
                </a>

                <button type="submit"
                        class="profile-save-button">

                    <svg width="18" height="18"
                         viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="2"
                         stroke-linecap="round"
                         stroke-linejoin="round">
                        <path d="m5 12 4 4L19 6"/>
                    </svg>

                    Save Changes

                </button>

            </div>

        </form>

    <?php else: ?>

        <div class="profile-info-grid">

            <!-- Contact Number -->
            <div class="profile-info-item">

                <span class="profile-info-icon">

                    <svg width="24" height="24"
                         viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="1.8"
                         stroke-linecap="round"
                         stroke-linejoin="round">
                        <path d="M5 3h4l2 5-3 2a15 15 0 0 0 6 6l2-3 5 2v4c0 2-2 3-4 2C9 19 5 15 3 7c-1-2 0-4 2-4Z"/>
                    </svg>

                </span>

                <div class="profile-info-text">

                    <span>Contact Number</span>

                    <strong>
                        <?= e($student['contact_number'] ?: 'Not provided') ?>
                    </strong>

                </div>

            </div>

            <!-- Address -->
            <div class="profile-info-item">

                <span class="profile-info-icon">

                    <svg width="24" height="24"
                         viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="1.8"
                         stroke-linecap="round"
                         stroke-linejoin="round">
                        <path d="M20 10c0 6-8 11-8 11S4 16 4 10a8 8 0 0 1 16 0Z"/>
                        <circle cx="12" cy="10" r="3"/>
                    </svg>

                </span>

                <div class="profile-info-text">

                    <span>Address</span>

                    <strong>
                        <?= e($student['address'] ?: 'Not provided') ?>
                    </strong>

                </div>

            </div>

        </div>

    <?php endif; ?>

</section>
                            


            <!-- INTERNSHIP INFORMATION -->
<section class="profile-info-card">

    <h2 class="profile-section-heading">

        <span class="profile-heading-icon">
            <svg width="22" height="22"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">
                <rect x="3" y="7" width="18"
                      height="14" rx="2"/>
                <path d="M8 7V3h8v4M3 12h18M10 12v3h4v-3"/>
            </svg>
        </span>

        Internship Information

    </h2>

    <div class="profile-internship-grid">

        <!-- Assigned Company -->
        <div class="profile-info-item">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <rect x="4" y="3" width="16"
                          height="18" rx="2"/>
                    <path d="M8 7h2M14 7h2M8 11h2M14 11h2M8 15h2M14 15h2M10 21v-3h4v3"/>
                </svg>
            </span>

            <div class="profile-info-text">

                <span>Assigned Company</span>

                <strong>
                    <?= e($assignment['company_name'] ?? 'Not yet assigned') ?>
                </strong>

            </div>

        </div>

        <!-- Supervisor -->
        <div class="profile-info-item">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <circle cx="10" cy="7" r="4"/>
                    <path d="M2 21v-2a8 8 0 0 1 13-6M16 17l2 2 4-4"/>
                </svg>
            </span>

            <div class="profile-info-text">

                <span>Supervisor</span>

                <strong>
                    <?= e($assignment['supervisor_name'] ?? 'Not yet assigned') ?>
                </strong>

            </div>

        </div>

        <!-- Internship Status -->
        <div class="profile-info-item">

            <span class="profile-info-icon">
                <svg width="24" height="24"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="m8 12 3 3 5-6"/>
                </svg>
            </span>

            <div class="profile-info-text">

                <span>Internship Status</span>

                <strong class="profile-internship-status">

                    <?= e(ucfirst($assignment['status'] ?? 'pending')) ?>

                </strong>

            </div>

        </div>

    </div>

</section>

        </div>

        <!-- FOOTER -->
        <footer class="dashboard-footer">
            <span class="footer-left"><strong>InternTrack</strong> · Internship Management and Monitoring System</span>
<span class="footer-right">DOrSU · BS Information Technology</span>
        </footer>

    </main>
</div>

<!-- SHARED STUDENT JAVASCRIPT -->
<script src="../assets/js/student.js?v=6"></script>
<script src="../assets/js/profile-photo.js?v=1"></script>

</body>
</html>
