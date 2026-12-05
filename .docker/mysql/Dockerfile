# MySQL 5.7 rather than 8: the code uses `groups` (reserved in MySQL 8) as an unquoted table name.
FROM mysql:5.7

COPY .docker/mysql/my.cnf /etc/mysql/conf.d/tripwire.cnf
COPY .docker/mysql/tripwire.sql /docker-entrypoint-initdb.d/01-tripwire.sql
COPY .docker/mysql/02-sde-database.sh /docker-entrypoint-initdb.d/02-sde-database.sh

# Strip Windows line endings (a CRLF checkout breaks the init script) and make the
# config file non-world-writable so mysqld does not ignore it.
RUN sed -i 's/\r$//' /etc/mysql/conf.d/tripwire.cnf /docker-entrypoint-initdb.d/* \
 && chmod 644 /etc/mysql/conf.d/tripwire.cnf /docker-entrypoint-initdb.d/*
