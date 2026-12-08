<?php

session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/email_verification.php';

date_default_timezone_set('Asia/Manila');

header('Content-Type: application/json');
header('Cache-Control: no-store');

$db = $pdo ?? $conn ?? null;

try {

    if (!$db instanceof PDO) {
        throw new RuntimeException(
            'Database connection unavailable.'
        );
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        throw new DomainException('Invalid request method.');
    }

    $csrf = (string) ($_POST['csrf_token'] ?? '');

    if (
        empty($_SESSION['registration_csrf']) ||
        !hash_equals($_SESSION['registration_csrf'], $csrf)
    ) {
        throw new DomainException(
            'Invalid request. Please refresh the page.'
        );
    }

    $action = (string) ($_POST['action'] ?? '');
    $email = strtolower(
        trim((string) ($_POST['email'] ?? ''))
    );

    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 150
    ) {
        throw new DomainException(
            'Please enter a valid email address.'
        );
    }

    if ($action === 'send') {

        $now = time();

        $requests = array_filter(
            $_SESSION['otp_requests'] ?? [],
            fn($timestamp) => $timestamp > $now - 3600
        );

        if (count($requests) >= 5) {
            throw new DomainException(
                'Too many requests. Please try again later.'
            );
        }

        $requests[] = $now;
        $_SESSION['otp_requests'] = $requests;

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

        requestVerificationOTP($db, $email);

        echo json_encode([
            'success' => true,
            'message' => 'Verification code sent to your email.'
        ]);

    } elseif ($action === 'verify') {

        $otp = (string) ($_POST['otp'] ?? '');

        verifyEmailOTP($db, $email, $otp);

        echo json_encode([
            'success' => true,
            'message' => 'Email successfully verified.'
        ]);

    } else {

        throw new DomainException('Invalid action.');
    }

} catch (DomainException $exception) {

    echo json_encode([
        'success' => false,
        'message' => $exception->getMessage()
    ]);

} catch (Throwable $exception) {

    error_log('Email OTP: ' . $exception->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Unable to process verification. Please try again.'
    ]);
}