#!/bin/bash
# Creates the empty EVE static data database and lets the Tripwire user read it.
set -e
mysql -uroot -p"$MYSQL_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS \`${EVE_DUMP:-eve_sde}\`;
GRANT ALL PRIVILEGES ON \`${EVE_DUMP:-eve_sde}\`.* TO '${MYSQL_USER}'@'%';
FLUSH PRIVILEGES;
SQL
