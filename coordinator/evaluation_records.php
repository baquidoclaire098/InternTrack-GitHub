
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

// Coordinator access only
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'coordinator'
) {
    header('Location: ../auth/login.php');
    exit;
}

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    exit('Database connection error.');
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

// Escape HTML output
function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Format evaluation dates
function formatDateValue($value)
{
    if (empty($value)) {
        return '-';
    }

    try {
        return (new DateTimeImmutable($value))
            ->format('M d, Y h:i A');
    } catch (Throwable $error) {
        return (string) $value;
    }
}

// Search and rating filters
$search = trim((string) ($_GET['search'] ?? ''));
$ratingFilter = (string) ($_GET['rating'] ?? 'all');

$allowedRatings = ['all', '5', '4', '3', '2', '1'];

if (!in_array($ratingFilter, $allowedRatings, true)) {
    $ratingFilter = 'all';
}

// Default values
$totalEvaluations = 0;
$evaluatedStudents = 0;
$averageRating = 0;
$highestRating = 0;
$lowestRating = 0;

$evaluationRecords = [];
$error = '';

try {

    // Total submitted evaluations
    $totalEvaluations = (int) $db->query("
        SELECT COUNT(*)
        FROM evaluations
    ")->fetchColumn();

    // Number of students with evaluations
    $evaluatedStudents = (int) $db->query("
        SELECT COUNT(DISTINCT ia.student_id)
        FROM evaluations ev
        INNER JOIN internship_assignments ia
            ON ia.assignment_id = ev.assignment_id
    ")->fetchColumn();

    // Average overall rating
    $averageRating = (float) $db->query("
        SELECT COALESCE(AVG(overall_rating), 0)
        FROM evaluations
    ")->fetchColumn();

    // Highest rating
    $highestRating = (float) $db->query("
        SELECT COALESCE(MAX(overall_rating), 0)
        FROM evaluations
    ")->fetchColumn();

    // Lowest rating
    $lowestRating = (float) $db->query("
        SELECT COALESCE(MIN(overall_rating), 0)
        FROM evaluations
    ")->fetchColumn();

    // Fetch evaluations with student and supervisor details
    $sql = "
        SELECT
            ev.evaluation_id,
            ev.work_performance,
            ev.attendance_rating,
            ev.professionalism,
            ev.overall_rating,
            ev.feedback,
            ev.created_at,

            u.full_name AS student_name,
            s.school_id,
            s.program,

            c.company_name,

            su.full_name AS supervisor_name

        FROM evaluations ev

        INNER JOIN internship_assignments ia
            ON ia.assignment_id = ev.assignment_id

        INNER JOIN students s
            ON s.student_id = ia.student_id

        INNER JOIN users u
            ON u.user_id = s.user_id

        INNER JOIN companies c
            ON c.company_id = ia.company_id

        LEFT JOIN supervisors sup
            ON sup.supervisor_id = ev.supervisor_id

        LEFT JOIN users su
            ON su.user_id = sup.user_id

        WHERE 1 = 1
    ";

    $params = [];

    // Search student, ID, company, or supervisor
    if ($search !== '') {
        $sql .= "
            AND (
                u.full_name LIKE :student_name
                OR s.school_id LIKE :school_id
                OR c.company_name LIKE :company_name
                OR su.full_name LIKE :supervisor_name
            )
        ";

        $keyword = '%' . $search . '%';

        $params[':student_name'] = $keyword;
        $params[':school_id'] = $keyword;
        $params[':company_name'] = $keyword;
        $params[':supervisor_name'] = $keyword;
    }

    // Rating filter:
    // 4 means ratings from 4.00 up to below 5.00.
    if ($ratingFilter !== 'all') {
        $minRating = (int) $ratingFilter;

        if ($minRating === 5) {
            $sql .= " AND ev.overall_rating = 5 ";
        } else {
            $sql .= "
                AND ev.overall_rating >= :min_rating
                AND ev.overall_rating < :max_rating
            ";

            $params[':min_rating'] = $minRating;
            $params[':max_rating'] = $minRating + 1;
        }
    }

    $sql .= "
        ORDER BY
            ev.created_at DESC,
            ev.evaluation_id DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $evaluationRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        'Coordinator Evaluation Records: ' .
        $exception->getMessage()
    );

    $error =
        'Unable to load evaluation records. Check the PHP error log.';
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Evaluation Records &amp; Feedback</title>

    <link rel="stylesheet"
          href="../assets/css/coordinator/coordinator.css?v=7">

    <link rel="stylesheet"
          href="../assets/css/coordinator/evaluation_records.css?v=2">

</head>


<body>

<!-- COORDINATOR SIDEBAR -->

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

            <a href="dashboard.php" title="Dashboard">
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

            <a href="evaluation_records.php"
               class="active"
               title="Evaluation Records &amp; Feedback">

                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluation Records &amp; Feedback</span>

            </a>

            <a href="report_generation.php" title="Report Generation">
                <span class="nav-icon">📄</span>
                <span class="nav-text">Report Generation</span>
            </a>

        </nav>

    </aside>

<!-- MAIN CONTENT -->

<main class="main-content">

    <!-- TOPBAR -->

    <header class="topbar">

        <div>
            <h1>Evaluation Records &amp; Feedback</h1>

            <p class="topbar-subtitle">
                Monitor student performance ratings and supervisor feedback.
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
                    ↪ Sign out
                </a>

            </div>

        </div>

    </header>

    <!-- EXISTING MAIN CONTENT -->

    <div class="main">

    <section class="evaluation-banner">

    <div class="evaluation-banner-content">

        <h1>Monitor Student Evaluations</h1>

        <p>
            View supervisor evaluations, student performance
            ratings, and feedback.
        </p>

    </div>

    <div class="evaluation-banner-icon">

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

            <rect x="8" y="3" width="8" height="4" rx="1"/>

            <path d="M16 5h2a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2"/>

            <path d="m7 12 2 2 4-4"/>

            <path d="M15 12h2"/>

            <path d="m7 18 2 2 4-4"/>

            <path d="M15 18h2"/>

        </svg>

    </div>

</section>

    <?php if ($error): ?>
        <div class="error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

   <div class="stats-grid">

    <!-- TOTAL EVALUATIONS -->

    <div class="stat-card">

        <div class="stat-icon">

            <svg width="30" height="30"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <rect x="8" y="3" width="8" height="4" rx="1"/>
                <path d="M16 5h2a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2"/>
                <path d="M8 12h8"/>
                <path d="M8 16h8"/>

            </svg>

        </div>

        <div class="stat-content">
            <p>Total Evaluations</p>
            <h2><?= $totalEvaluations ?></h2>
        </div>

    </div>

    <!-- EVALUATED STUDENTS -->

    <div class="stat-card">

        <div class="stat-icon">

            <svg width="30" height="30"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>

            </svg>

        </div>

        <div class="stat-content">
            <p>Evaluated Students</p>
            <h2><?= $evaluatedStudents ?></h2>
        </div>

    </div>

    <!-- AVERAGE RATING -->

    <div class="stat-card">

        <div class="stat-icon">

            <svg width="30" height="30"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9z"/>

            </svg>

        </div>

        <div class="stat-content">

            <p>Average Rating</p>

            <h2>
                <?= number_format($averageRating, 2) ?>/5
            </h2>

        </div>

    </div>

    <!-- HIGHEST RATING -->

    <div class="stat-card">

        <div class="stat-icon">

            <svg width="30" height="30"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M8 21h8"/>
                <path d="M12 17v4"/>
                <path d="M7 4h10v6a5 5 0 0 1-10 0z"/>
                <path d="M7 6H3v2a4 4 0 0 0 4 4"/>
                <path d="M17 6h4v2a4 4 0 0 1-4 4"/>

            </svg>

        </div>

        <div class="stat-content">

            <p>Highest Rating</p>

            <h2>
                <?= number_format($highestRating, 2) ?>/5
            </h2>

        </div>

    </div>

    <!-- LOWEST RATING -->

    <div class="stat-card">

        <div class="stat-icon">

            <svg width="30" height="30"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="m3 7 6 6 4-4 8 8"/>
                <path d="M15 17h6v-6"/>

            </svg>

        </div>

        <div class="stat-content">

            <p>Lowest Rating</p>

            <h2>
                <?= number_format($lowestRating, 2) ?>/5
            </h2>

        </div>

    </div>

</div>
  

<!-- EVALUATION RECORDS -->

<section class="card evaluation-records-card">

    <div class="evaluation-section-header">

        <div class="evaluation-section-icon">

            <svg width="26" height="26"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9z"/>

            </svg>

        </div>

        <div class="evaluation-section-text">

            <h2>Student Evaluation Records</h2>

            <p>
                View all student evaluations, ratings,
                and supervisor feedback.
            </p>

        </div>

    </div>

        <form method="GET" class="filter-form">

    <!-- SEARCH INPUT -->

    <div class="search-wrapper">

        <svg width="20" height="20"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <circle cx="11" cy="11" r="8"/>
            <path d="m21 21-4.35-4.35"/>

        </svg>

        <input
            type="text"
            name="search"
            placeholder="Search student, ID, company, or supervisor"
            value="<?= e($search) ?>"
            aria-label="Search evaluation records"
        >

    </div>

    <!-- RATING FILTER -->

    <select name="rating" aria-label="Filter overall rating">

        <option value="all"
            <?= $ratingFilter === 'all' ? 'selected' : '' ?>>
            All Ratings
        </option>

        <option value="5"
            <?= $ratingFilter === '5' ? 'selected' : '' ?>>
            5.00
        </option>

        <option value="4"
            <?= $ratingFilter === '4' ? 'selected' : '' ?>>
            4.00 - 4.99
        </option>

        <option value="3"
            <?= $ratingFilter === '3' ? 'selected' : '' ?>>
            3.00 - 3.99
        </option>

        <option value="2"
            <?= $ratingFilter === '2' ? 'selected' : '' ?>>
            2.00 - 2.99
        </option>

        <option value="1"
            <?= $ratingFilter === '1' ? 'selected' : '' ?>>
            1.00 - 1.99
        </option>

    </select>

    <!-- SEARCH / FILTER BUTTON -->

    <button type="submit" class="filter-btn">

        <svg width="18" height="18"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <path d="M4 7h16"/>
            <path d="M7 12h10"/>
            <path d="M10 17h4"/>

        </svg>

        Search / Filter

    </button>

    <!-- RESET BUTTON -->

    <a href="evaluation_records.php" class="reset-link">

        <svg width="18" height="18"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <path d="M3 12a9 9 0 1 1 9 9"/>
            <path d="M3 3v9h9"/>

        </svg>

        Reset

    </a>

</form>

        <p class="record-count">
            Showing <?= count($evaluationRecords) ?> evaluation record(s)
        </p>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Program</th>
                        <th>Company</th>
                        <th>Supervisor</th>
                        <th>Work Performance</th>
                        <th>Attendance</th>
                        <th>Professionalism</th>
                        <th>Overall Rating</th>
                        <th>Feedback</th>
                        <th>Date Evaluated</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($evaluationRecords)): ?>

                   <tr>

    <td colspan="11" class="empty-cell">

        <div class="empty-state">

            <svg width="40" height="40"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.5"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <rect x="8" y="3" width="8" height="4" rx="1"/>

                <path d="M16 5h2a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2"/>

                <path d="M9 12h6"/>
                <path d="M9 16h6"/>

            </svg>

            <p>No evaluation records found.</p>

        </div>

    </td>

</tr>

                <?php else: ?>

                    <?php foreach ($evaluationRecords as $record): ?>

                        <tr>

                            <td class="student-name">
                                <?= e($record['student_name']) ?>
                            </td>

                            <td>
                                <?= e($record['school_id']) ?>
                            </td>

                            <td>
                                <?= e($record['program']) ?>
                            </td>

                            <td>
                                <?= e($record['company_name']) ?>
                            </td>

                            <td>
                                <?= e($record['supervisor_name'] ?: '-') ?>
                            </td>

                            <td>
                                <?= number_format(
                                    (float) $record['work_performance'],
                                    2
                                ) ?>/5
                            </td>

                            <td>
                                <?= number_format(
                                    (float) $record['attendance_rating'],
                                    2
                                ) ?>/5
                            </td>

                            <td>
                                <?= number_format(
                                    (float) $record['professionalism'],
                                    2
                                ) ?>/5
                            </td>

                            <td class="rating">

    <span class="rating-badge">

        <svg width="16" height="16"
             viewBox="0 0 24 24"
             fill="currentColor"
             stroke="currentColor"
             stroke-width="1.5"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9z"/>

        </svg>

        <?= number_format(
            (float) $record['overall_rating'],
            2
        ) ?>/5

    </span>

</td>

                            <td class="feedback">
                                <?= $record['feedback'] !== null &&
                                    trim($record['feedback']) !== ''
                                    ? nl2br(e($record['feedback']))
                                    : '<span class="muted">No feedback</span>'
                                ?>
                            </td>

                            <td>
                                <?= e(formatDateValue(
                                    $record['created_at']
                                )) ?>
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

<script src="../assets/js/coordinator.js?v=2"></script>

</body>
</html>
