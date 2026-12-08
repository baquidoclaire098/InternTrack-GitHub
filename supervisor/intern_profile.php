<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';
date_default_timezone_set('Asia/Manila');

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'supervisor') {
    header('Location: ../auth/login.php');
    exit;
}
$db = $pdo ?? $conn ?? null;
if (!$db instanceof PDO) {
    exit('Database connection error.');
}
function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function showValue($value) {
    return ($value === null || $value === '') ? 'Not provided' : e($value);
}
function hoursText($hours) {
    return number_format((float)$hours, 2) . ' hours';
}

$assignmentId = filter_input(INPUT_GET, 'assignment_id', FILTER_VALIDATE_INT);
$supervisorUserId = (int)$_SESSION['user_id'];

$supervisorName = $_SESSION['full_name'] ?? 'Supervisor';

$nameParts = preg_split('/\s+/', trim($supervisorName));
$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

$intern = null;
$assignedInterns = [];
$summaryError = '';
$verifiedHours = 0.0;
$attendanceDays = 0;
$pendingTasks = 0;
$inProgressTasks = 0;
$completedTasks = 0;
$evaluation = null;

try {
    // Only active assignments owned by the logged-in supervisor are selectable.
    $stmt = $db->prepare("SELECT ia.assignment_id, s.school_id, u.full_name
        FROM internship_assignments ia
        JOIN students s ON s.student_id = ia.student_id
        JOIN users u ON u.user_id = s.user_id
        JOIN supervisors sup ON sup.supervisor_id = ia.supervisor_id
        WHERE sup.user_id = ? AND ia.status = 'active'
        ORDER BY u.full_name");
    $stmt->execute([$supervisorUserId]);
    $assignedInterns = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // The sidebar can open this page without an ID; show a selector instead of an error.
    if ($assignmentId) {
        $stmt = $db->prepare("SELECT ia.assignment_id, ia.student_id, ia.start_date,
            ia.end_date, ia.required_hours, ia.status,
            s.school_id, s.program, s.year_level, s.contact_number, s.address,
            u.full_name, u.email, c.company_name, su.full_name AS supervisor_name
            FROM internship_assignments ia
            JOIN students s ON s.student_id = ia.student_id
            JOIN users u ON u.user_id = s.user_id
            JOIN companies c ON c.company_id = ia.company_id
            JOIN supervisors sup ON sup.supervisor_id = ia.supervisor_id
            JOIN users su ON su.user_id = sup.user_id
            WHERE ia.assignment_id = ? AND sup.user_id = ? AND ia.status = 'active'
            LIMIT 1");
        $stmt->execute([$assignmentId, $supervisorUserId]);
        $intern = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$intern) {
            http_response_code(404);
        }

        // Mark assignment as viewed only if it belongs to this supervisor
if ($intern) {
    $stmt = $db->prepare("
        INSERT IGNORE INTO supervisor_assignment_views
            (assignment_id, supervisor_id)
        SELECT
            ia.assignment_id,
            ia.supervisor_id
        FROM internship_assignments ia
        INNER JOIN supervisors sup
            ON sup.supervisor_id = ia.supervisor_id
        WHERE ia.assignment_id = ?
          AND sup.user_id = ?
          AND ia.status = 'active'
    ");

    $stmt->execute([
        $assignmentId,
        $supervisorUserId
    ]);
}
    }

    if ($intern) {
        // Carry over verified hours from all of this student's assignments.
        // Records remain attached to their original assignments after transfer.
        $stmt = $db->prepare("SELECT COALESCE(SUM(a.rendered_hours), 0) AS total_hours,
            COUNT(*) AS total_days
            FROM attendance a
            JOIN internship_assignments ia ON ia.assignment_id = a.assignment_id
            WHERE ia.student_id = ? AND a.status = 'verified'");
        $stmt->execute([(int)$intern['student_id']]);
        $attendanceSummary = $stmt->fetch(PDO::FETCH_ASSOC);
        $verifiedHours = (float)$attendanceSummary['total_hours'];
        $attendanceDays = (int)$attendanceSummary['total_days'];

        $stmt = $db->prepare("SELECT status, COUNT(*) AS total
            FROM tasks WHERE assignment_id = ? GROUP BY status");
        $stmt->execute([$assignmentId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['status'] === 'pending') $pendingTasks = (int)$row['total'];
            if ($row['status'] === 'in-progress') $inProgressTasks = (int)$row['total'];
            if ($row['status'] === 'completed') $completedTasks = (int)$row['total'];
        }

        $stmt = $db->prepare("SELECT overall_rating, feedback, created_at
            FROM evaluations WHERE assignment_id = ?
            ORDER BY created_at DESC, evaluation_id DESC LIMIT 1");
        $stmt->execute([$assignmentId]);
        $evaluation = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (Throwable $exception) {
    error_log('Intern Profile Error: ' . $exception->getMessage());
    $summaryError = 'Unable to load some intern information. Please check the server error log.';
}

// Default unread notification counts
$unreadInternCount = 0;
$unreadSubmissionCount = 0;

try {
    // Count unread assigned interns
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM internship_assignments ia
        INNER JOIN supervisors sup
            ON sup.supervisor_id = ia.supervisor_id
        LEFT JOIN supervisor_assignment_views sav
            ON sav.assignment_id = ia.assignment_id
            AND sav.supervisor_id = ia.supervisor_id
        WHERE sup.user_id = ?
          AND ia.status = 'active'
          AND sav.view_id IS NULL
    ");

    $stmt->execute([$supervisorUserId]);
    $unreadInternCount = (int) $stmt->fetchColumn();

    // Count unread student submissions
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM task_submissions ts
        INNER JOIN tasks t
            ON t.task_id = ts.task_id
        INNER JOIN internship_assignments ia
            ON ia.assignment_id = t.assignment_id
        INNER JOIN supervisors sup
            ON sup.supervisor_id = ia.supervisor_id
        LEFT JOIN supervisor_submission_views ssv
            ON ssv.submission_id = ts.submission_id
            AND ssv.supervisor_id = ia.supervisor_id
        WHERE sup.user_id = ?
          AND ssv.view_id IS NULL
    ");

    $stmt->execute([$supervisorUserId]);
    $unreadSubmissionCount = (int) $stmt->fetchColumn();

} catch (Throwable $exception) {
    error_log('Supervisor Badge Error: ' . $exception->getMessage());
}


$requiredHours = $intern ? (float)$intern['required_hours'] : 0.0;
$progress = $requiredHours > 0 ? min(100, max(0, ($verifiedHours / $requiredHours) * 100)) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Intern Profile | Internship System</title>

<link rel="stylesheet" href="../assets/css/supervisor/supervisor.css?v=9">

<link rel="stylesheet" href="../assets/css/supervisor/intern_profile.css?v=3">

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

            <a href="attendance_verification.php" title="Attendance Verification">
                <span class="nav-icon">🕒</span>
                <span class="nav-text">Attendance Verification</span>
            </a>

            <a href="evaluation_feedback.php" title="Evaluation & Feedback">
                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluation &amp; Feedback</span>
            </a>

            

        </nav>

    </aside>

<main class="main-content">

    <header class="topbar">

        <div>
            <h1>Intern Profile</h1>

            <p class="topbar-subtitle">
                View student internship information and progress.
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

          <a href="notifications.php" id="notification-link">

    <span>🔔 Notifications</span>

    <span
        class="dropdown-notification-badge"
        id="notifications-badge"
        hidden
    ></span>

</a>
                <a href="profile.php">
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

    <div class="profile-main">


    <?php if ($summaryError): ?><div class="alert"><?= e($summaryError) ?></div><?php endif; ?>
    <a class="back-link" href="assigned_interns.php">&larr; Back to Assigned Interns</a>

    <?php if (!$assignmentId): ?>
        <section class="profile-card">
            <h2>Select an Intern</h2>
            <?php if (!$assignedInterns): ?>
                <p>No active interns assigned to your account yet.</p>
            <?php else: ?>
                <form method="GET">
                    <label for="assignment_id">Assigned Student</label>
                    <p><select id="assignment_id" name="assignment_id" required>
                        <option value="">-- Select Student --</option>
                        <?php foreach ($assignedInterns as $option): ?>
                            <option value="<?= (int)$option['assignment_id'] ?>"><?= e($option['full_name']) ?> (<?= e($option['school_id']) ?>)</option>
                        <?php endforeach; ?>
                    </select></p>
                    <button type="submit">View Profile</button>
                </form>
            <?php endif; ?>
        </section>
    <?php elseif (!$intern): ?>
        <section class="profile-card"><p>Intern profile not found or access denied. Select an intern from <a href="assigned_interns.php">Assigned Interns</a>.</p></section>
 <?php else: ?>

    <?php
    $internInitials = '';

    $internNameParts = preg_split(
        '/\s+/',
        trim($intern['full_name'])
    );

    foreach (array_slice($internNameParts, 0, 2) as $part) {
        $internInitials .= strtoupper(substr($part, 0, 1));
    }
    ?>

    <!-- STUDENT PROFILE BANNER -->

    <section class="intern-profile-banner">

        <div class="intern-banner-left">

            <div class="intern-avatar">
                <?= e($internInitials) ?>
            </div>

            <div class="intern-banner-details">

                <h2><?= e($intern['full_name']) ?></h2>

                <div class="intern-banner-meta">

                    <span>
                        <?= e($intern['school_id']) ?>
                    </span>

                    <span class="intern-meta-divider">|</span>

                    <span>
                        <?= e($intern['program']) ?>
                        – Year <?= e($intern['year_level']) ?>
                    </span>

                </div>

                <p class="intern-banner-company">
                    <?= e($intern['company_name']) ?>
                </p>

            </div>

        </div>

        <div class="intern-status-badge">

            <span class="intern-status-dot"></span>

            <?= e(ucfirst($intern['status'])) ?> Intern

        </div>

    </section>

   <!-- PERSONAL AND INTERNSHIP INFORMATION -->

<div class="intern-information-grid">

    <section class="profile-card information-card">

        <h2 class="profile-section-title">

            <svg viewBox="0 0 24 24"
                 width="24" height="24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <circle cx="12" cy="7" r="4"/>
                <path d="M4 21v-2a8 8 0 0 1 16 0v2z"/>

            </svg>

            Personal Information

        </h2>
            <div class="profile-grid">
                <?php foreach ([
                    'Full Name' => 'full_name', 'Student ID' => 'school_id',
                    'Email' => 'email', 'Contact Number' => 'contact_number',
                    'Program' => 'program', 'Year Level' => 'year_level',
                    'Address' => 'address'
                ] as $label => $field): ?>
                    <div class="profile-field"><strong><?= e($label) ?></strong><span><?= showValue($intern[$field]) ?></span></div>
                <?php endforeach; ?>
            </div>
        </section>
      <section class="profile-card information-card">

    <h2 class="profile-section-title">

        <svg viewBox="0 0 24 24"
             width="24" height="24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.8"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="3" y="7"
                  width="18" height="14" rx="2"/>

            <path d="M8 7V4h8v3"/>
            <path d="M3 13h18"/>

        </svg>

        Internship Information

    </h2>
            <div class="profile-grid">
                <?php foreach ([
                    'Company' => 'company_name', 'Supervisor' => 'supervisor_name',
                    'Start Date' => 'start_date', 'End Date' => 'end_date',
                    'Internship Status' => 'status'
                ] as $label => $field): ?>
                    <div class="profile-field"><strong><?= e($label) ?></strong><span><?= showValue($intern[$field]) ?></span></div>
                <?php endforeach; ?>
                <div class="profile-field"><strong>Required Hours</strong><span><?= hoursText($requiredHours) ?></span></div>
            </div>
       </section>

</div>

<!-- INTERNSHIP PROGRESS -->

<section class="profile-card internship-progress-card">

    <h2 class="profile-section-title">

        <svg viewBox="0 0 24 24"
             width="24" height="24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.8"
             stroke-linecap="round"
             stroke-linejoin="round">

            <path d="M3 3v18h18"/>
            <path d="m7 14 5-5 4 4 5-7"/>
            <path d="M17 6h4v4"/>

        </svg>

        Internship Progress

    </h2>

    <div class="stats internship-progress-stats">
                <div class="stat"><strong>Required Hours</strong><span><?= number_format($requiredHours, 2) ?></span></div>
                <div class="stat"><strong>Verified Rendered Hours</strong><span><?= number_format($verifiedHours, 2) ?></span></div>
                <div class="stat"><strong>Verified Attendance Records</strong><span><?= $attendanceDays ?></span></div>
                <div class="stat"><strong>Progress</strong><span><?= number_format($progress, 1) ?>%</span></div>
            </div>
            <div class="progress-label">

    <strong>Overall Internship Progress</strong>

    <span><?= number_format($progress, 1) ?>%</span>

</div>
            <div class="progress-track" role="progressbar" aria-valuenow="<?= (int)$progress ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Internship progress">
                <div class="progress-fill"
     style="width: <?= number_format($progress, 2, '.', '') ?>%">
</div>

</div>

<p class="muted progress-note">
    ⓘ Verified hours include previous assignments
    after a transfer.
</p>
        </section>
      <section class="profile-card task-summary-card">

    <h2 class="profile-section-title">

        <svg viewBox="0 0 24 24"
             width="24" height="24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.8"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="5" y="4"
                  width="14" height="18" rx="2"/>

            <rect x="9" y="2"
                  width="6" height="4" rx="1"/>

            <path d="m8 11 2 2 5-5"/>
            <path d="M8 17h8"/>

        </svg>

        Task Summary (Current Assignment)

    </h2>

    <div class="stats task-summary-stats">
               <div class="stat task-pending">
    <strong>Pending Tasks</strong>
    <span><?= $pendingTasks ?></span>
</div>

<div class="stat task-in-progress">
    <strong>In-progress Tasks</strong>
    <span><?= $inProgressTasks ?></span>
</div>

<div class="stat task-completed">
    <strong>Completed Tasks</strong>
    <span><?= $completedTasks ?></span>
</div>
            </div>
        </section>
      <section class="profile-card evaluation-summary-card">

    <h2 class="profile-section-title">

        <svg viewBox="0 0 24 24"
             width="24" height="24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.8"
             stroke-linecap="round"
             stroke-linejoin="round">

            <path d="m12 3 2.8 5.7 6.2.9-4.5 4.4
                     1.1 6.2-5.6-3-5.6 3 1.1-6.2
                     L3 9.6l6.2-.9z"/>

        </svg>

        Evaluation Summary (Current Assignment)

    </h2>
            <?php if (!$evaluation): ?>
                <p>No evaluation submitted yet.</p>
            <?php else: ?>
                <div class="profile-grid">
                    <div class="profile-field"><strong>Overall Rating</strong><span><?= showValue($evaluation['overall_rating']) ?></span></div>
                    <div class="profile-field"><strong>Evaluation Date</strong><span><?= showValue($evaluation['created_at']) ?></span></div>
                    <div class="profile-field"><strong>Feedback</strong><span><?= showValue($evaluation['feedback']) ?></span></div>
                </div>
            <?php endif; ?>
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

<script>
async function updateSupervisorBadges() {
    try {
        const response = await fetch(
            'dashboard.php?badge_counts=1',
            { cache: 'no-store' }
        );

        if (!response.ok) {
            return;
        }

        const data = await response.json();

        const internBadge = document.getElementById(
            'assigned-interns-badge'
        );

        const taskBadge = document.getElementById(
            'task-management-badge'
        );

        if (internBadge) {
            const count = Number(data.interns) || 0;

            internBadge.textContent = count > 0 ? count : '';
            internBadge.hidden = count === 0;
        }

        if (taskBadge) {
            const count = Number(data.submissions) || 0;

            taskBadge.textContent = count > 0 ? count : '';
            taskBadge.hidden = count === 0;
        }

    } catch (error) {
        console.error('Badge update failed:', error);
    }
}

// Update immediately when the page loads
updateSupervisorBadges();

// Automatically check every 10 seconds
setInterval(updateSupervisorBadges, 10000);
</script>

<script src="../assets/js/supervisor.js?v=3"></script>

</body>
</html>
