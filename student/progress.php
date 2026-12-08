
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once '../config/profile_photo.php';

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: ../auth/login.php');
    exit;
}

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    exit('Database connection error.');
}

$userId = (int) $_SESSION['user_id'];

function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Get student profile
$stmt = $db->prepare("
    SELECT
        s.student_id,
        s.school_id,
        s.program,
        u.full_name,
         u.profile_photo
    FROM students s
    INNER JOIN users u
        ON u.user_id = s.user_id
    WHERE s.user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    exit('Student profile not found.');
}

$studentId = (int) $student['student_id'];

// Get current internship assignment
$stmt = $db->prepare("
    SELECT
        ia.assignment_id,
        ia.required_hours,
        ia.start_date,
        ia.end_date,
        ia.status,
        c.company_name
    FROM internship_assignments ia
    INNER JOIN companies c
        ON c.company_id = ia.company_id
    WHERE ia.student_id = ?
      AND ia.status = 'active'
    ORDER BY ia.assignment_id DESC
    LIMIT 1
");

$stmt->execute([$studentId]);
$assignment = $stmt->fetch(PDO::FETCH_ASSOC);

$requiredHours = 0;
$renderedHours = 0;
$remainingHours = 0;
$progressPercentage = 0;
$totalTasks = 0;
$completedTasks = 0;
$pendingTasks = 0;

// Only active assignments unlock progress details.
if ($assignment) {
    $assignmentId = (int) $assignment['assignment_id'];
    $requiredHours = (float) $assignment['required_hours'];

    // Only verified attendance counts
   // Count verified hours from current and previous assignments
$stmt = $db->prepare("
    SELECT
        COALESCE(SUM(a.rendered_hours), 0)
    FROM attendance a
    INNER JOIN internship_assignments ia
        ON a.assignment_id = ia.assignment_id
    WHERE ia.student_id = ?
      AND ia.status IN (
          'active',
          'transferred',
          'completed'
      )
      AND a.status = 'verified'
");

$stmt->execute([$studentId]);
$renderedHours = (float) $stmt->fetchColumn();

    $remainingHours = max(
        0,
        $requiredHours - $renderedHours
    );

    if ($requiredHours > 0) {
        $progressPercentage = min(
            100,
            ($renderedHours / $requiredHours) * 100
        );
    }

    // Count tasks
    $stmt = $db->prepare("
        SELECT
            COUNT(*) AS total_tasks,
            COALESCE(SUM(
                CASE WHEN status = 'completed'
                THEN 1 ELSE 0 END
            ), 0) AS completed_tasks
        FROM tasks
        WHERE assignment_id = ?
    ");

    $stmt->execute([$assignmentId]);
    $taskSummary = $stmt->fetch(PDO::FETCH_ASSOC);

    $totalTasks = (int) $taskSummary['total_tasks'];
    $completedTasks = (int) $taskSummary['completed_tasks'];
    $pendingTasks = max(
        0,
        $totalTasks - $completedTasks
    );
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Progress Tracking</title>

   
<link rel="stylesheet" href="../assets/css/student/student.css?v=26">
<link rel="stylesheet" href="../assets/css/student/student-progress.css?v=2">


</head>

<body>

<?php
$studentName = $student['full_name'] ?? 'Student Intern';
$schoolId = $student['school_id'] ?? '';

$nameParts = preg_split('/\s+/', trim($studentName));
$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}
?>

<div class="dashboard-layout" id="dashboardLayout">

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
                <span class="sidebar-badge" id="tasks-badge" hidden></span>
            </a>

            <a href="attendance.php" title="Attendance">
                <span class="nav-icon">🕒</span>
                <span class="nav-text">Attendance</span>
            </a>

            <a href="progress.php" class="active" title="My Progress">
                <span class="nav-icon">📈</span>
                <span class="nav-text">My Progress</span>
            </a>

            <a href="evaluation.php" title="Evaluations">
                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluations</span>
                <span class="sidebar-badge" id="evaluation-badge" hidden></span>
            </a>

        </nav>
    </aside>

    <main class="main-content">

        <header class="topbar">

            <div>
                <p class="topbar-eyebrow">
                    INTERNTRACK WORKSPACE
                </p>

                <h1>My Progress</h1>

                <p class="topbar-subtitle">
                    Monitor your internship hours and task completion.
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

    <?php if (hasProfilePhoto($student['profile_photo'] ?? null)): ?>

        <img src="../auth/profile_image.php"
             alt="Profile photo"
             class="profile-avatar-image">

    <?php else: ?>

        <?= e($initials) ?>

    <?php endif; ?>

</span>

                    <span class="profile-details">
                        <strong><?= e($studentName) ?></strong>
                        <small>Student Intern · <?= e($schoolId) ?></small>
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
                            class="sidebar-badge"
                            id="notifications-badge"
                            hidden
                        ></span>
                    </a>

                    <a href="profile.php">👤 My Profile</a>

                    <button type="button" id="darkModeToggle">
                        🌙 Dark Mode
                    </button>

                    <div class="dropdown-divider"></div>

                    <a href="../auth/logout.php">↪ Sign Out</a>
                </div>

            </div>
        </header>

        <div class="dashboard-content">
            <div class="progress-page">

               <div class="progress-banner">

    <div class="progress-banner-icon">
        <svg viewBox="0 0 24 24" fill="currentColor">
            <rect x="3" y="12" width="5" height="9" rx="1"/>
            <rect x="10" y="3" width="5" height="18" rx="1"/>
            <rect x="17" y="8" width="5" height="13" rx="1"/>
        </svg>
    </div>

    <div class="progress-banner-text">
        <h1>Every Hour Counts!</h1>

        <p>
            Every step brings you closer to completing your internship.
        </p>
    </div>

    <div class="progress-banner-decoration" aria-hidden="true">

        <svg viewBox="0 0 100 100" fill="none"
             stroke="currentColor" stroke-width="4"
             stroke-linecap="round" stroke-linejoin="round">

            <rect x="15" y="15" width="55" height="75" rx="7"/>
            <rect x="28" y="7" width="29" height="17" rx="5"/>

            <path d="m25 36 5 5 9-10M45 36h14"/>
            <path d="m25 52 5 5 9-10M45 52h14"/>
            <path d="m25 68 5 5 9-10M45 68h10"/>

            <circle cx="76" cy="76" r="20" fill="#fff0e4"/>
            <path d="M76 64v12l8 5"/>

        </svg>

    </div>

</div>

                <!-- Existing progress content continues below -->


    <?php if (!$assignment): ?>

        <section class="card waiting-card">
            <div class="waiting-icon">⏳</div>
            <h2>Waiting for Internship Assignment</h2>
            <p>
                Please wait until your Internship Coordinator assigns
                you to your designated company and internship supervisor.
            </p>
            <p>
                Once your internship assignment is active, you can view
                your rendered hours, internship progress, and task completion.
            </p>
            <span class="waiting-label">Pending Assignment</span>
        </section>

    <?php else: ?>

        <section class="progress-info-card">

    <h2 class="progress-section-heading">

        <span class="progress-heading-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <rect x="3" y="7" width="18" height="14" rx="2"/>
                <path d="M8 7V3h8v4M3 12h18M10 12v3h4v-3"/>
            </svg>
        </span>

        Internship Information

    </h2>

    <div class="progress-info-grid">

        <!-- Student Name -->
        <div class="progress-info-item">

            <span class="progress-info-icon">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
                </svg>
            </span>

            <div>
                <p>Student Name</p>
                <strong><?= e($student['full_name']) ?></strong>
            </div>

        </div>

        <!-- Student ID -->
        <div class="progress-info-item">

            <span class="progress-info-icon">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <rect x="3" y="5" width="18" height="14" rx="2"/>
                    <circle cx="8" cy="10" r="2"/>
                    <path d="M5 16c0-4 6-4 6 0M14 9h4M14 13h4"/>
                </svg>
            </span>

            <div>
                <p>Student ID</p>
                <strong><?= e($student['school_id']) ?></strong>
            </div>

        </div>

        <!-- Company -->
        <div class="progress-info-item">

            <span class="progress-info-icon">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <rect x="5" y="3" width="14" height="18" rx="2"/>
                    <path d="M9 7h1M14 7h1M9 11h1M14 11h1M10 21v-6h4v6"/>
                </svg>
            </span>

            <div>
                <p>Company</p>
                <strong><?= e($assignment['company_name']) ?></strong>
            </div>

        </div>

        <!-- Start Date -->
        <div class="progress-info-item">

            <span class="progress-info-icon">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <rect x="3" y="5" width="18" height="16" rx="2"/>
                    <path d="M8 3v4M16 3v4M3 10h18"/>
                </svg>
            </span>

            <div>
                <p>Start Date</p>
                <strong><?= e($assignment['start_date']) ?></strong>
            </div>

        </div>

        <!-- End Date -->
        <div class="progress-info-item">

            <span class="progress-info-icon">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <rect x="3" y="5" width="18" height="16" rx="2"/>
                    <path d="M8 3v4M16 3v4M3 10h18"/>
                    <path d="m8 15 3 3 5-5"/>
                </svg>
            </span>

            <div>
                <p>End Date</p>
                <strong>
                    <?= e($assignment['end_date'] ?: 'Not set') ?>
                </strong>
            </div>

        </div>

        <!-- Status -->
        <div class="progress-info-item">

            <span class="progress-info-icon">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="m8 12 3 3 5-6"/>
                </svg>
            </span>

            <div>
                <p>Status</p>
                <strong class="progress-assignment-status">
                    <?= e(ucfirst($assignment['status'])) ?>
                </strong>
            </div>

        </div>

    </div>

</section>

        <div class="progress-summary-grid">

    <!-- Required Hours -->
    <div class="progress-summary-card">

        <span class="progress-summary-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 7v5l3 2"/>
            </svg>
        </span>

        <p>Required Hours</p>

        <h2><?= number_format($requiredHours, 2) ?></h2>

        <small>Total internship hours</small>

    </div>

    <!-- Rendered Hours -->
    <div class="progress-summary-card">

        <span class="progress-summary-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="9"/>
                <path d="m8 12 3 3 5-6"/>
            </svg>
        </span>

        <p>Rendered Hours</p>

        <h2><?= number_format($renderedHours, 2) ?></h2>

        <small>Verified internship hours</small>

    </div>

    <!-- Remaining Hours -->
    <div class="progress-summary-card">

        <span class="progress-summary-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 3h12M6 21h12"/>
                <path d="M7 3v4l5 5-5 5v4"/>
                <path d="M17 3v4l-5 5 5 5v4"/>
            </svg>
        </span>

        <p>Remaining Hours</p>

        <h2><?= number_format($remainingHours, 2) ?></h2>

        <small>Hours left to complete</small>

    </div>

    <!-- Progress -->
    <div class="progress-summary-card">

        <span class="progress-summary-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="m3 17 6-6 4 4 8-10"/>
                <path d="M15 5h6v6"/>
            </svg>
        </span>

        <p>Progress</p>

        <h2><?= number_format($progressPercentage, 1) ?>%</h2>

        <small>Overall hours completion</small>

    </div>

</div>

<section class="hours-progress-card">

    <h2 class="progress-section-heading">

        <span class="progress-heading-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 7v5l4 2"/>
            </svg>
        </span>

        Internship Hours Progress

    </h2>

    <div class="hours-progress-label">

        <div>
            <strong>
                <?= number_format($renderedHours, 2) ?>
            </strong>
            <span>hours completed</span>
        </div>

        <span class="hours-progress-percentage">
            <?= number_format($progressPercentage, 1) ?>%
        </span>

    </div>

    <progress
        class="hours-progress-bar"
        value="<?= e($progressPercentage) ?>"
        max="100"
        aria-label="Internship hours completion">
    </progress>

    <div class="hours-progress-footer">

        <span>
            Required:
            <strong>
                <?= number_format($requiredHours, 2) ?> hours
            </strong>
        </span>

        <span>
            Remaining:
            <strong>
                <?= number_format($remainingHours, 2) ?> hours
            </strong>
        </span>

    </div>

</section>
           
<?php
$taskPercentage = $totalTasks > 0
    ? ($completedTasks / $totalTasks) * 100
    : 0;
?>

<section class="task-progress-card">

    <h2 class="progress-section-heading">

        <span class="progress-heading-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <rect x="4" y="4" width="16" height="18" rx="2"/>
                <path d="m7 10 2 2 4-4M15 10h2"/>
                <path d="m7 17 2 2 4-4M15 17h2"/>
            </svg>
        </span>

        Task Progress

    </h2>

    <div class="task-progress-content">

        <!-- Circular Progress -->
        <div class="task-progress-chart">

            <svg class="task-progress-circle"
                 viewBox="0 0 120 120"
                 role="img"
                 aria-label="Task completion: <?= number_format($taskPercentage, 1) ?>%">

                <circle
                    class="task-circle-track"
                    cx="60" cy="60" r="48"
                    fill="none"
                    stroke-width="12"
                />

                <circle
                    class="task-circle-fill"
                    cx="60" cy="60" r="48"
                    fill="none"
                    stroke-width="12"
                    pathLength="100"
                    stroke-dasharray="<?= e($taskPercentage) ?> 100"
                    transform="rotate(-90 60 60)"
                />

            </svg>

            <div class="task-chart-label">
                <strong>
                    <?= number_format($taskPercentage, 1) ?>%
                </strong>
                <span>Completed</span>
            </div>

        </div>

        <!-- Task Statistics -->
        <div class="task-progress-stats">

            <div class="task-stat-row">
                <span class="task-stat-dot total-dot"></span>
                <span>Total Assigned Tasks</span>
                <strong><?= $totalTasks ?></strong>
            </div>

            <div class="task-stat-row">
                <span class="task-stat-dot completed-dot"></span>
                <span>Completed Tasks</span>
                <strong><?= $completedTasks ?></strong>
            </div>

            <div class="task-stat-row">
                <span class="task-stat-dot pending-dot"></span>
                <span>Not Yet Completed</span>
                <strong><?= $pendingTasks ?></strong>
            </div>

        </div>

    </div>

</section>

   <?php endif; ?>

            </div>

            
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
document.addEventListener('DOMContentLoaded', function () {

    async function refreshSidebarBadges() {
        try {
            const response = await fetch(
                'dashboard.php?badge_counts=1',
                {
                    credentials: 'same-origin',
                    cache: 'no-store'
                }
            );

            if (!response.ok) return;

            const counts = await response.json();

            const badges = {
                'tasks-badge': counts.tasks,
                'evaluation-badge': counts.evaluations,
                'notifications-badge': counts.notifications
            };

            for (const [id, value] of Object.entries(badges)) {
                const badge = document.getElementById(id);

                if (!badge) continue;

                const count = Number(value) || 0;

                badge.textContent = count > 0 ? count : '';
                badge.hidden = count <= 0;
            }

        } catch (error) {
            console.error('Badge update failed:', error);
        }
    }

    refreshSidebarBadges();
    setInterval(refreshSidebarBadges, 10000);

});
</script>

<script src="../assets/js/student.js?v=21"></script>

</body>
</html>
