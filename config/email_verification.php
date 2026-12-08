<?php

require_once __DIR__ . '/mail.php';

function sendVerificationOTP(
    string $email,
    string $otp
): void {

    $mail = createMailer();

    $mail->addAddress($email);

    $mail->Subject = 'InternTrack - Email Verification';

    $mail->Body = "
        <h2>InternTrack Email Verification</h2>

        <p>Your verification code is:</p>

        <h1>{$otp}</h1>

        <p>This code will expire in 5 minutes.</p>

        <p>If you did not request this code,
        please ignore this email.</p>

        <p>InternTrack<br>
        Internship Management and Monitoring System</p>
    ";

    $mail->AltBody =
        "Your InternTrack verification code is: {$otp}. "
        . "This code will expire in 5 minutes.";

    $mail->send();
}

function generateVerificationOTP(): string
{
    return (string) random_int(100000, 999999);
}

function hashVerificationOTP(string $otp): string
{
    return password_hash($otp, PASSWORD_DEFAULT);
}

function getVerificationSessionHash(): string
{
    if (empty($_SESSION['email_verification_token'])) {
        $_SESSION['email_verification_token'] =
            bin2hex(random_bytes(32));
    }

    return hash(
        'sha256',
        $_SESSION['email_verification_token']
    );
}

function requestVerificationOTP(
    PDO $db,
    string $email
): void {

    $email = strtolower(trim($email));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)
        || strlen($email) > 150) {
        throw new DomainException(
            'Invalid email address.'
        );
    }

    $sessionHash = getVerificationSessionHash();

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT verification_id, last_sent_at
            FROM email_verifications
            WHERE email = ?
            FOR UPDATE
        ");

        $stmt->execute([$email]);

        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($record) {

            $elapsed = time() -
                strtotime($record['last_sent_at']);

            if ($elapsed < 60) {
                throw new DomainException(
                    'Please wait 60 seconds before requesting another code.'
                );
            }
        }

        $otp = generateVerificationOTP();
        $otpHash = hashVerificationOTP($otp);

        $expiresAt = date(
            'Y-m-d H:i:s',
            time() + 300
        );

        $lastSentAt = date('Y-m-d H:i:s');

        $stmt = $db->prepare("
            INSERT INTO email_verifications (
                email,
                session_token_hash,
                otp_hash,
                expires_at,
                attempts,
                last_sent_at,
                verified_at
            )
            VALUES (?, ?, ?, ?, 0, ?, NULL)

            ON DUPLICATE KEY UPDATE
                session_token_hash = VALUES(session_token_hash),
                otp_hash = VALUES(otp_hash),
                expires_at = VALUES(expires_at),
                attempts = 0,
                last_sent_at = VALUES(last_sent_at),
                verified_at = NULL
        ");

        $stmt->execute([
            $email,
            $sessionHash,
            $otpHash,
            $expiresAt,
            $lastSentAt
        ]);

        $db->commit();

    } catch (Throwable $exception) {

        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $exception;
    }

    sendVerificationOTP($email, $otp);
}

function verifyEmailOTP(
    PDO $db,
    string $email,
    string $otp
): void {

    $email = strtolower(trim($email));
    $otp = trim($otp);

    if (!preg_match('/^[0-9]{6}$/', $otp)) {
        throw new DomainException(
            'Please enter a valid 6-digit code.'
        );
    }

    $sessionHash = getVerificationSessionHash();

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT *
            FROM email_verifications
            WHERE email = ?
            AND session_token_hash = ?
            FOR UPDATE
        ");

        $stmt->execute([
            $email,
            $sessionHash
        ]);

        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$record) {
            throw new DomainException(
                'Please request a verification code first.'
            );
        }

        if (strtotime($record['expires_at']) <= time()) {
            throw new DomainException(
                'Verification code has expired. Please request a new code.'
            );
        }

        if ((int) $record['attempts'] >= 5) {
            throw new DomainException(
                'Maximum attempts reached. Please request a new code.'
            );
        }

        if ($record['verified_at'] !== null) {
            throw new DomainException(
                'This code has already been verified.'
            );
        }

        if (!password_verify($otp, $record['otp_hash'])) {

            $stmt = $db->prepare("
                UPDATE email_verifications
                SET attempts = attempts + 1
                WHERE verification_id = ?
            ");

            $stmt->execute([
                $record['verification_id']
            ]);

            $db->commit();

            throw new DomainException(
                'Incorrect verification code.'
            );
        }

        $stmt = $db->prepare("
            UPDATE email_verifications
            SET verified_at = ?
            WHERE verification_id = ?
        ");

        $stmt->execute([
            date('Y-m-d H:i:s'),
            $record['verification_id']
        ]);

        $db->commit();

    } catch (Throwable $exception) {

        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $exception;
    }
}