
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

function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Search and filter
$search = trim((string) ($_GET['search'] ?? ''));
$status = (string) ($_GET['status'] ?? 'all');

$allowedStatuses = ['all', 'active', 'completed'];

if (!in_array($status, $allowedStatuses, true)) {
    $status = 'all';
}

// Default values
$totalInterns = 0;
$activeInterns = 0;
$completedInterns = 0;
$totalRequiredHours = 0;
$totalRenderedHours = 0;

$progressRecords = [];
$error = '';

try {

    // Get internship progress
    $sql = "
        SELECT
            ia.assignment_id,
            ia.start_date,
            ia.end_date,
            ia.required_hours,
            ia.status,
            u.full_name AS student_name,
            s.school_id,
            s.program,
            c.company_name,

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

        INNER JOIN companies c
            ON c.company_id = ia.company_id

       LEFT JOIN internship_assignments history
    ON history.student_id = ia.student_id
    AND history.status IN ('active', 'completed', 'transferred')

LEFT JOIN attendance a
    ON a.assignment_id = history.assignment_id

WHERE ia.status IN ('active', 'completed')

AND ia.assignment_id = (
    SELECT MAX(latest.assignment_id)
    FROM internship_assignments latest
    WHERE latest.student_id = ia.student_id
)

    ";

    $params = [];

    if ($search !== '') {
        $sql .= "
            AND (
                u.full_name LIKE :search_name
                OR s.school_id LIKE :search_id
                OR c.company_name LIKE :search_company
            )
        ";

        $keyword = '%' . $search . '%';

        $params[':search_name'] = $keyword;
        $params[':search_id'] = $keyword;
        $params[':search_company'] = $keyword;
    }

    if ($status !== 'all') {
        $sql .= " AND ia.status = :status ";
        $params[':status'] = $status;
    }

    $sql .= "
        GROUP BY
            ia.assignment_id,
            ia.start_date,
            ia.end_date,
            ia.required_hours,
            ia.status,
            u.full_name,
            s.school_id,
            s.program,
            c.company_name

        ORDER BY ia.assignment_id DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $progressRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

  // Dashboard statistics

// Total internship assignments including previous records
$totalInterns = (int) $db->query("
    SELECT COUNT(*)
    FROM internship_assignments
")->fetchColumn();

// Active internships
$activeInterns = (int) $db->query("
    SELECT COUNT(*)
    FROM internship_assignments ia
    WHERE ia.status = 'active'
    AND ia.assignment_id = (
        SELECT MAX(latest.assignment_id)
        FROM internship_assignments latest
        WHERE latest.student_id = ia.student_id
    )
")->fetchColumn();

// Completed internships
$completedInterns = (int) $db->query("
    SELECT COUNT(*)
    FROM internship_assignments ia
    WHERE ia.status = 'completed'
    AND ia.assignment_id = (
        SELECT MAX(latest.assignment_id)
        FROM internship_assignments latest
        WHERE latest.student_id = ia.student_id
    )
")->fetchColumn();

// Total required hours from current assignments only
$totalRequiredHours = (float) $db->query("
    SELECT COALESCE(SUM(ia.required_hours), 0)
    FROM internship_assignments ia
    WHERE ia.status IN ('active', 'completed')
    AND ia.assignment_id = (
        SELECT MAX(latest.assignment_id)
        FROM internship_assignments latest
        WHERE latest.student_id = ia.student_id
    )
")->fetchColumn();

// Total verified rendered hours including previous assignments
$totalRenderedHours = (float) $db->query("
    SELECT COALESCE(SUM(a.rendered_hours), 0)
    FROM attendance a
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = a.assignment_id
    WHERE a.status = 'verified'
    AND ia.status IN ('active', 'completed', 'transferred')
")->fetchColumn();
} catch (Throwable $exception) {

    error_log(
        'Coordinator Progress Monitoring: ' .
        $exception->getMessage()
    );

    $error = 'Unable to load internship progress. Check the PHP error log.';
}

function formatDateValue($value)
{
    if (empty($value)) {
        return '-';
    }

    try {
        return (new DateTimeImmutable($value))->format('M d, Y');
    } catch (Throwable $error) {
        return (string) $value;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Progress Monitoring</title>

    <link rel="stylesheet"
          href="../assets/css/coordinator/coordinator.css?v=7">

    <link rel="stylesheet"
          href="../assets/css/coordinator/progress_monitoring.css?v=2">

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

            <a href="progress_monitoring.php"
               class="active"
               title="Progress Monitoring">

                <span class="nav-icon">📊</span>
                <span class="nav-text">Progress Monitoring</span>

            </a>

            <a href="evaluation_records.php" title="Evaluation Records &amp; Feedback">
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
            <h1>Progress Monitoring</h1>

            <p class="topbar-subtitle">
                Monitor student internship progress and completion.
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

   <section class="progress-banner">

    <div class="progress-banner-content">

        <h1>Track Internship Progress</h1>

        <p>
            Monitor student internship hours, completion
            percentage, and internship status.
        </p>

    </div>

    <div class="progress-banner-icon">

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

            <path d="M3 3v18h18"/>

            <path d="m7 14 4-4 4 4 6-8"/>

            <path d="M16 6h5v5"/>

        </svg>

    </div>

</section>

    <?php if ($error): ?>
        <div class="error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="stats-grid">

    <!-- TOTAL INTERNSHIP ASSIGNMENTS -->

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
            <p>Total Internship Assignments</p>
            <h2><?= $totalInterns ?></h2>
        </div>

    </div>

    <!-- ACTIVE INTERNSHIPS -->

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
            <p>Active Internships</p>
            <h2><?= $activeInterns ?></h2>
        </div>

    </div>

    <!-- COMPLETED INTERNSHIPS -->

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

                <circle cx="12" cy="12" r="10"/>
                <path d="m8 12 3 3 5-6"/>

            </svg>

        </div>

        <div class="stat-content">
            <p>Completed Internships</p>
            <h2><?= $completedInterns ?></h2>
        </div>

    </div>

    <!-- TOTAL REQUIRED HOURS -->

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

                <circle cx="12" cy="12" r="10"/>
                <path d="M12 6v6l4 2"/>

            </svg>

        </div>

        <div class="stat-content">

            <p>Total Required Hours</p>

            <h2>
                <?= number_format($totalRequiredHours, 2) ?>
            </h2>

        </div>

    </div>

    <!-- TOTAL RENDERED HOURS -->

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

                <path d="M3 3v18h18"/>
                <path d="M8 16v-3"/>
                <path d="M13 16V9"/>
                <path d="M18 16V5"/>

            </svg>

        </div>

        <div class="stat-content">

            <p>Total Rendered Hours</p>

            <h2>
                <?= number_format($totalRenderedHours, 2) ?>
            </h2>

        </div>

    </div>

</div>

   <!-- PROGRESS TABLE -->

<section class="card progress-records-card">

    <div class="progress-section-header">

        <div class="progress-section-icon">

            <svg width="26" height="26"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M3 3v18h18"/>
                <path d="M8 16v-3"/>
                <path d="M13 16V9"/>
                <path d="M18 16V5"/>

            </svg>

        </div>

        <div class="progress-section-text">

            <h2>Student Internship Progress</h2>

            <p>
                View and monitor the overall internship
                progress of each student.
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
            placeholder="Search student, ID, or company"
            value="<?= e($search) ?>"
            aria-label="Search student, ID, or company"
        >

    </div>

    <!-- STATUS FILTER -->

    <select name="status" aria-label="Filter internship status">

        <option value="all"
            <?= $status === 'all' ? 'selected' : '' ?>>
            All Status
        </option>

        <option value="active"
            <?= $status === 'active' ? 'selected' : '' ?>>
            Active
        </option>

        <option value="completed"
            <?= $status === 'completed' ? 'selected' : '' ?>>
            Completed
        </option>

    </select>

    <!-- FILTER BUTTON -->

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

    <a href="progress_monitoring.php" class="reset-link">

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
            Showing <?= count($progressRecords) ?> internship record(s)
        </p>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Program</th>
                        <th>Company</th>
                        <th>Start Date</th>
                        <th>End Date</th>
                        <th>Required Hours</th>
                        <th>Rendered Hours</th>
                        <th>Remaining Hours</th>
                        <th>Progress</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($progressRecords)): ?>

                    <tr>
                        <td colspan="11">
                            No internship progress records found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($progressRecords as $record): ?>

                        <?php
                        $required = (float) $record['required_hours'];
                        $rendered = (float) $record['rendered_hours'];

                        $remaining = max(
                            0,
                            $required - $rendered
                        );

                        $percentage = $required > 0
                            ? min(
                                100,
                                ($rendered / $required) * 100
                            )
                            : 0;
                        ?>

                        <tr>

                            <td>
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
                                <?= e(formatDateValue(
                                    $record['start_date']
                                )) ?>
                            </td>

                            <td>
                                <?= e(formatDateValue(
                                    $record['end_date']
                                )) ?>
                            </td>

                            <td>
                                <?= number_format($required, 2) ?>
                            </td>

                            <td>
                                <?= number_format($rendered, 2) ?>
                            </td>

                            <td>
                                <?= number_format($remaining, 2) ?>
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

                            <td>
                               <span class="status status-<?= e(strtolower($record['status'])) ?>">

    <span class="status-dot"></span>

    <?= e($record['status']) ?>

</span>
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
