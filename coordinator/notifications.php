<?php

session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

//coordinator access only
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

function e($value) {
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$userId = (int) $_SESSION['user_id'];

$coordinatorName = $_SESSION['full_name'] ?? 'Coordinator';

$nameParts = preg_split('/\s+/', trim($coordinatorName));
$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

// CSRF protection
if (empty($_SESSION['coordinator_notification_csrf'])) {
    $_SESSION['coordinator_notification_csrf'] =
        bin2hex(random_bytes(32));
}

// Create notification without duplicates
function createNotification(
    $db,
    $userId,
    $key,
    $title,
    $message
) {
    $stmt = $db->prepare("
        INSERT INTO notifications (
            user_id,
            notification_key,
            title,
            message
        )
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            title = VALUES(title),
            message = VALUES(message)
    ");

    $stmt->execute([
        $userId,
        $key,
        $title,
        $message
    ]);
}

// Mark notification as read
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(
        $_SESSION['coordinator_notification_csrf'],
        (string) ($_POST['csrf_token'] ?? '')
    )) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $notificationId = filter_var(
        $_POST['notification_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if ($notificationId && $notificationId > 0) {

        $stmt = $db->prepare("
            UPDATE notifications
            SET is_read = 1,
                read_at = COALESCE(read_at, NOW())
            WHERE notification_id = ?
              AND user_id = ?
        ");

        $stmt->execute([
            $notificationId,
            $userId
        ]);
    }

    header('Location: notifications.php');
    exit;
}

// ========================================
// NEW STUDENT REGISTRATION NOTIFICATIONS
// ========================================

$stmt = $db->query("
    SELECT
        s.student_id,
        s.school_id,
        u.full_name
    FROM students s
    INNER JOIN users u
        ON u.user_id = s.user_id
");

$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($students as $student) {

    createNotification(
        $db,
        $userId,
        'coordinator_student_' . $student['student_id'],
        'New Student Registration',
        $student['full_name'] . ' (' .
        $student['school_id'] .
        ') has registered in the internship system.'
    );
}

// ========================================
// PENDING SUPERVISOR REGISTRATIONS
// ========================================

$stmt = $db->query("
    SELECT
        u.user_id,
        u.full_name
    FROM users u
    WHERE u.role = 'supervisor'
      AND u.account_status = 'pending'
");

$pendingSupervisors = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($pendingSupervisors as $supervisor) {

    createNotification(
        $db,
        $userId,
        'coordinator_supervisor_' . $supervisor['user_id'],
        'Pending Supervisor Registration',
        $supervisor['full_name'] .
        ' has registered as a company supervisor and is awaiting approval.'
    );
}

// ========================================
// INTERNSHIP ASSIGNMENT NOTIFICATIONS
// ========================================

$stmt = $db->query("
    SELECT
        ia.assignment_id,
        u.full_name,
        c.company_name
    FROM internship_assignments ia
    INNER JOIN students s
        ON s.student_id = ia.student_id
    INNER JOIN users u
        ON u.user_id = s.user_id
    INNER JOIN companies c
        ON c.company_id = ia.company_id
    WHERE ia.status = 'active'
");

$assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($assignments as $assignment) {

    createNotification(
        $db,
        $userId,
        'coordinator_assignment_' . $assignment['assignment_id'],
        'Internship Assignment',
        $assignment['full_name'] .
        ' has been assigned to ' .
        $assignment['company_name'] .
        ' for internship training.'
    );
}

// ========================================
// NEW TASK SUBMISSION NOTIFICATIONS
// ========================================

$stmt = $db->query("
    SELECT
        ts.submission_id,
        t.task_title,
        u.full_name
    FROM task_submissions ts
    INNER JOIN tasks t
        ON t.task_id = ts.task_id
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = t.assignment_id
    INNER JOIN students s
        ON s.student_id = ia.student_id
    INNER JOIN users u
        ON u.user_id = s.user_id
");

$submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($submissions as $submission) {

    createNotification(
        $db,
        $userId,
        'coordinator_submission_' . $submission['submission_id'],
        'New Task Submission',
        $submission['full_name'] .
        ' submitted the task "' .
        $submission['task_title'] . '".'
    );
}

// ========================================
// VERIFIED ATTENDANCE NOTIFICATIONS
// ========================================

$stmt = $db->query("
    SELECT
        a.attendance_id,
        a.attendance_date,
        a.rendered_hours,
        u.full_name
    FROM attendance a
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = a.assignment_id
    INNER JOIN students s
        ON s.student_id = ia.student_id
    INNER JOIN users u
        ON u.user_id = s.user_id
    WHERE a.status = 'verified'
");

$attendanceRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($attendanceRecords as $attendance) {

    createNotification(
        $db,
        $userId,
        'coordinator_attendance_' . $attendance['attendance_id'],
        'Attendance Verified',
        $attendance['full_name'] .
        "'s attendance for " .
        date(
            'F j, Y',
            strtotime($attendance['attendance_date'])
        ) .
        ' has been verified with ' .
        number_format((float) $attendance['rendered_hours'], 2) .
        ' rendered hours.'
    );
}

// ========================================
// NEW STUDENT EVALUATION NOTIFICATIONS
// ========================================

$stmt = $db->query("
    SELECT
        ev.evaluation_id,
        ev.overall_rating,
        u.full_name
    FROM evaluations ev
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = ev.assignment_id
    INNER JOIN students s
        ON s.student_id = ia.student_id
    INNER JOIN users u
        ON u.user_id = s.user_id
");

$evaluations = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($evaluations as $evaluation) {

    createNotification(
        $db,
        $userId,
        'coordinator_evaluation_' . $evaluation['evaluation_id'],
        'New Student Evaluation',
        $evaluation['full_name'] .
        ' has received a supervisor evaluation with an overall rating of ' .
        number_format((float) $evaluation['overall_rating'], 2) .
        '/5.'
    );
}

// ========================================
// RETRIEVE COORDINATOR NOTIFICATIONS
// ========================================

$stmt = $db->prepare("
    SELECT
        notification_id,
        notification_key,
        title,
        message,
        is_read,
        created_at,
        read_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC, notification_id DESC
");

$stmt->execute([$userId]);

$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Notification summary
$totalNotifications = count($notifications);

$unreadNotifications = 0;

foreach ($notifications as $notification) {

    if ((int) $notification['is_read'] === 0) {
        $unreadNotifications++;
    }
}

// ========================================
// SIDEBAR SUPERVISOR REGISTRATION BADGE
// ========================================

$unreadSupervisorCount = count($pendingSupervisors);

?>


<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Notifications</title>

    <link rel="stylesheet"
          href="../assets/css/coordinator/coordinator.css?v=7">

    <link rel="stylesheet"
          href="../assets/css/coordinator/notifications.css?v=3">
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
            <small>Coordinator</small>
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

        <a href="students_record.php" title="Student Record">
            <span class="nav-icon">👥</span>
            <span class="nav-text">Student Record</span>
        </a>

        <a href="supervisor_management.php"
           title="Supervisor Management">

            <span class="nav-icon">👨‍💼</span>
            <span class="nav-text">Supervisor Management</span>

            <span
                class="sidebar-badge"
                id="supervisor-management-badge"
                <?= $unreadSupervisorCount === 0 ? 'hidden' : '' ?>
            ><?= $unreadSupervisorCount ?></span>

        </a>

        <a href="attendance_monitoring.php"
           title="Attendance Monitoring">

            <span class="nav-icon">📅</span>
            <span class="nav-text">Attendance Monitoring</span>

        </a>

        <a href="progress_monitoring.php"
           title="Progress Monitoring">

            <span class="nav-icon">📊</span>
            <span class="nav-text">Progress Monitoring</span>

        </a>

        <a href="evaluation_records.php"
           title="Evaluation &amp; Feedback">

            <span class="nav-icon">⭐</span>
            <span class="nav-text">
                Evaluation Records &amp; Feedback
            </span>

        </a>

        <a href="report_generation.php"
           title="Report Generation">

            <span class="nav-icon">📄</span>
            <span class="nav-text">Report Generation</span>

        </a>

    </nav>

</aside>

    <main class="main-content">

        <header class="topbar">

            <div>
                <h1>Notifications</h1>

                <p class="topbar-subtitle">
    Stay updated with student registrations,
    supervisor approvals, and internship activities.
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

                <div
                    class="profile-dropdown"
                    id="profileDropdown"
                    hidden

                    >

                     <a href="notifications.php" class="active">
    🔔 Notifications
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

       <div class="dashboard-content notifications-page">

        <section class="notification-banner">

    <div class="notification-banner-text">
    <h2>Stay Up to Date!</h2>

    <p>
        Keep track of student registrations,
        supervisor approvals, and important
        internship updates.
    </p>
</div>

    <div class="notification-banner-icon">
        <svg viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="1.5"
             stroke-linecap="round" stroke-linejoin="round">

            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>
            <path d="M2 8a10 10 0 0 1 3-6"/>
            <path d="M22 8a10 10 0 0 0-3-6"/>

        </svg>
    </div>

</section>

<section class="notification-summary">

    <div class="notification-summary-card">

        <div class="notification-summary-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="1.8"
                 stroke-linecap="round" stroke-linejoin="round">

                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
                <path d="M10 21h4"/>

            </svg>
        </div>

        <div>
            <h3>Total Notifications</h3>

            <strong><?= $totalNotifications ?></strong>

            <p>All notifications</p>
        </div>

    </div>

    <div class="notification-summary-card">

        <div class="notification-summary-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="1.8"
                 stroke-linecap="round" stroke-linejoin="round">

                <rect x="3" y="5" width="18" height="14" rx="2"/>
                <path d="m3 7 9 6 9-6"/>

            </svg>
        </div>

        <div>
            <h3>Unread Notifications</h3>

            <strong><?= $unreadNotifications ?></strong>

            <p>Needs your attention</p>
        </div>

    </div>

</section>

<section class="notification-history">

    <div class="notification-history-header">

        <div>
            <h2>Notification History</h2>

            <p>View and manage your internship notifications.</p>
        </div>

        <div class="notification-filters">

            <button type="button"
                    class="filter-btn active"
                    data-filter="all">
                All
            </button>

            <button type="button"
                    class="filter-btn"
                    data-filter="unread">
                Unread
            </button>

            <button type="button"
                    class="filter-btn"
                    data-filter="read">
                Read
            </button>

        </div>

    </div>

    <div class="notification-list">

    <?php if (empty($notifications)): ?>

        <div class="notification-empty">
            <span>🔔</span>
            <h3>No notifications yet</h3>
            <p>Your internship updates will appear here.</p>
        </div>

    <?php else: ?>

        <?php foreach ($notifications as $notification): ?>

            <?php
                $isRead = (int) $notification['is_read'] === 1;

                $key = $notification['notification_key'] ?? '';

                $icon = '🔔';
                $detailsLink = '';

               if (strpos($key, 'coordinator_student_') === 0) {

    $icon = '👥';
    $detailsLink = 'students_record.php';

} elseif (strpos($key, 'coordinator_supervisor_') === 0) {

    $icon = '👨‍💼';
    $detailsLink = 'supervisor_management.php';

} elseif (strpos($key, 'coordinator_assignment_') === 0) {

    $icon = '🏢';
    $detailsLink = 'students_record.php';

} elseif (strpos($key, 'coordinator_submission_') === 0) {

    $icon = '📝';
    $detailsLink = 'report_generation.php?report=requirements';

} elseif (strpos($key, 'coordinator_attendance_') === 0) {

    $icon = '📅';
    $detailsLink = 'attendance_monitoring.php';

} elseif (strpos($key, 'coordinator_evaluation_') === 0) {

    $icon = '⭐';
    $detailsLink = 'evaluation_records.php';

}
            ?>

            <article
                class="notification-item <?= $isRead ? 'read' : 'unread' ?>"
                data-status="<?= $isRead ? 'read' : 'unread' ?>"
            >

                <div class="notification-item-icon">
                    <?= e($icon) ?>
                </div>

                <div class="notification-item-content">

                    <div class="notification-item-heading">

                        <h3><?= e($notification['title']) ?></h3>

                        <?php if (!$isRead): ?>
                            <span class="unread-dot"></span>
                        <?php endif; ?>

                    </div>

                    <p class="notification-message">
                        <?= e($notification['message']) ?>
                    </p>

                    <p class="notification-date">
                        <?= e(date(
                            'F j, Y \a\t h:i A',
                            strtotime($notification['created_at'])
                        )) ?>
                    </p>

                    <div class="notification-actions">

                        <?php if ($detailsLink !== ''): ?>

                            <a href="<?= e($detailsLink) ?>"
                               class="notification-details-btn">
                                View Details →
                            </a>

                        <?php endif; ?>

                        <?php if (!$isRead): ?>

                            <form method="POST">

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e($_SESSION['coordinator_notification_csrf']) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="notification_id"
                                    value="<?= (int) $notification['notification_id'] ?>"
                                >

                                <button
                                    type="submit"
                                    class="mark-read-btn"
                                >
                                    ✓ Mark as Read
                                </button>

                            </form>

                        <?php else: ?>

                            <span class="notification-read-label">
                                ✓✓ Read
                            </span>

                        <?php endif; ?>

                    </div>

                </div>

            </article>

        <?php endforeach; ?>

    <?php endif; ?>

</div>

<div class="notification-empty" id="filterEmpty" hidden>
    <span>🔔</span>
    <h3>No matching notifications</h3>
    <p>There are no notifications under this filter.</p>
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



<script>
document.addEventListener('DOMContentLoaded', function () {

    const filterButtons = document.querySelectorAll('.filter-btn');

    const notificationItems = document.querySelectorAll(
        '.notification-item'
    );

    const filterEmpty = document.getElementById('filterEmpty');

    filterButtons.forEach(button => {

        button.addEventListener('click', function () {

            const filter = this.dataset.filter;

            filterButtons.forEach(btn => {
                btn.classList.remove('active');
            });

            this.classList.add('active');

            let visibleCount = 0;

            notificationItems.forEach(item => {

                const status = item.dataset.status;

                const shouldShow =
                    filter === 'all' || status === filter;

                item.hidden = !shouldShow;

                if (shouldShow) {
                    visibleCount++;
                }

            });

            filterEmpty.hidden =
                visibleCount > 0 ||
                notificationItems.length === 0;

        });

    });

});
</script>

<script>
async function updateCoordinatorBadges() {

    try {

        const response = await fetch(
            'supervisor_management.php?badge_count=1',
            { cache: 'no-store' }
        );

        if (!response.ok) return;

        const data = await response.json();

        const supervisorBadge = document.getElementById(
            'supervisor-management-badge'
        );

        if (supervisorBadge) {

            const count = Number(data.count);

            if (!Number.isFinite(count)) return;

            supervisorBadge.textContent = count;
            supervisorBadge.hidden = count === 0;

        }

    } catch (error) {

        console.error('Badge update failed:', error);

    }

}

updateCoordinatorBadges();

setInterval(updateCoordinatorBadges, 10000);
</script>

<script src="../assets/js/coordinator.js?v=2"></script>

</body>
</html>