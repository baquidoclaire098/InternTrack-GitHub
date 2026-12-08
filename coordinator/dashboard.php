
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';
date_default_timezone_set('Asia/Manila');

// COORDINATOR PROFILE INFORMATION

$coordinatorName = $_SESSION['full_name'] ?? 'Coordinator';

$nameParts = preg_split('/\s+/', trim($coordinatorName));

$initials = '';

foreach ($nameParts as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

$initials = substr($initials, 0, 2);

if (empty($initials)) {
    $initials = 'CO';
}

// Only coordinators can access this page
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
    exit('Database connection error: PDO connection not found.');
}

// Retrieve coordinator profile photo
$userId = (int) $_SESSION['user_id'];

$stmt = $db->prepare("
    SELECT profile_photo
    FROM users
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);

$profilePhoto = $stmt->fetchColumn() ?: null;

// Get unread notification count
$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM notifications
    WHERE user_id = ?
      AND is_read = 0
");

$stmt->execute([$userId]);

$unreadNotificationCount = (int) $stmt->fetchColumn();

// Return live notification badge count
if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['badge_counts'] ?? '') === '1'
) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    echo json_encode([
        'notifications' => $unreadNotificationCount
    ]);

    exit;
}
// Escape output
function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Default dashboard values
$totalStudents = 0;
$activeInternships = 0;
$totalCompanies = 0;
$completedInternships = 0;
$verifiedAttendance = 0;
$pendingAttendance = 0;
$totalRenderedHours = 0;
$totalEvaluations = 0;

$recentInterns = [];
$progressRecords = [];
$recentEvaluations = [];

$dashboardError = '';

// ============================================
// FETCH DASHBOARD DATA
// ============================================

