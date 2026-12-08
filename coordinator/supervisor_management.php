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
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'coordinator') {
    header('Location: ../auth/login.php'); exit;
}
$db = $pdo ?? $conn ?? null;
if (!$db instanceof PDO) exit('Database connection error.');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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


// Live notification count for pending supervisors
if (isset($_GET['badge_count'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    try {
        $stmt = $db->prepare("
            SELECT COUNT(*)
            FROM users u
            INNER JOIN supervisors s
                ON s.user_id = u.user_id
            WHERE u.role = 'supervisor'
              AND u.account_status = 'pending'
        ");

        $stmt->execute();

        echo json_encode([
            'count' => (int) $stmt->fetchColumn()
        ]);

    } catch (Throwable $ex) {
        error_log('Supervisor badge count: ' . $ex->getMessage());

        http_response_code(500);

        echo json_encode([
            'error' => 'Unable to load notification count.'
        ]);
    }

    exit;
}

function e($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
if (empty($_SESSION['supervisor_csrf'])) $_SESSION['supervisor_csrf'] = bin2hex(random_bytes(32));
$error = '';
$notice = $_SESSION['supervisor_notice'] ?? '';
unset($_SESSION['supervisor_notice']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    $id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $action = (string)($_POST['action'] ?? '');
    if (!hash_equals($_SESSION['supervisor_csrf'], $token) || !$id || !in_array($action, ['approve','reject'], true)) {
        $error = 'Invalid request. Please try again.';
    } else {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("SELECT u.user_id, u.account_status FROM users u INNER JOIN supervisors s ON s.user_id=u.user_id WHERE u.user_id=? AND u.role='supervisor' FOR UPDATE");
            $stmt->execute([$id]);
            $supervisor = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$supervisor || $supervisor['account_status'] !== 'pending') {
                throw new DomainException('This supervisor is no longer pending.');
            }
            $newStatus = $action === 'approve' ? 'active' : 'rejected';
            $stmt = $db->prepare("UPDATE users SET account_status=? WHERE user_id=? AND role='supervisor' AND account_status='pending'");
            $stmt->execute([$newStatus, $id]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('Update failed.');
            $db->commit();
            $_SESSION['supervisor_notice'] = $action === 'approve' ? 'Supervisor approved successfully.' : 'Supervisor registration rejected.';
            header('Location: supervisor_management.php'); exit;
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Supervisor management: '.$ex->getMessage());
            $error = $ex instanceof DomainException ? $ex->getMessage() : 'Unable to update supervisor. Check that account_status supports rejected.';
        }
    }
}
$supervisors = [];
try {
    $stmt = $db->query("SELECT u.user_id,u.full_name,u.email,u.account_status,s.position,c.company_name FROM supervisors s INNER JOIN users u ON u.user_id=s.user_id LEFT JOIN companies c ON c.company_id=s.company_id WHERE u.role='supervisor' ORDER BY CASE u.account_status WHEN 'pending' THEN 0 WHEN 'active' THEN 1 ELSE 2 END,u.full_name");
    $supervisors = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) { error_log($ex->getMessage()); $error = 'Unable to load supervisors.'; }
$pending = array_filter($supervisors, fn($s)=>$s['account_status']==='pending');
// Count pending supervisor registrations
$unreadSupervisorCount = count($pending);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Supervisor Management</title>

    <link rel="stylesheet"
          href="../assets/css/coordinator/coordinator.css?v=7">

    <link rel="stylesheet"
          href="../assets/css/coordinator/supervisor_management.css?v=2">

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

            <a href="supervisor_management.php"
               class="active"
               title="Supervisor Management">

                <span class="nav-icon">👨‍💼</span>

                <span class="nav-text">Supervisor Management</span>

                <span class="sidebar-badge"
                      id="supervisor-management-badge"
                      <?= $unreadSupervisorCount === 0 ? 'hidden' : '' ?>>

                    <?= $unreadSupervisorCount > 0 ? $unreadSupervisorCount : '' ?>

                </span>

            </a>

            <a href="attendance_monitoring.php" title="Attendance Monitoring">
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

<main class="main-content">

    <!-- TOPBAR -->

    <header class="topbar">

        <div>
            <h1>Supervisor Management</h1>

            <p class="topbar-subtitle">
                Manage and review supervisor registrations.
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

<section class="supervisor-banner">

    <div class="supervisor-banner-content">

        <h1>Manage Company Supervisors</h1>

        <p>
            Review supervisor registrations, manage approvals,
            and monitor registered company supervisors.
        </p>

    </div>

    <div class="supervisor-banner-icon">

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

            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>

            <circle cx="9" cy="7" r="4"/>

            <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>

            <path d="M16 3.13a4 4 0 0 1 0 7.75"/>

        </svg>

    </div>

</section>
<?php if ($notice): ?><div class="notice"><?=e($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="error"><?=e($error)?></div><?php endif; ?>
<section class="card pending-card">

    <div class="supervisor-section-header">

        <div class="supervisor-section-icon">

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
                <path d="M12 13v3"/>
                <path d="M12 18h.01"/>

            </svg>

        </div>

        <h2>Pending Supervisors (<?= count($pending) ?>)</h2>

    </div>

    <div class="table-wrap">

        <table>

            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Company</th>
                    <th>Position</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody>
<?php if (!$pending): ?>

    <tr>

        <td colspan="5" class="empty-cell">

            <div class="empty-state">

                <svg width="42" height="42"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.5"
                     stroke-linecap="round"
                     stroke-linejoin="round"
                     aria-hidden="true">

                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>

                </svg>

                <p>No pending supervisor registrations.</p>

            </div>

        </td>

    </tr>

<?php endif; ?>
<?php foreach ($pending as $s): ?><tr><td><?=e($s['full_name'])?></td><td><?=e($s['email'])?></td><td><?=e($s['company_name'])?></td><td><?=e($s['position'])?></td><td><div class="actions">
<form method="post"><input type="hidden" name="csrf_token" value="<?=e($_SESSION['supervisor_csrf'])?>"><input type="hidden" name="user_id" value="<?=(int)$s['user_id']?>"><input type="hidden" name="action" value="approve">
<button type="submit"
        class="approve"
        onclick="return confirm('Approve this supervisor?')">

    <svg width="16" height="16"
         viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="2"
         stroke-linecap="round"
         stroke-linejoin="round"
         aria-hidden="true">

        <path d="m5 12 4 4L19 6"/>

    </svg>

    Approve

</button>
</form>
<form method="post"><input type="hidden" name="csrf_token" value="<?=e($_SESSION['supervisor_csrf'])?>"><input type="hidden" name="user_id" value="<?=(int)$s['user_id']?>"><input type="hidden" name="action" value="reject">

<button type="submit"
        class="reject"
        onclick="return confirm('Reject this supervisor registration?')">

    <svg width="16" height="16"
         viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="2"
         stroke-linecap="round"
         aria-hidden="true">

        <path d="m18 6-12 12"/>
        <path d="m6 6 12 12"/>

    </svg>

    Reject

</button>

</form>
</div></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="card"><h2>All Supervisors</h2><div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Company</th><th>Position</th><th>Status</th></tr></thead><tbody>
<?php if (!$supervisors): ?><tr><td colspan="5">No supervisors registered yet.</td></tr><?php endif; ?>
<?php foreach ($supervisors as $s): ?><tr><td><?=e($s['full_name'])?></td><td><?=e($s['email'])?></td><td><?=e($s['company_name'])?></td><td><?=e($s['position'])?></td><td>
   <span class="status status-<?= e(strtolower($s['account_status'])) ?>">
    <?= e($s['account_status']) ?>
</span>
</td></tr><?php endforeach; ?></tbody></table></div></section>

    </div>

</main><footer class="dashboard-footer">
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

async function updateSupervisorBadge() {
    try {
        const response = await fetch(
            'supervisor_management.php?badge_count=1',
            { cache: 'no-store' }
        );

        if (!response.ok) return;

        const data = await response.json();
        const badge = document.getElementById('supervisor-management-badge');

        if (!badge) return;

        const count = Number(data.count) || 0;

        badge.textContent = count > 0 ? count : '';
        badge.hidden = count === 0;

    } catch (error) {
        console.error('Supervisor badge update failed:', error);
    }
}

updateSupervisorBadge();
setInterval(updateSupervisorBadge, 10000);
</script>

<script src="../assets/js/coordinator.js?v=2"></script>

</body>
</html>
