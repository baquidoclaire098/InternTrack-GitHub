
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

require_once '../config/profile_photo.php';
date_default_timezone_set('Asia/Manila');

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

if (empty($_SESSION['notification_csrf'])) {
    $_SESSION['notification_csrf'] = bin2hex(random_bytes(32));
}

// Get student
$stmt = $db->prepare("
    SELECT student_id
    FROM students
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);
$studentId = $stmt->fetchColumn();

if (!$studentId) {
    exit('Student profile not found.');
}

// Read notification status will be stored in the database.

$notifications = [];

// Check whether the coordinator has assigned this student.
$stmt = $db->prepare("
    SELECT assignment_id, status
    FROM internship_assignments
    WHERE student_id = ? AND status = 'active'
    ORDER BY assignment_id DESC LIMIT 1
");
$stmt->execute([$studentId]);
$activeAssignment = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$activeAssignment) {
    $notifications[] = [
        'id' => 'assignment_pending_' . $studentId,
        'title' => 'Waiting for Internship Assignment',
        'message' => 'Please wait until your Internship Coordinator assigns you to a company and supervisor.',
        'date' => '',
        'link' => 'dashboard.php'
    ];
} else {
    $notifications[] = [
        'id' => 'assignment_active_' . $activeAssignment['assignment_id'],
        'title' => 'Internship Assignment Active',
        'message' => 'Your internship assignment is active. You can now access your tasks, attendance, progress and evaluations.',
        'date' => '',
        'link' => 'dashboard.php'
    ];
}

