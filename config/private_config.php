<?php

$privateDir = dirname(__DIR__) . '/internship_private';

if (!is_dir($privateDir) || !is_readable($privateDir)) {
    throw new RuntimeException(
        'Private configuration directory is unavailable.'
    );
}

define('INTERNSHIP_PRIVATE_DIR', $privateDir);

define(
    'DATABASE_CREDENTIALS_FILE',
    INTERNSHIP_PRIVATE_DIR . '/database_credentials.php'
);

define(
    'MAIL_CREDENTIALS_FILE',
    INTERNSHIP_PRIVATE_DIR . '/mail_credentials.php'
);

define(
    'RECAPTCHA_CONFIG_FILE',
    INTERNSHIP_PRIVATE_DIR . '/recaptcha.php'
);

define(
    'QR_SECRET_FILE',
    INTERNSHIP_PRIVATE_DIR . '/internship_qr_secret.key'
);