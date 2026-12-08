
<?php
session_start();

require_once '../config/database.php';
require_once '../vendor/autoload.php';
require_once '../config/profile_photo.php';
require_once __DIR__ . '/../config/private_config.php';

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: ../auth/login.php');
    exit;
}

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    die('Database connection error.');
}

$userId = (int) $_SESSION['user_id'];

function e($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// Retrieve student personal information
$stmt = $db->prepare("
    SELECT
        s.student_id,
        s.school_id,
        s.program,
        s.year_level,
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
    die('Student profile not found.');
}

$studentId = (int) $student['student_id'];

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

$qrImage = null;
$attendance = [];
$qrError = '';

// Only load attendance features if assigned
if ($hasActiveAssignment) {

    // Generate persistent private QR token
    $keyFile = QR_SECRET_FILE;

    if (!file_exists($keyFile)) {
        $secret = random_bytes(32);

        if (
            file_put_contents(
                $keyFile,
                $secret,
                LOCK_EX
            ) === false
        ) {
            die('Unable to create QR secret key.');
        }

        @chmod($keyFile, 0600);
    }

   $secretHex = trim((string) file_get_contents($keyFile));

if (!preg_match('/^[a-fA-F0-9]{64}$/', $secretHex)) {
    die('Invalid QR secret key.');
}

$secret = hex2bin($secretHex);

    // Generate deterministic token
    $qrToken = hash_hmac(
        'sha256',
        'internship-student-qr:' . $studentId,
        $secret
    );

    $tokenHash = hash('sha256', $qrToken);

    // Check existing QR token
    $stmt = $db->prepare("
        SELECT qr_id, token_hash, is_active
        FROM student_qr_tokens
        WHERE student_id = ?
        LIMIT 1
    ");

    $stmt->execute([$studentId]);
    $existingToken = $stmt->fetch(PDO::FETCH_ASSOC);

    $qrAllowed = true;

    if (!$existingToken) {

        $stmt = $db->prepare("
            INSERT INTO student_qr_tokens
                (student_id, token_hash, is_active)
            VALUES (?, ?, 1)
        ");

        $stmt->execute([
            $studentId,
            $tokenHash
        ]);

    } elseif (
        (int) $existingToken['is_active'] !== 1 ||
        !hash_equals(
            $existingToken['token_hash'],
            $tokenHash
        )
    ) {

        $qrAllowed = false;
        $qrError = 'Your QR code is inactive or unavailable. Please contact the coordinator.';
    }

    // Generate QR only if token is valid
    if ($qrAllowed) {

        $qr = Builder::create()
            ->writer(new SvgWriter())
            ->data($qrToken)
            ->size(260)
            ->margin(10)
            ->build();

        $qrImage = $qr->getDataUri();
    }

    // Retrieve attendance history
    // Includes previous assignments to preserve
    // attendance records after reassignment
    $stmt = $db->prepare("
        SELECT
            a.attendance_date,
            a.time_in,
            a.time_out,
            a.rendered_hours,
            a.status
        FROM attendance a
        INNER JOIN internship_assignments ia
            ON ia.assignment_id = a.assignment_id
        WHERE ia.student_id = ?
        ORDER BY
            a.attendance_date DESC,
            a.attendance_id DESC
    ");

    $stmt->execute([$studentId]);

    $attendance = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Attendance | InternTrack</title>

 <link rel="stylesheet" href="../assets/css/student/student.css?v=26">
<link rel="stylesheet" href="../assets/css/student/student-attendance.css?v=3">

   
</head>

<body>

<?php
$studentName = $student['full_name'] ?? 'Student Intern';
$schoolId = $student['school_id'] ?? '';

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

           

            <a href="tasks.php" title="My Tasks">
                <span class="nav-icon">📝</span>
                <span class="nav-text">My Tasks</span>
                <span class="sidebar-badge" id="tasks-badge" hidden></span>
            </a>

            <a href="attendance.php" class="active" title="Attendance">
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

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <!-- TOPBAR -->
        <header class="topbar">

            <div>
                <p class="topbar-eyebrow">
                    INTERNTRACK WORKSPACE
                </p>

                <h1>Attendance</h1>

                <p class="topbar-subtitle">
                    View your attendance QR code and internship records.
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

                <div
                    class="profile-dropdown"
                    id="profileDropdown"
                    hidden
                >
                    <a href="notifications.php" id="notification-link">
                        <span>🔔 Notifications</span>
                        <span
                            class="sidebar-badge"
                            id="notifications-badge"
                            hidden
                        ></span>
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

        <!-- EXISTING ATTENDANCE CONTENT -->
        <div class="dashboard-content">

            <div class="attendance-page">

               <h1 class="attendance-page-heading">

               <!-- ATTENDANCE MOTIVATIONAL BANNER -->
<section class="attendance-banner">

    <div class="attendance-banner-icon">

        <svg width="32" height="32"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round">

            <circle cx="12" cy="12" r="9"/>
            <path d="M12 6v6l4 3"/>

        </svg>

    </div>

    <div class="attendance-banner-text">

        <h2>Show Up and Make It Count!</h2>

        <p>
            Every day is an opportunity to learn and gain experience.
        </p>

    </div>

    <div class="attendance-banner-decoration" aria-hidden="true">

        <svg width="115" height="115"
             viewBox="0 0 100 100"
             fill="none"
             stroke="currentColor"
             stroke-width="3.5"
             stroke-linecap="round"
             stroke-linejoin="round">

            <rect x="10" y="15" width="70"
                  height="68" rx="8"/>

            <path d="M10 34h70M28 7v16M62 7v16"/>

            <path d="M23 46h7M42 46h7M60 46h7"/>
            <path d="M23 60h7M42 60h7"/>

            <circle cx="75" cy="75" r="22"
                    fill="#fff0e3"/>

            <path d="M75 62v14l10 6"/>

        </svg>

    </div>

</section>

   

   

</h1>

                <?php if (!$hasActiveAssignment): ?>

                    <section class="waiting-card">
                        <div class="waiting-icon">⏳</div>

                        <h2>Waiting for Internship Assignment</h2>

                        <p>
                            Please wait until your Internship Coordinator
                            assigns you to your designated company
                            and internship supervisor.
                        </p>

                        <p>
                            Once your internship assignment is active,
                            you will be able to access your personal
                            attendance QR code, view attendance records,
                            and monitor your rendered internship hours.
                        </p>

                        <span class="waiting-label">
                            Pending Assignment
                        </span>
                    </section>

                <?php else: ?>

                    
                  <div class="attendance-card qr-section">

    <div class="personal-code-card" id="personalCodeCard">

        <!-- Orange Header -->
        <div class="qr-card-header">

            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <rect x="3" y="3" width="7" height="7" rx="1"/>
                <rect x="14" y="3" width="7" height="7" rx="1"/>
                <rect x="3" y="14" width="7" height="7" rx="1"/>
                <path d="M14 14h3v3h4M14 18v3M21 14v1M18 21h3"/>
            </svg>

            <h2>Student Attendance QR Code</h2>

        </div>

        <div class="qr-card-body">

            <!-- LEFT SIDE: QR Code -->
            <div class="qr-left">

                <?php if ($qrImage): ?>

                    <div class="qr-frame">

                        <span class="qr-corner top-left"></span>
                        <span class="qr-corner top-right"></span>
                        <span class="qr-corner bottom-left"></span>
                        <span class="qr-corner bottom-right"></span>

                        <img
                            src="<?= e($qrImage) ?>"
                            alt="Student Attendance QR Code"
                            class="qr-image"
                            id="studentQrImage"
                        >

                    </div>

                    

                <?php else: ?>

                    <div class="qr-error">
                        <?= e($qrError) ?>
                    </div>

                <?php endif; ?>

            </div>

            <!-- RIGHT SIDE: Student Information -->
            <div class="qr-right">

                <div class="student-info-heading">

                    <div class="student-info-avatar">

                        <svg viewBox="0 0 24 24"
                             fill="currentColor">
                            <circle cx="12" cy="7" r="5"/>
                            <path d="M3 22v-3a9 9 0 0 1 18 0v3Z"/>
                        </svg>

                    </div>

                    <h3>Student Information</h3>

                </div>

                <div class="student-info">

                    <!-- Name -->
                    <p>
                        <span class="student-info-icon">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <rect x="3" y="5" width="18" height="14" rx="2"/>
                                <circle cx="8" cy="10" r="2"/>
                                <path d="M5 16c0-4 6-4 6 0M14 9h4M14 13h4"/>
                            </svg>
                        </span>

                        <strong>Name:</strong>

                        <span class="student-info-value">
                            <?= e($student['full_name']) ?>
                        </span>
                    </p>

                    <!-- Student ID -->
                    <p>
                        <span class="student-info-icon">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="m2 9 10-5 10 5-10 5-10-5Z"/>
                                <path d="M6 11v6c4 3 8 3 12 0v-6M22 9v7"/>
                            </svg>
                        </span>

                        <strong>Student ID:</strong>

                        <span class="student-info-value">
                            <?= e($student['school_id']) ?>
                        </span>
                    </p>

                    <!-- Program -->
                    <p>
                        <span class="student-info-icon">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="m12 3 10 6-10 6L2 9l10-6Z"/>
                                <path d="m2 13 10 6 10-6M2 17l10 6 10-6"/>
                            </svg>
                        </span>

                        <strong>Program:</strong>

                        <span class="student-info-value">
                            <?= e($student['program']) ?>
                        </span>
                    </p>

                    

                </div>

                

            </div>

            

        </div>

        

        <!-- Bottom Instruction -->
        <?php if ($qrImage): ?>

            <div class="qr-card-footer">

                <p class="qr-instruction">

                    <svg viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <path d="M12 11v6M12 7h.01"/>
                    </svg>

                    Present this QR code to your assigned
                    company supervisor for attendance.

                </p>

            </div>

            

        <?php endif; ?>

    </div>

     

   <div class="qr-download-wrapper">

    <button
        type="button"
        class="download-qr-btn"
        id="downloadQrBtn"
    >

        <svg viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2">
            <path d="M12 3v12m-5-5 5 5 5-5"/>
            <path d="M4 16v5h16v-5"/>
        </svg>

        Download QR Code

    </button>

</div>

    

</div>

 



                        <!-- ATTENDANCE HISTORY -->
<section class="attendance-history-card">

    <h2 class="attendance-section-heading">

        <span class="attendance-heading-icon">
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 7v5l4 2"/>
            </svg>
        </span>

        Attendance History

    </h2>

    <div class="table-wrapper">

        <table class="attendance-table">

            <thead>
                <tr>

                    <!-- Date -->
                    <th>
                        <div class="attendance-th">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <rect x="3" y="5" width="18" height="16" rx="2"/>
                                <path d="M8 3v4M16 3v4M3 10h18"/>
                            </svg>
                            Date
                        </div>
                    </th>

                    <!-- Time In -->
                    <th>
                        <div class="attendance-th">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M14 3h7v18h-7"/>
                                <path d="M3 12h13m-5-5 5 5-5 5"/>
                            </svg>
                            Time In
                        </div>
                    </th>

                    <!-- Time Out -->
                    <th>
                        <div class="attendance-th">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M10 3H3v18h7"/>
                                <path d="M8 12h13m-5-5 5 5-5 5"/>
                            </svg>
                            Time Out
                        </div>
                    </th>

                    <!-- Rendered Hours -->
                    <th>
                        <div class="attendance-th">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="9"/>
                                <path d="M12 7v5l4 2"/>
                            </svg>
                            Rendered Hours
                        </div>
                    </th>

                    <!-- Status -->
                    <th>
                        <div class="attendance-th">
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="9"/>
                                <path d="m8 12 3 3 5-6"/>
                            </svg>
                            Status
                        </div>
                    </th>

                </tr>
            </thead>

            <tbody>

                <?php if (empty($attendance)): ?>

                    <tr>
                        <td colspan="5" class="attendance-empty">
                            No attendance records yet.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($attendance as $record): ?>

                        <tr>

                            <td>
                                <?= e($record['attendance_date']) ?>
                            </td>

                            <td>
                               <?= e(!empty($record['time_in'])
    ? date('h:i:s A', strtotime($record['time_in']))
    : '-') ?>
                            </td>

                            <td>
                               <?= e(!empty($record['time_out'])
    ? date('h:i:s A', strtotime($record['time_out']))
    : '-') ?>
                            </td>

                            <td>
                                <?= e($record['rendered_hours']) ?>
                            </td>

                            <td>
                                <span class="attendance-status <?= strtolower($record['status']) === 'verified'
                                    ? 'status-verified'
                                    : 'status-other' ?>">

                                    <?php if (strtolower($record['status']) === 'verified'): ?>

                                        <svg viewBox="0 0 24 24" fill="none"
                                             stroke="currentColor" stroke-width="3">
                                            <path d="m5 12 4 4L19 6"/>
                                        </svg>

                                    <?php endif; ?>

                                    <?= e(ucfirst($record['status'])) ?>

                                </span>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>
                    </div>

                <?php endif; ?>

            </div>

            <footer class="dashboard-footer">
    <span class="footer-left">
        <strong>InternTrack</strong> · Internship Management and Monitoring System
    </span>

    <span class="footer-right">
        DOrSU · BS Information Technology
    </span>
</footer>

        </div>
        

      

    </main>
</div>

<script src="../assets/js/student.js?v=22"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const downloadBtn = document.getElementById('downloadQrBtn');
    const personalCard = document.getElementById('personalCodeCard');
    const qrImage = document.getElementById('studentQrImage');

    if (!downloadBtn || !personalCard || !qrImage) return;

    downloadBtn.addEventListener('click', async function () {

        const originalContent = downloadBtn.innerHTML;

        try {

            downloadBtn.disabled = true;
            downloadBtn.textContent = 'Preparing Download...';

            await document.fonts.ready;
            await qrImage.decode();

            const canvas = await html2canvas(personalCard, {
                scale: 3,
                backgroundColor: '#ffffff',
                useCORS: true,
                logging: false
            });

            const link = document.createElement('a');

            link.download = 'Student-Attendance-QR-Card.png';
            link.href = canvas.toDataURL('image/png');

            link.click();

        } catch (error) {

            console.error('QR card download failed:', error);

            alert('Unable to download QR card. Please try again.');

        } finally {

            downloadBtn.disabled = false;
            downloadBtn.innerHTML = originalContent;

        }

    });

});
</script>



</body>
</html>
