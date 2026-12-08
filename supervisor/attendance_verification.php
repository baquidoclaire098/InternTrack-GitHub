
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

// Find logged-in supervisor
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
if (empty($_SESSION['attendance_csrf'])) {
    $_SESSION['attendance_csrf'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function jsonResponse($success, $message, $extra = [])
{
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($success ? 200 : 400);

    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $extra));

    exit;
}

// ======================================================
// PROCESS QR SCAN AND ATTENDANCE SAVING
// ======================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $_SESSION['attendance_csrf'],
            (string) ($_POST['csrf_token'] ?? '')
        )) {
            throw new Exception(
                'Invalid request. Please refresh the page.'
            );
        }

        $action = $_POST['action'] ?? '';

        // ----------------------------------------------
        // ACTION 1: IDENTIFY STUDENT THROUGH QR CODE
        // ----------------------------------------------

        if ($action === 'identify') {
            $qrData = trim(
                (string) ($_POST['qr_data'] ?? '')
            );

            // Support current QR and prefixed QR formats
            if (preg_match(
                '/^IMS-INTERN:([a-f0-9]{64})$/i',
                $qrData,
                $matches
            )) {
                $qrData = $matches[1];
            }

            if (!preg_match('/^[a-f0-9]{64}$/i', $qrData)) {
                throw new Exception('Invalid student QR code.');
            }

            $qrData = strtolower($qrData);
            $tokenHash = hash('sha256', $qrData);

            // Identify assigned student using token hash
            $stmt = $db->prepare("
                SELECT
                    ia.assignment_id,
                    s.school_id,
                    s.program,
                    u.full_name
                FROM student_qr_tokens q
                INNER JOIN students s
                    ON s.student_id = q.student_id
                INNER JOIN users u
                    ON u.user_id = s.user_id
                INNER JOIN internship_assignments ia
                    ON ia.student_id = s.student_id
                WHERE q.token_hash = ?
                  AND q.is_active = 1
                  AND ia.supervisor_id = ?
                  AND ia.company_id = ?
                  AND ia.status = 'active'
                LIMIT 1
            ");

            $stmt->execute([
                $tokenHash,
                $supervisorId,
                $companyId
            ]);

            $intern = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$intern) {
                throw new Exception(
                    'QR code is invalid or student is not assigned to you.'
                );
            }

            $assignmentId = (int) $intern['assignment_id'];

            $_SESSION['scanned_assignment_id'] = $assignmentId;

            // Check today's attendance status
            $today = date('Y-m-d');

            $stmt = $db->prepare("
                SELECT
                    attendance_id,
                    time_in,
                    time_out
                FROM attendance
                WHERE assignment_id = ?
                  AND attendance_date = ?
                ORDER BY attendance_id DESC
                LIMIT 1
            ");

            $stmt->execute([$assignmentId, $today]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$record) {
                $nextAction = 'Time In';
            } elseif (empty($record['time_out'])) {
                $nextAction = 'Time Out';
            } else {
                $nextAction = 'Completed';
            }

            jsonResponse(
                true,
                'Student identified successfully.',
                [
                    'student' => $intern,
                    'next_action' => $nextAction,
                    'date' => $today
                ]
            );
        }

        // ----------------------------------------------
        // ACTION 2: SAVE TIME IN OR TIME OUT
        // ----------------------------------------------

        if ($action === 'save_attendance') {
            $assignmentId = (int) (
                $_SESSION['scanned_assignment_id'] ?? 0
            );

            if ($assignmentId <= 0) {
                throw new Exception(
                    'Please scan the student QR code first.'
                );
            }

            $db->beginTransaction();

            // Lock assignment to avoid duplicate submissions
            $stmt = $db->prepare("
                SELECT
                    assignment_id,
                    start_date,
                    end_date
                FROM internship_assignments
                WHERE assignment_id = ?
                  AND supervisor_id = ?
                  AND company_id = ?
                  AND status = 'active'
                FOR UPDATE
            ");

            $stmt->execute([
                $assignmentId,
                $supervisorId,
                $companyId
            ]);

            $assignment = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$assignment) {
                throw new Exception(
                    'Student internship assignment is not active.'
                );
            }

            // Server time when Save button is clicked
            $now = new DateTimeImmutable(
                'now',
                new DateTimeZone('Asia/Manila')
            );

            $today = $now->format('Y-m-d');
            $currentTime = $now->format('Y-m-d H:i:s');

            if (
                $today < $assignment['start_date'] ||
                (
                    !empty($assignment['end_date']) &&
                    $today > $assignment['end_date']
                )
            ) {
                throw new Exception(
                    'Today is outside the internship assignment period.'
                );
            }

            // Find today's existing attendance
            $stmt = $db->prepare("
                SELECT *
                FROM attendance
                WHERE assignment_id = ?
                  AND attendance_date = ?
                ORDER BY attendance_id DESC
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$assignmentId, $today]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$record) {
                // FIRST SAVE: TIME IN
                $stmt = $db->prepare("
                    INSERT INTO attendance (
                        assignment_id,
                        attendance_date,
                        time_in,
                        rendered_hours,
                        status
                    )
                    VALUES (?, ?, ?, 0, 'pending')
                ");

                $stmt->execute([
                    $assignmentId,
                    $today,
                    $currentTime
                ]);

                $savedAction = 'Time In';
                $hours = 0;

            } elseif (empty($record['time_out'])) {
                // SECOND SAVE: TIME OUT
                $timeIn = new DateTimeImmutable(
                    $record['time_in'],
                    new DateTimeZone('Asia/Manila')
                );

                if ($now <= $timeIn) {
                    throw new Exception(
                        'Time Out must be later than Time In.'
                    );
                }

                $hours = round(
                    (
                        $now->getTimestamp() -
                        $timeIn->getTimestamp()
                    ) / 3600,
                    2
                );

                // Limit attendance duration to 24 hours
                if ($hours > 24) {
                    throw new Exception(
                        'Attendance duration exceeds 24 hours.'
                    );
                }

                $stmt = $db->prepare("
                    UPDATE attendance
                    SET
                        time_out = ?,
                        rendered_hours = ?,
                        status = 'verified',
                        verified_by = ?
                    WHERE attendance_id = ?
                      AND time_out IS NULL
                ");

                $stmt->execute([
                    $currentTime,
                    $hours,
                    $userId,
                    $record['attendance_id']
                ]);

                if ($stmt->rowCount() !== 1) {
                    throw new Exception(
                        'Unable to update attendance.'
                    );
                }

                $savedAction = 'Time Out';

            } else {
                throw new Exception(
                    'Attendance already completed for today.'
                );
            }

            $db->commit();

            // Require a fresh scan before another save
            unset($_SESSION['scanned_assignment_id']);

            jsonResponse(
                true,
                $savedAction . ' saved successfully!',
                [
                    'saved_action' => $savedAction,
                    'hours' => $hours,
                    'date' => $today,
                    'time' => $currentTime
                ]
            );
        }

        throw new Exception('Unknown action.');

    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        error_log($error->getMessage());

        jsonResponse(
            false,
            $error instanceof PDOException
                ? 'Database error while saving attendance.'
                : $error->getMessage()
        );
    }
}

