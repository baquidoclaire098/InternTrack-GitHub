
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once '../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

// Student access only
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

function ratingLabel($rating)
{
    $labels = [
        1 => 'Poor',
        2 => 'Fair',
        3 => 'Satisfactory',
        4 => 'Very Good',
        5 => 'Excellent'
    ];

    $rounded = (int) round((float) $rating);

    return $labels[$rounded] ?? 'Not Rated';
}

// Get student information
$stmt = $db->prepare("
    SELECT
        s.student_id,
        s.school_id,
        s.program,
        u.full_name,
         u.profile_photo
    FROM students s
    INNER JOIN users u
        ON u.user_id = s.user_id
    WHERE s.user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    exit('Student profile not found.');
}

$studentId = (int) $student['student_id'];

// Mark student's evaluations as read when opening this page
$stmt = $db->prepare("
    UPDATE evaluations e
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = e.assignment_id
    SET
        e.is_read = 1,
        e.read_at = NOW()
    WHERE ia.student_id = ?
      AND e.is_read = 0
");

$stmt->execute([$studentId]);

// Only an active assignment unlocks evaluation details.
$stmt = $db->prepare("SELECT assignment_id FROM internship_assignments WHERE student_id = ? AND status = 'active' LIMIT 1");
$stmt->execute([$studentId]);
$hasActiveAssignment = $stmt->fetchColumn() !== false;
$evaluations = [];

if ($hasActiveAssignment) {
// Get evaluations belonging to this student
$stmt = $db->prepare("
    SELECT
        ev.evaluation_id,
        ev.work_performance,
        ev.attendance_rating,
        ev.professionalism,
        ev.overall_rating,
        ev.feedback,
        ev.created_at,
        ia.assignment_id,
        c.company_name,
        u.full_name AS supervisor_name
    FROM evaluations ev
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = ev.assignment_id
    INNER JOIN companies c
        ON c.company_id = ia.company_id
    INNER JOIN supervisors sup
        ON sup.supervisor_id = ev.supervisor_id
    INNER JOIN users u
        ON u.user_id = sup.user_id
    WHERE ia.student_id = ?
    ORDER BY
        ev.created_at DESC,
        ev.evaluation_id DESC
");

$stmt->execute([$studentId]);
$evaluations = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalEvaluations = count($evaluations);

$latestEvaluation = $totalEvaluations > 0
    ? $evaluations[0]
    : null;

$averageRating = 0;

if ($totalEvaluations > 0) {
    $totalRating = 0;

    foreach ($evaluations as $evaluation) {
        $totalRating += (float) $evaluation['overall_rating'];
    }

    $averageRating = $totalRating / $totalEvaluations;
}
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Evaluation &amp; Feedback</title>

    <link rel="stylesheet" href="../assets/css/student/student.css?v=26">
    <link rel="stylesheet" href="../assets/css/student/student-evaluation.css?v=2">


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

            <a href="evaluation.php" class="active" title="Evaluations">
                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluations</span>
                <span class="sidebar-badge" id="evaluation-badge" hidden></span>
            </a>

        </nav>
    </aside>

    <main class="main-content">

    <?php
$studentName = $student['full_name'] ?? 'Student';
$schoolId = $student['school_id'] ?? 'N/A';

$nameParts = preg_split('/\s+/', trim($studentName));
$initials = strtoupper(substr($nameParts[0] ?? 'S', 0, 1));

if (count($nameParts) > 1) {
    $initials .= strtoupper(substr(end($nameParts), 0, 1));
}
?>

<header class="topbar">

    <div>
        <p class="topbar-eyebrow">INTERNTRACK WORKSPACE</p>
        <h1>Evaluations</h1>
        <p class="topbar-subtitle">
            View your internship performance and supervisor feedback.
        </p>
    </div>

    <div class="profile-wrapper">

        <button type="button"
                class="profile-button"
                id="profileToggle"
                aria-expanded="false"
                aria-controls="profileDropdown">

          <span class="profile-avatar">

    <?php if (hasProfilePhoto($student['profile_photo'] ?? null)): ?>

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
    <div class="evaluation-page">

    <section class="evaluation-banner">

    <div class="evaluation-banner-icon">
        <svg width="36" height="36" viewBox="0 0 24 24"
             fill="none" stroke="currentColor"
             stroke-width="1.7" stroke-linecap="round"
             stroke-linejoin="round">
            <rect x="5" y="4" width="14" height="18" rx="2"/>
            <rect x="9" y="2" width="6" height="4" rx="1"/>
            <path d="m12 9 1.5 3 3.5.5-2.5 2.5.6 3.5-3.1-1.7-3.1 1.7.6-3.5L7 12.5l3.5-.5z"/>
        </svg>
    </div>

    <div class="evaluation-banner-text">
        <h1>Learn, Improve, and Grow</h1>

        <p>
            Use feedback as an opportunity to develop your skills.
        </p>
    </div>

    <div class="evaluation-banner-decoration" aria-hidden="true">
        <svg width="140" height="140" viewBox="0 0 24 24"
             fill="none" stroke="currentColor"
             stroke-width="0.8" stroke-linecap="round"
             stroke-linejoin="round">
            <rect x="5" y="4" width="14" height="18" rx="2"/>
            <rect x="9" y="2" width="6" height="4" rx="1"/>
            <path d="m12 9 1.5 3 3.5.5-2.5 2.5.6 3.5-3.1-1.7-3.1 1.7.6-3.5L7 12.5l3.5-.5z"/>
        </svg>
    </div>

</section>

    <?php if (!$hasActiveAssignment): ?>
        <section class="card empty-state">
            <div style="font-size:48px; margin-bottom:12px">⏳</div>
            <h2>Waiting for Internship Assignment</h2>
            <p class="muted">Please wait until your Internship Coordinator assigns you to your designated company and internship supervisor.</p>
            <p class="muted">Once your assignment is active, you can view your performance evaluations and supervisor feedback here.</p>
            <strong style="color:#92400e">Pending Assignment</strong>
        </section>
    <?php else: ?>
   
        
        <section class="evaluation-info-card">

    <h2 class="evaluation-section-heading">
        <span class="evaluation-heading-icon">
            <svg width="22" height="22" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="1.8">
                <circle cx="12" cy="8" r="4"/>
                <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
            </svg>
        </span>
        Student Information
    </h2>

    <div class="evaluation-info-grid">

        <div class="evaluation-info-item">
            <span class="evaluation-info-icon">
                <svg width="24" height="24" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor"
                     stroke-width="1.8">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
                </svg>
            </span>

            <div>
                <p>Full Name</p>
                <strong><?= e($student['full_name']) ?></strong>
            </div>
        </div>

        <div class="evaluation-info-item">
            <span class="evaluation-info-icon">
                <svg width="24" height="24" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor"
                     stroke-width="1.8">
                    <rect x="2" y="5" width="20" height="14" rx="3"/>
                    <circle cx="8" cy="10" r="2"/>
                    <path d="M5 16c0-4 6-4 6 0M14 9h5M14 13h5"/>
                </svg>
            </span>

            <div>
                <p>Student ID</p>
                <strong><?= e($student['school_id']) ?></strong>
            </div>
        </div>

        <div class="evaluation-info-item">
            <span class="evaluation-info-icon">
                <svg width="24" height="24" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor"
                     stroke-width="1.8">
                    <path d="m2 9 10-5 10 5-10 5z"/>
                    <path d="M6 11v6c4 3 8 3 12 0v-6M22 9v7"/>
                </svg>
            </span>

            <div>
                <p>Program</p>
                <strong><?= e($student['program']) ?></strong>
            </div>
        </div>

    </div>

</section>

    <section class="evaluation-summary-section">

    <h2 class="evaluation-section-heading">
        <span class="evaluation-heading-icon">
            <svg width="22" height="22" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="1.8" stroke-linecap="round">
                <path d="M3 3v18h18"/>
                <path d="M7 16v-4M12 16V8M17 16V4"/>
            </svg>
        </span>
        Evaluation Summary
    </h2>

    <div class="evaluation-summary-grid">

        <!-- Total Evaluations -->
        <div class="evaluation-summary-card">

            <div class="evaluation-summary-icon">
                <svg width="28" height="28" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor"
                     stroke-width="1.8" stroke-linecap="round">
                    <rect x="5" y="4" width="14" height="18" rx="2"/>
                    <rect x="9" y="2" width="6" height="4" rx="1"/>
                    <path d="M9 11h6M9 15h6M9 19h4"/>
                </svg>
            </div>

            <div class="evaluation-summary-text">
                <p>Total Evaluations</p>
                <h2><?= $totalEvaluations ?></h2>
                <small>Evaluations received</small>
            </div>

        </div>

        <!-- Average Overall Rating -->
        <div class="evaluation-summary-card">

            <div class="evaluation-summary-icon">
                <svg width="28" height="28" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor"
                     stroke-width="1.8" stroke-linejoin="round">
                    <path d="m12 2 3.1 6.3 6.9 1-5 4.9
                             1.2 6.8-6.2-3.2-6.2 3.2
                             1.2-6.8-5-4.9 6.9-1z"/>
                </svg>
            </div>

            <div class="evaluation-summary-text">
                <p>Average Overall Rating</p>

                <h2>
                    <?= $totalEvaluations > 0
                        ? number_format($averageRating, 2) . '/5'
                        : 'N/A'
                    ?>
                </h2>

                <small>Across all evaluations</small>
            </div>

        </div>

        <!-- Latest Overall Rating -->
        <div class="evaluation-summary-card">

            <div class="evaluation-summary-icon">
                <svg width="28" height="28" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor"
                     stroke-width="1.8" stroke-linecap="round"
                     stroke-linejoin="round">
                    <path d="m3 17 6-6 4 4 8-10"/>
                    <path d="M15 5h6v6"/>
                </svg>
            </div>

            <div class="evaluation-summary-text">
                <p>Latest Overall Rating</p>

                <h2>
                    <?= $latestEvaluation
                        ? number_format(
                            (float) $latestEvaluation['overall_rating'],
                            2
                        ) . '/5'
                        : 'N/A'
                    ?>
                </h2>

                <small>Most recent evaluation</small>
            </div>

        </div>

    </div>

</section>

    <?php if (empty($evaluations)): ?>

        <section class="card empty-state">
            <h2>No Evaluation Available</h2>

            <p class="muted">
                Your company supervisor has not
                submitted an evaluation yet.
            </p>

            <p class="muted">
                Once an evaluation is submitted,
                your ratings and feedback will
                automatically appear here.
            </p>
        </section>

    <?php else: ?>

        <section class="evaluation-records-section">

    <h2 class="evaluation-section-heading">
        <span class="evaluation-heading-icon">
            <svg width="22" height="22" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor"
                 stroke-width="1.8" stroke-linecap="round">
                <rect x="5" y="4" width="14" height="18" rx="2"/>
                <rect x="9" y="2" width="6" height="4" rx="1"/>
                <path d="m9 13 2 2 4-4"/>
            </svg>
        </span>
        Performance Evaluations
    </h2>

    <?php foreach ($evaluations as $evaluation): ?>

        <article class="evaluation-record-card">

            <!-- Evaluation Information -->
            <div class="evaluation-record-header">

                <div class="evaluation-record-info">

                    <h3>Performance Evaluation</h3>

                    <p>
                        <strong>Company:</strong>
                        <?= e($evaluation['company_name']) ?>
                    </p>

                    <p>
                        <strong>Evaluated By:</strong>
                        <?= e($evaluation['supervisor_name']) ?>
                    </p>

                    <p>
                        <strong>Date:</strong>
                        <?= e($evaluation['created_at']) ?>
                    </p>

                </div>

                <div class="evaluation-overall">

                    <small>Overall Rating</small>

                    <div class="evaluation-overall-score">
                        <?= number_format(
                            (float) $evaluation['overall_rating'], 2
                        ) ?>
                        <span>/5</span>
                    </div>

                    <span class="evaluation-rating-label">
                        ★ <?= e(ratingLabel(
                            $evaluation['overall_rating']
                        )) ?>
                    </span>

                </div>

            </div>

            <!-- Performance and Feedback -->
           <div class="evaluation-action-row">

    <button type="button"
            class="view-feedback-btn"
            data-feedback-toggle
            aria-expanded="false"
            aria-controls="feedback-<?= (int) $evaluation['evaluation_id'] ?>">

        <span class="feedback-button-text">
            View Feedback
        </span>

        <svg width="18" height="18"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round">
            <path d="m6 9 6 6 6-6"/>
        </svg>

    </button>

</div>

<!-- Performance and Feedback -->
<div class="evaluation-record-body"
     id="feedback-<?= (int) $evaluation['evaluation_id'] ?>"
     hidden>

                <div class="evaluation-breakdown">

                    <h3>Performance Breakdown</h3>

                    <?php
                    $ratingItems = [
                        'Work Performance' => $evaluation['work_performance'],
                        'Attendance' => $evaluation['attendance_rating'],
                        'Professionalism' => $evaluation['professionalism'],
                        'Overall Rating' => $evaluation['overall_rating']
                    ];
                    ?>

                    <?php foreach ($ratingItems as $label => $rating): ?>

                        <div class="evaluation-rating-row">

                            <div class="evaluation-rating-top">
                                <span><?= e($label) ?></span>

                                <strong>
                                    <?= e($rating) ?>/5
                                </strong>
                            </div>

                            <progress
                                class="evaluation-rating-progress"
                                value="<?= e($rating) ?>"
                                max="5"
                                aria-label="<?= e($label) ?>">
                            </progress>

                        </div>

                    <?php endforeach; ?>

                </div>

                <!-- Supervisor Feedback -->
                <div class="evaluation-feedback-box">

                    <h3>
                        <svg width="22" height="22"
                             viewBox="0 0 24 24"
                             fill="none" stroke="currentColor"
                             stroke-width="1.8"
                             stroke-linejoin="round">
                            <path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5
                                     H3l2-5a8.5 8.5 0 1 1 16-3.5z"/>
                            <path d="M8 10h8M8 14h5"/>
                        </svg>

                        Supervisor Feedback
                    </h3>

                    <div class="evaluation-feedback-text">
                        <?= e(
                            $evaluation['feedback']
                            ?: 'No additional feedback provided.'
                        ) ?>
                    </div>

                </div>

            </div>

        </article>

    <?php endforeach; ?>

</section>
            

         

    <?php endif; ?>
   <?php endif; // active assignment ?>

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

    // View and Hide Evaluation Feedback
document.querySelectorAll('[data-feedback-toggle]').forEach(button => {

    button.addEventListener('click', function () {

        const panelId = button.getAttribute('aria-controls');
        const panel = document.getElementById(panelId);
        const buttonText = button.querySelector('.feedback-button-text');

        if (!panel) return;

        const isExpanded =
            button.getAttribute('aria-expanded') === 'true';

        panel.hidden = isExpanded;

        button.setAttribute(
            'aria-expanded',
            String(!isExpanded)
        );

        buttonText.textContent = isExpanded
            ? 'View Feedback'
            : 'Hide Feedback';

    });

});

});
</script>


<script src="../assets/js/student.js?v=21"></script>


</body>
</html>
