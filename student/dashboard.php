<?php
session_start();

require_once '../config/database.php';
require_once '../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

// Protect student dashboard
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: ../auth/login.php');
    exit;
}

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    die('Database connection must be a PDO instance.');
}

$userId = (int) $_SESSION['user_id'];

// Check if this request is for sidebar badge counts
$isBadgeRequest = (
    $_SERVER['REQUEST_METHOD'] === 'GET'
    && ($_GET['badge_counts'] ?? '') === '1'
);

// Prevent HTML injection
function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// ==========================================
// GET LOGGED-IN STUDENT INFORMATION
// ==========================================

$stmt = $db->prepare("
    SELECT
        s.student_id,
        s.school_id,
        s.program,
        s.year_level,
        u.full_name,
        u.profile_photo
    FROM students s
    JOIN users u
        ON s.user_id = u.user_id
    WHERE s.user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);

$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    die('Student record not found.');
}

$studentId = (int) $student['student_id'];
$studentName = $student['full_name'];

// ==========================================
// DEFAULT DASHBOARD VALUES
// ==========================================

$requiredHours = 0;
$renderedHours = 0;
$totalTasks = 0;
$completedTasks = 0;

$companyName = 'Not yet assigned';
$supervisorName = 'Not yet assigned';
$internshipStatus = 'Pending';

$assignmentId = null;
$assignment = null;

// ==========================================
// CHECK ACTIVE INTERNSHIP ASSIGNMENT
// ==========================================

// Only active assignments unlock
// internship activities.