if ($activeAssignment) {
// Get task notifications
$stmt = $db->prepare("
    SELECT
        t.task_id,
        t.task_title,
        t.status,
        t.created_at
    FROM tasks t
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = t.assignment_id
    WHERE ia.student_id = ?
    ORDER BY t.created_at DESC
");

$stmt->execute([$studentId]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $task) {
    $notifications[] = [
        'id' => 'task_' . $task['task_id'],
        'title' => 'Assigned Task',
        'message' => 'Task: ' . $task['task_title']
            . ' | Status: ' . $task['status'],
        'date' => $task['created_at'],
        'link' => 'tasks.php'
    ];
}

// Get upcoming task deadline reminders
$stmt = $db->prepare("
    SELECT
        t.task_id,
        t.task_title,
        t.due_date
    FROM tasks t
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = t.assignment_id
    WHERE ia.student_id = ?
      AND ia.status = 'active'
      AND t.due_date IS NOT NULL
      AND t.due_date BETWEEN CURDATE()
                         AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)
      AND t.status IN ('pending', 'in_progress')
    ORDER BY t.due_date ASC
");

$stmt->execute([$studentId]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $task) {

    $daysLeft = (int) (
        (new DateTimeImmutable($task['due_date']))
            ->diff(new DateTimeImmutable('today'))
            ->format('%r%a')
    );

    // Due date minus today
    $daysLeft = -$daysLeft;

    if ($daysLeft === 0) {
        $deadlineMessage = 'This task is due TODAY!';
    } elseif ($daysLeft === 1) {
        $deadlineMessage = 'This task is due TOMORROW!';
    } else {
        $deadlineMessage = 'This task is due in '
            . $daysLeft . ' days.';
    }

    $notifications[] = [
        'id' => 'deadline_' . $task['task_id'] . '_' . $task['due_date'],
        'title' => 'Upcoming Task Deadline',
        'message' => $task['task_title'] . ' — ' . $deadlineMessage,
        'date' => $task['due_date'],
        'link' => 'tasks.php'
    ];
}

// Get task submission review notifications
$stmt = $db->prepare("
    SELECT
        ts.submission_id,
        ts.review_status,
        ts.supervisor_feedback,
        ts.reviewed_at,
        t.task_title
    FROM task_submissions ts
    INNER JOIN tasks t
        ON t.task_id = ts.task_id
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = t.assignment_id
    WHERE ia.student_id = ?
      AND ts.review_status IN ('approved', 'revision_required')
    ORDER BY ts.reviewed_at DESC
");

$stmt->execute([$studentId]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $submission) {

    $approved = $submission['review_status'] === 'approved';

    $notifications[] = [
        'id' => 'review_' . $submission['submission_id'],
        'title' => $approved
            ? 'Task Approved'
            : 'Revision Required',
        'message' => 'Task: ' . $submission['task_title']
            . ($approved
                ? ' — Your submission has been approved.'
                : ' — Your supervisor requested a revision.')
            . (!empty($submission['supervisor_feedback'])
                ? ' Feedback: ' . $submission['supervisor_feedback']
                : ''),
        'date' => $submission['reviewed_at'] ?? '',
        'link' => 'tasks.php'
    ];
}
// Get verified attendance notifications
$stmt = $db->prepare("
    SELECT
        a.attendance_id,
        a.attendance_date,
        a.rendered_hours,
        a.created_at
    FROM attendance a
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = a.assignment_id
    WHERE ia.student_id = ?
      AND a.status = 'verified'
    ORDER BY a.attendance_date DESC
");

$stmt->execute([$studentId]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $attendance) {
    $notifications[] = [
        'id' => 'attendance_' . $attendance['attendance_id'],
        'title' => 'Attendance Verified',
        'message' => 'Your attendance for '
            . $attendance['attendance_date']
            . ' is verified. Rendered hours: '
            . number_format(
                (float) $attendance['rendered_hours'],
                2
            ),
        'date' => $attendance['created_at'],
        'link' => 'attendance.php'
    ];
}

// Get evaluation notifications
$stmt = $db->prepare("
    SELECT
        ev.evaluation_id,
        ev.overall_rating,
        ev.created_at
    FROM evaluations ev
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = ev.assignment_id
    WHERE ia.student_id = ?
    ORDER BY ev.created_at DESC
");

$stmt->execute([$studentId]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $evaluation) {
    $notifications[] = [
        'id' => 'evaluation_' . $evaluation['evaluation_id'],
        'title' => 'New Evaluation',
        'message' => 'Your supervisor submitted an evaluation. '
            . 'Overall rating: '
            . number_format(
                (float) $evaluation['overall_rating'],
                2
            ) . '/5',
        'date' => $evaluation['created_at'],
        'link' => 'evaluation.php'
    ];
}

}


// ==========================================
// SAVE GENERATED NOTIFICATIONS TO DATABASE
// ==========================================

$saveNotification = $db->prepare("
    INSERT INTO notifications
        (user_id, notification_key, title, message, is_read)
    VALUES (?, ?, ?, ?, 0)
    ON DUPLICATE KEY UPDATE
        title = VALUES(title),
        message = VALUES(message)
");

foreach ($notifications as $notification) {
    $saveNotification->execute([
        $userId,
        $notification['id'],
        $notification['title'],
        $notification['message']
    ]);
}

// Load saved read notification statuses from database
$stmt = $db->prepare("
    SELECT notification_key
    FROM notifications
    WHERE user_id = ?
      AND is_read = 1
      AND notification_key IS NOT NULL
");

$stmt->execute([$userId]);

$readNotifications = array_fill_keys(
    $stmt->fetchAll(PDO::FETCH_COLUMN),
    true
);

// Sort latest first
usort($notifications, function ($a, $b) {
    return strcmp(
        (string) $b['date'],
        (string) $a['date']
    );
});

// Only mark a notification as read if it belongs to this student.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['notification_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('Invalid request.');
    }
    $notificationId = (string) ($_POST['notification_id'] ?? '');
    $validIds = array_column($notifications, 'id');
    if (in_array($notificationId, $validIds, true)) {
       $stmt = $db->prepare("
    INSERT INTO notifications
        (user_id, notification_key, title, message, is_read, read_at)
    VALUES (?, ?, ?, ?, 1, NOW())
    ON DUPLICATE KEY UPDATE
        is_read = 1,
        read_at = NOW()
");

$selectedNotification = null;

foreach ($notifications as $notification) {
    if ($notification['id'] === $notificationId) {
        $selectedNotification = $notification;
        break;
    }
}

if ($selectedNotification !== null) {
    $stmt->execute([
        $userId,
        $notificationId,
        $selectedNotification['title'],
        $selectedNotification['message']
    ]);
}
    }
    header('Location: notifications.php');
    exit;
}

$totalNotifications = count($notifications);
$unreadCount = 0;

foreach ($notifications as $notification) {
    if (empty($readNotifications[$notification['id']])) {
        $unreadCount++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Student Notifications</title>

   <link rel="stylesheet" href="../assets/css/student/student.css?v=26">
   <link rel="stylesheet" href="../assets/css/student/student-notifications.css?v=2">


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
                <strong>InternTrack</strong>
                <small>Student Intern</small>
            </div>

            <button type="button"
                    class="sidebar-toggle"
                    id="sidebarToggle"
                    aria-label="Toggle sidebar"
                    aria-expanded="true">◀</button>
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

            <a href="progress.php" title="My Progress">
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

    <?php
// Get student information for the topbar
$stmt = $db->prepare("
    SELECT u.full_name, s.school_id,  u.profile_photo
    FROM students s
    INNER JOIN users u ON u.user_id = s.user_id
    WHERE s.student_id = ?
    LIMIT 1
");
$stmt->execute([$studentId]);
$studentInfo = $stmt->fetch(PDO::FETCH_ASSOC);

$studentName = $studentInfo['full_name'] ?? 'Student';
$schoolId = $studentInfo['school_id'] ?? 'N/A';

$nameParts = preg_split('/\s+/', trim($studentName));
$initials = strtoupper(substr($nameParts[0] ?? 'S', 0, 1));

if (count($nameParts) > 1) {
    $initials .= strtoupper(substr(end($nameParts), 0, 1));
}
?>

<header class="topbar">

    <div>
        <p class="topbar-eyebrow">INTERNTRACK WORKSPACE</p>
        <h1>Notifications</h1>
        <p class="topbar-subtitle">
            Stay updated with your internship activities.
        </p>
    </div>

    <div class="profile-wrapper">

        <button type="button"
                class="profile-button"
                id="profileToggle"
                aria-expanded="false"
                aria-controls="profileDropdown">

           <span class="profile-avatar">

    <?php if (hasProfilePhoto($studentInfo['profile_photo'] ?? null)): ?>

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

        <div class="profile-dropdown"
             id="profileDropdown"
             hidden>

            <a href="notifications.php" id="notification-link">
                <span>🔔 Notifications</span>
                <span class="sidebar-badge"
                      id="notifications-badge"
                      hidden></span>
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
    <div class="notifications-page">

    <section class="notification-banner">

    <div class="notification-banner-icon">
        <svg width="36" height="36"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.8"
             stroke-linecap="round"
             stroke-linejoin="round">
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>
            <path d="M3 3 1 6M21 3l2 3"/>
        </svg>
    </div>

    <div class="notification-banner-text">
        <h1>Notifications</h1>

        <p>
            Stay updated with your internship activities,
            task reminders, and supervisor feedback.
        </p>
    </div>

    <div class="notification-banner-decoration"
         aria-hidden="true">

        <svg width="140" height="140"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="0.8"
             stroke-linecap="round"
             stroke-linejoin="round">
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>
            <path d="M3 3 1 6M21 3l2 3"/>
        </svg>

    </div>

</section>

    

    

  <section class="notification-history-card">

    <div class="notification-history-header">

        <h2 class="notification-section-heading">

            <span class="notification-heading-icon">
                <svg width="22" height="22"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="M12 7v5l4 2"/>
                </svg>
            </span>

            Notification History

        </h2>

    </div>

    <!-- Notification Filters -->
    <div class="notification-filters">

        <button type="button"
                class="notification-filter active"
                data-filter="all"
                aria-pressed="true">
            All
            <span><?= $totalNotifications ?></span>
        </button>

        <button type="button"
                class="notification-filter"
                data-filter="unread"
                aria-pressed="false">
            Unread
            <span><?= $unreadCount ?></span>
        </button>

        <button type="button"
                class="notification-filter"
                data-filter="read"
                aria-pressed="false">
            Read
            <span>
                <?= $totalNotifications - $unreadCount ?>
            </span>
        </button>

    </div>

        <?php if (empty($notifications)): ?>

            <p>No notifications available yet.</p>

        <?php else: ?>

           <?php foreach ($notifications as $notification): ?>

    <?php
        $isRead = !empty(
            $readNotifications[$notification['id']]
        );

        $notificationIcon = match ($notification['title']) {

            'New Evaluation' =>
                '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9Z"/>',

            'Upcoming Task Deadline' =>
                '<circle cx="12" cy="12" r="9"/>
                 <path d="M12 7v5l3 2M4 3 2 5M20 3l2 2"/>',

            'Assigned Task' =>
                '<rect x="5" y="4" width="14" height="17" rx="2"/>
                 <path d="M9 4V2h6v2M9 10h6M9 14h6M9 18h4"/>',

            'Task Approved', 'Attendance Verified' =>
                '<circle cx="12" cy="12" r="9"/>
                 <path d="m8 12 3 3 5-6"/>',

            'Revision Required' =>
                '<path d="M12 20H4V4h12v5"/>
                 <path d="m10 17 1-4 7-7 3 3-7 7-4 1Z"/>',

            'Internship Assignment Active',
            'Waiting for Internship Assignment' =>
                '<rect x="3" y="7" width="18" height="14" rx="2"/>
                 <path d="M8 7V3h8v4M3 12h18M10 12v3h4v-3"/>',

            default =>
                '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
                 <path d="M10 21h4"/>'
        };
    ?>

    <article class="notification-item <?= $isRead ? 'is-read' : 'is-unread' ?>"
             data-status="<?= $isRead ? 'read' : 'unread' ?>">

        <div class="notification-item-icon">

            <svg width="25" height="25"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <?= $notificationIcon ?>

            </svg>

        </div>

        <div class="notification-item-content">

            <div class="notification-item-header">

                <h3><?= e($notification['title']) ?></h3>

                <?php if (!$isRead): ?>

                    <span class="notification-unread-dot"
                          aria-label="Unread"></span>

                <?php endif; ?>

            </div>

            <p class="notification-message">
                <?= e($notification['message']) ?>
            </p>

            <?php if (!empty($notification['date'])): ?>

                <div class="notification-date">

                    <svg width="14" height="14"
                         viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="1.8">
                        <circle cx="12" cy="12" r="9"/>
                        <path d="M12 7v5l3 2"/>
                    </svg>

                    <?= e($notification['date']) ?>

                </div>

            <?php endif; ?>

            <div class="notification-actions">

                <a class="notification-details-link"
                   href="<?= e($notification['link']) ?>">

                    View Details

                    <svg width="16" height="16"
                         viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="2">
                        <path d="M5 12h14m-6-6 6 6-6 6"/>
                    </svg>

                </a>

                <?php if (!$isRead): ?>

                    <form method="POST">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= e($_SESSION['notification_csrf']) ?>">

                        <input type="hidden"
                               name="notification_id"
                               value="<?= e($notification['id']) ?>">

                        <button type="submit"
                                class="notification-read-btn">

                            Mark as Read

                        </button>

                    </form>

                <?php else: ?>

                    <span class="notification-read-status">

                        <svg width="18" height="18"
                             viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="1.8"
                             stroke-linecap="round"
                             stroke-linejoin="round">
                            <path d="m2 12 5 5L17 7"/>
                            <path d="m12 16 3 3 7-8"/>
                        </svg>

                        Read

                    </span>

                <?php endif; ?>

            </div>

        </div>

    </article>

<?php endforeach; ?>

<?php endif; ?>

<div class="notification-filter-empty"
     id="notificationFilterEmpty"
     hidden>

    <svg width="48" height="48"
         viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="1.5"
         stroke-linecap="round"
         stroke-linejoin="round">
        <rect x="3" y="5" width="18" height="15" rx="3"/>
        <path d="m3 8 9 6 9-6"/>
    </svg>

    <h3>No notifications found</h3>

    <p>There are no notifications in this category.</p>

</div>

</section>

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

// Notification Filters
const filterButtons = document.querySelectorAll(
    '.notification-filter'
);

const notificationItems = document.querySelectorAll(
    '.notification-item'
);

const filterEmpty = document.getElementById(
    'notificationFilterEmpty'
);

filterButtons.forEach(function (button) {

    button.addEventListener('click', function () {

        const selectedFilter = button.dataset.filter;

        filterButtons.forEach(function (filter) {
            filter.classList.remove('active');
            filter.setAttribute('aria-pressed', 'false');
        });

        button.classList.add('active');
        button.setAttribute('aria-pressed', 'true');

        let visibleCount = 0;

        notificationItems.forEach(function (item) {

            const matches =
                selectedFilter === 'all' ||
                item.dataset.status === selectedFilter;

            item.hidden = !matches;

            if (matches) {
                visibleCount++;
            }

        });

        if (filterEmpty) {
            filterEmpty.hidden =
                visibleCount > 0 ||
                (selectedFilter === 'all' &&
                 notificationItems.length === 0);
        }

    });

});

});

</script>

<script src="../assets/js/student.js?v=21"></script>
</body>
</html>
