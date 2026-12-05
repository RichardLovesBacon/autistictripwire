#!/bin/sh
# Simple scheduler: account_update every 3 minutes, system_activity at the top of each hour.
cd /opt/app
last_hour=""
while true; do
    php account_update.cron.php || echo "account_update failed"
    hour=$(date -u +%Y%m%d%H)
    if [ "$hour" != "$last_hour" ]; then
        php system_activity.cron.php || echo "system_activity failed"
        last_hour="$hour"
    fi
    sleep 180
done
