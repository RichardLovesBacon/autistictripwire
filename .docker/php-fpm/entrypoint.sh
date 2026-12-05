#!/bin/sh
# First run: create config.php and db.inc.php from the examples. Both read their values from .env.
cd /opt/app
[ -f config.php ] || cp config.example.php config.php
[ -f db.inc.php ] || cp db.inc.example.php db.inc.php
# PHP-FPM hides environment variables from scripts unless told otherwise.
if [ "$1" = "php-fpm" ]; then
    sed -i 's/^;\?clear_env = .*/clear_env = no/' /usr/local/etc/php-fpm.d/www.conf
fi
exec docker-php-entrypoint "$@"
