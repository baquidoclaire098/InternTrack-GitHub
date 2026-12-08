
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

        $reportTypes = [
            'students' => 'Student Internship Report',
            'attendance' => 'Attendance Report',
            'progress' => 'Progress Report',
            'evaluations' => 'Evaluation Report',
            'requirements' => 'Student Requirements Report'
        ];

        $reportType = (string) ($_GET['report'] ?? 'students');

        if (!array_key_exists($reportType, $reportTypes)) {
            $reportType = 'students';
        }

        $search = trim((string) ($_GET['search'] ?? ''));
        $export = (string) ($_GET['export'] ?? '');

        $columns = [];
        $records = [];
        $error = '';

        try {

            switch ($reportType) {

                // =========================================
                // STUDENT INTERNSHIP REPORT
                // =========================================

                case 'students':

                    $columns = [
                        'Student Name',
                        'Student ID',
                        'Program',
                        'Company',
                        'Supervisor',
                        'Start Date',
                        'End Date',
                        'Required Hours',
                        'Internship Status'
                    ];

                    $sql = "
                        SELECT
                            u.full_name AS student_name,
                            s.school_id,
                            s.program,
                            c.company_name,
                            su.full_name AS supervisor_name,
                            ia.start_date,
                            ia.end_date,
                            ia.required_hours,
                            ia.status

                        FROM internship_assignments ia

                        INNER JOIN students s
                            ON s.student_id = ia.student_id

                        INNER JOIN users u
                            ON u.user_id = s.user_id

                        INNER JOIN companies c
                            ON c.company_id = ia.company_id

                        LEFT JOIN supervisors sup
                            ON sup.supervisor_id = ia.supervisor_id

                        LEFT JOIN users su
                            ON su.user_id = sup.user_id

                        WHERE 1 = 1
                    ";

                    break;

                // =========================================
                // ATTENDANCE REPORT
                // =========================================

                case 'attendance':

                    $columns = [
                        'Student Name',
                        'Student ID',
                        'Program',
                        'Company',
                        'Attendance Date',
                        'Time In',
                        'Time Out',
                        'Rendered Hours',
                        'Attendance Status'
                    ];

                    $sql = "
                        SELECT
                            u.full_name AS student_name,
                            s.school_id,
                            s.program,
                            c.company_name,
                            a.attendance_date,
                            a.time_in,
                            a.time_out,
                            a.rendered_hours,
                            a.status

                        FROM attendance a

                        INNER JOIN internship_assignments ia
                            ON ia.assignment_id = a.assignment_id

                        INNER JOIN students s
                            ON s.student_id = ia.student_id

                        INNER JOIN users u
                            ON u.user_id = s.user_id

                        INNER JOIN companies c
                            ON c.company_id = ia.company_id

                        WHERE 1 = 1
                    ";

                    break;

                // =========================================
                // PROGRESS REPORT
                // =========================================

                case 'progress':

                    $columns = [
                        'Student Name',
                        'Student ID',
                        'Program',
                        'Company',
                        'Required Hours',
                        'Rendered Hours',
                        'Remaining Hours',
                        'Progress Percentage',
                        'Internship Status'
                    ];

                    $sql = "
                        SELECT
                            u.full_name AS student_name,
                            s.school_id,
                            s.program,
                            c.company_name,
                            ia.required_hours,

                            (
    SELECT COALESCE(SUM(a2.rendered_hours), 0)
    FROM attendance a2
    INNER JOIN internship_assignments ia2
        ON ia2.assignment_id = a2.assignment_id
    WHERE ia2.student_id = ia.student_id
        AND a2.status = 'verified'
        AND (
            ia2.assignment_id = ia.assignment_id
            OR (
                ia.status = 'active'
                AND ia2.status IN ('transferred', 'completed')
            )
        )
) AS rendered_hours,

                            ia.status

                        FROM internship_assignments ia

                        INNER JOIN students s
                            ON s.student_id = ia.student_id

                        INNER JOIN users u
                            ON u.user_id = s.user_id

                        INNER JOIN companies c
                            ON c.company_id = ia.company_id

                       
                        WHERE 1 = 1
                    ";

                    break;

                // =========================================
                // EVALUATION REPORT
                // =========================================

                case 'evaluations':

                    $columns = [
                        'Student Name',
                        'Student ID',
                        'Program',
                        'Company',
                        'Work Performance',
                        'Attendance Rating',
                        'Professionalism',
                        'Overall Rating',
                        'Feedback',
                        'Evaluation Date'
                    ];

                    $sql = "
                        SELECT
                            u.full_name AS student_name,
                            s.school_id,
                            s.program,
                            c.company_name,
                            ev.work_performance,
                            ev.attendance_rating,
                            ev.professionalism,
                            ev.overall_rating,
                            ev.feedback,
                            ev.created_at

                        FROM evaluations ev

                        INNER JOIN internship_assignments ia
                            ON ia.assignment_id = ev.assignment_id

                        INNER JOIN students s
                            ON s.student_id = ia.student_id

                        INNER JOIN users u
                            ON u.user_id = s.user_id

                        INNER JOIN companies c
                            ON c.company_id = ia.company_id

                        WHERE 1 = 1
                    ";

                    break;

                            // =========================================
                // STUDENT REQUIREMENTS REPORT
                // =========================================

                case 'requirements':

                    $columns = [
                        'Student Name',
                        'Student ID',
                        'Program',
                        'Company',
                        'Task / Requirement',
                        'Deadline',
                        'Submission Date',
                        'Submission Status'
                    ];

                    $sql = "
                        SELECT
                            u.full_name AS student_name,
                            s.school_id,
                            s.program,
                            c.company_name,
                            t.task_title AS requirement_title,
                            t.due_date,
                            ts.submitted_at,
                            ts.review_status

                        FROM tasks t

                        INNER JOIN internship_assignments ia
                            ON ia.assignment_id = t.assignment_id

                        INNER JOIN students s
                            ON s.student_id = ia.student_id

                        INNER JOIN users u
                            ON u.user_id = s.user_id

                        INNER JOIN companies c
                            ON c.company_id = ia.company_id

                        LEFT JOIN task_submissions ts
                            ON ts.submission_id = (
                                SELECT ts2.submission_id
                                FROM task_submissions ts2
                                WHERE ts2.task_id = t.task_id
                                ORDER BY ts2.submission_id DESC
                                LIMIT 1
                            )

                        WHERE 1 = 1
                    ";

                    break;
            }

            $params = [];

            // Search student, ID, or company
            if ($search !== '') {

                $sql .= "
                    AND (
                        u.full_name LIKE :student_name
                        OR s.school_id LIKE :school_id
                        OR c.company_name LIKE :company_name
                    )
                ";

                $keyword = '%' . $search . '%';

                $params[':student_name'] = $keyword;
                $params[':school_id'] = $keyword;
                $params[':company_name'] = $keyword;
            }

            // Group and sort records
            if ($reportType === 'progress') {

                $sql .= "
                    GROUP BY
                        ia.assignment_id,
                        u.full_name,
                        s.school_id,
                        s.program,
                        c.company_name,
                        ia.required_hours,
                        ia.status

                    ORDER BY u.full_name
                ";

            } elseif ($reportType === 'attendance') {

                $sql .= "
                    ORDER BY
                        a.attendance_date DESC,
                        a.attendance_id DESC
                ";

            } elseif ($reportType === 'evaluations') {

                $sql .= "
                    ORDER BY
                        ev.created_at DESC,
                        ev.evaluation_id DESC
                ";

            } else {

                $sql .= "
                    ORDER BY u.full_name
                ";
            }

            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            $rawRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Prepare display and export rows
            foreach ($rawRecords as $record) {

                if ($reportType === 'students') {

                    $records[] = [
                        $record['student_name'],
                        $record['school_id'],
                        $record['program'],
                        $record['company_name'],
                        $record['supervisor_name'] ?: '-',
                        $record['start_date'] ?: '-',
                        $record['end_date'] ?: '-',
                        number_format(
                            (float) $record['required_hours'],
                            2,
                            '.',
                            ''
                        ),
                        ucfirst($record['status'])
                    ];

                } elseif ($reportType === 'attendance') {

                    $records[] = [
                        $record['student_name'],
                        $record['school_id'],
                        $record['program'],
                        $record['company_name'],
                        $record['attendance_date'],
                        $record['time_in'] ?: '-',
                        $record['time_out'] ?: '-',
                        number_format(
                            (float) $record['rendered_hours'],
                            2,
                            '.',
                            ''
                        ),
                        ucfirst($record['status'])
                    ];

                } elseif ($reportType === 'progress') {

                    $required = (float) $record['required_hours'];
                    $rendered = (float) $record['rendered_hours'];

                    $remaining = max(0, $required - $rendered);

                    $percentage = $required > 0
                        ? min(100, ($rendered / $required) * 100)
                        : 0;

                    $records[] = [
                        $record['student_name'],
                        $record['school_id'],
                        $record['program'],
                        $record['company_name'],
                        number_format($required, 2, '.', ''),
                        number_format($rendered, 2, '.', ''),
                        number_format($remaining, 2, '.', ''),
                        number_format($percentage, 1, '.', '') . '%',
                        ucfirst($record['status'])
                    ];

            } elseif ($reportType === 'evaluations') {

            $records[] = [
                $record['student_name'],
                $record['school_id'],
                $record['program'],
                $record['company_name'],
                $record['work_performance'],
                $record['attendance_rating'],
                $record['professionalism'],
                $record['overall_rating'],
                $record['feedback'] ?: '-',
                $record['created_at']
            ];

        } elseif ($reportType === 'requirements') {

           $status = $record['review_status'];

$isOverdue = !empty($record['due_date'])
    && new DateTimeImmutable() >=
       new DateTimeImmutable($record['due_date']);

if (
    $isOverdue &&
    ($status === null || $status === 'revision_required')
) {
    $status = 'Missing';

} elseif ($status === null) {
    $status = 'Not Submitted';

} elseif ($status === 'pending') {
    $status = 'Pending';

} elseif ($status === 'approved') {
    $status = 'Approved';

} elseif ($status === 'revision_required') {
    $status = 'Revision Required';

} else {
    $status = ucwords(str_replace('_', ' ', $status));
}

            $records[] = [
                $record['student_name'],
                $record['school_id'],
                $record['program'],
                $record['company_name'],
                $record['requirement_title'],
                $record['due_date'] ?: '-',
                $record['submitted_at'] ?: '-',
                $status
            ];
        }
            }

         

            // =========================================
            // CSV DOWNLOAD
            // =========================================

            if ($export === 'csv') {

                $filename = $reportType .
                    '_report_' .
                    date('Y-m-d_H-i-s') .
                    '.csv';

                header('Content-Type: text/csv; charset=UTF-8');

                header(
                    'Content-Disposition: attachment; filename="' .
                    $filename .
                    '"'
                );

                header('Cache-Control: no-store');

                $output = fopen('php://output', 'w');

                // UTF-8 BOM for Excel compatibility
                fwrite($output, "\xEF\xBB\xBF");

                fputcsv($output, $columns);

                foreach ($records as $row) {
                    // Prevent spreadsheet formula injection
                    $safeRow = array_map(
                        function ($value) {
                            $value = (string) ($value ?? '');

                            if (preg_match('/^[\s]*[=+\-@]/u', $value)) {
                                return "'" . $value;
                            }

                            return $value;
                        },
                        $row
                    );

                    fputcsv($output, $safeRow);
                }

                fclose($output);
                exit;
            }

        } catch (Throwable $exception) {

            error_log(
                'Coordinator Report Generation: ' .
                $exception->getMessage()
            );

        $error = 'Unable to generate report. Check the PHP error log.';
        }

        $queryParams = http_build_query([
            'report' => $reportType,
            'search' => $search,
            'export' => 'csv'
        ]);

        $reportTitle = $reportTypes[$reportType];
        $generatedAt = date('F d, Y h:i A');
        ?>

        <!DOCTYPE html>
        <html lang="en">

        <head>
            <meta charset="UTF-8">

            <meta name="viewport"
                content="width=device-width, initial-scale=1.0">

            <title>Report Generation</title>

            <link rel="stylesheet"
                href="../assets/css/coordinator/coordinator.css?v=7">

            <link rel="stylesheet"
                href="../assets/css/coordinator/report_generation.css?v=4">

        </head>


        <body>

        <!-- COORDINATOR SIDEBAR -->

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

                    <a href="report_generation.php"
                    class="active"
                    title="Report Generation">

                        <span class="nav-icon">📄</span>
                        <span class="nav-text">Report Generation</span>

                    </a>

                </nav>

            </aside>

        <main class="main-content">

            <!-- TOPBAR -->

            <header class="topbar">

                <div>
                    <h1>Report Generation</h1>

                    <p class="topbar-subtitle">
                       Generate and download internship reports.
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

            <section class="report-banner">

            <div class="report-banner-content">

                <h1>Generate Internship Reports</h1>

                <p>
                    Generate and download internship reports
