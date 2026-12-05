<?php

$dbHost = getenv('DB_HOST') ?: 'localhost';
$dbName = getenv('DB_NAME') ?: 'tripwire';
$dbUser = getenv('MYSQL_USER') ?: 'username';
$dbPass = getenv('MYSQL_PASSWORD') ?: 'password';

try {
    $mysql = new PDO(
        'mysql:host=' . $dbHost . ';dbname=' . $dbName . ';charset=utf8',
        $dbUser,
        $dbPass,
        Array(
            PDO::ATTR_PERSISTENT     => true
        )
    );
} catch (PDOException $error) {
    error_log($error->getMessage());
}
