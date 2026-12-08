<?php

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/private_config.php';

function createMailer(): PHPMailer
{
    $credentials = require MAIL_CREDENTIALS_FILE;

    $mail = new PHPMailer(true);

    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;

    $mail->Username = $credentials['email'];
    $mail->Password = $credentials['app_password'];

    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;

    $mail->setFrom($credentials['email'], 'InternTrack');
    $mail->isHTML(true);
    $mail->CharSet = 'UTF-8';

    return $mail;
}