try {

    // Total registered students
    $totalStudents = (int) $db->query("
        SELECT COUNT(*)
        FROM students
    ")->fetchColumn();

    // Active internship assignments
    $activeInternships = (int) $db->query("
        SELECT COUNT(*)
        FROM internship_assignments
        WHERE status = 'active'
    ")->fetchColumn();

    // Total partner companies
    $totalCompanies = (int) $db->query("
        SELECT COUNT(*)
        FROM companies
    ")->fetchColumn();

    // Completed internships
    $completedInternships = (int) $db->query("
        SELECT COUNT(*)
        FROM internship_assignments
        WHERE status = 'completed'
    ")->fetchColumn();

    // Verified attendance records
    $verifiedAttendance = (int) $db->query("
        SELECT COUNT(*)
        FROM attendance
        WHERE status = 'verified'
    ")->fetchColumn();

    // Pending attendance records
    $pendingAttendance = (int) $db->query("
        SELECT COUNT(*)
        FROM attendance
        WHERE status = 'pending'
    ")->fetchColumn();

    // Total verified rendered hours
    $totalRenderedHours = (float) $db->query("
        SELECT COALESCE(SUM(rendered_hours), 0)
        FROM attendance
        WHERE status = 'verified'
    ")->fetchColumn();

    // Total evaluations
    $totalEvaluations = (int) $db->query("
        SELECT COUNT(*)
        FROM evaluations
    ")->fetchColumn();

    // ============================================
    // RECENT INTERNSHIP ASSIGNMENTS
    // ============================================

    $stmt = $db->query("
        SELECT
            ia.assignment_id,
            ia.status,
            ia.start_date,
            u.full_name,
            s.school_id,
            s.program,
            c.company_name
        FROM internship_assignments ia
        INNER JOIN students s
            ON s.student_id = ia.student_id
        INNER JOIN users u
            ON u.user_id = s.user_id
        INNER JOIN companies c
            ON c.company_id = ia.company_id
        ORDER BY ia.assignment_id DESC
        LIMIT 5
    ");

    $recentInterns = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ============================================
    // STUDENT INTERNSHIP PROGRESS
    // ============================================

    $stmt = $db->query("
        SELECT
            ia.assignment_id,
            ia.required_hours,
            u.full_name,
            s.school_id,
            COALESCE(
                SUM(
                    CASE
                        WHEN a.status = 'verified'
                        THEN a.rendered_hours
                        ELSE 0
                    END
                ),
                0
            ) AS rendered_hours
        FROM internship_assignments ia
        INNER JOIN students s
            ON s.student_id = ia.student_id
        INNER JOIN users u
            ON u.user_id = s.user_id
        LEFT JOIN attendance a
            ON a.assignment_id = ia.assignment_id
        WHERE ia.status = 'active'
        GROUP BY
            ia.assignment_id,
            ia.required_hours,
            u.full_name,
            s.school_id
        ORDER BY ia.assignment_id DESC
        LIMIT 5
    ");

    $progressRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ============================================
    // RECENT EVALUATIONS
    // ============================================

    $stmt = $db->query("
        SELECT
            ev.evaluation_id,
            ev.overall_rating,
            ev.created_at,
            u.full_name,
            s.school_id
        FROM evaluations ev
        INNER JOIN internship_assignments ia
            ON ia.assignment_id = ev.assignment_id
        INNER JOIN students s
            ON s.student_id = ia.student_id
        INNER JOIN users u
            ON u.user_id = s.user_id
        ORDER BY
            ev.created_at DESC,
            ev.evaluation_id DESC
        LIMIT 5
    ");

    $recentEvaluations = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $error) {

    error_log(
        'Coordinator Dashboard Error: ' .
        $error->getMessage()
    );

    $dashboardError =
        'Some dashboard data could not be loaded. Check the PHP error log.';
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Coordinator Dashboard</title>

    <link rel="stylesheet"href="../assets/css/coordinator/coordinator.css?v=7">
    <link rel="stylesheet"href="../assets/css/coordinator/dashboard.css?v=2">

    
</head>

<body>

<!-- ======================================= -->
<!-- COORDINATOR SIDEBAR -->
<!-- ======================================= -->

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

            <button type="button"
                    class="sidebar-toggle"
                    id="sidebarToggle"
                    aria-label="Toggle sidebar"
                    aria-expanded="true">
                ◀
            </button>

        </div>

        <p class="menu-label">▸ MAIN MENU</p>

        <nav class="sidebar-nav">

            <a href="dashboard.php" class="active" title="Dashboard">
                <span class="nav-icon">🏠</span>
                <span class="nav-text">Dashboard</span>
            </a>

            <a href="students_record.php" title="Student Record">
                <span class="nav-icon">👥</span>
                <span class="nav-text">Student Record</span>
            </a>

            <a href="supervisor_management.php" title="Supervisor Management">
                <span class="nav-icon">👨‍💼</span>
                <span class="nav-text">Supervisor Management</span>
            </a>

            <a href="attendance_monitoring.php" title="Attendance Monitoring">
                <span class="nav-icon">📅</span>
                <span class="nav-text">Attendance Monitoring</span>
            </a>

            <a href="progress_monitoring.php" title="Progress Monitoring">
                <span class="nav-icon">📊</span>
                <span class="nav-text">Progress Monitoring</span>
            </a>

            <a href="evaluation_records.php" title="Evaluation Records & Feedback">
                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluation Records & Feedback</span>
            </a>

            <a href="report_generation.php" title="Report Generation">
                <span class="nav-icon">📄</span>
                <span class="nav-text">Report Generation</span>
            </a>

        </nav>

    </aside>

<!-- ======================================= -->
<!-- MAIN DASHBOARD -->
<!-- ======================================= -->

<main class="main-content">

    <!-- TOPBAR -->

    <header class="topbar">

        <div>
            <h1>Coordinator Dashboard</h1>

            <p class="topbar-subtitle">
                Manage and monitor student internships.
            </p>
        </div>

        <!-- PROFILE BUTTON -->

        <div class="profile-wrapper">

            <button type="button"
                    class="profile-button"
                    id="profileToggle"
                    aria-expanded="false"
                    aria-controls="profileDropdown">

                <span class="profile-avatar">

   <?php if (hasProfilePhoto($profilePhoto)): ?>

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

            <!-- PROFILE DROPDOWN -->

            <div class="profile-dropdown"
                 id="profileDropdown"
                 hidden>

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

                <a href="profile.php">
                    👤 My Profile
                </a>

                <button type="button" id="darkModeToggle">
                    🌙 Dark Mode
                </button>

                <div class="dropdown-divider"></div>

                <a href="../auth/logout.php">
                    ↪ Sign Out
                </a>

            </div>

        </div>

    </header>

    <!-- EXISTING DASHBOARD CONTENT -->

    <div class="main">

   <section class="dashboard-banner">

    <div class="dashboard-banner-content">

        <h1>Welcome, <?= e($coordinatorName) ?>!</h1>

        <p>
            Monitor student interns, internship assignments,
            attendance, progress, and evaluations.
        </p>

    </div>

    <div class="dashboard-banner-icon">

        <svg xmlns="http://www.w3.org/2000/svg"
             width="100"
             height="100"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.5"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <rect x="8" y="2" width="8" height="4" rx="1"/>

            <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>

            <path d="m8 14 3 3 5-6"/>

        </svg>

    </div>

</section>

    <?php if ($dashboardError): ?>

        <div class="error">
            <?= e($dashboardError) ?>
        </div>

    <?php endif; ?>

    <!-- DASHBOARD STATISTICS -->
<div class="stats-grid">

    <!-- TOTAL STUDENTS -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Total Students</p>
            <h2><?= $totalStudents ?></h2>
        </div>

    </div>

    <!-- ACTIVE INTERNSHIPS -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <rect x="2" y="7" width="20" height="14" rx="2"/>
                <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                <path d="M2 13h20"/>
                <path d="M10 13v2h4v-2"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Active Internships</p>
            <h2><?= $activeInternships ?></h2>
        </div>

    </div>

    <!-- PARTNER COMPANIES -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <rect x="4" y="2" width="12" height="20" rx="2"/>
                <path d="M16 8h4v14H2"/>
                <path d="M8 6h4"/>
                <path d="M8 10h4"/>
                <path d="M8 14h4"/>
                <path d="M9 22v-4h2v4"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Partner Companies</p>
            <h2><?= $totalCompanies ?></h2>
        </div>

    </div>

    <!-- COMPLETED INTERNSHIPS -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <rect x="3" y="3" width="18" height="18" rx="3"/>
                <path d="m7 12 3 3 7-7"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Completed Internships</p>
            <h2><?= $completedInternships ?></h2>
        </div>

    </div>

    <!-- VERIFIED ATTENDANCE -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <rect x="3" y="5" width="18" height="16" rx="2"/>
                <path d="M16 3v4"/>
                <path d="M8 3v4"/>
                <path d="M3 10h18"/>
                <path d="m8 15 3 3 5-5"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Verified Attendance</p>
            <h2><?= $verifiedAttendance ?></h2>
        </div>

    </div>

    <!-- PENDING ATTENDANCE -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <rect x="3" y="5" width="18" height="16" rx="2"/>
                <path d="M16 3v4"/>
                <path d="M8 3v4"/>
                <path d="M3 10h18"/>
                <path d="M12 13v3"/>
                <path d="M12 18h.01"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Pending Attendance</p>
            <h2><?= $pendingAttendance ?></h2>
        </div>

    </div>

    <!-- TOTAL RENDERED HOURS -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <circle cx="12" cy="12" r="10"/>
                <path d="M12 6v6l4 2"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Total Rendered Hours</p>
            <h2><?= number_format($totalRenderedHours, 2) ?></h2>
        </div>

    </div>

    <!-- TOTAL EVALUATIONS -->

    <div class="stat-card">

        <div class="stat-icon">
            <svg width="30" height="30" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">

                <polygon points="12 2 15.09 8.26 22 9.27
                    17 14.14 18.18 21.02 12 17.77
                    5.82 21.02 7 14.14 2 9.27
                    8.91 8.26 12 2"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Total Evaluations</p>
            <h2><?= $totalEvaluations ?></h2>
        </div>

    </div>

</div>
       

    <!-- RECENT INTERNSHIP ASSIGNMENTS -->

   <!-- RECENT INTERNSHIP ASSIGNMENTS -->

<section class="card assignments-card">

    <div class="dashboard-section-header">

        <div class="dashboard-section-title">

            <div class="dashboard-section-icon">

                <svg width="28" height="28"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="2"
                     stroke-linecap="round"
                     stroke-linejoin="round"
                     aria-hidden="true">

                    <rect x="8" y="2" width="8" height="4" rx="1"/>

                    <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>

                    <path d="M8 11h8"/>
                    <path d="M8 15h8"/>
                    <path d="M8 19h5"/>

                </svg>

            </div>

            <h2>Recent Internship Assignments</h2>

        </div>

        <a href="students_record.php" class="section-link">

            View Students Record

            <svg width="16" height="16"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M5 12h14"/>
                <path d="m12 5 7 7-7 7"/>

            </svg>

        </a>

    </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Program</th>
                        <th>Company</th>
                        <th>Start Date</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($recentInterns)): ?>

                    <tr>
                        <td colspan="6">
                            No internship assignments found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($recentInterns as $intern): ?>

                        <tr>
                            <td><?= e($intern['full_name']) ?></td>
                            <td><?= e($intern['school_id']) ?></td>
                            <td><?= e($intern['program']) ?></td>
                            <td><?= e($intern['company_name']) ?></td>
                            <td><?= e($intern['start_date']) ?></td>

                            <td>
                            
                            <span class="status status-<?= e(strtolower($intern['status'])) ?>">
    <?= e($intern['status']) ?>
</span>
                            
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

       

    </section>

    <!-- INTERNSHIP PROGRESS -->

    <!-- INTERNSHIP PROGRESS -->

<section class="card progress-card">

    <div class="dashboard-section-header">

        <div class="dashboard-section-title">

            <div class="dashboard-section-icon">

                <svg width="28" height="28"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="2"
                     stroke-linecap="round"
                     stroke-linejoin="round"
                     aria-hidden="true">

                    <path d="M3 3v18h18"/>
                    <path d="M8 16v-3"/>
                    <path d="M13 16V8"/>
                    <path d="M18 16V4"/>

                </svg>

            </div>

            <h2>Internship Progress Overview</h2>

        </div>

        <a href="progress_monitoring.php" class="section-link">

            View Progress Monitoring

            <svg width="16" height="16"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M5 12h14"/>
                <path d="m12 5 7 7-7 7"/>

            </svg>

        </a>

    </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Required Hours</th>
                        <th>Rendered Hours</th>
                        <th>Progress</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($progressRecords)): ?>

                    <tr>
                        <td colspan="4">
                            No active internship records found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($progressRecords as $record): ?>

                        <?php
                        $required = (float) $record['required_hours'];
                        $rendered = (float) $record['rendered_hours'];

                        $percentage = $required > 0
                            ? min(
                                100,
                                ($rendered / $required) * 100
                            )
                            : 0;
                        ?>

                        <tr>

                            <td>
                                <?= e($record['full_name']) ?>
                            </td>

                            <td>
                                <?= number_format($required, 2) ?>
                            </td>

                            <td>
                                <?= number_format($rendered, 2) ?>
                            </td>

                            <td>
                                <div class="progress-wrapper">

    <progress
        class="progress-track"
        value="<?= number_format($percentage, 2, '.', '') ?>"
        max="100"
        aria-label="Internship completion">
    </progress>

    <span class="progress-text">
        <?= number_format($percentage, 1) ?>%
    </span>

</div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

       

    </section>

    <!-- RECENT EVALUATIONS -->

   <!-- RECENT EVALUATIONS -->

<section class="card evaluations-card">

    <div class="dashboard-section-header">

        <div class="dashboard-section-title">

            <div class="dashboard-section-icon">

                <svg width="28" height="28"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="2"
                     stroke-linecap="round"
                     stroke-linejoin="round"
                     aria-hidden="true">

                    <polygon points="12 2 15.09 8.26
                        22 9.27 17 14.14 18.18 21.02
                        12 17.77 5.82 21.02 7 14.14
                        2 9.27 8.91 8.26 12 2"/>

                </svg>

            </div>

            <h2>Recent Evaluations</h2>

        </div>

        <a href="evaluation_records.php" class="section-link">

            View Evaluation Records

            <svg width="16" height="16"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M5 12h14"/>
                <path d="m12 5 7 7-7 7"/>

            </svg>

        </a>

    </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Overall Rating</th>
                        <th>Evaluation Date</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($recentEvaluations)): ?>

                    <tr>
                        <td colspan="4">
                            No evaluation records found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($recentEvaluations as $evaluation): ?>

                        <tr>

                            <td>
                                <?= e($evaluation['full_name']) ?>
                            </td>

                            <td>
                                <?= e($evaluation['school_id']) ?>
                            </td>

                            <td>
                                <span class="rating-badge">

    <svg width="16" height="16"
         viewBox="0 0 24 24"
         fill="currentColor"
         aria-hidden="true">

        <polygon points="12 2 15.09 8.26
            22 9.27 17 14.14 18.18 21.02
            12 17.77 5.82 21.02 7 14.14
            2 9.27 8.91 8.26 12 2"/>

    </svg>

    <?= number_format(
        (float) $evaluation['overall_rating'],
        2
    ) ?>/5

</span>
                            </td>

                            <td>
                                <?= e($evaluation['created_at']) ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

       

    </section>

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

<script src="../assets/js/coordinator.js?v=1"></script>
</body>
</html>
