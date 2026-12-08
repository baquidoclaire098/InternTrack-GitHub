<?php
session_start();

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Manila');

$error = '';
$success = '';
$validToken = false;

$token = $_POST['token'] ?? $_GET['token'] ?? '';

if (empty($_SESSION['password_reset_csrf'])) {
    $_SESSION['password_reset_csrf'] = bin2hex(random_bytes(32));
}

if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {

    $tokenHash = hash('sha256', $token);

    $stmt = $pdo->prepare("
        SELECT r.reset_id, r.user_id
        FROM password_reset_tokens r
        JOIN users u ON u.user_id = r.user_id
        WHERE r.token_hash = ?
          AND r.used_at IS NULL
          AND r.expires_at > ?
          AND u.account_status = 'active'
        LIMIT 1
    ");

    $stmt->execute([
        $tokenHash,
        date('Y-m-d H:i:s')
    ]);

    $reset = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($reset) {
        $validToken = true;
    }
}

if (!$validToken) {
    $error = 'This password reset link is invalid or has expired.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $validToken) {

    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $csrf = $_POST['csrf_token'] ?? '';

    if (!is_string($csrf) ||
        !hash_equals($_SESSION['password_reset_csrf'], $csrf)) {

        $error = 'Invalid request. Please try again.';

    } elseif (!is_string($password) ||
              !is_string($confirmPassword)) {

        $error = 'Invalid password.';

    } elseif (strlen($password) < 8) {

        $error = 'Password must contain at least 8 characters.';

    } elseif (strlen($password) > 72) {

        $error = 'Password is too long.';

    } elseif ($password !== $confirmPassword) {

        $error = 'Passwords do not match.';

    } else {

        try {

            $pdo->beginTransaction();

            // Lock the user record
            $stmt = $pdo->prepare("
                SELECT user_id
                FROM users
                WHERE user_id = ?
                  AND account_status = 'active'
                FOR UPDATE
            ");

            $stmt->execute([$reset['user_id']]);

            if (!$stmt->fetch()) {
                throw new RuntimeException('Invalid account.');
            }

            // Verify and consume the reset token
            $stmt = $pdo->prepare("
                UPDATE password_reset_tokens
                SET used_at = ?
                WHERE reset_id = ?
                  AND used_at IS NULL
                  AND expires_at > ?
            ");

            $now = date('Y-m-d H:i:s');

            $stmt->execute([
                $now,
                $reset['reset_id'],
                $now
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Invalid reset token.');
            }

            // Update the password
            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            $stmt = $pdo->prepare("
                UPDATE users
                SET password_hash = ?
                WHERE user_id = ?
            ");

            $stmt->execute([
                $passwordHash,
                $reset['user_id']
            ]);

            // Invalidate remaining reset links
            $stmt = $pdo->prepare("
                UPDATE password_reset_tokens
                SET used_at = ?
                WHERE user_id = ?
                  AND used_at IS NULL
            ");

            $stmt->execute([
                $now,
                $reset['user_id']
            ]);

            $pdo->commit();

            unset($_SESSION['password_reset_csrf']);

            $success = 'Your password has been reset successfully. You can now sign in using your new password.';

            $validToken = false;
            $error = '';

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Password reset failed: ' . $e->getMessage());

            $error = 'Unable to reset your password. Please request a new reset link.';
            $validToken = false;
        }
    }
}

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reset Password | InternTrack</title>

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
                <h2>Reset Password</h2>
                <p>Create a new password for your account.</p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="login-error" role="alert">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($success !== ''): ?>
                <div class="login-success" role="status">
                    <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($validToken): ?>

                <form method="POST" action="reset_password.php">

                    <input
                        type="hidden"
                        name="token"
                        value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>"
                    >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['password_reset_csrf'], ENT_QUOTES, 'UTF-8') ?>"
                    >

                    <div class="form-group">
                        <label for="password">New Password</label>

                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your new password"
                            autocomplete="new-password"
                            minlength="8"
                            maxlength="72"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="confirm_password">
                            Confirm Password
                        </label>

                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            placeholder="Confirm your new password"
                            autocomplete="new-password"
                            minlength="8"
                            maxlength="72"
                            required
                        >
                    </div>

                    <button type="submit" class="login-button">
                        Reset Password
                        <span aria-hidden="true">→</span>
                    </button>

                </form>

            <?php elseif ($success === ''): ?>

                <a href="forgot_password.php" class="login-button">
                    Request New Reset Link
                </a>

            <?php endif; ?>

            <div class="register-section">
                <p>
                    <a href="login.php">← Back to Login</a>
                </p>
            </div>

        </div>
    </section>

</main>

</body>
</html>