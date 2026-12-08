
<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

// Only logged-in supervisors can access this page
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'supervisor'
) {
    header('Location: ../auth/login.php');
    exit;
}

$userId = $_SESSION['user_id'];

$supervisorName = $_SESSION['full_name'] ?? 'Supervisor';

// Retrieve supervisor profile photo
$stmt = $pdo->prepare("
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

// Find the supervisor ID
$stmt = $pdo->prepare("
    SELECT supervisor_id
    FROM supervisors
    WHERE user_id = ?
");
$stmt->execute([$userId]);
$supervisorId = $stmt->fetchColumn();

if (!$supervisorId) {
    exit('Supervisor record not found.');
}

// Get assigned interns
$stmt = $pdo->prepare("
    SELECT
        ia.assignment_id,
        s.school_id,
        u.full_name,
        u.email,
        s.program,
        s.year_level,
        ia.start_date,
        ia.end_date,
        ia.required_hours,
        ia.status
    FROM internship_assignments ia
    INNER JOIN students s
        ON ia.student_id = s.student_id
    INNER JOIN users u
        ON s.user_id = u.user_id
    WHERE ia.supervisor_id = ?
    ORDER BY u.full_name ASC
");

$stmt->execute([$supervisorId]);
$interns = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Count assigned interns not yet viewed by supervisor
$stmt = $pdo->prepare("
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


?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assigned Interns</title>
    
<link rel="stylesheet" href="../assets/css/supervisor/supervisor.css?v=9">

<link rel="stylesheet" href="../assets/css/supervisor/assigned_interns.css?v=4">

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

            <a href="assigned_interns.php" class="active" title="Assigned Interns">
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



    

    <header class="topbar">

        <div>
            <h1>Assigned Interns</h1>

            <p class="topbar-subtitle">
                View students assigned to your company.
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

        <?= htmlspecialchars($initials) ?>

    <?php endif; ?>

</span>


                <span class="profile-details">
                    <strong>
                        <?= htmlspecialchars($supervisorName) ?>
                    </strong>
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

    <!-- ASSIGNED INTERNS BANNER -->

<section class="assigned-interns-banner">

    <div class="intern-banner-text">

        <h2>Mentor, Support, and Empower!</h2>

        <p>
            Guide your interns toward growth,
            learning, and professional success.
        </p>

    </div>

    <div class="intern-banner-icon">

        <svg viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.5"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="5" y="4" width="14" height="18" rx="2"/>
            <rect x="9" y="2" width="6" height="4" rx="1"/>

            <circle cx="9" cy="10" r="1.5"/>
            <path d="M6.5 15v-1a2.5 2.5 0 0 1 5 0v1"/>

            <path d="M14 10h2"/>
            <path d="M14 14h2"/>
            <path d="m9 18 2 2 5-4"/>

        </svg>

    </div>

</section>

    <div class="card">
        <h2>Intern List</h2>

       <div class="intern-search">

    <svg viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="2"
         stroke-linecap="round"
         stroke-linejoin="round">

        <circle cx="11" cy="11" r="7"/>
        <path d="m20 20-4-4"/>

    </svg>

    <input
        type="text"
        id="searchInput"
        placeholder="Search intern..."
        aria-label="Search interns"
        onkeyup="searchInterns()"
    >

</div>

       <div class="intern-table-wrap">
    <table id="internTable">
                <thead>
                    <tr>
                        <th>Student ID</th>
                        <th>Full Name</th>
                        <th>Program</th>
                        <th>Year Level</th>
                        <th>Required Hours</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($interns)): ?>
                    <tr>
                        <td colspan="7">No assigned interns found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($interns as $intern): ?>
                    <tr>
                        <td><?= htmlspecialchars($intern['school_id']) ?></td>
                        <td><?= htmlspecialchars($intern['full_name']) ?></td>
                        <td><?= htmlspecialchars($intern['program']) ?></td>
                        <td><?= htmlspecialchars($intern['year_level']) ?></td>
                        <td><?= htmlspecialchars($intern['required_hours']) ?></td>
                        <td>
    <span class="intern-status status-<?= htmlspecialchars(strtolower($intern['status'])) ?>">
        <?= htmlspecialchars($intern['status']) ?>
    </span>
</td>
                        <td>
                           <a class="view-intern-btn"
   href="intern_profile.php?assignment_id=<?= urlencode($intern['assignment_id']) ?>">

    <svg viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="2"
         stroke-linecap="round"
         stroke-linejoin="round">

        <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/>
        <circle cx="12" cy="12" r="3"/>

    </svg>

    View Profile

</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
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
function searchInterns() {
    const input = document.getElementById('searchInput').value.toLowerCase();
    const rows = document.querySelectorAll('#internTable tbody tr');

    rows.forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(input)
            ? ''
            : 'none';
    });
}
</script>

<script src="../assets/js/supervisor.js?v=3"></script>

</body>
</html>

