<?php

// Local Docker database settings, read from .env (see .env.local.example).
// Copied to the repo root as db.inc.php on first start of docker-compose.local.yml;
// mounted read-only as db.inc.php by docker-compose.hosted.yml.

try {
    $mysql = new PDO(
        'mysql:host=' . (getenv('DB_HOST') ?: 'mysql') . ';dbname=' . (getenv('DB_NAME') ?: 'tripwire_database') . ';charset=utf8',
        getenv('MYSQL_USER'),
        getenv('MYSQL_PASSWORD'),
        Array(
            PDO::ATTR_PERSISTENT     => true,
            // Fail loudly. Without this a failed query returns false and the
            // app carries on with no data, which reads as "empty" rather than
            // "broken" -- a dead database looks like a quiet one.
            PDO::ATTR_ERRMODE        => PDO::ERRMODE_EXCEPTION
            // NOTE: do not set PDO::ATTR_EMULATE_PREPARES => false here.
            // Fifteen queries in this codebase bind one named placeholder that
            // appears twice in the statement (login.php:80, refresh.php:135
            // and :228, lib.inc.php:42, masks.inc.php:23 among others).
            // Client-side emulation tolerates that; native prepares reject it
            // with "Invalid parameter number", which breaks login and the
            // refresh poll. Those queries must be rewritten first.
        )
    );
} catch (PDOException $error) {
    // Do not continue with an unset $mysql: every later query would fatal with
    // a confusing error a long way from the actual cause.
    error_log('Tripwire: database connection failed: ' . $error->getMessage());
    http_response_code(503);
    exit('Database unavailable');
}

// Connection Tripwire uses to apply its own database updates (db-update.php).
// Without it every page stops with "Tripwire's database needs to be updated,
// but no update connection is configured."
// Locally this uses MySQL root: some updates alter the scheduled events, which
// the schema import created as root, and MySQL 8 only lets a user with the
// SYSTEM_USER privilege change those. Only used while updates run.
// The hosted stack (docker-compose.hosted.yml) does not give the web server
// MYSQL_ROOT_PASSWORD at all: its one-shot `migrate` job applies the updates
// before the web server starts, so this connection is skipped there.
if (getenv('MYSQL_ROOT_PASSWORD') !== false && getenv('MYSQL_ROOT_PASSWORD') !== '') {
    try {
        $mysql_update = new PDO(
            'mysql:host=' . (getenv('DB_HOST') ?: 'mysql') . ';dbname=' . (getenv('DB_NAME') ?: 'tripwire_database') . ';charset=utf8',
            'root',
            getenv('MYSQL_ROOT_PASSWORD'),
            Array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION)
        );
    } catch (PDOException $error) {
        error_log('Tripwire: database update connection failed: ' . $error->getMessage());
    }
}
