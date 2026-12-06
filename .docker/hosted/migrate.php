<?php
// Hosted stack only: the `migrate` job in docker-compose.hosted.yml runs this
// before the web server starts. It applies db-update.php's pending database
// updates as MySQL root, so the web server itself never holds root.
//
// db-update.php runs update_database() when it is included and calls die() on
// failure, which would exit with status 0. The shutdown check below turns any
// update that did not land into a non-zero exit, so the stack stops here with
// a clear log instead of starting a web server that refuses every page.

chdir(dirname(__DIR__, 2));

if (getenv('MYSQL_ROOT_PASSWORD') === false || getenv('MYSQL_ROOT_PASSWORD') === '') {
    fwrite(STDERR, "migrate: MYSQL_ROOT_PASSWORD is not set\n");
    exit(1);
}

require 'db.inc.php';
if (!isset($mysql_update)) {
    fwrite(STDERR, "migrate: could not connect to MySQL as root\n");
    exit(1);
}

register_shutdown_function(function () {
    global $db_update_diffs;
    $version = 0;
    $state = 'cache/db-update-state.php';
    clearstatcache();
    if (file_exists($state)) {
        include $state;
    }
    $wanted = is_array($db_update_diffs ?? null) ? count($db_update_diffs) : -1;
    if ($wanted < 0 || $version < $wanted) {
        fwrite(STDERR, "migrate: database updates did not complete (at $version of $wanted). See the errors above.\n");
        exit(1);
    }
    echo "migrate: database is up to date ($version updates applied)\n";
});

require 'db-update.php';
