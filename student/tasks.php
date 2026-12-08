
<?php
session_start();
require_once '../config/database.php';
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
    die('Database connection must be a PDO instance.');
}

$userId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

function e($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function isTaskOverdue($dueDate): bool
{
    if (empty($dueDate)) {
        return false;
    }

    return new DateTimeImmutable() >= new DateTimeImmutable($dueDate);
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Get student information
$stmt = $db->prepare("
    SELECT student_id
    FROM students
    WHERE user_id = ?
");
$stmt->execute([$userId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    die('Student record not found.');
}

$studentId = (int) $student['student_id'];

// Secure student submission file viewer
if (isset($_GET['view_file'])) {

    $submissionId = (int) $_GET['view_file'];

    // Verify that the submission belongs to the student
    $stmt = $db->prepare("
        SELECT ts.file_path, ts.original_file_name
        FROM task_submissions ts
        JOIN tasks t
            ON t.task_id = ts.task_id
        JOIN internship_assignments ia
            ON ia.assignment_id = t.assignment_id
        WHERE ts.submission_id = ?
          AND ia.student_id = ?
        LIMIT 1
    ");

    $stmt->execute([$submissionId, $studentId]);
    $submission = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$submission || empty($submission['file_path'])) {
        http_response_code(404);
        exit('File not found or access denied.');
    }

    $uploadDir = dirname(__DIR__, 2) . '/internship_uploads/';

    $fileName = $submission['file_path'];

    if (!preg_match('/^[a-f0-9]{32}\.(pdf|jpg|jpeg|png|docx|xlsx)$/i', $fileName)) {
        http_response_code(403);
        exit('Invalid file.');
    }

    $filePath = $uploadDir . $fileName;

$extension = strtolower(
    pathinfo($fileName, PATHINFO_EXTENSION)
);

// Use converted PDF for Word and Excel documents
if (in_array($extension, ['docx', 'xlsx'], true)) {

    $previewName = pathinfo(
        $fileName, PATHINFO_FILENAME
    ) . '.pdf';

    $filePath = $uploadDir . 'previews/' . $previewName;

    if (!is_file($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        exit('PDF preview is not yet available.');
    }
}

    if (!is_file($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        exit('Submitted file is unavailable.');
    }

    // Detect actual file type
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($filePath);

    $previewTypes = [
        'application/pdf',
        'image/jpeg',
        'image/png'
    ];

    if (!in_array($mimeType, $previewTypes, true)) {
        http_response_code(415);
        exit('Browser preview is not available for this file type.');
    }

   $originalName = $submission['original_file_name'] ?: $fileName;

if (in_array($extension, ['docx', 'xlsx'], true)) {

    $originalName = pathinfo(
        $originalName, PATHINFO_FILENAME
    ) . '.pdf';
}

    session_write_close();

    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($originalName));
    header('Content-Length: ' . filesize($filePath));

    readfile($filePath);
    exit;
}

// Check active internship assignment
$stmt = $db->prepare("
    SELECT assignment_id
    FROM internship_assignments
    WHERE student_id = ?
      AND status = 'active'
    ORDER BY assignment_id DESC
    LIMIT 1
");
$stmt->execute([$studentId]);

$activeAssignmentId = $stmt->fetchColumn();
$hasActiveAssignment = $activeAssignmentId !== false;

$tasks = [];
$totalTasks = 0;
$completedTasks = 0;
$pendingTaskCount = 0;

// Only assigned students can submit tasks
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!$hasActiveAssignment) {
        http_response_code(403);
        $error = 'You cannot submit tasks until your coordinator assigns you to a company.';
    } else {

        $token = $_POST['csrf_token'] ?? '';
        $taskId = (int) ($_POST['task_id'] ?? 0);
        $notes = trim($_POST['submission_notes'] ?? '');

        // Get submitted website link
$submissionUrl = trim($_POST['submission_url'] ?? '');
$urlError = '';

// Validate website link if provided
if ($submissionUrl !== '') {
    if (
        strlen($submissionUrl) > 2048 ||
        !filter_var($submissionUrl, FILTER_VALIDATE_URL) ||
        !in_array(
            strtolower((string) parse_url($submissionUrl, PHP_URL_SCHEME)),
            ['http', 'https'],
            true
        )
    ) {
        $urlError = 'Please enter a valid HTTP or HTTPS website link.';
    }
}

        // Get uploaded file
$uploadedFile = $_FILES['submission_file'] ?? null;
$hasFile = $uploadedFile
    && $uploadedFile['error'] !== UPLOAD_ERR_NO_FILE;

// Validate uploaded file
$fileError = '';

if ($hasFile) {
    if ($uploadedFile['error'] !== UPLOAD_ERR_OK) {
        $fileError = 'File upload failed. Please try again.';
    } elseif ($uploadedFile['size'] > 5 * 1024 * 1024) {
        $fileError = 'File must not exceed 5MB.';
    } else {
        $allowedTypes = [
            'application/pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'image/jpeg',
            'image/png',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        ];

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($uploadedFile['tmp_name']);

        $extension = strtolower(
            pathinfo($uploadedFile['name'], PATHINFO_EXTENSION)
        );

        $allowedExtensions = [
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png'
        ];

        if (
            !isset($allowedExtensions[$extension]) ||
            !in_array($mimeType, $allowedTypes, true) ||
            $mimeType !== $allowedExtensions[$extension]
        ) {
           $fileError = 'Only PDF, DOCX, XLSX, JPG, and PNG files are allowed.';
        }
    }
}

            if (!hash_equals($_SESSION['csrf_token'], $token)) {
                $error = 'Invalid request. Please refresh the page.';
           } elseif ($notes === '' && !$hasFile && $submissionUrl === '') {
                 $error = 'Please provide notes, attach a file, or enter a website link.';
            } elseif (strlen($notes) > 5000) {
                $error = 'Submission notes are too long.';
            } elseif ($fileError !== '') {
                $error = $fileError;
                
            } 
            
            elseif ($urlError !== '') {
    $error = $urlError;
}else {

            
            try {
                $db->beginTransaction();

                $stmt = $db->prepare("
                    SELECT t.task_id, t.status, t.due_date
                    FROM tasks t
                    JOIN internship_assignments ia
                        ON t.assignment_id = ia.assignment_id
                    WHERE t.task_id = ?
                      AND ia.student_id = ?
                      AND ia.assignment_id = ?
                      AND ia.status = 'active'
                    FOR UPDATE
                ");

                $stmt->execute([
                    $taskId,
                    $studentId,
                    $activeAssignmentId
                ]);

                $task = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$task) {
                    throw new RuntimeException(
                        'Invalid task selection.'
                    );
                }

                if (isTaskOverdue($task['due_date'])) {
    throw new RuntimeException(
        'The deadline has passed. Please contact your supervisor to extend the deadline.'
    );
}

                if (!in_array(
                    $task['status'],
                    ['pending', 'in_progress', 'submitted'],
                    true
                )) {
                    throw new RuntimeException(
                        'This task cannot be submitted.'
                    );
                }

                // Check latest submission
                $stmt = $db->prepare("
                    SELECT submission_id, review_status
                    FROM task_submissions
                    WHERE task_id = ?
                    ORDER BY submission_id DESC
                    LIMIT 1
                ");

                $stmt->execute([$taskId]);
                $latest = $stmt->fetch(PDO::FETCH_ASSOC);

                if (
                    $latest &&
                    $latest['review_status'] === 'pending'
                ) {
                    throw new RuntimeException(
                        'Your submission is still waiting for supervisor review.'
                    );
                }

                if (
                    $latest &&
                    $latest['review_status'] === 'approved'
                ) {
                    throw new RuntimeException(
                        'This task is already approved.'
                    );
                }

                // Save uploaded document
                    $filePath = null;

                    if ($hasFile) {
                    $uploadDir = dirname(__DIR__) . '/internship_uploads/';

                        if (!is_dir($uploadDir)) {
                            throw new RuntimeException('Upload folder not found.');
                        }

                        $extension = strtolower(
                            pathinfo($uploadedFile['name'], PATHINFO_EXTENSION)
                        );

                        // Generate a unique filename
                        $fileName = bin2hex(random_bytes(16)) . '.' . $extension;

                        $destination = $uploadDir . $fileName;

                        if (!move_uploaded_file(
                            $uploadedFile['tmp_name'],
                            $destination
                        )) {
                            throw new RuntimeException('Failed to save uploaded file.');
                        }

                        $filePath = $fileName;
                    }

                    // Save task submission
                    $originalFileName = null;

if ($hasFile) {
    $originalFileName = basename(
        str_replace('\\', '/', $uploadedFile['name'])
    );
}

                   $stmt = $db->prepare("
    INSERT INTO task_submissions
        (task_id, file_path, original_file_name, submission_url, submission_notes, review_status)
    VALUES (?, ?, ?, ?, ?, 'pending')
");

$stmt->execute([
    $taskId,
    $filePath,
    $originalFileName,
    $submissionUrl !== '' ? $submissionUrl : null,
    $notes
]);
                // Update task status
                $stmt = $db->prepare("
                    UPDATE tasks
                    SET status = 'submitted'
                    WHERE task_id = ?
                ");

                $stmt->execute([$taskId]);

                $db->commit();

                header('Location: tasks.php?submitted=1');
                exit;

                        } catch (Throwable $ex) {

                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }

                    // Delete uploaded file if submission failed
                    if (
                        !empty($filePath) &&
                        isset($uploadDir) &&
                        is_file($uploadDir . $filePath)
                    ) {
                        unlink($uploadDir . $filePath);
                    }

                    $error = $ex->getMessage();
                }
        }
    }
}

if ($hasActiveAssignment) {

    if (isset($_GET['submitted'])) {
        $success = 'Task submitted successfully!';
    }

 // Load tasks for active assignment only
$stmt = $db->prepare("
    SELECT
        t.task_id,
        t.task_title,
        t.description_date,
        t.assigned_date,
        t.due_date,
        t.status,
        ts.submission_id,
        ts.file_path,
        ts.original_file_name,
        ts.submission_url,
        ts.submission_notes,
        ts.review_status,
        ts.supervisor_feedback,
        ts.submitted_at
    FROM tasks t
    JOIN internship_assignments ia
        ON t.assignment_id = ia.assignment_id
    LEFT JOIN task_submissions ts
        ON ts.submission_id = (
            SELECT MAX(ts2.submission_id)
            FROM task_submissions ts2
            WHERE ts2.task_id = t.task_id
        )
    WHERE ia.student_id = ?
      AND ia.assignment_id = ?
      AND ia.status = 'active'
    ORDER BY t.created_at DESC, t.task_id DESC
");
    $stmt->execute([
        $studentId,
        $activeAssignmentId
    ]);

    $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Count tasks that still need student action
$pendingTaskCount = 0;

foreach ($tasks as $task) {

    $needsSubmission =
        in_array(
            $task['status'],
            ['pending', 'in_progress', 'submitted'],
            true
        )
        &&
        (
            empty($task['submission_id'])
            || $task['review_status'] === 'revision_required'
        );

    if (
        $needsSubmission
        && !isTaskOverdue($task['due_date'])
    ) {
        $pendingTaskCount++;
    }
}

    $totalTasks = count($tasks);

    foreach ($tasks as $task) {
        if ($task['status'] === 'completed') {
            $completedTasks++;
        }
    }
}
?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Tasks | InternTrack</title>

    <link rel="stylesheet" href="../assets/css/student//student.css?v=26">
    <link rel="stylesheet" href="../assets/css/student/student-tasks.css?v=12">
</head>

<body>

<?php
// Display information for the topbar
$profileStmt = $db->prepare("
    SELECT u.full_name, s.school_id, u.profile_photo
    FROM students s
    JOIN users u ON s.user_id = u.user_id
    WHERE s.user_id = ?
    LIMIT 1
");
$profileStmt->execute([$userId]);
$profileInfo = $profileStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$studentName = $profileInfo['full_name'] ?? 'Student Intern';
$schoolId = $profileInfo['school_id'] ?? '';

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

            <a href="dashboard.php" title="Dashboard">
                <span class="nav-icon">🏠</span>
                <span class="nav-text">Dashboard</span>
            </a>

           

            <a href="tasks.php" class="active" title="My Tasks">
                <span class="nav-icon">📝</span>
                <span class="nav-text">My Tasks</span>

                <span
                    class="sidebar-badge"
                    id="tasks-badge"
                    <?= $pendingTaskCount > 0 ? '' : 'hidden' ?>
                ><?= $pendingTaskCount > 0 ? (int) $pendingTaskCount : '' ?></span>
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
                    hidden
                ></span>
            </a>

        </nav>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <!-- TOPBAR -->
        <header class="topbar">

            <div>
                <p class="topbar-eyebrow">
                    INTERNTRACK WORKSPACE
                </p>

                <h1>My Tasks</h1>

                <p class="topbar-subtitle">
                    View, submit, and monitor your internship tasks.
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

    <?php if (hasProfilePhoto($profileInfo['profile_photo'] ?? null)): ?>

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
                            Student Intern · <?= e($schoolId) ?>
                        </small>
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

                    <a
                        href="notifications.php"
                        id="notification-link"
                    >
                        <span>🔔 Notifications</span>

                        <span
                            class="sidebar-badge"
                            id="notifications-badge"
                            hidden
                        ></span>
                    </a>

                    <a href="profile.php">
                        👤 My Profile
                    </a>

                    <button
                        type="button"
                        id="darkModeToggle"
                    >
                        🌙 Dark Mode
                    </button>

                    <div class="dropdown-divider"></div>

                    <a href="../auth/logout.php">
                        ↪ Sign Out
                    </a>

                </div>
            </div>

        </header>

        <!-- PAGE CONTENT -->
        <div class="dashboard-content">

        <!-- TASK MOTIVATIONAL BANNER -->
<section class="task-banner">

    <div class="task-banner-icon">

        <svg width="32" height="32"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="8" y="2" width="8" height="4" rx="1"/>
            <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>
            <path d="m8 11 1 1 2-2M13 11h3M8 16l1 1 2-2M13 16h3"/>

        </svg>

    </div>

    <div class="task-banner-text">

        <h2>Stay on Track!</h2>

        <p>
            Take one task at a time and keep moving toward your goals.
        </p>

    </div>

    <div class="task-banner-decoration" aria-hidden="true">

        <svg width="110" height="110"
             viewBox="0 0 100 100"
             fill="none"
             stroke="currentColor"
             stroke-width="3.5"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="20" y="15" width="60" height="78" rx="9"/>
            <rect x="34" y="7" width="32" height="17" rx="5"
                  fill="#fff0e3"/>

            <path d="m30 38 5 5 9-11M52 38h17"/>
            <path d="m30 57 5 5 9-11M52 57h17"/>
            <path d="m30 76 5 5 9-11M52 76h17"/>

        </svg>

    </div>

</section>

          
            <?php if ($error): ?>
                <div class="task-alert error">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="task-alert success">
                    <?= e($success) ?>
                </div>
            <?php endif; ?>

            <?php if (!$hasActiveAssignment): ?>

                <!-- WAITING FOR ASSIGNMENT -->
                <section class="task-waiting-card">

                    <div class="task-waiting-icon">⏳</div>

                    <h2>Waiting for Internship Assignment</h2>

                    <p>
                        Please wait until your Internship Coordinator
                        assigns you to your designated company and
                        internship supervisor.
                    </p>

                    <p>
                        Once your internship assignment is active,
                        you will be able to view your assigned tasks,
                        submit your work, and monitor your progress.
                    </p>

                    <span class="task-waiting-label">
                        Pending Assignment
                    </span>

                </section>

            <?php else: ?>

    

<!-- TASK SUMMARY -->
<?php
$pendingCount = 0;
$submittedCount = 0;
$missingCount = 0;

foreach ($tasks as $item) {

    $needsSubmission =
        in_array(
            $item['status'],
            ['pending', 'in_progress', 'submitted'],
            true
        )
        &&
        (
            empty($item['submission_id'])
            || $item['review_status'] === 'revision_required'
        );

    if ($needsSubmission && isTaskOverdue($item['due_date'])) {
        $missingCount++;

    } elseif ($needsSubmission) {
        $pendingCount++;

    } elseif ($item['status'] === 'submitted') {
        $submittedCount++;
    }
}
?>


<div class="task-summary-grid">

    <div class="task-summary-card">
        <span class="task-summary-icon">
    <svg width="28" height="28" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <rect x="8" y="2" width="8" height="4" rx="1"/>
        <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>
        <path d="m8 11 1 1 2-2M13 11h3M8 16l1 1 2-2M13 16h3"/>
    </svg>
</span>

<p>Total Tasks</p>
<strong><?= (int) $totalTasks ?></strong>
<small>All assigned tasks</small>
    </div>

    <div class="task-summary-card">
        <span class="task-summary-icon">
    <svg width="28" height="28" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <circle cx="12" cy="12" r="10"/>
        <path d="M12 6v6l4 3"/>
    </svg>
</span>

<p>Pending</p>
<strong><?= $pendingCount ?></strong>
<small>Tasks to complete</small>
    </div>

    <div class="task-summary-card">
       <span class="task-summary-icon">
    <svg width="28" height="28" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <path d="m22 2-7 20-4-9-9-4Z"/>
        <path d="M22 2 11 13"/>
    </svg>
</span>

<p>Submitted</p>
<strong><?= $submittedCount ?></strong>
<small>Awaiting review</small>
    </div>

    <div class="task-summary-card">
        <span class="task-summary-icon">
    <svg width="28" height="28" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <circle cx="12" cy="12" r="10"/>
        <path d="m7 12 3 3 7-7"/>
    </svg>
</span>

    <p>Completed</p>
    <strong><?= (int) $completedTasks ?></strong>
    <small>Approved tasks</small>
</div>

<!-- MISSING CARD -->
<div class="task-summary-card missing-summary-card">

    <span class="task-summary-icon">
        <svg width="28" height="28"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round">

            <circle cx="12" cy="12" r="10"/>
            <path d="M12 8v4"/>
            <path d="M12 16h.01"/>

        </svg>
    </span>

    <p>Missing</p>
    <strong><?= (int) $missingCount ?></strong>
    <small>Overdue tasks</small>

</div>

</div>

<!-- ASSIGNED TASKS -->

<section class="assigned-tasks-section">

    <div class="task-section-heading">
   <span class="task-heading-icon">
    <svg width="28" height="28" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <rect x="8" y="2" width="8" height="4" rx="1"/>
        <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>
        <path d="m8 11 1 1 2-2M13 11h3M8 16l1 1 2-2M13 16h3"/>
    </svg>
</span>

    <div>
        <h2>Assigned Tasks</h2>
        <p>View your tasks, check details, and submit your work.</p>
    </div>
</div>

    <?php if (empty($tasks)): ?>

        <div class="task-empty-card">
            <h3>No Tasks Assigned Yet</h3>
            <p>Your supervisor's assigned tasks will appear here.</p>
        </div>

    <?php else: ?>

        <?php foreach ($tasks as $task): ?>

         <?php
$taskId = (int) $task['task_id'];
$taskStatus = (string) $task['status'];
$reviewStatus = (string) ($task['review_status'] ?? '');

$needsSubmission =
    in_array(
        $taskStatus,
        ['pending', 'in_progress', 'submitted'],
        true
    )
    &&
    (
        empty($task['submission_id'])
        || $reviewStatus === 'revision_required'
    );

$isMissing =
    $needsSubmission
    && isTaskOverdue($task['due_date']);

$canSubmit = $needsSubmission && !$isMissing;

// Determine display status
$displayStatus = $taskStatus;

if ($isMissing) {
    $taskStatus = 'missing';
    $displayStatus = 'missing';
} elseif (
    $reviewStatus === 'revision_required'
    && $taskStatus !== 'completed'
) {
    $displayStatus = 'revision_required';
}

$detailsId = 'task-details-' . $taskId;
$submitId = 'task-submit-' . $taskId;

?>

            <article class="assigned-task-card">

                <div class="assigned-task-main">

                   <div class="assigned-task-title">
    <span class="assigned-task-icon">
    <svg width="25" height="25" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round">
        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
        <path d="M14 2v6h6M8 12h8M8 16h8"/>
    </svg>
</span>
   <div class="task-title-content">

    <h3><?= e($task['task_title']) ?></h3>

    <div class="task-meta">

        <span class="task-due-date">
            Due: <?= e($task['due_date']
                ? date('M d, Y - h:i A', strtotime($task['due_date']))
                : 'Not set') ?>
        </span>

        <span class="task-status-badge status-<?= e($displayStatus) ?>">
            <?= e(ucwords(str_replace('_', ' ', $displayStatus))) ?>
        </span>

    </div>

</div>
</div>

                    <div class="assigned-task-actions">

                        <button
                            type="button"
                            class="task-outline-button"
                            data-task-toggle="<?= e($detailsId) ?>"
                            aria-expanded="false"
                            aria-controls="<?= e($detailsId) ?>"
                        >
                            View Details

                            
                        </button>

                      

                        <?php if ($canSubmit): ?>

                            <button
                                type="button"
                                class="task-primary-button"
                                data-task-toggle="<?= e($submitId) ?>"
                                aria-expanded="false"
                                aria-controls="<?= e($submitId) ?>"
                            >
                                <?= $reviewStatus === 'revision_required'
                                    ? 'Resubmit'
                                    : 'Submit' ?>
                            </button>
<?php endif; ?>

                    </div>
                </div>

                <!-- COLLAPSIBLE DETAILS -->
<div
    class="task-expand-panel task-details-panel"
    id="<?= e($detailsId) ?>"
    hidden
>
    <h4 class="td-heading">
        <svg viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2">
            <rect x="5" y="4" width="14" height="17" rx="2"/>
            <rect x="9" y="2" width="6" height="4" rx="1"/>
            <path d="M9 11h6M9 15h6"/>
        </svg>
        Task Details
    </h4>

    <!-- Description -->
    <div class="td-description">
        <span class="td-label">Description</span>
        <div class="td-value">
            <?= nl2br(e(
                $task['description_date']
                ?: 'No description provided.'
            )) ?>
        </div>
    </div>

    <!-- Task Information Cards -->
    <div class="td-info-grid">

        <!-- Assigned Date -->
        <div class="td-info-card">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <rect x="3" y="5" width="18" height="16" rx="2"/>
                <path d="M16 3v4M8 3v4M3 10h18M8 14h2M14 14h2M8 17h2"/>
            </svg>

            <span class="td-label">Assigned Date</span>

            <div class="td-value">
                <?= e($task['assigned_date']
                    ? date('M d, Y', strtotime($task['assigned_date']))
                    : 'Not set') ?>
            </div>
        </div>

        <!-- Due Date -->
        <div class="td-info-card">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <path d="M8 3v4M16 3v4M3 10h18"/>
                <path d="M10 21H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4"/>
                <circle cx="17" cy="17" r="5"/>
                <path d="M17 14v3l2 1"/>
            </svg>

            <span class="td-label">Due Date</span>

            <div class="td-value">
                <?= e($task['due_date']
                    ? date('M d, Y', strtotime($task['due_date']))
                    : 'Not set') ?>
            </div>
        </div>

        <!-- Task Status -->
        <div class="td-info-card">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="9"/>
                <path d="m8 12 3 3 5-6"/>
            </svg>

            <span class="td-label">Task Status</span>

            <div class="td-value <?= $taskStatus === 'completed'
                ? 'td-success' : 'td-status' ?>">
                <?= e(ucwords(str_replace('_', ' ', $taskStatus))) ?>
            </div>
        </div>

   </div>

<?php if ($task['submission_id']): ?>



    <!-- Latest Submission -->
    <div class="td-submission">

            <div class="td-submission-header">
                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <path d="m22 2-7 20-4-9-9-4 20-7Z"/>
                    <path d="M22 2 11 13"/>
                </svg>
                Latest Submission
            </div>

            <div class="td-submission-body">

                <div class="td-submission-grid">

                    <!-- Submitted At -->
                    <div class="td-submission-card">
                        <span class="td-label">Submitted At</span>

                        <div class="td-value">
                            <?= e($task['submitted_at']
                                ? date('M d, Y · g:i A', strtotime($task['submitted_at']))
                                : 'Not available') ?>
                        </div>
                    </div>

                    <!-- Review Status -->
                    <div class="td-submission-card">
                        <span class="td-label">Review Status</span>

                        <div class="td-value <?= $reviewStatus === 'approved'
                            ? 'td-success' : 'td-status' ?>">

                            <?= $reviewStatus === 'approved' ? '✓ ' : '' ?>

                            <?= e(ucwords(str_replace('_', ' ', $reviewStatus))) ?>
                        </div>
                    </div>

                </div>

                <!-- Submission Notes -->
                <div class="td-notes">
                    <h5>
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <path d="M12 20H5V4h14v7M8 8h8M8 12h4"/>
                            <path d="m14 17 5-5 3 3-5 5-4 1 1-4Z"/>
                        </svg>
                        Submission Notes
                    </h5>

                    <div class="td-content">
                        <?= nl2br(e(
                            $task['submission_notes'] ?: 'None'
                        )) ?>
                    </div>
                </div>
<!-- Submitted Document -->
<?php if (!empty($task['file_path'])): ?>

    <div class="td-notes">

        <h5>📎 Submitted Document</h5>

        <div class="td-content">

            <div class="submitted-file-row">

    <span class="submitted-file-name">
        📄 <?= e($task['original_file_name']
            ?: 'Submitted Document') ?>
    </span>

    <a href="tasks.php?view_file=<?= (int) $task['submission_id'] ?>"
       target="_blank"
       rel="noopener noreferrer"
       class="submitted-file-view">

        View File

    </a>

</div>

        </div>

    </div>

<?php endif; ?>


<!-- Submitted Website Link -->
<?php if (
    !empty($task['submission_url']) &&
    filter_var($task['submission_url'], FILTER_VALIDATE_URL) &&
    in_array(
        strtolower((string) parse_url(
            $task['submission_url'], PHP_URL_SCHEME
        )),
        ['http', 'https'],
        true
    )
): ?>

    <div class="td-notes">

        <h5>🔗 Submitted Website Link</h5>

        <div class="td-content">

            <a href="<?= e($task['submission_url']) ?>"
               target="_blank"
               rel="noopener noreferrer"
               class="submitted-website-link">

                <?= e($task['submission_url']) ?>

            </a>

        </div>

    </div>

<?php endif; ?>
                <!-- Supervisor Feedback -->
                <div class="td-feedback">
                    <h5>
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <path d="M21 11.5a9 9 0 0 1-9 9
                                9 9 0 0 1-4-.9L3 21l1.4-5
                                A9 9 0 1 1 21 11.5Z"/>
                        </svg>
                        Supervisor Feedback
                    </h5>

                    <div class="td-content">
                        <?= nl2br(e(
                            $task['supervisor_feedback']
                            ?: 'No feedback yet.'
                        )) ?>
                    </div>
                </div>

            </div>
        </div>

   
<?php endif; ?>
</div> 

 

               <!-- COLLAPSIBLE SUBMISSION FORM -->
<?php if ($canSubmit): ?>

    <div
        class="task-expand-panel task-submit-panel"
        id="<?= e($submitId) ?>"
        hidden
    >

        <form
            method="POST"
            enctype="multipart/form-data"
            class="intern-task-form redesigned-submit-form"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input
                type="hidden"
                name="task_id"
                value="<?= $taskId ?>"
            >

            <!-- Orange Header -->
            <div class="ts-header">

                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <path d="m22 2-7 20-4-9-9-4 20-7Z"/>
                    <path d="M22 2 11 13"/>
                </svg>

                <?= $reviewStatus === 'revision_required'
                    ? 'Resubmit Your Task'
                    : 'Submit Your Task' ?>

            </div>

            <div class="ts-body">

                <!-- Submission Notes -->
                <div class="ts-notes">

                    <label for="notes_<?= $taskId ?>">

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <path d="M12 20H5V4h14v7M8 8h8M8 12h4"/>
                            <path d="m14 17 5-5 3 3-5 5-4 1 1-4Z"/>
                        </svg>

                        Submission Notes
                        <span class="ts-optional">(Optional)</span>

                    </label>

                    <textarea
                        id="notes_<?= $taskId ?>"
                        name="submission_notes"
                        rows="4"
                        maxlength="5000"
                        placeholder="Describe your completed work..."
                    ></textarea>

                </div>

                <!-- Two Column Layout -->
                <div class="ts-grid">

                    <!-- Attach Document -->
                    <div class="ts-field-card">

                        <label for="file_<?= $taskId ?>">

                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="m21 11.5-9.2 9.2a6 6 0 0 1-8.5-8.5l10-10a4 4 0 0 1 5.7 5.7l-10 10a2 2 0 0 1-2.8-2.8l9.2-9.2"/>
                            </svg>

                            Attach Document
                            <span class="ts-optional">(Optional)</span>

                        </label>

                        <div class="ts-upload-box">

                            <svg class="ts-upload-icon"
                                 viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M7 17H6a4 4 0 0 1-.8-7.9
                                    7 7 0 0 1 13.6 1
                                    A3.5 3.5 0 0 1 19 17h-2"/>
                                <path d="M12 21V11m-4 4 4-4 4 4"/>
                            </svg>

                            <input
                                type="file"
                                id="file_<?= $taskId ?>"
                                name="submission_file"
                                accept=".pdf,.docx,.xlsx,.jpg,.jpeg,.png"
                            >

                            <small class="task-field-help">
                                PDF, DOCX, XLSX, JPG, PNG — Maximum 5MB.
                            </small>

                        </div>

                    </div>

                    <!-- Website Link -->
                    <div class="ts-field-card">

                        <label for="url_<?= $taskId ?>">

                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M10 13a5 5 0 0 0 7.5.5l3-3
                                    a5 5 0 0 0-7-7l-1.7 1.7"/>
                                <path d="M14 11a5 5 0 0 0-7.5-.5l-3 3
                                    a5 5 0 0 0 7 7l1.7-1.7"/>
                            </svg>

                            Website Link
                            <span class="ts-optional">(Optional)</span>

                        </label>

                        <div class="ts-link-input">

                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M10 13a5 5 0 0 0 7.5.5l3-3
                                    a5 5 0 0 0-7-7l-1.7 1.7"/>
                                <path d="M14 11a5 5 0 0 0-7.5-.5l-3 3
                                    a5 5 0 0 0 7 7l1.7-1.7"/>
                            </svg>

                            <input
                                type="url"
                                id="url_<?= $taskId ?>"
                                name="submission_url"
                                maxlength="2048"
                                placeholder="https://example.com"
                            >

                        </div>

                    </div>

                </div>

                <!-- Note -->
                <div class="ts-note">

                    <svg viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <path d="M12 11v6M12 7h.01"/>
                    </svg>

                    <div>
                        <strong>Note:</strong>
                        You can submit notes, a file, or a website link.
                    </div>

                </div>

                <!-- Submit Button -->
                <div class="ts-footer">

                    <button
                        type="submit"
                        class="intern-task-submit-button"
                    >

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <path d="m22 2-7 20-4-9-9-4 20-7Z"/>
                            <path d="M22 2 11 13"/>
                        </svg>

                        <?= $reviewStatus === 'revision_required'
                            ? 'Resubmit Task'
                            : 'Submit Task' ?>

                    </button>

                </div>

            </div>

        </form>

    </div>

<?php endif; ?>

            </article>

        <?php endforeach; ?>

    <?php endif; ?>

</section>

<?php endif; ?>

               


        </div>

        <footer class="dashboard-footer">
            <span class="footer-left"><strong>InternTrack</strong> · Internship Management and Monitoring System</span>
<span class="footer-right">DOrSU · BS Information Technology</span>
        </footer>

    </main>
</div>

<script src="../assets/js/student.js?v=6"></script>


<script>
document.addEventListener('DOMContentLoaded', function () {

    document.querySelectorAll('[data-task-toggle]').forEach(function (button) {

        button.addEventListener('click', function () {

            const panelId = button.getAttribute('data-task-toggle');
            const panel = document.getElementById(panelId);

            if (!panel) {
                console.error('Task panel not found:', panelId);
                return;
            }

            const isOpening = panel.hidden;

            panel.hidden = !isOpening;

            button.setAttribute('aria-expanded', String(isOpening));

            if (panelId.startsWith('task-details-')) {
                button.textContent = isOpening
                    ? 'Hide Details'
                    : 'View Details';
            }

        });

    });

});
</script>




</body>
</html>
