
<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/profile_photo.php';

date_default_timezone_set('Asia/Manila');
function getTaskDisplayStatus($task, $submissions): string
{
    $status = $task['status'];

    $latestSubmission = $submissions[$task['task_id']][0] ?? null;

    $reviewStatus = $latestSubmission['review_status'] ?? '';

    $needsSubmission =
        in_array($status, ['pending', 'in_progress', 'submitted'], true)
        && (!$latestSubmission || $reviewStatus === 'revision_required');

    if (
        $needsSubmission &&
        !empty($task['due_date']) &&
        new DateTimeImmutable() >= new DateTimeImmutable($task['due_date'])
    ) {
        return 'missing';
    }

    if (
        $reviewStatus === 'revision_required' &&
        $status !== 'completed'
    ) {
        return 'revision_required';
    }

    return $status;
}

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'supervisor'
) {
    header('Location: ../auth/login.php');
    exit;
}

$db = $pdo ?? $conn ?? null;


if (!$db instanceof PDO) {
    exit('Database connection must be a PDO instance.');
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


$error = '';
$success = '';

if (empty($_SESSION['task_csrf'])) {
    $_SESSION['task_csrf'] = bin2hex(random_bytes(32));
}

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

// Handle form submissions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $_SESSION['task_csrf'],
            (string) ($_POST['csrf_token'] ?? '')
        )) {
            throw new Exception(
                'Invalid request. Please refresh the page.'
            );
        }

        $action = $_POST['action'] ?? '';

        if ($action === 'create_task') {
            $assignmentId = (int) ($_POST['assignment_id'] ?? 0);
            $title = trim((string) ($_POST['task_title'] ?? ''));
            $description = trim(
                (string) ($_POST['description_date'] ?? '')
            );
           $dueDate = trim((string) ($_POST['due_date'] ?? ''));
$dueTime = trim((string) ($_POST['due_time'] ?? ''));
$deadline = null;

            $check = $db->prepare("
                SELECT assignment_id
                FROM internship_assignments
                WHERE assignment_id = ?
                  AND supervisor_id = ?
                  AND company_id = ?
                  AND status = 'active'
                LIMIT 1
            ");
            $check->execute([
                $assignmentId,
                $supervisorId,
                $companyId
            ]);

            if (!$check->fetch()) {
                throw new Exception(
                    'Please select a valid assigned intern.'
                );
            }

            if ($title === '' || mb_strlen($title) > 150) {
                throw new Exception('Invalid task title.');
            }

            if ($dueDate !== '') {

    if ($dueTime === '') {
        throw new Exception('Please select a due time.');
    }

    if (strlen($dueTime) === 5) {
        $dueTime .= ':00';
    }

    $dateTime = $dueDate . ' ' . $dueTime;

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $dateTime
    );

    if (
        !$date ||
        $date->format('Y-m-d H:i:s') !== $dateTime
    ) {
        throw new Exception('Invalid due date or time.');
    }

    $deadline = $date->format('Y-m-d H:i:s');
}

            $insert = $db->prepare("
                INSERT INTO tasks (
                    assignment_id,
                    task_title,
                    description_date,
                    assigned_date,
                    due_date,
                    status
                )
                VALUES (?, ?, ?, CURDATE(), ?, 'pending')
            ");

          $insert->execute([
    $assignmentId,
    $title,
    $description,
    $deadline
]);

            $_SESSION['task_success'] =
                'Task assigned successfully!';

        } elseif ($action === 'edit_task' || $action === 'delete_task') {
            $taskId = filter_var($_POST['task_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$taskId || $taskId <= 0) {
                throw new Exception('Invalid task selected.');
            }

            $db->beginTransaction();

            // Only the current supervisor may change a task on an active assignment.
            $stmt = $db->prepare("
                SELECT t.task_id, t.status
                FROM tasks t
                JOIN internship_assignments ia ON ia.assignment_id = t.assignment_id
                WHERE t.task_id = ?
                  AND ia.supervisor_id = ?
                  AND ia.company_id = ?
                  AND ia.status = 'active'
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([$taskId, $supervisorId, $companyId]);
            $ownedTask = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ownedTask) {
                throw new Exception('Task not found or you cannot modify this task.');
            }

            // Protect existing submission history.
$stmt = $db->prepare("
    SELECT review_status
    FROM task_submissions
    WHERE task_id = ?
    ORDER BY submission_id DESC
    LIMIT 1
");

$stmt->execute([$taskId]);

$latestSubmission = $stmt->fetch(PDO::FETCH_ASSOC);

if ($latestSubmission) {

    if ($action === 'delete_task') {
        throw new Exception(
            'Cannot delete a task with existing submissions.'
        );
    }

    if (
        $action === 'edit_task' &&
        (
            $latestSubmission['review_status'] !== 'revision_required'
            || $ownedTask['status'] !== 'in_progress'
        )
    ) {
        throw new Exception(
            'Only tasks requiring revision can be edited after submission.'
        );
    }
}

            if ($action === 'edit_task') {
                $title = trim((string) ($_POST['task_title'] ?? ''));
                $description = trim((string) ($_POST['description_date'] ?? ''));
                $dueDate = trim((string) ($_POST['due_date'] ?? ''));
                $dueTime = trim((string) ($_POST['due_time'] ?? ''));
                $deadline = null;       

                if ($title === '' || mb_strlen($title) > 150) {
                    throw new Exception('Task title must be between 1 and 150 characters.');
                }
                if ($dueDate !== '') {

    if ($dueTime === '') {
        throw new Exception('Please select a due time.');
    }

    $dateTime = $dueDate . ' ' . $dueTime;

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i',
        $dateTime
    );

    if (
        !$date ||
        $date->format('Y-m-d H:i') !== $dateTime
    ) {
        throw new Exception('Invalid due date or time.');
    }

    if ($date <= new DateTimeImmutable()) {
        throw new Exception(
            'The deadline must be in the future.'
        );
    }

    $deadline = $date->format('Y-m-d H:i:s');
}
               if ($latestSubmission) {

    if (
        $deadline === null ||
        $date <= new DateTimeImmutable()
    ) {
        throw new Exception(
            'Please set a new future deadline for the revision.'
        );
    }

    $stmt = $db->prepare("
        UPDATE tasks
        SET due_date = ?
        WHERE task_id = ?
    ");

    $stmt->execute([
        $deadline,
        $taskId
    ]);

} else {

    $stmt = $db->prepare("
        UPDATE tasks
        SET task_title = ?,
            description_date = ?,
            due_date = ?
        WHERE task_id = ?
    ");

    $stmt->execute([
        $title,
        $description,
        $deadline,
        $taskId
    ]);
}

                $_SESSION['task_success'] = 'Task updated successfully!';
            } else {
                $stmt = $db->prepare("DELETE FROM tasks WHERE task_id = ?");
                $stmt->execute([$taskId]);
                $_SESSION['task_success'] = 'Task deleted successfully!';
            }

            $db->commit();

        } elseif ($action === 'review_submission') {
            $submissionId = (int) (
                $_POST['submission_id'] ?? 0
            );
            $decision = $_POST['decision'] ?? '';
            $feedback = trim(
                (string) ($_POST['supervisor_feedback'] ?? '')
            );

            if (!in_array(
                $decision,
                ['approved', 'revision_required'],
                true
            )) {
                throw new Exception('Invalid review decision.');
            }

            if (
                $decision === 'revision_required' &&
                $feedback === ''
            ) {
                throw new Exception(
                    'Please provide feedback for the revision.'
                );
            }

            if (strlen($feedback) > 5000) {
                throw new Exception('Feedback is too long.');
            }

            $db->beginTransaction();

            // Lock submission and validate ownership.
            $stmt = $db->prepare("
                SELECT
                    ts.submission_id,
                    ts.task_id,
                    ts.review_status,
                    t.status AS task_status
                FROM task_submissions ts
                JOIN tasks t
                    ON ts.task_id = t.task_id
                JOIN internship_assignments ia
                    ON t.assignment_id = ia.assignment_id
                WHERE ts.submission_id = ?
                  AND ia.supervisor_id = ?
                  AND ia.company_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([
                $submissionId,
                $supervisorId,
                $companyId
            ]);
            $submission = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$submission) {
                throw new Exception(
                    'Submission not found or not assigned to you.'
                );
            }

            if (
                $submission['review_status'] !== 'pending' ||
                $submission['task_status'] !== 'submitted'
            ) {
                throw new Exception(
                    'This submission is not awaiting review.'
                );
            }

            $stmt = $db->prepare("
                UPDATE task_submissions
                SET review_status = ?,
                    supervisor_feedback = ?,
                    reviewed_at = NOW()
                WHERE submission_id = ?
            ");
            $stmt->execute([
                $decision,
                $feedback !== '' ? $feedback : null,
                $submissionId
            ]);

            $newTaskStatus = $decision === 'approved'
                ? 'completed'
                : 'in_progress';

            $stmt = $db->prepare("
                UPDATE tasks
                SET status = ?
                WHERE task_id = ?
            ");
            $stmt->execute([
                $newTaskStatus,
                $submission['task_id']
            ]);

            $db->commit();

            $_SESSION['task_success'] =
                $decision === 'approved'
                    ? 'Submission approved successfully!'
                    : 'Revision requested successfully!';

        } else {
            throw new Exception('Invalid action.');
        }

        header('Location: task_management.php');
        exit;

    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        error_log($ex->getMessage());

        $error = $ex instanceof PDOException
            ? 'Database error. Please check your table structure.'
            : $ex->getMessage();
    }
}

if (isset($_SESSION['task_success'])) {
    $success = $_SESSION['task_success'];
    unset($_SESSION['task_success']);
}

// Assigned interns.
$stmt = $db->prepare("
    SELECT ia.assignment_id, u.full_name, s.school_id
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

// Assigned tasks.
$stmt = $db->prepare("
    SELECT
        t.task_id,
        t.task_title,
        t.description_date,
        t.assigned_date,
        t.due_date,
        t.status,
        (SELECT COUNT(*) FROM task_submissions ts2
         WHERE ts2.task_id = t.task_id) AS submission_count,
        u.full_name,
        s.school_id,
        s.student_id
    FROM tasks t
    JOIN internship_assignments ia
        ON t.assignment_id = ia.assignment_id
    JOIN students s
        ON ia.student_id = s.student_id
    JOIN users u
        ON s.user_id = u.user_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
    ORDER BY t.created_at DESC, t.task_id DESC
");
$stmt->execute([$supervisorId, $companyId]);
$tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Group assigned tasks by student
$groupedTasks = [];

foreach ($tasks as $task) {

    $studentId = (int) $task['student_id'];

    if (!isset($groupedTasks[$studentId])) {

        $groupedTasks[$studentId] = [
            'student_id' => $studentId,
            'full_name' => $task['full_name'],
            'school_id' => $task['school_id'],
            'latest_task' => $task,
            'tasks' => []
        ];

    }

    $groupedTasks[$studentId]['tasks'][] = $task;

}

// Student submissions.
$stmt = $db->prepare("
    SELECT
        ts.submission_id,
        ts.task_id,
        ts.file_path,
        ts.original_file_name,
        ts.submission_url,
        ts.submission_notes,
        ts.submitted_at,
        ts.review_status,
        ts.supervisor_feedback,
        ts.reviewed_at,
        t.task_title,
        t.status AS task_status,
        u.full_name,
        s.school_id
    FROM task_submissions ts
    JOIN tasks t
        ON ts.task_id = t.task_id
    JOIN internship_assignments ia
        ON t.assignment_id = ia.assignment_id
    JOIN students s
        ON ia.student_id = s.student_id
    JOIN users u
        ON s.user_id = u.user_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
    ORDER BY ts.submitted_at DESC,
             ts.submission_id DESC
");
$stmt->execute([$supervisorId, $companyId]);
$submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Group student submissions by task
$submissionsByTask = [];

foreach ($submissions as $submission) {

    $taskId = (int) $submission['task_id'];

    $submissionsByTask[$taskId][] = $submission;

}

// Count student submissions not yet viewed by this supervisor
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
      AND ssv.view_id IS NULL
");

$stmt->execute([$supervisorId, $companyId]);

$unreadSubmissionCount = (int) $stmt->fetchColumn();

// Count unread assigned interns
$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM internship_assignments ia
    LEFT JOIN supervisor_assignment_views sav
        ON sav.assignment_id = ia.assignment_id
        AND sav.supervisor_id = ia.supervisor_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
      AND ia.status = 'active'
      AND sav.view_id IS NULL
");

$stmt->execute([$supervisorId, $companyId]);

$unreadInternCount = (int) $stmt->fetchColumn();


// Secure download of student task submissions
if (isset($_GET['download'])) {

    if (
        !isset($_SESSION['user_id']) ||
        ($_SESSION['role'] ?? '') !== 'supervisor'
    ) {
        http_response_code(403);
        exit('Access denied.');
    }

    $submissionId = filter_var(
        $_GET['download'],
        FILTER_VALIDATE_INT
    );

    if (!$submissionId || $submissionId < 1) {
        http_response_code(400);
        exit('Invalid submission ID.');
    }

    // Verify that the submission belongs to this supervisor
    $stmt = $db->prepare("
       SELECT ts.file_path, ts.original_file_name
    FROM task_submissions ts
        JOIN tasks t
            ON ts.task_id = t.task_id
        JOIN internship_assignments ia
            ON t.assignment_id = ia.assignment_id
        JOIN supervisors s
            ON ia.supervisor_id = s.supervisor_id
        WHERE ts.submission_id = ?
          AND s.user_id = ?
        LIMIT 1
    ");

    $stmt->execute([
        $submissionId,
        (int) $_SESSION['user_id']
    ]);

   $fileData = $stmt->fetch(PDO::FETCH_ASSOC);

   // Mark the specific submission as viewed
// only after verifying supervisor ownership
if ($fileData) {
    $stmt = $db->prepare("
        INSERT IGNORE INTO supervisor_submission_views
            (submission_id, supervisor_id)
        VALUES (?, ?)
    ");

    $stmt->execute([
        $submissionId,
        $supervisorId
    ]);
}

$fileName = $fileData['file_path'] ?? null;
$originalFileName = $fileData['original_file_name'] ?? null;
    if (
    !is_string($fileName) ||
    !preg_match(
        '/^[a-f0-9]{32}\.(pdf|docx|xlsx|jpg|jpeg|png)$/',
        $fileName
    )
) {
    http_response_code(404);
    exit('File not found.');
}

   $uploadDir = dirname(__DIR__) . '/internship_uploads/';
$filePath = $uploadDir . $fileName;

if (!is_file($filePath)) {
    http_response_code(404);
    exit('Uploaded file does not exist.');
}

$mimeTypes = [
    'pdf' => 'application/pdf',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
];

$extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

$forceDownload = ($_GET['action'] ?? '') === 'download';

// Keep the original file when Download File is clicked.
// Serve the original uploaded file.
$servedFile = $filePath;
$servedMime = $mimeTypes[$extension];

$servedName = !empty($originalFileName)
    ? $originalFileName
    : $fileName;

// Word and Excel files require downloading on shared hosting.
if (in_array($extension, ['docx', 'xlsx'], true)) {
    $forceDownload = true;
}

header('Content-Type: ' . $servedMime);
header('Content-Length: ' . filesize($servedFile));

$disposition = $forceDownload ? 'attachment' : 'inline';

// Use the student's original filename when downloading.
if ($forceDownload && !empty($originalFileName)) {
    $servedName = $originalFileName;
}

$safeName = str_replace(
    ["\r", "\n", '"', '\\', '/', "\0"],
    '_',
    $servedName
);

header(
    'Content-Disposition: ' . $disposition .
    '; filename="' . $safeName . '"'
);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($servedFile);
exit;

}

?>



<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">
    <title>Task Management</title>
   
    <link rel="stylesheet" href="../assets/css/supervisor/supervisor.css?v=9">

<link rel="stylesheet" href="../assets/css/supervisor/task_management.css?v=7">

    

      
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

           

            <a href="task_management.php"
               class="active"
               title="Task Management">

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

            <a href="evaluation_feedback.php" title="Evaluation & Feedback">
                <span class="nav-icon">⭐</span>
                <span class="nav-text">Evaluation &amp; Feedback</span>
            </a>

            
        </nav>

    </aside>

<main class="main-content">

    <header class="topbar">

        <div>
            <h1>Task Management</h1>

            <p class="topbar-subtitle">
                Assign tasks, monitor progress, and
                review student submissions.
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

    <!-- TASK MANAGEMENT BANNER -->

    <section class="task-management-banner">

        <div class="task-banner-text">

            <h2>Lead with Purpose!</h2>

            <p>
                Assign meaningful tasks and guide your interns
                toward professional growth.
            </p>

        </div>

        <div class="task-banner-icon">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.5"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <rect x="5" y="4" width="14" height="18" rx="2"/>
                <rect x="9" y="2" width="6" height="4" rx="1"/>

                <path d="m8 10 1 1 2-2"/>
                <path d="M13 10h3"/>

                <path d="m8 15 1 1 2-2"/>
                <path d="M13 15h3"/>

                <path d="M8 19h8"/>

            </svg>

        </div>

    </section>

    <?php if ($success): ?>
        <section class="card">
            <p class="success"><?= e($success) ?></p>
        </section>
    <?php endif; ?>

    <?php if ($error): ?>
        <section class="card">
            <p class="error"><?= e($error) ?></p>
        </section>
    <?php endif; ?>

  <section class="card assign-task-card">

    <div class="task-section-heading">
        <h2>Assign New Task</h2>
        <p>Create and assign tasks to your interns.</p>
    </div>

    <form method="POST" class="assign-task-form">

        <input type="hidden"
               name="csrf_token"
               value="<?= e($_SESSION['task_csrf']) ?>">

        <input type="hidden"
               name="action"
               value="create_task">

        <div class="task-form-grid">

            <div class="task-form-field">
                <label for="internSearch">Select Intern</label>
<div class="intern-search-dropdown">

    <input type="text"
           id="internSearch"
           placeholder="Search intern..."
           autocomplete="off"
           required>

    <input type="hidden"
           name="assignment_id"
           id="assignment_id">

    <button type="button"
            class="intern-dropdown-toggle"
            aria-label="Show interns"
            aria-expanded="false">
        ▾
    </button>

    <div id="internDropdownList"
         class="intern-dropdown-list"
         hidden>

        <?php foreach ($interns as $intern): ?>

            <button type="button"
                    class="intern-option"
                    data-id="<?= (int) $intern['assignment_id'] ?>"
                    data-name="<?= e($intern['full_name']) ?>">

                <?= e($intern['full_name']) ?>

                <small>
                    <?= e($intern['school_id']) ?>
                </small>

            </button>

        <?php endforeach; ?>

        <p id="noInternFound" hidden>
            No interns found.
        </p>

    </div>

</div>
            </div>

            <div class="task-form-field">
                <label for="task_title">Task Title</label>

                <input type="text"
                       id="task_title"
                       name="task_title"
                       placeholder="Enter task title"
                       maxlength="150"
                       required>
            </div>

            <div class="task-form-field">
                <label for="description_date">Description</label>

                <textarea id="description_date"
                          name="description_date"
                          placeholder="Enter task description..."
                          rows="4"></textarea>
            </div>

           <div class="task-form-field">
    <label for="due_date">Due Date</label>

    <input type="date"
           id="due_date"
           name="due_date">
</div>

<div class="task-form-field">
    <label for="due_time">Due Time</label>

    <input type="time"
           id="due_time"
           name="due_time"
           value="23:59">
</div>
        </div>

        <div class="assign-task-footer">

            <button type="submit" class="assign-task-btn">

                <svg viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="2"
                     stroke-linecap="round">

                    <path d="M12 5v14M5 12h14"/>

                </svg>

                Assign Task

            </button>

        </div>

    </form>

</section>

    <section class="card">
        <h2 id="assigned-tasks">Assigned Tasks</h2>

        <div class="table-wrap">

    <table class="grouped-tasks-table">

        <thead>
            <tr>
                <th>Intern</th>
                <th>Latest Task</th>
                <th>Assigned Date</th>
                <th>Deadline</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>

        <tbody>

            <?php if (empty($groupedTasks)): ?>

                <tr>
                    <td colspan="6">
                        No tasks assigned yet.
                    </td>
                </tr>

            <?php else: ?>

                <?php foreach ($groupedTasks as $group): ?>

                    <?php $latest = $group['latest_task']; ?>

                    <tr>

                        <td>
                            <strong>
                                <?= e($group['full_name']) ?>
                            </strong>

                            <small class="task-count">
                                <?= count($group['tasks']) ?> assigned task(s)
                            </small>
                        </td>

                        <td>
                            <?= e($latest['task_title']) ?>
                        </td>

                        <td>
                            <?= e($latest['assigned_date']) ?>
                        </td>

                        <td>
                           <?= e($latest['due_date']
    ? date('M d, Y - h:i A', strtotime($latest['due_date']))
    : 'Not set') ?>
                        </td>

                        <td>
                            <span class="task-status status-<?= e($latest['status']) ?>">
                                <?= e(str_replace('_', ' ', $latest['status'])) ?>
                            </span>
                        </td>

                        <td>
                            <button
                                type="button"
                                class="view-tasks-btn"
                                data-student-id="<?= (int) $group['student_id'] ?>"
                                aria-expanded="false"
                                aria-controls="student-tasks-<?= (int) $group['student_id'] ?>"
                            >
                                View Tasks ▾
                            </button>
                        </td>

                    </tr>

                    <tr
                        id="student-tasks-<?= (int) $group['student_id'] ?>"
                        class="student-tasks-row"
                        hidden
                    >
                        <td colspan="6">

                            <div class="student-tasks-panel">

                                <h3>
                                    All Assigned Tasks —
                                    <?= e($group['full_name']) ?>
                                </h3>

                                <?php foreach ($group['tasks'] as $task): ?>

                                    <?php
$latestReview = $submissionsByTask[$task['task_id']][0] ?? null;

$canExtendDeadline =
    $task['status'] === 'in_progress'
    && ($latestReview['review_status'] ?? '') === 'revision_required';
?>

                                    <div class="individual-task-card">

                                        <div class="individual-task-info">

                                            <strong>
                                                <?= e($task['task_title']) ?>
                                            </strong>

                                            <span class="task-status status-<?= e($task['status']) ?>">
                                                <?= e(str_replace('_', ' ', $task['status'])) ?>
                                            </span>

                                           <small>
    Due:
    <?= e($task['due_date']
        ? date('M d, Y - h:i A', strtotime($task['due_date']))
        : 'Not set') ?>
</small>

</div>

<div class="task-actions">
    <?php if ($canExtendDeadline): ?>

    <a class="edit-task-btn"
       href="#edit-task-<?= (int) $task['task_id'] ?>">
        Edit Deadline
    </a>

<?php endif; ?>

    <?php if ((int) $task['submission_count'] === 0): ?>

        <a class="edit-task-btn"
           href="#edit-task-<?= (int) $task['task_id'] ?>">
            Edit
        </a>

        <form method="POST"
              onsubmit="return confirm('Delete this task permanently?');">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['task_csrf']) ?>">

            <input type="hidden"
                   name="action"
                   value="delete_task">

            <input type="hidden"
                   name="task_id"
                   value="<?= (int) $task['task_id'] ?>">

            <button type="submit" class="delete-btn">
                Delete
            </button>

        </form>

    <?php else: ?>

        <button type="button"
                class="view-submission-btn"
                data-task-id="<?= (int) $task['task_id'] ?>"
                aria-expanded="false">
            View Submission
        </button>

    <?php endif; ?>

</div>

</div>

<?php if (
    (int) $task['submission_count'] === 0
    || $canExtendDeadline
): ?>

    <div id="edit-task-<?= (int) $task['task_id'] ?>"
         class="edit-panel">

        <h3>Edit Task — <?= e($task['full_name']) ?></h3>

        <form method="POST">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['task_csrf']) ?>">

            <input type="hidden"
                   name="action"
                   value="edit_task">

            <input type="hidden"
                   name="task_id"
                   value="<?= (int) $task['task_id'] ?>">

            <label>Task Title</label>

          <input type="text"
       name="task_title"
       maxlength="150"
       required
       <?= $canExtendDeadline ? 'readonly' : '' ?>
       value="<?= e($task['task_title']) ?>">

            <label>Description</label>

            <textarea name="description_date"
          rows="3"
          <?= $canExtendDeadline ? 'readonly' : '' ?>
><?= e($task['description_date']) ?></textarea>

           <label>Due Date</label>

<input type="date"
       name="due_date"
       value="<?= e($task['due_date']
           ? date('Y-m-d', strtotime($task['due_date']))
           : '') ?>">

<label>Due Time</label>

<input type="time"
       name="due_time"
       step="1"
       value="<?= e($task['due_date']
           ? date('H:i:s', strtotime($task['due_date']))
           : '23:59:00') ?>">

            <button type="submit">
                Save Changes
            </button>

            <a class="cancel-link" href="#assigned-tasks">
                Cancel
            </a>

        </form>

    </div>

<?php endif; ?>

<?php if (!empty($submissionsByTask[$task['task_id']])): ?>

    <div class="task-submission-panel"
         id="task-submissions-<?= (int) $task['task_id'] ?>"
         hidden>

        <h4>Student Submissions</h4>

        <?php foreach ($submissionsByTask[$task['task_id']] as $submission): ?>

            <div class="submission-summary-card">

                <div class="submission-summary-info">

                    <strong>
                        <?= e($submission['task_title']) ?>
                    </strong>

                    <p>
                        Submitted:
                        <?= e(date(
                            'M d, Y - h:i A',
                            strtotime($submission['submitted_at'])
                        )) ?>
                    </p>

                    <span class="task-status status-<?= e($submission['review_status']) ?>">

                        <?= e(str_replace(
                            '_',
                            ' ',
                            $submission['review_status']
                        )) ?>

                    </span>

                </div>

                <button type="button"
                        class="view-submission-details-btn"
                        data-submission-id="<?= (int) $submission['submission_id'] ?>"
                        aria-expanded="false">

                    View Details

                </button>

                <div class="submission-details-panel"
     id="submission-details-<?= (int) $submission['submission_id'] ?>"
     hidden>

    <div class="submission-detail-item">

        <h4>Submission Notes</h4>

        <p class="notes">
            <?= e($submission['submission_notes'] ?: 'None') ?>
        </p>

    </div>

    <div class="submission-detail-item">

        <h4>Uploaded File</h4>

        <?php
        $fileName = $submission['file_path'] ?? '';

        $validFileName = (bool) preg_match(
            '/^[a-f0-9]{32}\.(pdf|docx|xlsx|jpg|jpeg|png)$/',
            $fileName
        );
        ?>

       <?php if ($validFileName): ?>

    <p class="submission-original-filename">
        📄 <?= e($submission['original_file_name']
            ?: 'Submitted Document') ?>
    </p>

    <div class="submission-file-actions">

                <a class="submission-file-btn"
                   href="task_management.php?download=<?= (int) $submission['submission_id'] ?>"
                   target="_blank"
                   rel="noopener noreferrer">

                    View File

                </a>

                <a class="submission-file-btn"
                   href="task_management.php?download=<?= (int) $submission['submission_id'] ?>&amp;action=download">

                    Download File

                </a>

            </div>

        <?php elseif ($fileName !== ''): ?>

            <p>File path requires validation.</p>

        <?php else: ?>

            <p>No file attached.</p>

        <?php endif; ?>

    </div>

    <div class="submission-detail-item">

        <h4>Submitted Link</h4>

        <?php
        $submittedUrl = trim(
            (string) ($submission['submission_url'] ?? '')
        );

        $urlScheme = strtolower(
            (string) parse_url($submittedUrl, PHP_URL_SCHEME)
        );

        $validUrl = $submittedUrl !== ''
            && filter_var($submittedUrl, FILTER_VALIDATE_URL)
            && in_array($urlScheme, ['http', 'https'], true);
        ?>

        <?php if ($validUrl): ?>

    <p class="submission-url-text">
        <?= e($submittedUrl) ?>
    </p>

    <a class="submission-file-btn"
       href="<?= e($submittedUrl) ?>"
       target="_blank"
       rel="noopener noreferrer">

        View Link

    </a>

<?php else: ?>

    <p>No link submitted.</p>

<?php endif; ?>



    </div>

    <?php if (!empty($submission['supervisor_feedback'])): ?>

        <div class="submission-detail-item">

            <h4>Supervisor Feedback</h4>

            <p class="notes">
                <?= e($submission['supervisor_feedback']) ?>
            </p>

        </div>

    <?php endif; ?>

    <?php if (
        $submission['review_status'] === 'pending' &&
        $submission['task_status'] === 'submitted'
    ): ?>

        <form method="POST" class="submission-review-form">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['task_csrf']) ?>">

            <input type="hidden"
                   name="action"
                   value="review_submission">

            <input type="hidden"
                   name="submission_id"
                   value="<?= (int) $submission['submission_id'] ?>">

            <label>Supervisor Feedback</label>

            <textarea name="supervisor_feedback"
                      rows="3"
                      maxlength="5000"
                      placeholder="Write review comments..."></textarea>

            <div class="review-actions">

                <button type="submit"
                        class="approve-btn"
                        name="decision"
                        value="approved">

                    Approve Submission

                </button>

                <button type="submit"
                        class="revision-btn"
                        name="decision"
                        value="revision_required">

                    Request Revision

                </button>

            </div>

        </form>

    <?php endif; ?>

</div>

            </div>

        <?php endforeach; ?>

    </div>

<?php endif; ?>

                                <?php endforeach; ?>

                            </div>

                        </td>
                    </tr>

                <?php endforeach; ?>

            <?php endif; ?>

        </tbody>

    </table>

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

document.querySelectorAll('.view-submission-btn').forEach(button => {

    button.addEventListener('click', function () {

        const taskId = this.dataset.taskId;

        const panel = document.getElementById(
            'task-submissions-' + taskId
        );

        if (!panel) return;

        const isOpen = !panel.hidden;

        panel.hidden = isOpen;

        this.setAttribute(
            'aria-expanded',
            String(!isOpen)
        );

        this.textContent = isOpen
            ? 'View Submission'
            : 'Hide Submission';

    });

});

document.querySelectorAll('.view-submission-details-btn').forEach(button => {

    button.addEventListener('click', function () {

        const submissionId = this.dataset.submissionId;

        const panel = document.getElementById(
            'submission-details-' + submissionId
        );

        if (!panel) return;

        const isOpen = !panel.hidden;

        panel.hidden = isOpen;

        this.setAttribute(
            'aria-expanded',
            String(!isOpen)
        );

        this.textContent = isOpen
            ? 'View Details'
            : 'Hide Details';

    });

});

</script>

<script>

document.querySelectorAll('.view-tasks-btn').forEach(button => {

    button.addEventListener('click', function () {

        const studentId = this.dataset.studentId;

        const panel = document.getElementById(
            'student-tasks-' + studentId
        );

        if (!panel) return;

        const isOpen = !panel.hidden;

        panel.hidden = isOpen;

        this.setAttribute(
            'aria-expanded',
            String(!isOpen)
        );

        this.textContent = isOpen
            ? 'View Tasks ▾'
            : 'Hide Tasks ▴';

    });

});

</script>

<script>

const internSearch = document.getElementById('internSearch');
const internAssignment = document.getElementById('assignment_id');
const internList = document.getElementById('internDropdownList');
const internToggle = document.querySelector('.intern-dropdown-toggle');
const internOptions = document.querySelectorAll('.intern-option');
const internDropdown = document.querySelector('.intern-search-dropdown');
const noInternFound = document.getElementById('noInternFound');

function openInternDropdown() {
    internList.hidden = false;
    internToggle.setAttribute('aria-expanded', 'true');
}

function closeInternDropdown() {
    internList.hidden = true;
    internToggle.setAttribute('aria-expanded', 'false');
}

function filterInterns(search) {

    let found = false;

    internOptions.forEach(option => {

        const matches = option.textContent
            .toLowerCase()
            .includes(search.toLowerCase().trim());

        option.hidden = !matches;

        if (matches) found = true;

    });

    noInternFound.hidden = found;
}

internSearch.addEventListener('focus', function () {

    filterInterns(internAssignment.value ? '' : this.value);

    openInternDropdown();

});

internSearch.addEventListener('input', function () {

    internAssignment.value = '';

    this.setCustomValidity(
        'Please select an intern from the dropdown.'
    );

    filterInterns(this.value);

    openInternDropdown();

});

internToggle.addEventListener('click', function () {

    if (internList.hidden) {

        filterInterns('');
        openInternDropdown();

    } else {

        closeInternDropdown();

    }

});

internOptions.forEach(option => {

    option.addEventListener('click', function () {

        internSearch.value = this.dataset.name;

        internAssignment.value = this.dataset.id;

        internSearch.setCustomValidity('');

        closeInternDropdown();

    });

});

document.addEventListener('click', function (event) {

    if (!internDropdown.contains(event.target)) {

        closeInternDropdown();

    }

});

internDropdown.addEventListener('keydown', function (event) {

    if (event.key === 'Escape') {

        closeInternDropdown();

    }

});

internSearch.closest('form').addEventListener('submit', function (event) {

    if (!internAssignment.value) {

        event.preventDefault();

        internSearch.setCustomValidity(
            'Please select an intern from the dropdown.'
        );

        internSearch.reportValidity();

    }

});

</script>

<script src="../assets/js/supervisor.js?v=3"></script>

</body>
</html>
