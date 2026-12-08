<?php

session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

// Supervisor access only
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

function e($value) {
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$userId = (int) $_SESSION['user_id'];

$supervisorName = $_SESSION['full_name'] ?? 'Supervisor';

// Retrieve supervisor profile photo
$stmt = $db->prepare("
    SELECT profile_photo
    FROM users
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);

$profilePhoto = $stmt->fetchColumn() ?: null;

$nameParts = preg_split('/\s+/', trim($supervisorName));
$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

// Get logged-in supervisor
$stmt = $db->prepare("
    SELECT supervisor_id, company_id
    FROM supervisors
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);

$supervisor = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$supervisor) {
    exit('Supervisor record not found.');
}

$supervisorId = (int) $supervisor['supervisor_id'];
$companyId = (int) $supervisor['company_id'];

// CSRF protection
if (empty($_SESSION['supervisor_notification_csrf'])) {
    $_SESSION['supervisor_notification_csrf'] =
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
        $_SESSION['supervisor_notification_csrf'],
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
// NEW ASSIGNED INTERN NOTIFICATIONS
// ========================================

$stmt = $db->prepare("
    SELECT
        ia.assignment_id,
        u.full_name,
        s.school_id
    FROM internship_assignments ia
    INNER JOIN students s
        ON s.student_id = ia.student_id
    INNER JOIN users u
        ON u.user_id = s.user_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
      AND ia.status = 'active'
");

$stmt->execute([$supervisorId, $companyId]);

$assignedInterns = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($assignedInterns as $intern) {

    createNotification(
        $db,
        $userId,
        'supervisor_assignment_' . $intern['assignment_id'],
        'New Intern Assigned',
        $intern['full_name'] . ' (' .
        $intern['school_id'] .
        ') has been assigned to you for internship supervision.'
    );
}

// ========================================
// NEW TASK SUBMISSION NOTIFICATIONS
// ========================================

$stmt = $db->prepare("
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
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
      AND ia.status = 'active'
");

$stmt->execute([$supervisorId, $companyId]);

$submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($submissions as $submission) {

    createNotification(
        $db,
        $userId,
        'supervisor_submission_' . $submission['submission_id'],
        'New Task Submission',
        $submission['full_name'] .
        ' submitted a task: "' .
        $submission['task_title'] . '".'
    );
}

// ========================================
// UPCOMING TASK DEADLINE NOTIFICATIONS
// ========================================

$today = date('Y-m-d');
$upcomingDate = date('Y-m-d', strtotime('+3 days'));

$stmt = $db->prepare("
    SELECT
        t.task_id,
        t.task_title,
        t.due_date,
        u.full_name
    FROM tasks t
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = t.assignment_id
    INNER JOIN students s
        ON s.student_id = ia.student_id
    INNER JOIN users u
        ON u.user_id = s.user_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
      AND ia.status = 'active'
      AND t.status IN ('pending', 'in_progress')
      AND t.due_date BETWEEN ? AND ?
");

$stmt->execute([
    $supervisorId,
    $companyId,
    $today,
    $upcomingDate
]);

$upcomingTasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($upcomingTasks as $task) {

    createNotification(
        $db,
        $userId,
        'supervisor_deadline_' .
        $task['task_id'] . '_' . $task['due_date'],

        'Upcoming Task Deadline',

        'The task "' . $task['task_title'] .
        '" assigned to ' . $task['full_name'] .
        ' is due on ' .
        date('F j, Y', strtotime($task['due_date'])) . '.'
    );
}

// ========================================
// RETRIEVE SUPERVISOR NOTIFICATIONS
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
// SIDEBAR NOTIFICATION BADGES
// ========================================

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


// Count unread task submissions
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
      AND ia.company_id = ?
      AND ia.status = 'active'
      AND ssv.view_id IS NULL
");

$stmt->execute([$supervisorId, $companyId]);

$unreadSubmissionCount = (int) $stmt->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Notifications</title>

    <link rel="stylesheet"
          href="../assets/css/supervisor/supervisor.css?v=9">

    <link rel="stylesheet"href="../assets/css/supervisor/notifications.css?v=2">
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

            <a href="attendance_verification.php"
               title="Attendance Verification">

                <span class="nav-icon">🕒</span>
                <span class="nav-text">Attendance Verification</span>
            </a>

            <a href="evaluation_feedback.php"
               title="Evaluation &amp; Feedback">

                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluation &amp; Feedback</span>
            </a>

            

        </nav>

    </aside>

    <main class="main-content">

        <header class="topbar">

            <div>
                <h1>Notifications</h1>

                <p class="topbar-subtitle">
                    Stay updated with your interns and
                    important internship activities.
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

        <div class="dashboard-content notifications-page">

        <section class="notification-banner">

    <div class="notification-banner-text">
        <h2>Stay Up to Date!</h2>

        <p>
            Keep track of your interns and important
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

                if (strpos($key, 'supervisor_assignment_') === 0) {

                    $icon = '👥';
                    $detailsLink = 'assigned_interns.php';

                } elseif (strpos($key, 'supervisor_submission_') === 0) {

                    $icon = '📝';
                    $detailsLink = 'task_management.php';

                } elseif (strpos($key, 'supervisor_deadline_') === 0) {

                    $icon = '📅';
                    $detailsLink = 'task_management.php';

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
                                    value="<?= e($_SESSION['supervisor_notification_csrf']) ?>"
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

<script src="../assets/js/supervisor.js?v=3"></script>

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
async function updateSupervisorBadges() {

    try {

        const response = await fetch(
            'dashboard.php?badge_counts=1',
            { cache: 'no-store' }
        );

        if (!response.ok) return;

        const data = await response.json();

        const internBadge = document.getElementById(
            'assigned-interns-badge'
        );

        const taskBadge = document.getElementById(
            'task-management-badge'
        );

        if (internBadge) {

            const count = Number(data.interns) || 0;

            internBadge.textContent = count;
            internBadge.hidden = count === 0;

        }

        if (taskBadge) {

            const count = Number(data.submissions) || 0;

            taskBadge.textContent = count;
            taskBadge.hidden = count === 0;

        }

    } catch (error) {

        console.error('Badge update failed:', error);

    }

}

updateSupervisorBadges();

setInterval(updateSupervisorBadges, 10000);
</script>

</body>
</html>