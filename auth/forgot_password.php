<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/mail.php';

date_default_timezone_set('Asia/Manila');

$message = '';
$error = '';

if (empty($_SESSION['reset_csrf'])) {
    $_SESSION['reset_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = trim($_POST['email'] ?? '');
    $csrf = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['reset_csrf'], $csrf)) {

        $error = 'Invalid request. Please try again.';

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error = 'Please enter a valid email address.';

    } elseif (
        time() - ($_SESSION['last_reset_request'] ?? 0) < 60
    ) {

        $error = 'Please wait 60 seconds before trying again.';

    } else {

        $_SESSION['last_reset_request'] = time();

        $message = 'If your email is registered, a password reset link will be sent to your inbox.';

        try {

            $stmt = $pdo->prepare("
                SELECT user_id, full_name, email
                FROM users
                WHERE email = ?
                  AND account_status = 'active'
                LIMIT 1
            ");

            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user) {

                $token = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $token);

                $expiresAt = date(
                    'Y-m-d H:i:s',
                    time() + 900
                );

                $pdo->beginTransaction();

                // Invalidate previous unused reset links
                $stmt = $pdo->prepare("
                    UPDATE password_reset_tokens
                    SET used_at = NOW()
                    WHERE user_id = ?
                      AND used_at IS NULL
                ");

                $stmt->execute([$user['user_id']]);

                // Save the hashed reset token
                $stmt = $pdo->prepare("
                    INSERT INTO password_reset_tokens
                    (user_id, token_hash, expires_at)
                    VALUES (?, ?, ?)
                ");

                $stmt->execute([
                    $user['user_id'],
                    $tokenHash,
                    $expiresAt
                ]);

                $pdo->commit();

                // Password reset link
                $resetLink =
                    "https://interntrack.xo.je/auth/reset_password.php?token="
                    . urlencode($token);

                $name = htmlspecialchars(
                    $user['full_name'],
                    ENT_QUOTES,
                    'UTF-8'
                );

                $safeLink = htmlspecialchars(
                    $resetLink,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $mail = createMailer();

                $mail->addAddress($user['email']);

                $mail->Subject =
                    'InternTrack - Password Reset Request';

                $mail->Body = "
                    <div style='font-family:Arial,sans-serif;
                                max-width:500px;margin:auto;'>

                        <h2 style='color:#ff6500;'>
                            InternTrack
                        </h2>

                        <p>Hello, {$name}!</p>

                        <p>
                            We received a request to reset
                            your InternTrack password.
                        </p>

                        <p>
                            Click the button below to
                            create a new password.
                        </p>

                        <a href='{$safeLink}'
                           style='display:inline-block;
                                  background:#ff6500;
                                  color:white;
                                  padding:12px 24px;
                                  text-decoration:none;
                                  border-radius:5px;'>

                            Reset Password

                        </a>

                        <p>
                            This link will expire in
                            15 minutes.
                        </p>

                        <p>
                            If you did not request a password
                            reset, please ignore this email.
                        </p>

                        <hr>

                        <small>
                            InternTrack |
                            Internship Management System
                        </small>

                    </div>
                ";

                $mail->AltBody =
                    "Reset your password using this link: "
                    . $resetLink
                    . "\nThis link expires in 15 minutes.";

                $mail->send();
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Password reset request failed: '
                . $e->getMessage()
            );
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Forgot Password | InternTrack</title>

    <link rel="stylesheet" href="../assets/css/login.css?v=3">
</head>
<body>

<main class="login-container">

    <!-- LEFT SIDE -->
    <section class="welcome-panel">
        <div class="welcome-content">

            <div class="logo">
                <span>IT</span>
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
                <div class="brand-icon">ITS</div>

                <div class="brand-text">
                    <strong>InternTrack</strong>
                    <small>Internship Management System</small>
                </div>
            </div>

            <div class="login-heading">
                <h2>Forgot Password?</h2>

                <p>
                    Enter your registered email address and
                    we'll send you a link to reset your password.
                </p>
            </div>

            <?php if ($message !== ''): ?>
    <div class="login-success" role="status">
        <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="login-error" role="alert">
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<form method="POST">

    <input
        type="hidden"
        name="csrf_token"
        value="<?= htmlspecialchars($_SESSION['reset_csrf'], ENT_QUOTES, 'UTF-8') ?>"
    >

                <div class="form-group">
                    <label for="email">Email Address</label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="Enter your email address"
                        autocomplete="email"
                        required
                    >
                </div>

                <button type="submit" class="login-button">
                    Send Reset Link
                    <span aria-hidden="true">→</span>
                </button>

            </form>

            <div class="register-section">
                <p>
                    Remember your password?
                    <a href="login.php">Back to Login</a>
                </p>
            </div>

        </div>
    </section>

</main>

</body>
</html>