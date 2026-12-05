#!/bin/sh
# Downloads the Fuzzwork MySQL dump of the EVE static data export and imports it into $EVE_DUMP.
# Run once with: docker compose --profile setup run --rm sde-import
set -e
URL="${SDE_URL:-https://www.fuzzwork.co.uk/dump/mysql-latest.tar.bz2}"
DB="${EVE_DUMP:-eve_sde}"
apk add --no-cache -q curl bzip2 tar mariadb-client >/dev/null
cd /sde

if [ ! -f mysql-latest.tar.bz2 ] || [ "$1" = "--refresh" ]; then
    echo "Downloading $URL ..."
    curl -fL -o mysql-latest.tar.bz2 "$URL"
fi

rm -rf extract && mkdir extract
echo "Extracting ..."
tar -xjf mysql-latest.tar.bz2 -C extract
SQL_FILE=$(find extract -name '*.sql' | head -n 1)
if [ -z "$SQL_FILE" ]; then
    echo "No .sql file found in the download" >&2
    exit 1
fi

echo "Importing $SQL_FILE into $DB (this takes a few minutes) ..."
mysql --skip-ssl -h mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS \`$DB\`"
mysql --skip-ssl -h mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$DB" < "$SQL_FILE"
rm -rf extract
echo "Done. Tables in $DB:"
mysql --skip-ssl -h mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$DB'"
