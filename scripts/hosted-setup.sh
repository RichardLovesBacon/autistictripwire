#!/usr/bin/env bash
# Writes .env for a hosted Tripwire (docker-compose.hosted.yml), with random
# database passwords. Run from anywhere: ./scripts/hosted-setup.sh
# On Windows run it from Git Bash. See HOSTING.md for the whole walkthrough.
set -euo pipefail

cd "$(dirname "$0")/.."

if [ -f .env ]; then
  echo "A .env file already exists here. It holds your database passwords;"
  echo "if the database already has data, changing them locks the app out."
  read -r -p "Replace it anyway? (type yes) " answer
  [ "$answer" = "yes" ] || { echo "Left .env alone."; exit 0; }
  cp .env ".env.backup.$(date +%Y%m%d%H%M%S)"
  echo "Saved the old one as .env.backup.*"
fi

random_password() {
  # Letters and digits only: safe in .env, YAML and shell without quoting.
  LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 32 || true
}

ask() { # ask VAR "Question" [default]
  local reply
  if [ -n "${3:-}" ]; then
    read -r -p "$2 [$3]: " reply
    reply="${reply:-$3}"
  else
    reply=""
    while [ -z "$reply" ]; do read -r -p "$2: " reply; done
  fi
  printf -v "$1" '%s' "$reply"
}

echo
echo "How will people reach your Tripwire?"
echo "  1) Cloudflare Tunnel - you own a domain on Cloudflare. No router changes. (recommended)"
echo "  2) Tailscale Funnel  - free https://<name>.<tailnet>.ts.net address. No domain, no router changes."
echo "  3) Caddy             - you own a domain and can forward ports 80 and 443 to this machine."
ask choice "Pick 1, 2 or 3" "1"

TUNNEL_TOKEN=""; TS_KEY=""; TS_NAME="tripwire"
case "$choice" in
  1) PROFILE=tunnel
     ask DOMAIN "Address people will use, e.g. tripwire.example.com"
     ask TUNNEL_TOKEN "Cloudflare tunnel token (the long string after --token)" ;;
  2) PROFILE=tailscale
     ask TS_NAME "Machine name in Tailscale" "tripwire"
     ask DOMAIN "Full address: ${TS_NAME}.<your-tailnet>.ts.net (tailnet name is in the Tailscale admin DNS page)"
     ask TS_KEY "Tailscale auth key (tskey-auth-...)" ;;
  3) PROFILE=caddy
     ask DOMAIN "Address people will use, e.g. tripwire.example.com" ;;
  *) echo "Please run again and pick 1, 2 or 3."; exit 1 ;;
esac
DOMAIN="${DOMAIN#https://}"; DOMAIN="${DOMAIN#http://}"; DOMAIN="${DOMAIN%%/*}"

echo
echo "Create an EVE application at https://developers.eveonline.com/applications"
echo "  Callback URL: https://${DOMAIN}/index.php?mode=sso"
echo "  Scopes (all of them; HOSTING.md step 4 says what each is for):"
for scope in esi-location.read_location.v1 esi-location.read_ship_type.v1 \
    esi-location.read_online.v1 esi-ui.open_window.v1 esi-ui.write_waypoint.v1 \
    esi-search.search_structures.v1 esi-characters.read_corporation_roles.v1 \
    esi-characters.read_titles.v1 esi-corporations.read_structures.v1 \
    esi-characters.read_notifications.v1 esi-fleets.read_fleet.v1 \
    esi-fleets.write_fleet.v1 esi-assets.read_assets.v1; do
  echo "    $scope"
done
ask SSO_CLIENT "EVE application Client ID"
ask SSO_SECRET "EVE application Secret Key"
ask CONTACT "Your contact for CCP/zKillboard (character name, Discord or email)"

umask 077
cat > .env <<ENV
# Written by scripts/hosted-setup.sh on $(date -u +%Y-%m-%d). See .env.hosted.example.
COMPOSE_FILE=docker-compose.hosted.yml
COMPOSE_PROFILES=${PROFILE}
TRIPWIRE_DOMAIN=${DOMAIN}
APP_NAME=Tripwire

MYSQL_ROOT_PASSWORD=$(random_password)
MYSQL_USER=tripwire
MYSQL_PASSWORD=$(random_password)

EVE_SSO_CLIENT=${SSO_CLIENT}
EVE_SSO_SECRET=${SSO_SECRET}
ENABLE_SEARCH_SCOPE=true
ENABLE_STRUCTURE_SCOPES=true
ENABLE_FLEET_SCOPES=true
ENABLE_ASSET_SCOPE=true
USER_AGENT=Tripwire (${DOMAIN}) - ${CONTACT}

CLOUDFLARE_TUNNEL_TOKEN=${TUNNEL_TOKEN}
TS_AUTHKEY=${TS_KEY}
TS_HOSTNAME=${TS_NAME}

BACKUP_KEEP_DAYS=14
LOCAL_PORT=8080
KILLFEED_KEEP_HOURS=24
SDE_AUTO_REFRESH=true
ENV

echo
echo "Wrote .env (readable only by you). Keep a copy somewhere safe: without"
echo "MYSQL_ROOT_PASSWORD you cannot restore a backup."
echo
echo "Next:"
echo "  docker compose up -d --build"
echo "  docker compose logs -f migrate php-fpm     (Ctrl-C to stop watching)"
echo "Then open https://${DOMAIN}"