// ======================================================
// GET ATTENDANCE RECORDS
// ======================================================

$stmt = $db->prepare("
    SELECT
        a.attendance_date,
        a.time_in,
        a.time_out,
        a.rendered_hours,
        a.status,
        u.full_name,
        s.school_id
    FROM attendance a
    INNER JOIN internship_assignments ia
        ON ia.assignment_id = a.assignment_id
    INNER JOIN students s
        ON s.student_id = ia.student_id
    INNER JOIN users u
        ON u.user_id = s.user_id
    WHERE ia.supervisor_id = ?
      AND ia.company_id = ?
    ORDER BY
        a.attendance_date DESC,
        a.attendance_id DESC
");

$stmt->execute([
    $supervisorId,
    $companyId
]);

$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ATTENDANCE SUMMARY FOR TODAY

$today = date('Y-m-d');

$presentToday = 0;
$pendingTimeOut = 0;
$verifiedToday = 0;

foreach ($records as $record) {

    if ($record['attendance_date'] === $today) {

        if (!empty($record['time_in'])) {

            $presentToday++;

            if (empty($record['time_out'])) {
                $pendingTimeOut++;
            }

            if (
                $record['status'] === 'verified' &&
                !empty($record['time_out'])
            ) {
                $verifiedToday++;
            }

        }

    }

}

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

    <title>Attendance Verification</title>

    <script src="https://unpkg.com/html5-qrcode"></script>

    <link rel="stylesheet" href="../assets/css/supervisor/supervisor.css?v=9">

<link rel="stylesheet" href="../assets/css/supervisor/attendance_verification.css?v=4">

   
             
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
               class="active"
               title="Attendance Verification">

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
            <h1>Attendance Verification</h1>

            <p class="topbar-subtitle">
                Scan the student's permanent QR code.
                The system will automatically record the
                date and time when you click Save.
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

    <!-- ATTENDANCE MOTIVATIONAL BANNER -->

<section class="attendance-banner">

    <div class="attendance-banner-text">

        <h2>Every Moment Counts!</h2>

        <p>
            Monitor attendance and help your interns
            stay on track.
        </p>

    </div>

    <div class="attendance-banner-icon">

        <svg viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.5"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="3" y="5"
                  width="17" height="16" rx="2"/>

            <path d="M16 3v4M7 3v4M3 10h17"/>

            <circle cx="17" cy="17" r="6"/>

            <path d="M17 14v3l2 1"/>

        </svg>

    </div>

</section>

<!-- ATTENDANCE SUMMARY CARDS -->

<div class="attendance-summary-grid">

    <!-- PRESENT TODAY -->

    <div class="attendance-summary-card">

        <div class="attendance-summary-icon">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <circle cx="9" cy="7" r="3"/>
                <path d="M3 21v-3a6 6 0 0 1 12 0v3"/>
                <path d="M16 4a3 3 0 0 1 0 6"/>
                <path d="M21 21v-3a6 6 0 0 0-4-5"/>

            </svg>

        </div>

        <h3><?= $presentToday ?></h3>

        <p>Present Today</p>

        <div class="attendance-summary-line"></div>

    </div>


    <!-- PENDING TIME OUT -->

    <div class="attendance-summary-card">

        <div class="attendance-summary-icon">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <circle cx="12" cy="12" r="9"/>
                <path d="M12 7v5l-3 3"/>

            </svg>

        </div>

        <h3><?= $pendingTimeOut ?></h3>

        <p>Pending Time Out</p>

        <div class="attendance-summary-line"></div>

    </div>


    <!-- VERIFIED TODAY -->

    <div class="attendance-summary-card">

        <div class="attendance-summary-icon">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <circle cx="12" cy="12" r="9"/>
                <path d="m8 12 3 3 5-6"/>

            </svg>

        </div>

        <h3><?= $verifiedToday ?></h3>

        <p>Verified Today</p>

        <div class="attendance-summary-line"></div>

    </div>

</div>

    <section class="card" id="attendanceForm">
        <h2>Record Student Attendance</h2>

        <div class="student-info" id="studentInfo"></div>

        <div class="automatic-info">
            <p>
                <strong>Date:</strong>
                Automatic (Philippine Time)
            </p>

            <p>
                <strong>Time:</strong>
                Automatic when Save is clicked
            </p>

            <p>
                <strong>Attendance Action:</strong>
                <span id="attendanceAction"></span>
            </p>
        </div>

        <form id="recordForm">
            <button type="submit" id="saveBtn">
                Save Attendance
            </button>
        </form>
    </section>

<!-- QR SCANNER SECTION -->

<section class="card qr-scanner-card">

    <div class="attendance-section-heading">

        <h2>Scan Student QR Code</h2>

        <p>
            Scan the student's permanent QR code
            to record attendance.
        </p>

    </div>

    <div class="scanner-container">

        <!-- INACTIVE CAMERA PLACEHOLDER -->

        <div id="cameraPlaceholder"
             class="camera-placeholder">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round">

                <path d="M8 3H5a2 2 0 0 0-2 2v3"/>
                <path d="M16 3h3a2 2 0 0 1 2 2v3"/>
                <path d="M21 16v3a2 2 0 0 1-2 2h-3"/>
                <path d="M8 21H5a2 2 0 0 1-2-2v-3"/>

                <rect x="7" y="7"
                      width="4" height="4" rx="1"/>

                <path d="M15 7h2v4h-2z"/>
                <path d="M7 15h4v2H7z"/>
                <path d="M15 15h2v2h-2z"/>

            </svg>

            <p>Camera is inactive</p>

        </div>

        <!-- ACTUAL QR SCANNER -->

        <div id="reader" hidden></div>

        <!-- SCANNER BUTTONS -->

        <div class="scanner-buttons">

            <button type="button" id="startBtn">

                <svg viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="2"
                     stroke-linecap="round"
                     stroke-linejoin="round">

                    <path d="M14 4H10L8 7H4
                             a2 2 0 0 0-2 2v9
                             a2 2 0 0 0 2 2h16
                             a2 2 0 0 0 2-2V9
                             a2 2 0 0 0-2-2h-4z"/>

                    <circle cx="12" cy="13" r="3"/>

                </svg>

                Start QR Scanner

            </button>

            <button type="button"
                    id="stopBtn"
                    disabled>

                Stop Scanner

            </button>

        </div>

    </div>

    <div id="scanResult"
         role="status"
         aria-live="polite">
    </div>

</section>

   <section class="card attendance-records-card">

    <div class="attendance-section-heading">

        <h2>Attendance Records</h2>

        <p>View and monitor your interns' attendance.</p>

    </div>

    <!-- SEARCH AND DATE FILTER -->

    <div class="attendance-filters">

        <div class="attendance-search">

            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round">

                <circle cx="11" cy="11" r="7"/>
                <path d="m16 16 4 4"/>

            </svg>

            <input type="search"
                   id="attendanceSearch"
                   placeholder="Search by name or student ID..."
                   aria-label="Search attendance records">

        </div>

        <div class="attendance-date-filter">

            <input type="date"
                   id="attendanceDateFilter"
                   aria-label="Filter attendance by date">

        </div>

    </div>

    <div class="table-wrap">
            <table class="attendance-table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Date</th>
                        <th>Time In</th>
                        <th>Time Out</th>
                        <th>Rendered Hours</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (empty($records)): ?>
                    <tr>
                        <td colspan="7">
                            No attendance records found.
                        </td>
                    </tr>
                <?php else: ?>
                   <?php foreach ($records as $record): ?>

    <tr class="attendance-record-row"
        data-name="<?= e($record['full_name']) ?>"
        data-school-id="<?= e($record['school_id']) ?>"
        data-date="<?= e($record['attendance_date']) ?>">
                            <td><?= e($record['full_name']) ?></td>
                            <td><?= e($record['school_id']) ?></td>
                            <td><?= e($record['attendance_date']) ?></td>
                            <td><?= e($record['time_in'] ?: '-') ?></td>
                            <td><?= e($record['time_out'] ?: '-') ?></td>
                            <td>
                                <?= number_format(
                                    (float) $record['rendered_hours'],
                                    2
                                ) ?>
                            </td>
                           <td>

    <span class="attendance-status status-<?= e($record['status']) ?>">

        <?= e(ucfirst($record['status'])) ?>

    </span>

</td>
                        </tr>
                    <?php endforeach; ?>
<?php endif; ?>

<tr id="noAttendanceResults" hidden>

    <td colspan="7" class="attendance-empty">

        No matching attendance records found.

    </td>

</tr>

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
let scanner = null;
let processing = false;
const csrfToken = <?= json_encode(
    $_SESSION['attendance_csrf']
) ?>;

const startBtn = document.getElementById('startBtn');
const stopBtn = document.getElementById('stopBtn');
const scanResult = document.getElementById('scanResult');
const attendanceForm = document.getElementById('attendanceForm');
const studentInfo = document.getElementById('studentInfo');
const attendanceAction = document.getElementById('attendanceAction');
const recordForm = document.getElementById('recordForm');
const saveBtn = document.getElementById('saveBtn');
const cameraPlaceholder = document.getElementById('cameraPlaceholder');
const reader = document.getElementById('reader');

function showCamera() {
    cameraPlaceholder.hidden = true;
    reader.hidden = false;
}

function hideCamera() {
    cameraPlaceholder.hidden = false;
    reader.hidden = true;
}

function showResult(message) {
    scanResult.style.display = 'block';
    scanResult.textContent = message;
}

async function sendRequest(data) {
    data.append('csrf_token', csrfToken);

    const response = await fetch(
        'attendance_verification.php',
        {
            method: 'POST',
            body: data,
            credentials: 'same-origin'
        }
    );

    return await response.json();
}

// START QR SCANNER
startBtn.addEventListener('click', async () => {
    if (typeof Html5Qrcode === 'undefined') {
        showResult('QR scanner library could not load.');
        return;
    }

    try {
        showCamera();

scanner = new Html5Qrcode('reader');

        await scanner.start(
            { facingMode: 'environment' },
            {
                fps: 10,
                qrbox: {
                    width: 250,
                    height: 250
                }
            },
            onScanSuccess,
            () => {}
        );

        startBtn.disabled = true;
        stopBtn.disabled = false;

        showResult(
            'Scanner ready. Show the student QR code.'
        );

   } catch (error) {
    scanner = null;

    hideCamera();

    showResult('Unable to start camera: ' + error);
}
});

// STOP QR SCANNER
stopBtn.addEventListener('click', async () => {
    if (!scanner) return;

    try {
        await scanner.stop();
        scanner.clear();
    } catch (error) {
        console.error(error);
    }
scanner = null;

hideCamera();

startBtn.disabled = false;
stopBtn.disabled = true;

showResult('Scanner stopped.');
});

// IDENTIFY STUDENT
async function onScanSuccess(decodedText) {
    if (processing) return;

    processing = true;

    showResult('QR detected. Identifying student...');

    if (scanner) {
        try {
            await scanner.stop();
            scanner.clear();
        } catch (error) {
            console.error(error);
        }

          scanner = null;
}

hideCamera();

startBtn.disabled = true;
stopBtn.disabled = true;

    try {
        const data = new FormData();

        data.append('action', 'identify');
        data.append('qr_data', decodedText);

        const result = await sendRequest(data);

        if (!result.success) {
            throw new Error(result.message);
        }

        const student = result.student;

        studentInfo.textContent =
            'Name: ' + student.full_name +
            ' | Student ID: ' + student.school_id +
            ' | Program: ' + student.program;

        if (result.next_action === 'Completed') {
            attendanceForm.style.display = 'none';

            showResult(
                'Attendance already completed for today.'
            );
        } else {
            attendanceForm.style.display = 'block';

            attendanceAction.textContent =
                result.next_action;

            saveBtn.textContent =
                'Save ' + result.next_action;

            showResult(
                'Student identified. Click Save ' +
                result.next_action + '.'
            );
        }

    } catch (error) {
        attendanceForm.style.display = 'none';

        showResult(
            error.message || 'Unable to identify student.'
        );

    } finally {
        processing = false;
        startBtn.disabled = false;
        stopBtn.disabled = true;
    }
}

// SAVE TIME IN OR TIME OUT
recordForm.addEventListener('submit', async (event) => {
    event.preventDefault();

    if (processing) return;

    processing = true;
    saveBtn.disabled = true;

    try {
        const data = new FormData();

        data.append('action', 'save_attendance');

        const result = await sendRequest(data);

        if (!result.success) {
            throw new Error(result.message);
        }

        showResult(
            result.message +
            ' Date: ' + result.date +
            ' | Time: ' + result.time +
            ' | Rendered Hours: ' + result.hours
        );

        attendanceForm.style.display = 'none';

        // Reload to show latest attendance records
        setTimeout(() => {
            window.location.reload();
        }, 1500);

    } catch (error) {
        showResult(
            error.message || 'Unable to save attendance.'
        );

    } finally {
        processing = false;
        saveBtn.disabled = false;
    }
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
            const count = Number(data.interns ?? 0);

            internBadge.textContent = count;
            internBadge.hidden = count === 0;
        }

        if (taskBadge) {
            const count = Number(data.submissions ?? 0);

            taskBadge.textContent = count;
            taskBadge.hidden = count === 0;
        }

    } catch (error) {
        console.error('Unable to update badges:', error);
    }
}

