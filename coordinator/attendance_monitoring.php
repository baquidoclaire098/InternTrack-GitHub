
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

// Filter inputs
$search = trim((string) ($_GET['search'] ?? ''));
$status = (string) ($_GET['status'] ?? 'all');

$allowedStatuses = [
    'all',
    'pending',
    'verified',
    'rejected'
];

if (!in_array($status, $allowedStatuses, true)) {
    $status = 'all';
}

// Default values
$totalRecords = 0;
$verifiedRecords = 0;
$pendingRecords = 0;
$rejectedRecords = 0;
$totalHours = 0;

$attendanceRecords = [];
$error = '';

try {

    // Total attendance records
    $totalRecords = (int) $db->query("
        SELECT COUNT(*)
        FROM attendance
    ")->fetchColumn();

    // Verified attendance records
    $verifiedRecords = (int) $db->query("
        SELECT COUNT(*)
        FROM attendance
        WHERE status = 'verified'
    ")->fetchColumn();

    // Pending attendance records
    $pendingRecords = (int) $db->query("
        SELECT COUNT(*)
        FROM attendance
        WHERE status = 'pending'
    ")->fetchColumn();

    // Rejected attendance records
    $rejectedRecords = (int) $db->query("
        SELECT COUNT(*)
        FROM attendance
        WHERE status = 'rejected'
    ")->fetchColumn();

    // Total verified rendered hours
    $totalHours = (float) $db->query("
        SELECT COALESCE(SUM(rendered_hours), 0)
        FROM attendance
        WHERE status = 'verified'
    ")->fetchColumn();

    // Fetch attendance records
    $sql = "
        SELECT
            a.attendance_id,
            a.attendance_date,
            a.time_in,
            a.time_out,
            a.rendered_hours,
            a.status,
            u.full_name AS student_name,
            s.school_id,
            s.program,
            c.company_name,
            su.full_name AS supervisor_name
        FROM attendance a

        INNER JOIN internship_assignments ia
            ON ia.assignment_id = a.assignment_id

        INNER JOIN students s
            ON s.student_id = ia.student_id

        INNER JOIN users u
            ON u.user_id = s.user_id

        INNER JOIN companies c
            ON c.company_id = ia.company_id

        LEFT JOIN supervisors sup
            ON sup.supervisor_id = a.verified_by

        LEFT JOIN users su
            ON su.user_id = sup.user_id

        WHERE 1 = 1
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
        $sql .= " AND a.status = :status ";
        $params[':status'] = $status;
    }

    $sql .= "
        ORDER BY
            a.attendance_date DESC,
            a.attendance_id DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $attendanceRecords = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

} catch (Throwable $exception) {
    error_log(
        'Coordinator attendance monitoring: ' .
        $exception->getMessage()
    );

    $error = 'Unable to load attendance records. Check the PHP error log.';
}

// Format date and time
function formatDateValue($value, $format)
{
    if (empty($value)) {
        return '-';
    }

    try {
        return (new DateTimeImmutable($value))->format($format);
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

    <title>Attendance Monitoring</title>

    <link rel="stylesheet"
          href="../assets/css/coordinator/coordinator.css?v=7">

    <link rel="stylesheet"
          href="../assets/css/coordinator/attendance_monitoring.css?v=1">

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

            <a href="attendance_monitoring.php"
               class="active"
               title="Attendance Monitoring">

                <span class="nav-icon">📅</span>
                <span class="nav-text">Attendance Monitoring</span>

            </a>

            <a href="progress_monitoring.php" title="Progress Monitoring">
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
            <h1>Attendance Monitoring</h1>

            <p class="topbar-subtitle">
                Monitor student attendance and rendered hours.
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

    <section class="attendance-banner">

    <div class="attendance-banner-content">

        <h1>Track Student Attendance</h1>

        <p>
            View and monitor student internship attendance,
            rendered hours, and verification status.
        </p>

    </div>

    <div class="attendance-banner-icon">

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

            <rect x="3" y="5" width="18" height="16" rx="2"/>

            <path d="M16 3v4"/>

            <path d="M8 3v4"/>

            <path d="M3 10h18"/>

            <path d="m8 15 3 3 5-5"/>

        </svg>

    </div>

</section>

    <?php if ($error): ?>
        <div class="error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTICS -->

    <div class="stats-grid">

    <!-- TOTAL ATTENDANCE -->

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
            <p>Total Attendance</p>
            <h2><?= $totalRecords ?></h2>
        </div>

    </div>

    <!-- VERIFIED RECORDS -->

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

                <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11"/>
                <path d="m9 12 2 2 4-4"/>

            </svg>

        </div>

        <div class="stat-content">
            <p>Verified Records</p>
            <h2><?= $verifiedRecords ?></h2>
        </div>

    </div>

    <!-- PENDING RECORDS -->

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
            <p>Pending Records</p>
            <h2><?= $pendingRecords ?></h2>
        </div>

    </div>

    <!-- REJECTED RECORDS -->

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
                <path d="m15 9-6 6"/>
                <path d="m9 9 6 6"/>

            </svg>

        </div>

        <div class="stat-content">
            <p>Rejected Records</p>
            <h2><?= $rejectedRecords ?></h2>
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

                <path d="M12 2 2 7l10 5 10-5-10-5Z"/>
                <path d="m2 12 10 5 10-5"/>
                <path d="m2 17 10 5 10-5"/>

            </svg>

        </div>

        <div class="stat-content">

            <p>Total Rendered Hours</p>

            <h2><?= number_format($totalHours, 2) ?></h2>

        </div>

    </div>

</div>

   <!-- ATTENDANCE RECORDS -->

<section class="card attendance-records-card">

    <div class="attendance-section-header">

        <div class="attendance-section-icon">

            <svg width="28" height="28"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <rect x="3" y="5" width="18" height="16" rx="2"/>

                <path d="M16 3v4"/>
                <path d="M8 3v4"/>
                <path d="M3 10h18"/>
                <path d="m8 15 3 3 5-5"/>

            </svg>

        </div>

        <div class="attendance-section-text">

            <h2>Student Attendance Records</h2>

            <p>
                View, search, and filter student attendance records.
            </p>

        </div>

    </div>

        <form method="GET" class="filter-form">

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
        aria-label="Search attendance records"
    >

</div>

            <select name="status">

                <option value="all"
                    <?= $status === 'all' ? 'selected' : '' ?>>
                    All Status
                </option>

                <option value="pending"
                    <?= $status === 'pending' ? 'selected' : '' ?>>
                    Pending
                </option>

                <option value="verified"
                    <?= $status === 'verified' ? 'selected' : '' ?>>
                    Verified
                </option>

                <option value="rejected"
                    <?= $status === 'rejected' ? 'selected' : '' ?>>
                    Rejected
                </option>

            </select>

          <button type="submit" class="filter-btn">

    <svg width="18" height="18"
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

    Search / Filter

</button>

           <a href="attendance_monitoring.php" class="reset-link">

    <svg width="18" height="18"
         viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="2"
         stroke-linecap="round"
         stroke-linejoin="round"
         aria-hidden="true">

        <path d="M3 12a9 9 0 1 1 9 9"/>
        <path d="M3 4v8h8"/>

    </svg>

    Reset

</a>

        </form>

        <p class="record-count">
            Showing <?= count($attendanceRecords) ?> attendance record(s)
        </p>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Program</th>
                        <th>Company</th>
                        <th>Date</th>
                        <th>Time In</th>
                        <th>Time Out</th>
                        <th>Rendered Hours</th>
                        <th>Status</th>
                        <th>Verified By</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($attendanceRecords)): ?>

                   <tr>

    <td colspan="10" class="empty-cell">

        <div class="empty-state">

            <svg width="40" height="40"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.5"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <rect x="3" y="5" width="18" height="16" rx="2"/>
                <path d="M16 3v4"/>
                <path d="M8 3v4"/>
                <path d="M3 10h18"/>
                <path d="m10 14 4 4"/>
                <path d="m14 14-4 4"/>

            </svg>

            <p>No attendance records found.</p>

        </div>

    </td>

</tr>

                <?php else: ?>

                    <?php foreach ($attendanceRecords as $record): ?>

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
                                    $record['attendance_date'],
                                    'M d, Y'
                                )) ?>
                            </td>

                            <td>
                                <?= e(formatDateValue(
                                    $record['time_in'],
                                    'h:i A'
                                )) ?>
                            </td>

                            <td>
                                <?= e(formatDateValue(
                                    $record['time_out'],
                                    'h:i A'
                                )) ?>
                            </td>

                            <td>
                                <?= number_format(
                                    (float) $record['rendered_hours'],
                                    2
                                ) ?>
                            </td>

                            <td>
                               <span class="status status-<?= e(strtolower($record['status'])) ?>">
    <span class="status-dot"></span>
    <?= e($record['status']) ?>
</span>
                            </td>

                            <td>
                                <?= e($record['supervisor_name'] ?: '-') ?>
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
