
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/email_verification.php';

date_default_timezone_set('Asia/Manila');

$db = $pdo ?? $conn ?? null;

if (!$db instanceof PDO) {
    exit('Database connection error.');
}

$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function e($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// CSRF protection
if (empty($_SESSION['registration_csrf'])) {
    $_SESSION['registration_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$values = [
    'role' => 'student',
    'full_name' => '',
    'email' => '',
    'school_id' => '',
    'program' => '',
    'year_level' => '',
    'contact_number' => '',
    'address' => '',
    'company_id' => '',
    'position' => ''
];

// Load companies for Supervisor registration
try {
    $companies = $db->query("
        SELECT company_id, company_name
        FROM companies
        ORDER BY company_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $companies = [];
    $error = 'Unable to load company information.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    foreach ($values as $key => $default) {
        $values[$key] = trim((string) ($_POST[$key] ?? ''));
    }

    $role = $values['role'];
    $fullName = $values['full_name'];
    $email = strtolower($values['email']);

    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
    $invitationCode = strtoupper(
        trim((string) ($_POST['invitation_code'] ?? ''))
    );

    $csrf = (string) ($_POST['csrf_token'] ?? '');

    if (
        !hash_equals(
            $_SESSION['registration_csrf'],
            $csrf
        )
    ) {
        $error = 'Invalid request. Please refresh and try again.';

    } elseif (!in_array(
        $role,
        ['student', 'supervisor', 'coordinator'],
        true
    )) {
        $error = 'Invalid account role.';

    } elseif (
        $fullName === '' ||
        strlen($fullName) > 100
    ) {
        $error = 'Please enter a valid full name.';

    } elseif (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 150
    ) {
        $error = 'Please enter a valid email address.';

    } elseif (
        strlen($password) < 12 ||
        strlen($password) > 72
    ) {
        $error = 'Password must contain 12 to 72 characters.';

    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match.';

    } elseif (
        $role === 'student' &&
        (
            $values['school_id'] === '' ||
            strlen($values['school_id']) > 30 ||
            $values['program'] === '' ||
            strlen($values['program']) > 100 ||
            !ctype_digit($values['year_level']) ||
            (int) $values['year_level'] < 1 ||
            (int) $values['year_level'] > 6
        )
    ) {
        $error = 'Please complete the required student information.';

    } elseif (
        $role === 'supervisor' &&
        (
            !ctype_digit($values['company_id']) ||
            (int) $values['company_id'] < 1 ||
            strlen($values['position']) > 100
        )
    ) {
        $error = 'Please select a valid company.';

    } elseif (
        strlen($values['contact_number']) > 20
    ) {
        $error = 'Contact number is too long.';

    } elseif (
        $role === 'coordinator' &&
       !preg_match('/^[A-Z0-9]{5}$/', $invitationCode)
    ) {
        $error = 'A valid Coordinator invitation code is required.';
    }

    if ($error === '') {

        try {
            $db->beginTransaction();

            // Require successful email verification
$sessionHash = getVerificationSessionHash();

$stmt = $db->prepare("
    SELECT verification_id, verified_at
    FROM email_verifications
    WHERE email = ?
    AND session_token_hash = ?
    AND verified_at IS NOT NULL
    AND expires_at > ?
    FOR UPDATE
");

$stmt->execute([
    $email,
    $sessionHash,
    date('Y-m-d H:i:s')
]);

$verification = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$verification) {
    throw new DomainException(
        'Please verify your email address first or request a new OTP.'
    );
}

            $invitationId = null;

            // Verify Coordinator invitation while locked
            // Verify reusable Coordinator code
            if ($role === 'coordinator') {

                $codeHash = hash('sha256', $invitationCode);

                $stmt = $db->prepare("
                    SELECT invitation_id
                    FROM coordinator_invitations
                    WHERE code_hash = ?
                    LIMIT 1
                ");

                $stmt->execute([$codeHash]);

                $invitationId = $stmt->fetchColumn();

                if (!$invitationId) {
                    throw new DomainException(
                        'Invalid Coordinator invitation code.'
                    );
                }
            }
            // Validate Supervisor company
            if ($role === 'supervisor') {

                $stmt = $db->prepare("
                    SELECT company_id
                    FROM companies
                    WHERE company_id = ?
                    LIMIT 1
                ");

                $stmt->execute([
                    (int) $values['company_id']
                ]);

                if (!$stmt->fetchColumn()) {
                    throw new DomainException(
                        'The selected company does not exist.'
                    );
                }
            }

            // Check duplicate email
            $stmt = $db->prepare("
                SELECT user_id
                FROM users
                WHERE email = ?
                LIMIT 1
            ");

            $stmt->execute([$email]);

            if ($stmt->fetchColumn()) {
                throw new DomainException(
                    'This email address is already registered.'
                );
            }

            // Student ID must be unique
            if ($role === 'student') {

                $stmt = $db->prepare("
                    SELECT student_id
                    FROM students
                    WHERE school_id = ?
                    LIMIT 1
                ");

                $stmt->execute([
                    $values['school_id']
                ]);

                if ($stmt->fetchColumn()) {
                    throw new DomainException(
                        'This Student ID is already registered.'
                    );
                }
            }

            // Supervisors require approval
            $accountStatus = $role === 'supervisor'
                ? 'pending'
                : 'active';

            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

           // Create user
$stmt = $db->prepare("
    INSERT INTO users
    (
        full_name,
        email,
        password_hash,
        role,
        account_status
    )
    VALUES (?, ?, ?, ?, ?)
");

$stmt->execute([
    $fullName,
    $email,
    $passwordHash,
    $role,
    $accountStatus
]);

            $newUserId = (int) $db->lastInsertId();

            // Create Student profile
            if ($role === 'student') {

                $stmt = $db->prepare("
                    INSERT INTO students
                        (
                            user_id,
                            school_id,
                            program,
                            year_level,
                            contact_number,
                            address
                        )
                    VALUES (?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $newUserId,
                    $values['school_id'],
                    $values['program'],
                    (int) $values['year_level'],
                    $values['contact_number'] !== ''
                        ? $values['contact_number']
                        : null,
                    $values['address'] !== ''
                        ? $values['address']
                        : null
                ]);
            }

            // Create Supervisor profile
            if ($role === 'supervisor') {

                $stmt = $db->prepare("
                    INSERT INTO supervisors
                        (
                            user_id,
                            company_id,
                            position,
                            contact_number
                        )
                    VALUES (?, ?, ?, ?)
                ");

                $stmt->execute([
                    $newUserId,
                    (int) $values['company_id'],
                    $values['position'] !== ''
                        ? $values['position']
                        : null,
                    $values['contact_number'] !== ''
                        ? $values['contact_number']
                        : null
                ]);
            }

           // Consume email verification after successful registration
$stmt = $db->prepare("
    DELETE FROM email_verifications
    WHERE verification_id = ?
");

$stmt->execute([
    $verification['verification_id']
]);

            $db->commit();

unset(
    $_SESSION['registration_csrf'],
    $_SESSION['email_verification_token']
);
// Save the newly registered email for the login page
$_SESSION['registered_email'] = $email;

            $message = $role === 'supervisor'
                ? 'pending'
                : 'success';

            header(
                'Location: login.php?registration=' . $message
            );
            exit;

        } catch (Throwable $exception) {

            if ($db->inTransaction()) {
                $db->rollBack();
            }

            if ($exception instanceof DomainException) {
                $error = $exception->getMessage();
            } elseif (
                $exception instanceof PDOException &&
                $exception->getCode() === '23000'
            ) {
                $error = 'Email or Student ID is already registered.';
            } else {
                error_log(
                    'Registration error: ' .
                    $exception->getMessage()
                );

                $error = 'Registration failed. Please try again.';
            }
        }
    }
}
?>


<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account | InternTrack</title>
    <link rel="stylesheet" href="../assets/css/register.css?v=1">
</head>
<body>

<main class="register-container">

    <!-- LEFT PANEL -->
    <section class="welcome-panel">
        <div class="welcome-content">

            <div class="logo">IT</div>

            <p class="eyebrow">
                INTERNSHIP MANAGEMENT PORTAL
            </p>

            <h1>
                Build your future,<br>
                <span>one day at a time.</span>
            </h1>

            <p class="welcome-description">
                One workspace for your internship placement,
                attendance, documents, and progress.
            </p>

            <p class="user-roles">
                STUDENT · SUPERVISOR · COORDINATOR
            </p>

        </div>
    </section>

    <!-- RIGHT PANEL -->
    <section class="register-panel">
        <div class="register-content">

            <div class="brand">
                <div class="brand-icon">ITS</div>
                <div class="brand-text">
                    <strong>InternTrack</strong>
                    <small>Internship Management System</small>
                </div>
            </div>

            <div class="register-heading">
                <h2>Create your account</h2>
                <p>
                    Register for your internship management account.
                </p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="error" role="alert">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="register.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['registration_csrf']) ?>"
                >

                <!-- ROLE -->
                <div class="field">
                    <label for="role">Register As</label>

                    <select name="role" id="role" required>
                        <option value="student"
                            <?= $values['role'] === 'student' ? 'selected' : '' ?>>
                            Student Intern
                        </option>

                        <option value="supervisor"
                            <?= $values['role'] === 'supervisor' ? 'selected' : '' ?>>
                            Company Supervisor
                        </option>

                        <option value="coordinator"
                            <?= $values['role'] === 'coordinator' ? 'selected' : '' ?>>
                            Internship Coordinator
                        </option>
                    </select>
                </div>

                <!-- COMMON FIELDS -->
                <div class="form-grid">

                    <div class="field">
                        <label for="full_name">Full Name</label>
                        <input
                            type="text"
                            id="full_name"
                            name="full_name"
                            maxlength="100"
                            value="<?= e($values['full_name']) ?>"
                            required
                        >
                    </div>

                    <div class="field">
    <label for="email">Email Address</label>

    <div class="otp-input-group">
        <input
            type="email"
            id="email"
            name="email"
            maxlength="150"
            value="<?= e($values['email']) ?>"
            required
        >

        <button
            type="button"
            id="sendOtpBtn"
            class="otp-button"
        >
            Send OTP
        </button>
    </div>

    <div id="otpSection" class="otp-section" hidden>

        <label for="emailOtp">
            Verification Code
        </label>

        <div class="otp-input-group">
            <input
                type="text"
                id="emailOtp"
                maxlength="6"
                inputmode="numeric"
                autocomplete="one-time-code"
                placeholder="Enter 6-digit OTP"
            >

            <button
                type="button"
                id="verifyOtpBtn"
                class="otp-button"
            >
                Verify
            </button>
        </div>

    </div>

    <p
        id="otpMessage"
        class="otp-message"
        role="status"
        aria-live="polite"
    ></p>
</div>
                </div>

                <!-- STUDENT FIELDS -->
                <div id="student-fields" class="role-fields" hidden>
                    <h3>Student Information</h3>

                    <div class="form-grid">

                        <div class="field">
                            <label for="school_id">Student ID</label>
                            <input
                                type="text"
                                id="school_id"
                                name="school_id"
                                maxlength="30"
                                value="<?= e($values['school_id']) ?>"
                            >
                        </div>

                        <div class="field">
                            <label for="program">Program</label>
                            <input
                                type="text"
                                id="program"
                                name="program"
                                maxlength="100"
                                placeholder="Example: BSIT"
                                value="<?= e($values['program']) ?>"
                            >
                        </div>

                        <div class="field">
                            <label for="year_level">Year Level</label>
                            <select id="year_level" name="year_level">
                                <option value="">Select Year Level</option>

                                <?php for ($year = 1; $year <= 6; $year++): ?>
                                    <option
                                        value="<?= $year ?>"
                                        <?= $values['year_level'] === (string) $year
                                            ? 'selected' : '' ?>
                                    >
                                        <?= $year ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <div class="field">
                            <label for="student_contact">
                                Contact Number (Optional)
                            </label>
                            <input
                                type="text"
                                id="student_contact"
                                name="contact_number"
                                maxlength="20"
                                value="<?= e($values['contact_number']) ?>"
                            >
                        </div>

                        <div class="field full-width">
                            <label for="address">Address (Optional)</label>
                            <textarea
                                id="address"
                                name="address"
                                rows="2"
                            ><?= e($values['address']) ?></textarea>
                        </div>

                    </div>
                </div>

                <!-- SUPERVISOR FIELDS -->
                <div id="supervisor-fields" class="role-fields" hidden>
                    <h3>Supervisor Information</h3>

                    <div class="notice">
                        Your account will remain pending until
                        the Internship Coordinator approves it.
                    </div>

                    <div class="field">
                        <label for="company_id">Company</label>
                        <select id="company_id" name="company_id">
                            <option value="">Select Company</option>

                            <?php foreach ($companies as $company): ?>
                                <option
                                    value="<?= (int) $company['company_id'] ?>"
                                    <?= $values['company_id'] ===
                                        (string) $company['company_id']
                                        ? 'selected' : '' ?>
                                >
                                    <?= e($company['company_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-grid">
                        <div class="field">
                            <label for="position">Position (Optional)</label>
                            <input
                                type="text"
                                id="position"
                                name="position"
                                maxlength="100"
                                value="<?= e($values['position']) ?>"
                            >
                        </div>

                        <div class="field">
                            <label for="supervisor_contact">
                                Contact Number (Optional)
                            </label>
                            <input
                                type="text"
                                id="supervisor_contact"
                                name="contact_number"
                                maxlength="20"
                                value="<?= e($values['contact_number']) ?>"
                            >
                        </div>
                    </div>
                </div>

                <!-- COORDINATOR FIELDS -->
                <div id="coordinator-fields" class="role-fields" hidden>
                    <h3>Coordinator Verification</h3>

                    <div class="notice">
                        A private Coordinator invitation code is
                        required to create this account.
                    </div>

                    <div class="field">
                        <label for="invitation_code">
                            Coordinator Invitation Code
                        </label>
                        <input
                            type="text"
                            id="invitation_code"
                            name="invitation_code"
                            minlength="5"
                            maxlength="5"
                            autocomplete="off"
                            placeholder="Enter private invitation code"
                        >
                    </div>
                </div>

                <!-- PASSWORD FIELDS -->
                <div class="form-grid">

                    <div class="field">
                        <label for="password">Password</label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                minlength="12"
                                maxlength="72"
                                autocomplete="new-password"
                                required
                            >
                            <button
                                type="button"
                                class="toggle-password"
                                data-target="password"
                                aria-label="Show password"
                            >
                                Show
                            </button>
                        </div>
                    </div>

                    <div class="field">
                        <label for="confirm_password">
                            Confirm Password
                        </label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                minlength="12"
                                maxlength="72"
                                autocomplete="new-password"
                                required
                            >
                            <button
                                type="button"
                                class="toggle-password"
                                data-target="confirm_password"
                                aria-label="Show confirm password"
                            >
                                Show
                            </button>
                        </div>
                    </div>

                </div>

                <button type="submit" class="register-button">
                    Create Account
                </button>

            </form>

            <p class="login-link">
                Already have an account?
                <a href="login.php">Sign in</a>
            </p>

        </div>
    </section>

</main>

<script src="../assets/js/register.js?v=2"></script>

</body>
</html>