based on system records.
                </p>

            </div>

            <div class="report-banner-icon">

                <svg width="100" height="100"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.5"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true">

                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>

                    <path d="M14 2v6h6"/>

                    <path d="M8 12h8"/>

                    <path d="M8 18v-2"/>

                    <path d="M12 18v-4"/>

                    <path d="M16 18v-3"/>

                </svg>

            </div>

        </section>

            <?php if ($error): ?>
                <div class="error">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

        <!-- REPORT FILTER -->

        <section class="card filter-card">

            <div class="report-section-header">

                <div class="report-section-icon">

                    <svg width="26" height="26"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true">

                        <path d="M4 7h16"/>
                        <path d="M4 12h16"/>
                        <path d="M4 17h16"/>

                        <circle cx="8" cy="7" r="2"
                                fill="currentColor"/>

                        <circle cx="16" cy="12" r="2"
                                fill="currentColor"/>

                        <circle cx="10" cy="17" r="2"
                                fill="currentColor"/>

                    </svg>

                </div>

                <div class="report-section-text">

                    <h2> Select a report type and optionally search
                        for a specific student or company.</h2>

                    
                    
                    

                </div>

            </div>
                
            <form method="GET" class="filter-form">

            <!-- REPORT TYPE -->

            <div class="form-group">

                <label for="report">
                    Report Type
                </label>

                <select name="report" id="report">

                    <?php foreach ($reportTypes as $key => $label): ?>

                        <option
                            value="<?= e($key) ?>"
                            <?= $reportType === $key
                                ? 'selected'
                                : '' ?>
                        >
                            <?= e($label) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <!-- SEARCH STUDENT / COMPANY -->

            <div class="form-group">

                <label for="search">
                    Search Student / Company
                </label>

                <div class="search-wrapper">

                    <svg width="20" height="20"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true">

                        <circle cx="11" cy="11" r="8"/>
                        <path d="m21 21-4.35-4.35"/>

                    </svg>

                    <input
                        type="text"
                        name="search"
                        id="search"
                        placeholder="Search student, ID, or company"
                        value="<?= e($search) ?>"
                    >

                </div>

            </div>

            <!-- GENERATE REPORT BUTTON -->

            <button type="submit" class="btn generate-btn">

                <svg width="18" height="18"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true">

                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <path d="M14 2v6h6"/>
                    <path d="M8 13h8"/>
                    <path d="M8 17h8"/>

                </svg>

                Generate Report

            </button>

            <!-- RESET BUTTON -->

            <a href="report_generation.php"
            class="btn-link reset-link">

                <svg width="18" height="18"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true">

                    <path d="M3 12a9 9 0 1 1 9 9"/>
                    <path d="M3 3v9h9"/>

                </svg>

                Reset

            </a>

        </form>

            </section>

            <!-- GENERATED REPORT -->

            

        <section class="card generated-report-card">

            <!-- REPORT HEADING -->

            <div class="report-heading">

                <h3 class="university-name">
                    Davao Oriental State University
                </h3>

                <h2><?= e($reportTitle) ?></h2>

                <p class="system-name">
                    Internship Management and Monitoring System
                </p>

                <p class="generated-date">
                    Generated: <?= e($generatedAt) ?>
                </p>

            </div>

            <!-- REPORT ACTIONS -->

            <div class="report-actions">

                <!-- DOWNLOAD CSV -->

                <a
                    href="report_generation.php?<?= e($queryParams) ?>"
                    class="btn-link download-btn <?= $error ? 'disabled' : '' ?>"
                >

                    <svg width="19" height="19"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true">

                        <path d="M12 3v12"/>

                        <path d="m7 10 5 5 5-5"/>

                        <path d="M4 17v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>

                    </svg>

                    Download CSV

                </a>

            </div>

                <p class="record-count">
                    Total Records: <?= count($records) ?>
                </p>

                <div class="table-wrap">

                    <table>

                        <thead>
                            <tr>
                                <?php foreach ($columns as $column): ?>
                                    <th><?= e($column) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (empty($records)): ?>

                                <tr>

            <td colspan="<?= max(1, count($columns)) ?>"
                class="empty-cell">

                <div class="empty-state">

                    <svg width="42" height="42"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.5"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true">

                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>

                        <path d="M14 2v6h6"/>

                        <path d="M8 13h8"/>

                        <path d="M8 17h5"/>

                    </svg>

                    <p>No records found for this report.</p>

                </div>

            </td>

        </tr>

                            <?php else: ?>

                                <?php foreach ($records as $row): ?>

                                    <tr>
                                    <?php foreach ($row as $index => $value): ?>

            <td class="<?= $index === 0 ? 'student-name' : '' ?>">

                <?php if (in_array(
                    $columns[$index] ?? '',
                    [
                        'Internship Status',
                        'Attendance Status',
                        'Submission Status'
                    ],
                    true
                )): ?>

                    <?php
                        $statusClass = strtolower(
                            str_replace(' ', '-', trim((string) $value))
                        );
                    ?>

                    <span class="status status-<?= e($statusClass) ?>">

                        <span class="status-dot"></span>

                        <?= e($value) ?>

                    </span>

                <?php else: ?>

                    <?= nl2br(e($value)) ?>

                <?php endif; ?>

            </td>

        <?php endforeach; ?>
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
        <script src="../assets/js/coordinator.js?v=2"></script>

        </body>
        </html>
