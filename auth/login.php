
<?php
session_start();

$registeredEmail = $_SESSION['registered_email'] ?? '';
unset($_SESSION['registered_email']);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/private_config.php';

$recaptcha = require RECAPTCHA_CONFIG_FILE;
$error = '';

function verifyRecaptcha($token, $secretKey)
{
    if (!is_string($token) || trim($token) === '') {
        return false;
    }

    $ch = curl_init(
        'https://www.google.com/recaptcha/api/siteverify'
    );

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'secret' => $secretKey,
            'response' => $token
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($response === false || $status !== 200) {
        return false;
    }

    $result = json_decode($response, true);

    return ($result['success'] ?? false) === true
        && ($result['hostname'] ?? '') === 'interntrack.xo.je';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

  $captchaToken = $_POST['g-recaptcha-response'] ?? '';

if ($email === '' || $password === '') {

    $error = 'Please enter your email and password.';

} elseif (empty($captchaToken)) {

    $error = 'Please complete the reCAPTCHA verification.';

} elseif (!verifyRecaptcha(
    $captchaToken,
    $recaptcha['secret_key']
)) {

    $error = 'reCAPTCHA verification failed. Please try again.';

} else {

        $stmt = $pdo->prepare(
            "SELECT user_id, full_name, email, password_hash,
                    role, account_status
             FROM users
             WHERE email = ?
             LIMIT 1"
        );

        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            $user &&
            $user['account_status'] === 'active' &&
            password_verify($password, $user['password_hash'])
        ) {

            session_regenerate_id(true);

            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role'] = $user['role'];

            $dashboards = [
                'student' => '../student/dashboard.php',
                'coordinator' => '../coordinator/dashboard.php',
                'supervisor' => '../supervisor/dashboard.php'
            ];

            if (isset($dashboards[$user['role']])) {
                header('Location: ' . $dashboards[$user['role']]);
                exit;
            }

            $error = 'Invalid account role.';

        } else {
            $error = 'Invalid email or password.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | Internship Management System</title>

    <link rel="stylesheet" href="../assets/css/login.css?v=4">
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>
</head>
<body>

<main class="login-container">

    <!-- LEFT SIDE -->
    <section class="welcome-panel">
        <div class="welcome-content">

           <div class="logo">
    <img src="../assets/images/logo.jfif"
         alt="InternTrack Logo"
         class="brand-logo-image">
</div>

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

    <!-- RIGHT SIDE -->
    <section class="login-panel">
        <div class="login-content">

            <div class="brand">
                <div class="brand-icon">
    <img src="../assets/images/logo.jfif"
         alt="InternTrack Logo"
         class="brand-logo-image">
</div>

                <div class="brand-text">
                    <strong>InternTrack</strong>
                    <small>Internship Management System</small>
                </div>
            </div>

            <div class="login-heading">
                <h2>Welcome Back!</h2>
                <p>Sign in to access your internship account.</p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="login-error" role="alert">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form id="loginForm" method="POST">

                <div class="form-group">
                    <label for="email">Email Address</label>
<input
    type="email"
    id="email"
    name="email"
    placeholder="Enter your email address"
    autocomplete="username"
    value="<?= htmlspecialchars($registeredEmail, ENT_QUOTES, 'UTF-8') ?>"
    required
>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>

                    <div class="password-wrapper">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            id="togglePassword"
                            aria-label="Show password"
                        >
                            Show
                        </button>
                    </div>
                </div>

                <div class="forgot-password">
    <a href="forgot_password.php">Forgot Password?</a>
</div>

<div class="recaptcha-container">
    <div
        class="g-recaptcha"
        data-sitekey="<?= htmlspecialchars($recaptcha['site_key'], ENT_QUOTES, 'UTF-8') ?>"
    ></div>
</div>

                <button type="submit" class="login-button">
                    Sign in
                    <span aria-hidden="true">→</span>
                </button>

            </form>

            <div class="register-section">
                <p>
                    Don't have an account?
                    <a href="register.php">Create Account</a>
                </p>

            
            </div>

        </div>
    </section>

</main>

<script src="../assets/js/login.js"></script>

</body>
</html>
