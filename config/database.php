<?php

require_once __DIR__ . '/private_config.php';

$credentials = require DATABASE_CREDENTIALS_FILE;

$host = $credentials['host'];
$dbname = $credentials['dbname'];
$username = $credentials['username'];
$password = $credentials['password'];

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit("Database connection failed.");
}