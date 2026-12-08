
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

// Protect Supervisor Dashboard
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'supervisor'
) {
    header('Location: ../auth/login.php');
    exit;
}

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    exit('Database connection error.');
}

$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$supervisorName = $_SESSION['full_name'] ?? 'Supervisor';
$userId = (int) $_SESSION['user_id'];

// Retrieve supervisor profile photo
$stmt = $db->prepare("
    SELECT profile_photo
    FROM users
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);

$profilePhoto = $stmt->fetchColumn() ?: null;

// Return live notification counts for the Supervisor
if (isset($_GET['badge_counts'])) {

    header('Content-Type: application/json');

    try {
        $stmt = $db->prepare("
            SELECT supervisor_id
            FROM supervisors
            WHERE user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $supervisorId = (int) $stmt->fetchColumn();

        if (!$supervisorId) {
            throw new RuntimeException('Supervisor not found.');
        }

        // Unread assigned interns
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
        $internCount = (int) $stmt->fetchColumn();

        // Unread task submissions
        $stmt = $db->prepare("
            SELECT COUNT(*)
            FROM task_submissions ts
            JOIN tasks t ON t.task_id = ts.task_id
            JOIN internship_assignments ia
                ON ia.assignment_id = t.assignment_id
            LEFT JOIN supervisor_submission_views ssv
                ON ssv.submission_id = ts.submission_id
                AND ssv.supervisor_id = ia.supervisor_id
            WHERE ia.supervisor_id = ?
              AND ssv.view_id IS NULL
        ");
        $stmt->execute([$supervisorId]);
        $submissionCount = (int) $stmt->fetchColumn();

       // Count unread notifications
$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM notifications
    WHERE user_id = ?
      AND is_read = 0
");

$stmt->execute([$userId]);

$unreadNotificationCount = (int) $stmt->fetchColumn();

echo json_encode([
    'interns' => $internCount,
    'submissions' => $submissionCount,
    'notifications' => $unreadNotificationCount
]);

    } catch (Throwable $e) {
        error_log('Supervisor Badge Error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to load badge counts']);
    }

    exit;
}

// Default values
$assignedInterns = 0;
$activeTasks = 0;
$completedTasks = 0;
$pendingEvaluations = 0;

$interns = [];
$recentActivities = [];
$dashboardError = '';

try {

    // Get logged-in Supervisor
    $stmt = $db->prepare("
        SELECT supervisor_id
        FROM supervisors
        WHERE user_id = ?
        LIMIT 1
    ");

    $stmt->execute([$userId]);

    $supervisorId = $stmt->fetchColumn();

    if (!$supervisorId) {
        throw new RuntimeException(
            'Supervisor profile not found.'
        );
    }

    $supervisorId = (int) $supervisorId;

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


// Count unread student task submissions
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
      AND ssv.view_id IS NULL
");

$stmt->execute([$supervisorId]);
$unreadSubmissionCount = (int) $stmt->fetchColumn();

    // Count active assigned interns
    $stmt = $db->prepare("
        SELECT COUNT(DISTINCT student_id)
        FROM internship_assignments
        WHERE supervisor_id = ?
          AND status = 'active'
    ");

    $stmt->execute([$supervisorId]);

    $assignedInterns = (int) $stmt->fetchColumn();

    // Count active tasks
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM tasks t
        INNER JOIN internship_assignments ia
            ON ia.assignment_id = t.assignment_id
        WHERE ia.supervisor_id = ?
          AND ia.status = 'active'
          AND t.status IN ('pending', 'in-progress')
    ");

    $stmt->execute([$supervisorId]);

    $activeTasks = (int) $stmt->fetchColumn();

    // Count completed tasks
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM tasks t
        INNER JOIN internship_assignments ia
            ON ia.assignment_id = t.assignment_id
        WHERE ia.supervisor_id = ?
          AND t.status = 'completed'
    ");

    $stmt->execute([$supervisorId]);

    $completedTasks = (int) $stmt->fetchColumn();

    // Count active interns without evaluations
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM internship_assignments ia
        WHERE ia.supervisor_id = ?
          AND ia.status = 'active'
          AND NOT EXISTS (
              SELECT 1
              FROM evaluations ev
              WHERE ev.assignment_id = ia.assignment_id
          )
    ");

    $stmt->execute([$supervisorId]);

    $pendingEvaluations = (int) $stmt->fetchColumn();

    // Assigned interns overview
    $stmt = $db->prepare("
        SELECT
            s.school_id,
            s.program,
            u.full_name,
            c.company_name,
            ia.start_date,
            ia.end_date,
            ia.status
        FROM internship_assignments ia
        INNER JOIN students s
            ON s.student_id = ia.student_id
        INNER JOIN users u
            ON u.user_id = s.user_id
        INNER JOIN companies c
            ON c.company_id = ia.company_id
        WHERE ia.supervisor_id = ?
          AND ia.status = 'active'
        ORDER BY u.full_name ASC
        LIMIT 10
    ");

    $stmt->execute([$supervisorId]);

    $interns = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Recent task activities - one latest task per student
$stmt = $db->prepare("
    SELECT
        ranked.task_title,
        ranked.status,
        ranked.created_at,
        ranked.full_name
    FROM (
        SELECT
            t.task_title,
            t.status,
            t.created_at,
            t.task_id,
            u.full_name,
            ROW_NUMBER() OVER (
                PARTITION BY s.student_id
                ORDER BY t.created_at DESC, t.task_id DESC
            ) AS row_num
        FROM tasks t
        INNER JOIN internship_assignments ia
            ON ia.assignment_id = t.assignment_id
        INNER JOIN students s
            ON s.student_id = ia.student_id
        INNER JOIN users u
            ON u.user_id = s.user_id
        WHERE ia.supervisor_id = ?
    ) AS ranked
    WHERE ranked.row_num = 1
    ORDER BY ranked.created_at DESC, ranked.task_id DESC
    LIMIT 5
");

$stmt->execute([$supervisorId]);

$recentActivities = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        'Supervisor Dashboard Error: ' .
        $exception->getMessage()
    );

    $dashboardError =
        'Unable to load some dashboard data. Please check the PHP error log.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Supervisor Dashboard</title>

   <link rel="stylesheet" href="../assets/css/supervisor/supervisor.css?v=9">

<link rel="stylesheet" href="../assets/css/supervisor/dashboard.css?v=7">

    
       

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

            <a href="dashboard.php" class="active" title="Dashboard">
                <span class="nav-icon">🏠</span>
                <span class="nav-text">Dashboard</span>
            </a>

            <a href="assigned_interns.php" title="Assigned Interns">
                <span class="nav-icon">👥</span>
                <span class="nav-text">Assigned Interns</span>

                <span
                    class="sidebar-badge"
                    id="assigned-interns-badge"
                    <?= ($unreadInternCount ?? 0) === 0 ? 'hidden' : '' ?>
                ><?= $unreadInternCount ?? 0 ?></span>
            </a>

           

            <a href="task_management.php" title="Task Management">
                <span class="nav-icon">📝</span>
                <span class="nav-text">Task Management</span>

                <span
                    class="sidebar-badge"
                    id="task-management-badge"
                    <?= ($unreadSubmissionCount ?? 0) === 0 ? 'hidden' : '' ?>
                ><?= $unreadSubmissionCount ?? 0 ?></span>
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

    <?php
    $nameParts = preg_split('/\s+/', trim($supervisorName));
    $initials = '';

    foreach (array_slice($nameParts, 0, 2) as $part) {
        $initials .= strtoupper(substr($part, 0, 1));
    }
    ?>

    <header class="topbar">

        <div>
            <h1>Supervisor Dashboard</h1>

            <p class="topbar-subtitle">
                Welcome, <?= e($supervisorName) ?>!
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

  <?php if (hasProfilePhoto($profilePhoto)): ?>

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

    <div class="main">

    <?php if ($dashboardError !== ''): ?>
        <div class="error">
            <?= e($dashboardError) ?>
        </div>
    <?php endif; ?>

    <!-- SUPERVISOR MOTIVATIONAL BANNER -->

<section class="supervisor-dashboard-banner">

    <div class="dashboard-banner-text">

        <h2>Guide, Inspire, and Lead!</h2>

        <p>
            Help your interns grow through meaningful
            guidance and experience.
        </p>

    </div>

    <div class="dashboard-banner-icon">

        <svg viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.5"
             stroke-linecap="round"
             stroke-linejoin="round">

            <circle cx="12" cy="6" r="3"/>

            <path d="M6 15v-2a6 6 0 0 1 12 0v2"/>

            <circle cx="4" cy="14" r="2"/>

            <circle cx="20" cy="14" r="2"/>

            <path d="M1 22v-2a3 3 0 0 1 6 0v2"/>

            <path d="M17 22v-2a3 3 0 0 1 6 0v2"/>

            <path d="M8 22v-2a4 4 0 0 1 8 0v2"/>

        </svg>

    </div>

</section>

    <!-- DASHBOARD STATISTICS -->

<div class="cards">

    <!-- Assigned Interns -->
    <div class="card">

        <div class="dashboard-stat-icon">
            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <circle cx="9" cy="7" r="4"/>
                <path d="M2 21v-3a7 7 0 0 1 14 0v3"/>
                <path d="M17 4a4 4 0 0 1 0 8"/>
                <path d="M22 21v-3a7 7 0 0 0-4-6"/>

            </svg>
        </div>

        <div class="dashboard-stat-info">
            <h3>Assigned Interns</h3>
            <p><?= $assignedInterns ?></p>
        </div>

    </div>

    <!-- Active Tasks -->
    <div class="card">

        <div class="dashboard-stat-icon">
            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <rect x="5" y="4" width="14" height="18" rx="2"/>
                <rect x="9" y="2" width="6" height="4" rx="1"/>
                <path d="M9 11h6M9 15h6M9 19h4"/>

            </svg>
        </div>

        <div class="dashboard-stat-info">
            <h3>Active Tasks</h3>
            <p><?= $activeTasks ?></p>
        </div>

    </div>

    <!-- Completed Tasks -->
    <div class="card">

        <div class="dashboard-stat-icon">
            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <circle cx="12" cy="12" r="9"/>
                <path d="m8 12 3 3 5-6"/>

            </svg>
        </div>

        <div class="dashboard-stat-info">
            <h3>Completed Tasks</h3>
            <p><?= $completedTasks ?></p>
        </div>

    </div>

    <!-- Pending Evaluations -->
    <div class="card">

        <div class="dashboard-stat-icon">
            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <path d="m12 2 3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1z"/>

            </svg>
        </div>

        <div class="dashboard-stat-info">
            <h3>Pending Evaluations</h3>
            <p><?= $pendingEvaluations ?></p>
        </div>

    </div>

</div>
    <!-- ASSIGNED INTERNS OVERVIEW -->

    <div class="section">

        <h2>Assigned Interns Overview</h2>

        <?php if (empty($interns)): ?>

            <p>No assigned interns to display yet.</p>

        <?php else: ?>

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
                        <?php foreach ($interns as $intern): ?>
                            <tr>
                                <td>
                                    <?= e($intern['full_name']) ?>
                                </td>

                                <td>
                                    <?= e($intern['school_id']) ?>
                                </td>

                                <td>
                                    <?= e($intern['program']) ?>
                                </td>

                                <td>
                                    <?= e($intern['company_name']) ?>
                                </td>

                                <td>
                                    <?= e($intern['start_date']) ?>
                                </td>

                                <td>
                                    
                                <span class="status status-<?= e(strtolower($intern['status'])) ?>">
    <?= e($intern['status']) ?>
</span>       

                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php endif; ?>

        <a href="assigned_interns.php"
           class="section-link">
            View Assigned Interns
        </a>

    </div>

    <!-- RECENT ACTIVITIES -->

    <div class="section">

        <h2>Recent Activities</h2>

        <?php if (empty($recentActivities)): ?>

            <p>No recent activities available.</p>

        <?php else: ?>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Task</th>
                            <th>Status</th>
                            <th>Date Created</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($recentActivities as $activity): ?>
                            <tr>
                                <td>
                                    <?= e($activity['full_name']) ?>
                                </td>

                                <td>
                                    <?= e($activity['task_title']) ?>
                                </td>

                                <td>
                                    <span class="status status-<?= e(strtolower($activity['status'])) ?>">
    <?= e($activity['status']) ?>
</span>
                                </td>

                                <td>
                                    <?= e($activity['created_at']) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php endif; ?>

        <a href="task_management.php"
           class="section-link">
            View Task Management
        </a>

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




<script src="../assets/js/supervisor.js?v=3"></script>

</body>
</html>