$stmt = $db->prepare("
    SELECT
        ia.assignment_id,
        ia.required_hours,
        ia.status,
        c.company_name,
        u.full_name AS supervisor_name
    FROM internship_assignments ia

    JOIN companies c
        ON ia.company_id = c.company_id

    LEFT JOIN supervisors sp
        ON ia.supervisor_id = sp.supervisor_id

    LEFT JOIN users u
        ON sp.user_id = u.user_id

    WHERE ia.student_id = ?
      AND ia.status = 'active'

    ORDER BY ia.assignment_id DESC
    LIMIT 1
");

$stmt->execute([$studentId]);

$assignment = $stmt->fetch(PDO::FETCH_ASSOC);

// Student access permission
$hasActiveAssignment = !empty($assignment);

// ==========================================
// LOAD DATA IF STUDENT IS ASSIGNED
// ==========================================

if ($hasActiveAssignment) {

    $assignmentId = (int) $assignment['assignment_id'];

    $requiredHours = (float) $assignment['required_hours'];

    $companyName = $assignment['company_name'];

    $supervisorName =
        $assignment['supervisor_name'] ?? 'Not yet assigned';

    $internshipStatus = ucfirst($assignment['status']);

    // ======================================
    // CALCULATE VERIFIED RENDERED HOURS
    // ======================================

    $stmt = $db->prepare("
    SELECT
        COALESCE(SUM(a.rendered_hours), 0)
    FROM attendance a
    JOIN internship_assignments ia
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
    // ======================================
    // COUNT TASKS
    // ======================================

    $stmt = $db->prepare("
        SELECT
            COUNT(*) AS total_tasks,

            COALESCE(
                SUM(
                    CASE
                        WHEN status = 'completed'
                        THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS completed_tasks

        FROM tasks
        WHERE assignment_id = ?
    ");

    $stmt->execute([$assignmentId]);

    $taskSummary = $stmt->fetch(PDO::FETCH_ASSOC);

    $totalTasks = (int) ($taskSummary['total_tasks'] ?? 0);

    $completedTasks =
        (int) ($taskSummary['completed_tasks'] ?? 0);
}

// ==========================================
// NOTIFICATIONS SIDEBAR BADGE COUNT
// ==========================================

$unreadNotificationCount = 0;

$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM notifications
    WHERE user_id = ?
      AND is_read = 0
");

$stmt->execute([$userId]);

$unreadNotificationCount = (int) $stmt->fetchColumn();

// ==========================================
// EVALUATION & FEEDBACK SIDEBAR BADGE COUNT
// ==========================================

$unreadEvaluationCount = 0;

$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM evaluations e
    JOIN internship_assignments ia
        ON e.assignment_id = ia.assignment_id
    WHERE ia.student_id = ?
      AND e.is_read = 0
");

$stmt->execute([$studentId]);

$unreadEvaluationCount = (int) $stmt->fetchColumn();


// ==========================================
// MY TASKS SIDEBAR BADGE COUNT
// ==========================================

$pendingTaskCount = 0;

if ($hasActiveAssignment) {

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM tasks t
        LEFT JOIN task_submissions ts
            ON ts.submission_id = (
                SELECT MAX(ts2.submission_id)
                FROM task_submissions ts2
                WHERE ts2.task_id = t.task_id
            )
        WHERE t.assignment_id = ?

          AND t.status IN (
              'pending',
              'in_progress',
              'submitted'
          )

          AND (
              ts.submission_id IS NULL
              OR ts.review_status = 'revision_required'
          )

          AND (
              t.due_date IS NULL
             OR t.due_date > ?
          )
    ");

    $stmt->execute([
        $assignmentId,
        date('Y-m-d H:i:s')
    ]);

    $pendingTaskCount = (int) $stmt->fetchColumn();
}

// ==========================================
// RETURN SIDEBAR BADGE COUNTS AS JSON
// ==========================================

if ($isBadgeRequest) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    echo json_encode([
        'tasks' => $pendingTaskCount,
        'evaluations' => $unreadEvaluationCount,
        'notifications' => $unreadNotificationCount
    ]);

    exit;
}

// ==========================================
// CALCULATE INTERNSHIP PROGRESS
// ==========================================

$progress = $requiredHours > 0
    ? min(
        100,
        ($renderedHours / $requiredHours) * 100
    )
    : 0;

?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard | InternTrack</title>
    <link rel="stylesheet" href="../assets/css/student/student.css?v=26">
<link rel="stylesheet" href="../assets/css/student/student-dashboard.css?v=99">
</head>
<body>

<?php
// Initials for the student profile avatar  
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

            <a href="dashboard.php" class="active" title="Dashboard">
                <span class="nav-icon">🏠</span>
                <span class="nav-text">Dashboard</span>
            </a>

            

            <a href="tasks.php" title="My Tasks">
                <span class="nav-icon">📝</span>
                <span class="nav-text">My Tasks</span>
                <span
                    class="sidebar-badge"
                    id="tasks-badge"
                    <?= $pendingTaskCount > 0 ? '' : 'hidden' ?>
                ><?= $pendingTaskCount > 0 ? $pendingTaskCount : '' ?></span>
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
                    <?= $unreadEvaluationCount > 0 ? '' : 'hidden' ?>
                ><?= $unreadEvaluationCount > 0 ? $unreadEvaluationCount : '' ?></span>
            </a>

            



        </nav>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <header class="topbar">

            <div>
                <p class="topbar-eyebrow">INTERNTRACK WORKSPACE</p>
                <h1>Dashboard</h1>
                <p class="topbar-subtitle">
                    System overview and summary.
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

        <div class="dashboard-content">

            <!-- WELCOME BANNER -->
            <section class="welcome-banner">

                <h2>Welcome, <?= e($studentName) ?>!</h2>

                <?php if ($hasActiveAssignment): ?>
                    <p>
                        Monitor your internship progress, attendance,
                        tasks, and evaluations in one place.
                    </p>
                <?php else: ?>
                    <p>
                        Your internship account is ready.
                        Please wait for your company assignment.
                    </p>
                <?php endif; ?>

            </section>

            <!-- SUMMARY CARDS -->
            <div class="summary-cards">

                <div class="card">
                    <div class="card-top">
                        <h3>Rendered Hours</h3>
                        <span class="card-icon">⏱️</span>
                    </div>

                    <p class="number">
                        <?= number_format($renderedHours, 2) ?>
                    </p>

                    <p class="card-description">
                        of <?= number_format($requiredHours, 0) ?>
                        required hours
                    </p>
                </div>

                <div class="card">
                    <div class="card-top">
                        <h3>Assigned Company</h3>
                        <span class="card-icon">🏢</span>
                    </div>

                    <p class="number company-name">
                        <?= e($hasActiveAssignment ? $companyName : 'Unassigned') ?>
                    </p>

                    <p class="card-description">
                        Assigned by Coordinator
                    </p>
                </div>

                <div class="card">
                    <div class="card-top">
                        <h3>My Tasks</h3>
                        <span class="card-icon">📝</span>
                    </div>

                    <p class="number">
                        <?= $totalTasks ?>
                    </p>

                    <p class="card-description">
                        <?= $completedTasks ?> completed tasks
                    </p>
                </div>

                <div class="card">
                    <div class="card-top">
                        <h3>Evaluations</h3>
                        <span class="card-icon">⭐</span>
                    </div>

                    <p class="number">
                        <?= $unreadEvaluationCount ?>
                    </p>

                    <p class="card-description">
                        Unread evaluations
                    </p>
                </div>

            </div>

            <!-- ASSIGNMENT STATUS -->
            <?php if (!$hasActiveAssignment): ?>

                <section class="section">
                    <h2>Internship Assignment Pending</h2>
                    <p>
                        You are not yet assigned to a company and supervisor.
                        Please wait for the Internship Coordinator to assign
                        your internship placement.
                    </p>
                    <p>
                        Once your assignment becomes active, you can access
                        your internship tasks, attendance, progress tracking,
                        and evaluations.
                    </p>
                </section>

            <?php else: ?>

               
<section class="section internship-info">
   <h2 class="section-title">
    <span class="section-title-icon">💼</span>
    Internship Information
</h2>

    <div class="internship-info-grid">
        <div class="internship-info-item">
            <span class="info-icon">🏢</span>
            <div>
                <span class="info-label">Company</span>
                <strong><?= e($companyName) ?></strong>
            </div>
        </div>

        <div class="internship-info-item">
            <span class="info-icon">👤</span>
            <div>
                <span class="info-label">Supervisor</span>
                <strong><?= e($supervisorName) ?></strong>
            </div>
        </div>

        <div class="internship-info-item">
            <span class="info-icon">🟢</span>
            <div>
                <span class="info-label">Internship Status</span>
                <strong class="internship-status">
                    <?= e($internshipStatus) ?>
                </strong>
            </div>
        </div>
    </div>
</section>


                
<section class="section internship-progress">
    <div class="progress-heading">
        <div>
           <h2 class="section-title">
    <span class="section-title-icon">📊</span>
    Internship Progress
</h2>
            <p>Track your completed internship hours</p>
        </div>

        <span class="progress-percentage">
            <?= number_format($progress, 1) ?>%
        </span>
    </div>

    <div class="progress-stats">
        <div>
            <span>Rendered Hours</span>
            <strong><?= number_format($renderedHours, 2) ?></strong>
        </div>

        <div>
            <span>Required Hours</span>
            <strong><?= number_format($requiredHours, 0) ?></strong>
        </div>

        <div>
            <span>Remaining Hours</span>
            <strong>
                <?= number_format(max(0, $requiredHours - $renderedHours), 2) ?>
            </strong>
        </div>
    </div>

    <div
        class="progress-bar"
        role="progressbar"
        aria-label="Internship progress"
        aria-valuenow="<?= number_format($progress, 1, '.', '') ?>"
        aria-valuemin="0"
        aria-valuemax="100"
    >
        <div
            class="progress-fill"
            style="width: <?= number_format($progress, 2, '.', '') ?>%;"
        ></div>
    </div>

    <p class="progress-caption">
        <?= number_format($progress, 1) ?>% completed
        · <?= number_format(max(0, $requiredHours - $renderedHours), 2) ?>
        hours remaining
    </p>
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

<script src="../assets/js/student.js?v=6"></script>


</body>
</html>
