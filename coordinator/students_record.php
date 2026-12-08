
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

function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function validDate($date)
{
    $parsed = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $date
    );

    return $parsed &&
        $parsed->format('Y-m-d') === $date;
}

if (empty($_SESSION['assignment_csrf'])) {
    $_SESSION['assignment_csrf'] = bin2hex(random_bytes(32));
}

$message = $_SESSION['assignment_success'] ?? '';
$editAssignmentId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$editAssignment = null;
$assignmentHistory = [];

// The old assignment and its attendance stay in the database on reassignment.
// Totals across assignments must be summed by student_id on attendance/progress pages.

unset($_SESSION['assignment_success']);

$error = '';

// ================================================
// SAVE STUDENT INTERNSHIP ASSIGNMENT
// ================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $_SESSION['assignment_csrf'],
            (string) ($_POST['csrf_token'] ?? '')
        )) {
            throw new Exception('Invalid request. Refresh the page.');
        }

        $action = (string) ($_POST['assignment_action'] ?? 'create');
        if (!in_array($action, ['create', 'edit'], true)) {
            throw new Exception('Invalid assignment action.');
        }
        $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;

        $studentId = filter_var(
            $_POST['student_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $companyId = filter_var(
            $_POST['company_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $supervisorId = filter_var(
            $_POST['supervisor_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $startDate = trim(
            (string) ($_POST['start_date'] ?? '')
        );

        $endDate = trim(
            (string) ($_POST['end_date'] ?? '')
        );

        $requiredHours = filter_var(
            $_POST['required_hours'] ?? null,
            FILTER_VALIDATE_FLOAT
        );

        if (!$studentId || !$companyId || !$supervisorId) {
            throw new Exception(
                'Please select a student, company, and supervisor.'
            );
        }

        if (
            !validDate($startDate) ||
            !validDate($endDate)
        ) {
            throw new Exception('Please enter valid dates.');
        }

        if ($endDate < $startDate) {
            throw new Exception(
                'End date cannot be earlier than start date.'
            );
        }

        if (
            $requiredHours === false ||
            $requiredHours <= 0 ||
            $requiredHours > 10000
        ) {
            throw new Exception(
                'Required hours must be between 0 and 10000.'
            );
        }

        $db->beginTransaction();

        // Lock student record to serialize assignments.
        $stmt = $db->prepare("
            SELECT student_id
            FROM students
            WHERE student_id = ?
            FOR UPDATE
        ");

        $stmt->execute([$studentId]);

        if (!$stmt->fetchColumn()) {
            throw new Exception('Student not found.');
        }

        // Check existing active assignment.
        $stmt = $db->prepare("
            SELECT assignment_id, company_id, supervisor_id, start_date, end_date, required_hours
            FROM internship_assignments
            WHERE student_id = ?
              AND status = 'active'
            LIMIT 1
        ");

        $stmt->execute([$studentId]);

        $existingAssignment = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($action === 'create' && $existingAssignment) {
            throw new Exception('Student already has an active internship assignment.');
        }
        if ($action === 'edit' && (!$existingAssignment ||
            (int) $existingAssignment['assignment_id'] !== $assignmentId)) {
            throw new Exception('The active assignment has changed. Refresh the page.');
        }

        // Validate selected company.
        $stmt = $db->prepare("
            SELECT company_id
            FROM companies
            WHERE company_id = ?
            LIMIT 1
        ");

        $stmt->execute([$companyId]);

        if (!$stmt->fetchColumn()) {
            throw new Exception('Selected company not found.');
        }

        // Supervisor must belong to selected company.
        $stmt = $db->prepare("
            SELECT supervisor_id
            FROM supervisors
            INNER JOIN users supervisor_user ON supervisor_user.user_id = supervisors.user_id
            WHERE supervisor_id = ?
              AND company_id = ?
              AND supervisor_user.account_status = 'active'
            LIMIT 1
        ");

        $stmt->execute([$supervisorId, $companyId]);

        if (!$stmt->fetchColumn()) {
            throw new Exception(
                'Selected supervisor does not belong to this company.'
            );
        }

        // Edit dates/hours on the same placement. Reassignments create a new
        // assignment so attendance, tasks, and evaluations remain on the old one.
        if ($action === 'edit') {
            $placementChanged =
                (int) $existingAssignment['company_id'] !== (int) $companyId ||
                (int) $existingAssignment['supervisor_id'] !== (int) $supervisorId;

            if (!$placementChanged) {
                $stmt = $db->prepare("
                    UPDATE internship_assignments
                    SET start_date = ?, end_date = ?, required_hours = ?
                    WHERE assignment_id = ? AND status = 'active'
                ");
                $stmt->execute([$startDate, $endDate, $requiredHours, $assignmentId]);
                $db->commit();
                $_SESSION['assignment_success'] = 'Internship details updated successfully!';
                header('Location: students_record.php');
                exit;
            }

            // A dedicated historical status is ideal. Fall back only to a
            // supported non-active status; never silently mark an unfinished
            // internship as completed.
            $column = $db->query("SHOW COLUMNS FROM internship_assignments LIKE 'status'")
                ->fetch(PDO::FETCH_ASSOC);
            $type = strtolower((string) ($column['Type'] ?? ''));
            $oldStatus = null;
           foreach (['transferred'] as $candidate) {
                if (strpos($type, "'" . $candidate . "'") !== false) {
                    $oldStatus = $candidate;
                    break;
                }
            }
            if ($oldStatus === null) {
                throw new Exception(
                   'Reassignment requires the transferred status in internship_assignments.status.'
                );
            }
            $stmt = $db->prepare("
                UPDATE internship_assignments SET status = ?
                WHERE assignment_id = ? AND status = 'active'
            ");
            $stmt->execute([$oldStatus, $assignmentId]);
            if ($stmt->rowCount() !== 1) {
                throw new Exception('Unable to close the previous assignment.');
            }
        }

        // Save assignment.
        $stmt = $db->prepare("
            INSERT INTO internship_assignments (
                student_id,
                company_id,
                supervisor_id,
                start_date,
                end_date,
                required_hours,
                status
            )
            VALUES (?, ?, ?, ?, ?, ?, 'active')
        ");

        $stmt->execute([
            $studentId,
            $companyId,
            $supervisorId,
            $startDate,
            $endDate,
            $requiredHours
        ]);

        $db->commit();

        $_SESSION['assignment_success'] =
            ($action === 'edit' ? 'Student reassigned successfully! Previous records were preserved.' : 'Student assigned successfully!');

        header('Location: students_record.php');
        exit;

    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        error_log($ex->getMessage());

        $error = $ex instanceof PDOException
            ? 'Database error while saving assignment.'
            : $ex->getMessage();
    }
}

// ================================================
// LOAD STUDENTS AND ASSIGNMENT DETAILS
// ================================================

$stmt = $db->query("
    SELECT
        s.student_id,
        s.school_id,
        s.program,
        u.full_name,
        u.email,
        ia.assignment_id,
        ia.start_date,
        ia.end_date,
        ia.required_hours,
        ia.status AS internship_status,
        c.company_name,
        su.full_name AS supervisor_name
    FROM students s
    INNER JOIN users u
        ON u.user_id = s.user_id
    LEFT JOIN internship_assignments ia
        ON ia.assignment_id = (
            SELECT ia2.assignment_id
            FROM internship_assignments ia2
            WHERE ia2.student_id = s.student_id
            ORDER BY
                CASE
                    WHEN ia2.status = 'active' THEN 0
                    ELSE 1
                END,
                ia2.assignment_id DESC
            LIMIT 1
        )
    LEFT JOIN companies c
        ON c.company_id = ia.company_id
    LEFT JOIN supervisors sup
        ON sup.supervisor_id = ia.supervisor_id
    LEFT JOIN users su
        ON su.user_id = sup.user_id
    ORDER BY u.full_name
");

$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($editAssignmentId > 0) {
    $stmt = $db->prepare("
        SELECT ia.*, u.full_name, s.school_id
        FROM internship_assignments ia
        JOIN students s ON s.student_id = ia.student_id
        JOIN users u ON u.user_id = s.user_id
        WHERE ia.assignment_id = ? AND ia.status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$editAssignmentId]);
    $editAssignment = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$editAssignment) {
        $error = 'Active assignment not found. It may have changed.';
    }
}


// Load companies
$stmt = $db->query("
    SELECT company_id, company_name
    FROM companies
    ORDER BY company_name
");

$companies = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Load supervisors with their companies
$stmt = $db->query("
    SELECT
        sup.supervisor_id,
        sup.company_id,
        u.full_name
    FROM supervisors sup
    INNER JOIN users u
        ON u.user_id = sup.user_id
    WHERE u.account_status = 'active'
    ORDER BY u.full_name
");

$supervisors = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Organize records by current active company; keep students without
// an active assignment in their own section.
$companyGroups = [];
$unassignedRecords = [];
foreach ($students as $student) {
    if ($student['internship_status'] === 'active' && !empty($student['company_name'])) {
        $companyGroups[$student['company_name']][] = $student;
    } else {
        $unassignedRecords[] = $student;
    }
}
uksort($companyGroups, 'strnatcasecmp');

// Count students
$totalStudents = count($students);
$assignedStudents = 0;
$unassignedStudents = 0;

foreach ($students as $student) {
    if ($student['internship_status'] === 'active') {
        $assignedStudents++;
    } else {
        $unassignedStudents++;
    }
    
}
 // Count students who need an active internship assignment
$unreadStudentCount = $unassignedStudents;

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Students Record &amp; Assignment</title>

    <link rel="stylesheet"href="../assets/css/coordinator/coordinator.css?v=7">

    <link rel="stylesheet"href="../assets/css/coordinator/students_record.css?v=3">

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

            <a href="students_record.php" class="active" title="Student Record">
                <span class="nav-icon">👥</span>
                <span class="nav-text">Student Record</span>
            </a>

            <a href="supervisor_management.php" title="Supervisor Management">
                <span class="nav-icon">👨‍💼</span>
                <span class="nav-text">Supervisor Management</span>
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
            <h1>Students Record &amp; Company Assignment</h1>

            <p class="topbar-subtitle">
                Manage student records and internship assignments.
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

    <section class="student-banner">

    <div class="student-banner-content">

        <h1>Manage Student Interns</h1>

        <p>
            Organize student records and assign interns
            to partner companies and supervisors.
        </p>

    </div>

    <div class="student-banner-icon">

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

    <div class="stats">

    <!-- TOTAL STUDENTS -->

    <div class="stat">

        <div class="stat-icon">
            <svg xmlns="http://www.w3.org/2000/svg"
                 width="32"
                 height="32"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Total Students</p>
            <h2><?= $totalStudents ?></h2>
        </div>

    </div>

    <!-- ACTIVE ASSIGNMENTS -->

    <div class="stat">

        <div class="stat-icon">
            <svg xmlns="http://www.w3.org/2000/svg"
                 width="32"
                 height="32"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <rect x="8" y="2" width="8" height="4" rx="1"/>
                <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>
                <path d="m9 14 2 2 4-4"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Active Assignments</p>
            <h2><?= $assignedStudents ?></h2>
        </div>

    </div>

    <!-- WITHOUT ACTIVE ASSIGNMENT -->

    <div class="stat">

        <div class="stat-icon">
            <svg xmlns="http://www.w3.org/2000/svg"
                 width="32"
                 height="32"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <circle cx="9" cy="7" r="4"/>
                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                <path d="M19 8v6"/>
                <path d="M22 11h-6"/>

            </svg>
        </div>

        <div class="stat-content">
            <p>Without Active Assignment</p>
            <h2><?= $unassignedStudents ?></h2>
        </div>

    </div>

</div>

   <section class="card assignment-card" id="assignmentForm">

    <div class="student-section-header">

        <div class="student-section-icon">

            <svg xmlns="http://www.w3.org/2000/svg"
                 width="28"
                 height="28"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <rect x="4" y="2" width="12" height="20" rx="2"/>
                <path d="M16 8h4v14H2"/>
                <path d="M8 6h4"/>
                <path d="M8 10h4"/>
                <path d="M8 14h4"/>
                <path d="M9 22v-4h2v4"/>

            </svg>

        </div>

        <div class="student-section-text">

            <h2>
                <?= $editAssignment
                    ? 'Edit / Reassign Student'
                    : 'Assign Student to Company' ?>
            </h2>

            <p>
                Manage internship placement and assignments.
            </p>

        </div>

    </div>

        <?php if ($message): ?>
            <div class="message"><?= e($message) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="assignment_action" value="<?= $editAssignment ? 'edit' : 'create' ?>">
            <input type="hidden" name="student_id" value="<?= (int) ($editAssignment['student_id'] ?? 0) ?>" <?= $editAssignment ? '' : 'disabled' ?>>
            <input type="hidden" name="assignment_id" value="<?= (int) ($editAssignment['assignment_id'] ?? 0) ?>">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['assignment_csrf']) ?>">

            <div class="form-grid">

                <div>
                    <label for="student_id">Select Student</label>

                    <select name="student_id"
                            id="student_id"
                            required>

                        <option value="" <?= !$editAssignment ? 'selected' : '' ?>></option>

                        <?php foreach ($students as $student): ?>
                            <?php if (
                                $student['internship_status'] !== 'active' ||
                                ($editAssignment && (int) $student['student_id'] === (int) $editAssignment['student_id'])
                            ): ?>
                                <option value="<?= (int) $student['student_id'] ?>" <?= $editAssignment && (int) $student['student_id'] === (int) $editAssignment['student_id'] ? 'selected' : '' ?>>
                                    <?= e($student['full_name']) ?>
                                    (<?= e($student['school_id']) ?>)
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div>
                    <label for="company_id">Select Company</label>

                    <select name="company_id"
                            id="company_id"
                            required>

                        <option value="" <?= !$editAssignment ? 'selected' : '' ?>></option>

                        <?php foreach ($companies as $company): ?>
                            <option value="<?= (int) $company['company_id'] ?>" <?= $editAssignment && (int) $company['company_id'] === (int) $editAssignment['company_id'] ? 'selected' : '' ?>>
                                <?= e($company['company_name']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div>
                    <label for="supervisor_id">Select Supervisor</label>

                    <select name="supervisor_id"
                            id="supervisor_id"
                            required>

                       <option value="" <?= !$editAssignment ? 'selected' : '' ?>></option>

                        <?php foreach ($supervisors as $supervisor): ?>
                            <option
                                value="<?= (int) $supervisor['supervisor_id'] ?>"
                                data-company="<?= (int) $supervisor['company_id'] ?>"
                                 <?= $editAssignment && (int) $supervisor['supervisor_id'] === (int) $editAssignment['supervisor_id'] ? 'selected' : '' ?>
                            >
                                <?= e($supervisor['full_name']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div>
                    <label for="required_hours">
                        Required Internship Hours
                    </label>

                    <input type="number"
                           name="required_hours"
                           id="required_hours"
                           min="1"
                           max="10000"
                           step="0.5"
                          value="<?= e($editAssignment['required_hours'] ?? '') ?>"
                           required>
                </div>

                <div>
                    <label for="start_date">Start Date</label>

                    <input type="date"
                           name="start_date"
                           id="start_date"
                           value="<?= e($editAssignment['start_date'] ?? '') ?>"
                           required>
                </div>

                <div>
                    <label for="end_date">End Date</label>

                    <input type="date"
                           name="end_date"
                           id="end_date"
                           value="<?= e($editAssignment['end_date'] ?? '') ?>"
                           required>
                </div>

            </div>

            <div class="assignment-notice">

    <svg xmlns="http://www.w3.org/2000/svg"
         width="22"
         height="22"
         viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="2"
         stroke-linecap="round"
         stroke-linejoin="round"
         aria-hidden="true">

        <circle cx="12" cy="12" r="10"/>
        <path d="M12 16v-4"/>
        <path d="M12 8h.01"/>

    </svg>

    <p>
        <?= $editAssignment
            ? 'Changing company or supervisor creates a new assignment and preserves previous attendance, tasks and evaluations. Changing only dates/hours updates the existing assignment.'
            : 'Students with an active internship assignment cannot be assigned again. Use Edit Assignment in the records below.' ?>
    </p>

</div>

            <button type="submit"
        class="save-assignment-btn"
        <?= empty($companies) || empty($supervisors)
            ? 'disabled'
            : '' ?>>

    <svg xmlns="http://www.w3.org/2000/svg"
         width="20"
         height="20"
         viewBox="0 0 24 24"
         fill="none"
         stroke="currentColor"
         stroke-width="2"
         stroke-linecap="round"
         stroke-linejoin="round"
         aria-hidden="true">

        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h12l4 4v12a2 2 0 0 1-2 2z"/>
        <path d="M17 21v-8H7v8"/>
        <path d="M7 3v5h10"/>

    </svg>

    <span>
        <?= $editAssignment
            ? 'Save Changes'
            : 'Save Assignment' ?>
    </span>

</button>
           <?php if ($editAssignment): ?>
    <a href="students_record.php" class="cancel-edit">
        Cancel Edit
    </a>
<?php endif; ?>

        </form>
    </section>

   <section class="card student-records-card" id="studentRecords">

    <div class="student-section-header">

        <div class="student-section-icon">

            <svg xmlns="http://www.w3.org/2000/svg"
                 width="28"
                 height="28"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <rect x="8" y="2" width="8" height="4" rx="1"/>
                <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>
                <path d="M8 11h8"/>
                <path d="M8 15h8"/>
                <path d="M8 19h5"/>

            </svg>

        </div>

        <div class="student-section-text">

            <h2>Student Records</h2>

            <p>
                Active interns are grouped by company.
                Students without an active assignment appear separately.
            </p>

        </div>

    </div>
        <div class="record-filters">
            <div>
                <label for="recordSearch">Search Student</label>
                <input type="search" id="recordSearch" placeholder="Search name, student ID, or program">
            </div>
            <div>
                <label for="companyFilter">Filter by Company</label>
                <select id="companyFilter">
                    <option value="all">All Companies &amp; Unassigned</option>
                    <?php foreach (array_keys($companyGroups) as $companyName): ?>
                        <option value="<?= e($companyName) ?>"><?= e($companyName) ?></option>
                    <?php endforeach; ?>
                    <option value="unassigned">Unassigned Students</option>
                </select>
            </div>
        </div>
        <p id="noMatches" class="muted" hidden>No students match your search or filter.</p>

        <?php foreach ($companyGroups as $companyName => $group): ?>
            <div class="company-group" data-company="<?= e($companyName) ?>">
               <div class="company-group-header">

    <div class="company-group-title">

        <svg xmlns="http://www.w3.org/2000/svg"
             width="24"
             height="24"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <rect x="4" y="2" width="12" height="20" rx="2"/>
            <path d="M16 8h4v14H2"/>
            <path d="M8 6h4"/>
            <path d="M8 10h4"/>
            <path d="M8 14h4"/>
            <path d="M9 22v-4h2v4"/>

        </svg>

        <h3><?= e($companyName) ?></h3>

    </div>

    <span class="company-count">
        <?= count($group) ?> interns
    </span>

</div>
                <div class="table-wrap">
                    <table>
                        <thead><tr>
                            <th>Student</th><th>Student ID</th><th>Program</th>
                            <th>Supervisor</th><th>Required Hours</th><th>Status</th><th>Action</th>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($group as $student): ?>
                                <tr class="student-record" data-search="<?= e(strtolower($student['full_name'] . ' ' . $student['school_id'] . ' ' . $student['program'])) ?>">
                                    <td><?= e($student['full_name']) ?></td>
                                    <td><?= e($student['school_id']) ?></td>
                                    <td><?= e($student['program']) ?></td>
                                    <td><?= e($student['supervisor_name'] ?: '-') ?></td>
                                    <td><?= $student['required_hours'] !== null ? number_format((float) $student['required_hours'], 2) : '-' ?></td>
                                    <td>
    <span class="status status-active">
        Active
    </span>
</td>
                                    <td><a class="edit-link" href="students_record.php?edit=<?= (int) $student['assignment_id'] ?>#assignmentForm">Edit Assignment</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="company-group" data-company="unassigned">
           <div class="company-group-header unassigned-header">

    <div class="company-group-title">

        <svg xmlns="http://www.w3.org/2000/svg"
             width="24"
             height="24"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">

            <circle cx="9" cy="7" r="4"/>
            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
            <path d="M17 11h6"/>

        </svg>

        <h3>Unassigned Students</h3>

    </div>

    <span class="company-count">
        <?= count($unassignedRecords) ?> students
    </span>

</div>
            <div class="table-wrap">
                <table>
                    <thead><tr>
                        <th>Student</th><th>Student ID</th><th>Program</th>
                        <th>Previous Company</th><th>Status</th><th>Action</th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($unassignedRecords as $student): ?>
                            <tr class="student-record" data-search="<?= e(strtolower($student['full_name'] . ' ' . $student['school_id'] . ' ' . $student['program'])) ?>">
                                <td><?= e($student['full_name']) ?></td>
                                <td><?= e($student['school_id']) ?></td>
                                <td><?= e($student['program']) ?></td>
                                <td><?= e($student['company_name'] ?: '-') ?></td>
                                <td>
    <span class="status status-unassigned">
        <?= e($student['internship_status'] ?: 'Unassigned') ?>
    </span>
</td>
                                <td><button type="button" class="assign-btn" onclick="selectStudent(<?= (int) $student['student_id'] ?>)">Assign</button></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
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
const companySelect = document.getElementById('company_id');
const supervisorSelect = document.getElementById('supervisor_id');
const studentSelect = document.getElementById('student_id');

function filterSupervisors() {
    const companyId = companySelect.value;


    Array.from(supervisorSelect.options).forEach(option => {
        if (!option.value) {
            option.hidden = false;
            return;
        }

        option.hidden =
            option.dataset.company !== companyId;
    });
    if (supervisorSelect.selectedOptions[0]?.hidden) supervisorSelect.value = '';
}

companySelect.addEventListener('change', () => {
    supervisorSelect.value = '';
    filterSupervisors();
});

filterSupervisors();

// Search and filter only the displayed records; assignment submission
// and all server-side checks remain unchanged.
const recordSearch = document.getElementById('recordSearch');
const companyFilter = document.getElementById('companyFilter');
function filterRecords() {
    const search = recordSearch.value.trim().toLocaleLowerCase();
    const selectedCompany = companyFilter.value;
    let visibleTotal = 0;
    document.querySelectorAll('.company-group').forEach(group => {
        const company = group.dataset.company;
        const showCompany = selectedCompany === 'all' || selectedCompany === company;
        let visibleInGroup = 0;
        group.querySelectorAll('.student-record').forEach(row => {
            const matches = row.dataset.search.toLocaleLowerCase().includes(search);
            row.hidden = !(showCompany && matches);
            if (!row.hidden) visibleInGroup++;
        });
        group.hidden = !showCompany || visibleInGroup === 0;
        visibleTotal += visibleInGroup;
    });
    document.getElementById('noMatches').hidden = visibleTotal > 0;
}
recordSearch.addEventListener('input', filterRecords);
companyFilter.addEventListener('change', filterRecords);
filterRecords();

function selectStudent(studentId) {
    studentSelect.value = String(studentId);

    document.getElementById('assignmentForm')
        .scrollIntoView({
            behavior: 'smooth',
            block: 'start'
        });

    studentSelect.focus();
}
</script>

<script src="../assets/js/coordinator.js?v=2"></script>

</body>
</html>
