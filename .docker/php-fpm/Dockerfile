# PHP 7.4 is the version this code was written against.
FROM php:7.4-fpm

RUN docker-php-ext-install pdo_mysql \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY .docker/php-fpm/tripwire.ini $PHP_INI_DIR/conf.d/tripwire.ini
COPY .docker/php-fpm/entrypoint.sh /usr/local/bin/tripwire-entrypoint

WORKDIR /opt/app
ENTRYPOINT ["sh", "/usr/local/bin/tripwire-entrypoint"]
CMD ["php-fpm"]
