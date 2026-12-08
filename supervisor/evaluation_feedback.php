
<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'supervisor'
) {
    header('Location: ../auth/login.php');
    exit;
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
$message = '';
$error = '';

if (empty($_SESSION['evaluation_csrf'])) {
    $_SESSION['evaluation_csrf'] = bin2hex(random_bytes(32));
}

$stmt = $pdo->prepare("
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

// Load assigned interns.
$stmt = $pdo->prepare("
    SELECT
        ia.assignment_id,
        u.full_name,
        s.school_id,
        s.program
    FROM internship_assignments ia
    JOIN students s
        ON ia.student_id = s.student_id
    JOIN users u
        ON s.user_id = u.user_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
      AND ia.status = 'active'
    ORDER BY u.full_name
");
$stmt->execute([$supervisorId, $companyId]);
$interns = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Save evaluation.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $_SESSION['evaluation_csrf'],
            (string) ($_POST['csrf_token'] ?? '')
        )) {
            throw new Exception('Invalid request. Refresh the page.');
        }

        $assignmentId = filter_var(
            $_POST['assignment_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$assignmentId || $assignmentId < 1) {
            throw new Exception('Please select an intern.');
        }

        $ratings = [];

        foreach ([
            'work_performance',
            'attendance_rating',
            'professionalism'
        ] as $field) {
            $rating = filter_var(
                $_POST[$field] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($rating === false || $rating < 1 || $rating > 5) {
                throw new Exception(
                    'All ratings must be between 1 and 5.'
                );
            }

            $ratings[$field] = $rating;
        }

        $feedback = trim((string) ($_POST['feedback'] ?? ''));

        if (strlen($feedback) > 5000) {
            throw new Exception('Feedback is too long.');
        }

        // Check assignment ownership.
        $stmt = $pdo->prepare("
            SELECT assignment_id
            FROM internship_assignments
            WHERE assignment_id = ?
              AND supervisor_id = ?
              AND company_id = ?
              AND status = 'active'
            LIMIT 1
        ");
        $stmt->execute([
            $assignmentId,
            $supervisorId,
            $companyId
        ]);

        if (!$stmt->fetch()) {
            throw new Exception('Intern is not assigned to you.');
        }

        $overallRating = round(
            (
                $ratings['work_performance'] +
                $ratings['attendance_rating'] +
                $ratings['professionalism']
            ) / 3,
            2
        );

        $stmt = $pdo->prepare("
            INSERT INTO evaluations (
                assignment_id,
                supervisor_id,
                work_performance,
                attendance_rating,
                professionalism,
                overall_rating,
                feedback
            )
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $assignmentId,
            $supervisorId,
            $ratings['work_performance'],
            $ratings['attendance_rating'],
            $ratings['professionalism'],
            $overallRating,
            $feedback !== '' ? $feedback : null
        ]);

       // Generate a new token after successful submission.
$_SESSION['evaluation_csrf'] = bin2hex(random_bytes(32));

$_SESSION['evaluation_success'] =
    'Evaluation submitted successfully!';

header('Location: evaluation_feedback.php');
exit;

    } catch (Exception $ex) {
        $error = $ex instanceof PDOException
            ? 'Unable to save evaluation. Please check the database.'
            : $ex->getMessage();
    }
}

if (isset($_SESSION['evaluation_success'])) {
    $message = $_SESSION['evaluation_success'];
    unset($_SESSION['evaluation_success']);
}

// Load evaluations submitted by this supervisor.
$stmt = $pdo->prepare("
    SELECT
        ev.evaluation_id,
        ev.work_performance,
        ev.attendance_rating,
        ev.professionalism,
        ev.overall_rating,
        ev.feedback,
        ev.created_at,
        u.full_name,
        s.school_id
    FROM evaluations ev
    JOIN internship_assignments ia
        ON ev.assignment_id = ia.assignment_id
    JOIN students s
        ON ia.student_id = s.student_id
    JOIN users u
        ON s.user_id = u.user_id
    WHERE ev.supervisor_id = ?
      AND ia.supervisor_id = ?
      AND ia.company_id = ?
    ORDER BY ev.created_at DESC, ev.evaluation_id DESC
");
$stmt->execute([
    $supervisorId,
    $supervisorId,
    $companyId
]);
$evaluations = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Count unread assigned interns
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


// Count unread task submissions
$stmt = $pdo->prepare("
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
      AND ssv.submission_id IS NULL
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

    <title>Evaluation &amp; Feedback</title>

    <link rel="stylesheet" href="../assets/css/supervisor/supervisor.css?v=9">

<link rel="stylesheet" href="../assets/css/supervisor/evaluation_feedback.css?v=3">

   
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

            <a href="attendance_verification.php" title="Attendance Verification">
                <span class="nav-icon">🕒</span>
                <span class="nav-text">Attendance Verification</span>
            </a>

            <a href="evaluation_feedback.php"
               class="active"
               title="Evaluation &amp; Feedback">

                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluation &amp; Feedback</span>
            </a>

           

        </nav>

    </aside>

<main class="main-content">

    <header class="topbar">

        <div>
            <h1>Evaluation &amp; Feedback</h1>

            <p class="topbar-subtitle">
                Evaluate assigned student interns based on
                work performance, attendance, and professionalism.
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

    <!-- EVALUATION MOTIVATIONAL BANNER -->

    <section class="evaluation-banner">

        <div class="evaluation-banner-text">

            <h2>Guide Their Growth!</h2>

            <p>
                Evaluate your interns and provide feedback
                to help them improve.
            </p>

        </div>

        <div class="evaluation-banner-icon">

            <svg viewBox="0 0 24 24"
                 width="80"
                 height="80"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.5"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <rect x="5" y="4"
                      width="14" height="18" rx="2"/>

                <rect x="9" y="2"
                      width="6" height="4" rx="1"/>

                <path d="m12 9 1.5 3 3.5.5
                         -2.5 2.5.6 3.5
                         -3.1-1.7-3.1 1.7
                         .6-3.5L7 12.5l3.5-.5z"/>

            </svg>

        </div>

    </section>

    <!-- SUBMIT STUDENT EVALUATION -->

    <section class="card evaluation-form-card">

       <div class="evaluation-section-heading">

    <svg viewBox="0 0 24 24"
         width="32"
         height="32"
         fill="none"
         stroke="currentColor"
         stroke-width="1.8"
         stroke-linecap="round"
         stroke-linejoin="round">

        <rect x="5" y="4"
              width="14" height="18" rx="2"/>

        <rect x="9" y="2"
              width="6" height="4" rx="1"/>

        <path d="M9 10h6M9 14h6M9 18h6"/>

    </svg>

    <div>
        <h2>Submit Student Evaluation</h2>

        <p>
            Evaluate the performance of your
            assigned student interns.
        </p>
    </div>

</div>

        <?php if ($message): ?>
            <div class="message"><?= e($message) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="POST" id="evaluationForm">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['evaluation_csrf']) ?>">

            <label for="assignment_id">Select Intern</label>
            <select name="assignment_id"
                    id="assignment_id"
                    required>
                <option value="" disabled selected hidden></option>

                <?php foreach ($interns as $intern): ?>
                    <option value="<?= (int) $intern['assignment_id'] ?>">
                        <?= e($intern['full_name']) ?>
                        (<?= e($intern['school_id']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="rating-note">

    <div class="rating-note-title">

        <svg viewBox="0 0 24 24"
             width="20"
             height="20"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round">

            <circle cx="12" cy="12" r="9"/>
            <path d="M12 11v5"/>
            <path d="M12 7h.01"/>

        </svg>

        <strong>Rating Scale</strong>

    </div>

    <div class="rating-scale-items">

        <span>1 = Poor</span>
        <span>2 = Fair</span>
        <span>3 = Satisfactory</span>
        <span>4 = Very Good</span>
        <span>5 = Excellent</span>

    </div>

</div>

            <div class="rating-grid">

                <div>
                    <label for="work_performance">
                        Work Performance
                    </label>
                    <select name="work_performance"
                            id="work_performance" required>
                        <option value="">Select Rating</option>
                        <option value="1">1 - Poor</option>
                        <option value="2">2 - Fair</option>
                        <option value="3">3 - Satisfactory</option>
                        <option value="4">4 - Very Good</option>
                        <option value="5">5 - Excellent</option>
                    </select>
                </div>

                <div>
                    <label for="attendance_rating">
                        Attendance
                    </label>
                    <select name="attendance_rating"
                            id="attendance_rating" required>
                        <option value="">Select Rating</option>
                        <option value="1">1 - Poor</option>
                        <option value="2">2 - Fair</option>
                        <option value="3">3 - Satisfactory</option>
                        <option value="4">4 - Very Good</option>
                        <option value="5">5 - Excellent</option>
                    </select>
                </div>

                <div>
                    <label for="professionalism">
                        Professionalism
                    </label>
                    <select name="professionalism"
                            id="professionalism" required>
                        <option value="">Select Rating</option>
                        <option value="1">1 - Poor</option>
                        <option value="2">2 - Fair</option>
                        <option value="3">3 - Satisfactory</option>
                        <option value="4">4 - Very Good</option>
                        <option value="5">5 - Excellent</option>
                    </select>
                </div>

            </div>

            <label for="feedback">Feedback / Comments</label>
            <textarea name="feedback"
                      id="feedback"
                      rows="5"
                      maxlength="5000"
                      placeholder="Write your feedback here..."></textarea>

           <div class="evaluation-form-footer">

    <button type="submit"
            id="submitEvaluationBtn"
            class="submit-evaluation-btn"
            <?= empty($interns) ? 'disabled' : '' ?>>

        <svg viewBox="0 0 24 24"
             width="18"
             height="18"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round">

            <path d="m22 2-7 20-4-9-9-4Z"/>
            <path d="M22 2 11 13"/>

        </svg>

        Submit Evaluation

    </button>

</div>

        </form>
    </section>

    <section class="card">
       <div class="evaluation-section-heading">

    <svg viewBox="0 0 24 24"
         width="32"
         height="32"
         fill="none"
         stroke="currentColor"
         stroke-width="1.8"
         stroke-linecap="round"
         stroke-linejoin="round">

        <rect x="3" y="14"
              width="4" height="7" rx="1"/>

        <rect x="10" y="9"
              width="4" height="12" rx="1"/>

        <rect x="17" y="3"
              width="4" height="18" rx="1"/>

    </svg>

    <div>
        <h2>Evaluation Records</h2>

        <p>
            View previously submitted student evaluations.
        </p>
    </div>

</div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Work Performance</th>
                        <th>Attendance</th>
                        <th>Professionalism</th>
                        <th>Overall Rating</th>
                        <th>Feedback</th>
                        <th>Date</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (empty($evaluations)): ?>
                    <tr>
                        <td colspan="7">
                            No evaluation records found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($evaluations as $evaluation): ?>
                        <tr>
                            <td>
                                <?= e($evaluation['full_name']) ?>
                                <br>
                                <small>
                                    <?= e($evaluation['school_id']) ?>
                                </small>
                            </td>
                            <td>
                                <?= e($evaluation['work_performance']) ?>/5
                            </td>
                            <td>
                                <?= e($evaluation['attendance_rating']) ?>/5
                            </td>
                            <td>
                                <?= e($evaluation['professionalism']) ?>/5
                            </td>
                            <td>
    <span class="evaluation-rating-badge">

        <svg viewBox="0 0 24 24"
             width="16"
             height="16"
             fill="currentColor">

            <path d="m12 2 3.1 6.3 6.9 1
                     -5 4.9 1.2 6.9
                     -6.2-3.3-6.2 3.3
                     L7 14.2 2 9.3l6.9-1z"/>

        </svg>

        <?= number_format(
            (float) $evaluation['overall_rating'],
            2
        ) ?>/5

    </span>
</td>
                            <td class="feedback-cell">
                                <?= e($evaluation['feedback'] ?: '-') ?>
                            </td>
                            <td>
                                <?= e($evaluation['created_at']) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    </div>

    <span class="footer-left">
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
async function updateSupervisorBadges() {
    try {
        const response = await fetch(
            'dashboard.php?badge_counts=1',
            { cache: 'no-store' }
        );

        if (!response.ok) {
            return;
        }

        const data = await response.json();

        const internBadge = document.getElementById(
            'assigned-interns-badge'
        );

        const taskBadge = document.getElementById(
            'task-management-badge'
        );

        if (internBadge) {
            const count = Number(data.interns) || 0;

            internBadge.textContent = count > 0 ? count : '';
            internBadge.hidden = count === 0;
        }

        if (taskBadge) {
            const count = Number(data.submissions) || 0;

            taskBadge.textContent = count > 0 ? count : '';
            taskBadge.hidden = count === 0;
        }

    } catch (error) {
        console.error('Badge update failed:', error);
    }
}

// Update immediately when the page loads
updateSupervisorBadges();

// Automatically check every 10 seconds
setInterval(updateSupervisorBadges, 10000);

const evaluationForm = document.getElementById('evaluationForm');
const submitEvaluationBtn = document.getElementById('submitEvaluationBtn');

let isSubmitting = false;

evaluationForm.addEventListener('submit', function (event) {

    if (isSubmitting) {
        event.preventDefault();
        return;
    }

    isSubmitting = true;

    submitEvaluationBtn.disabled = true;
    submitEvaluationBtn.textContent = 'Submitting...';

});

</script>


<script src="../assets/js/supervisor.js?v=3"></script>

</body>
</html>