updateSupervisorBadges();

setInterval(updateSupervisorBadges, 10000);
</script>

<script>


const attendanceSearch =
    document.getElementById('attendanceSearch');

const attendanceDateFilter =
    document.getElementById('attendanceDateFilter');

const attendanceRows =
    document.querySelectorAll('.attendance-record-row');

const noAttendanceResults =
    document.getElementById('noAttendanceResults');

function filterAttendance() {

    const searchValue =
        attendanceSearch.value.trim().toLowerCase();

    const selectedDate =
        attendanceDateFilter.value;

    let visibleCount = 0;

    attendanceRows.forEach(row => {

        const name =
            (row.dataset.name || '').toLowerCase();

        const schoolId =
            (row.dataset.schoolId || '').toLowerCase();

        const date =
            row.dataset.date || '';

        const matchesSearch =
            name.includes(searchValue) ||
            schoolId.includes(searchValue);

        const matchesDate =
            selectedDate === '' ||
            date === selectedDate;

        const visible =
            matchesSearch && matchesDate;

        row.hidden = !visible;

        if (visible) {
            visibleCount++;
        }

    });

    noAttendanceResults.hidden =
        visibleCount > 0 || attendanceRows.length === 0;

}

attendanceSearch.addEventListener(
    'input',
    filterAttendance
);

attendanceDateFilter.addEventListener(
    'change',
    filterAttendance
);

filterAttendance();

                   

</script>

<script src="../assets/js/supervisor.js?v=3"></script>

</body>
</html>