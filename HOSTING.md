# Hosting Tripwire for your group

This guide gets a shared Tripwire running on a small always-on computer (an
Intel NUC, an old PC, a mini PC or a cheap VPS) so you and your friends can all
use it at `https://your-address`. You don't need to know Docker or Linux, but
expect to type a few commands. Plan on about an hour the first time.

If you only want Tripwire on your own PC, use the much simpler
`docker-compose.local.yml` setup in the [README](README.md) instead.

## What you need

- **The computer.** 2 GB of RAM and 10 GB of free disk is plenty. It needs to
  stay on, so turn off sleep. Linux (Ubuntu Server or Debian) is the smoothest;
  Windows 10/11 works too.
- **An EVE developer application.** It's free. You'll create it in step 3.
- **A web address with HTTPS.** EVE's login only sends players back to the
  exact address registered on your EVE application, and browsers need HTTPS.
  Pick one of these three ways in:

| Option | Cost | Router changes | Address looks like | Pick it when |
|---|---|---|---|---|
| **Cloudflare Tunnel** (recommended) | A domain, about $10 a year | None | `tripwire.yourdomain.com` | You want a normal address, and don't want to open ports or show your home IP |
| **Tailscale Funnel** | Free | None | `tripwire.tail1234.ts.net` | You don't want to buy a domain |
| **Caddy** | A domain (or a free DuckDNS name) | Forward ports 80 and 443 | `tripwire.yourdomain.com` | You're comfortable with port forwarding, or you're on a VPS |

All three give you real HTTPS certificates automatically.

## 1. Install Docker and Git

**Linux (Ubuntu/Debian):**

```bash
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker $USER
sudo apt-get install -y git
```

Log out and back in so the `docker` group takes effect, then check it with
`docker compose version`. Docker starts at boot on its own.

**Windows:** install [Docker Desktop](https://www.docker.com/products/docker-desktop/)
and [Git for Windows](https://git-scm.com/download/win). In Docker Desktop's
settings turn on **Start Docker Desktop when you sign in**, and in Windows set
**Sleep** to **Never**. Run every command below in **Git Bash**, which comes
with Git for Windows.

## 2. Get the code

```bash
git clone https://github.com/RichardLovesBacon/autistictripwire.git tripwire
cd tripwire
```

## 3. Set up your way in

Do just the section for the option you picked. Each one ends with the address
your Tripwire will live at. Write it down: you'll need it in the next steps.

### Option A: Cloudflare Tunnel

1. Buy a domain, or move one you own, to [Cloudflare](https://dash.cloudflare.com)
   (the free plan is fine).
2. In the Cloudflare dashboard open **Zero Trust**, then **Networks → Tunnels**,
   and choose **Create a tunnel**. Pick **Cloudflared**, and name it `tripwire`.
3. On the install screen choose **Docker**. You'll see a command ending in
   `--token eyJ...`. Copy just the long token after `--token`. You don't need
   to run the command, because this stack runs cloudflared for you.
4. On the next screen add a public hostname (Cloudflare may call it a
   *published application route*):
   - **Subdomain:** `tripwire`, **Domain:** your domain
   - **Service type:** `HTTP`, **URL:** `nginx:80`
5. Your address is `tripwire.yourdomain.com`.

### Option B: Tailscale Funnel

1. Make a free account at [tailscale.com](https://tailscale.com).
2. In the admin console open **DNS**. Make sure **MagicDNS** is on, then turn
   on **HTTPS Certificates**. Note your tailnet name shown there (something
   like `tail1234.ts.net`).
3. Open **Settings → Keys → Generate auth key** and copy the `tskey-auth-...`
   key.
4. Your address is `tripwire.tail1234.ts.net`, with your own tailnet name.

New tailnets allow Funnel by default. If yours says Funnel isn't permitted,
add the `funnel` attribute in **Access controls** as Tailscale's
[Funnel docs](https://tailscale.com/kb/1223/funnel) describe. After the first
start, open **Machines**, find `tripwire`, and choose **Disable key expiry** so
it doesn't drop off in six months.

### Option C: Caddy (port forwarding)

1. Point your domain's DNS **A record** at your home's public IP. If your IP
   changes, a free [DuckDNS](https://www.duckdns.org) name works too.
2. In your router, forward TCP ports **80** and **443** to this computer's LAN
   IP. Give the computer a fixed LAN IP (a DHCP reservation) so the forward
   keeps working.
3. Your address is your domain, such as `tripwire.yourdomain.com`.

## 4. Create the EVE application

1. Go to <https://developers.eveonline.com/applications> and create an
   application with **Authentication & API Access**.
2. **Callback URL:** `https://YOUR-ADDRESS/index.php?mode=sso`, matching it
   exactly.
3. Add these scopes:

   ```
   esi-location.read_location.v1
   esi-location.read_ship_type.v1
   esi-ui.open_window.v1
   esi-ui.write_waypoint.v1
   esi-characters.read_corporation_roles.v1
   esi-location.read_online.v1
   esi-characters.read_titles.v1
   esi-search.search_structures.v1
   esi-corporations.read_structures.v1
   esi-characters.read_notifications.v1
   esi-fleets.read_fleet.v1
   esi-fleets.write_fleet.v1
   esi-assets.read_assets.v1
   ```

   The two structure scopes feed the Structures panel (see
   [Structure timers](#structure-timers)), and the two fleet scopes the Fleet
   panel (see [Fleet management](#fleet-management)). The assets scope lets the
   wormhole rolling tools see whether a ship has a prop mod or Higgs Anchor fitted.

4. Keep the page open. You need its **Client ID** and **Secret Key** next.

Each hosted Tripwire needs its own EVE application, because the callback URL
has to match its address.

## 5. Run the setup script

```bash
./scripts/hosted-setup.sh
```

It asks which option you picked, your address, the token or key from step 3,
and your EVE Client ID and Secret. It then writes a `.env` file with long
random database passwords. **Back up `.env` somewhere safe**, such as a
password manager. It holds every secret for your install, and you need it to
restore a backup.

If you'd rather fill it in by hand, copy `.env.hosted.example` to `.env` and
follow the comments.

## 6. Start it

```bash
docker compose up -d --build
```

The first start takes a few minutes while images build and the database is
created. Watch it with:

```bash
docker compose logs -f migrate php-fpm
```

When you see `migrate: database is up to date`, press Ctrl-C and open your
address in a browser. Log in with EVE and you're running. Share the address
with your friends. Everyone logs in with their own EVE character, and masks
control who sees which signatures.

Quick check from the computer itself: `curl -I http://localhost:8080` should
answer `200 OK`.

## Everyday commands

Run these in the `tripwire` folder.

| What | Command |
|---|---|
| See what's running | `docker compose ps` |
| Watch the logs | `docker compose logs -f` |
| Stop | `docker compose down` (your data is kept) |
| Start again | `docker compose up -d` |
| **Update to the latest version** | `git pull && docker compose up -d --build` |

Updates apply any database changes on their own before the site comes back
(the `migrate` step). Take a backup first if you're nervous.

If `git pull` stops with "your local changes to public/js/combine.js would be
overwritten", that's the daily universe data refresh (see below). Run
`git checkout public/js/combine.js`, pull again, and the next refresh
redoes it.

## Backups

A backup of the database is written every night to the `backups/` folder, and
the last 14 days are kept (`BACKUP_KEEP_DAYS` in `.env`). **Copy that folder
somewhere else now and then**, such as a USB stick or cloud storage, because a
backup on the same disk won't survive the disk dying.

Back up right now:

```bash
docker compose exec backup sh -c 'mysqldump -h mysql -uroot --single-transaction --routines --events --triggers --databases tripwire_database | gzip > /backups/manual-$(date +%Y%m%d-%H%M).sql.gz'
```

Restore a backup (this replaces the current data):

```bash
gunzip -c backups/tripwire-YYYYMMDD-HHMM.sql.gz | docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"'
```

To move to a new computer, set it up with steps 1, 2 and 6, using a copy of
your old `.env`, then restore your latest backup.

## Structure timers

The Structures panel shows your corps' structure timers, attack alerts, fuel
and services to everyone on the mask (details in the
[README](README.md#structure-timers)). On a hosted Tripwire:

1. The EVE application needs `esi-corporations.read_structures.v1` and
   `esi-characters.read_notifications.v1` (step 4).
2. `.env` needs `ENABLE_STRUCTURE_SCOPES=true`. The setup script writes it for
   new installs. On an older install, add the line, then run
   `docker compose -f docker-compose.hosted.yml up -d` so the containers pick
   it up.
3. Each member who wants their corp covered removes their character under
   Characters, then adds it again, approving the new scopes. It must hold the
   **Station Manager** or **Director** role in game for the structure list;
   without the role, only notifications are read. One character with roles per
   corp is enough; for an alliance, one per member corp.

The `cron` container runs `structures.cron.php` every 3 minutes. Check it
with `docker compose -f docker-compose.hosted.yml logs cron | grep -i structures`.
The panel's footer says which characters are being read, and why any are not.

## Fleet management

The Fleet panel shows the fleet a tracked boss character is running to
everyone on the mask, marks fleet members on the chain map, and builds fleets
from shared templates (details in the [README](README.md#fleet-management)).
On a hosted Tripwire:

1. The EVE application needs `esi-fleets.read_fleet.v1` and
   `esi-fleets.write_fleet.v1` (step 4).
2. `.env` needs `ENABLE_FLEET_SCOPES=true`. The setup script writes it for new
   installs. On an older install, add the line, then run
   `docker compose -f docker-compose.hosted.yml up -d` so the containers pick
   it up.
3. Each member who bosses fleets removes their character under Characters,
   then adds it again, approving the new scopes.

There is no cron job: the boss's own Tripwire tab reads the fleet while it is
open.

## Live kill feed

The `killfeed` container reads zKillboard's live kill stream into the
database for the chain map's kill badges and alerts and the Route panel's camp
check (details in the [README](README.md#live-kill-feed)). It starts with the
stack; there is nothing to configure. It keeps 24 hours of kills; set
`KILLFEED_KEEP_HOURS` in `.env` to change that. Check it with
`docker compose -f docker-compose.hosted.yml logs killfeed`: every 10 minutes it
logs how many kills it stored.

## Map and pilot intel

Sovereignty, sov fights, incursions and raidable skyhooks on the chain map,
war targets and pilot history in Intel, and corp member lists from EVE Who
all come from public data, so there's nothing to set up (details in the
[README](README.md#where-the-intel-comes-from)). The `cron` container
refreshes the list of running wars every hour. Check it with
`docker compose -f docker-compose.hosted.yml logs cron | grep wars`.

## Universe data updates

Once a day the `cron` container checks CCP's Static Data Export for new
systems, regions, stargates and ships, and updates `public/js/combine.js` when
anything changed (details in the
[README](README.md#universe-data-from-the-sde)). Nothing to set up: the
`migrate` step gives that one file to the web server user on every start so
the job can write it. Check it with
`docker compose -f docker-compose.hosted.yml logs cron | grep sde`. Most days
it logs `no SDE tables changed`.

To see what the next update would change without writing anything:

```bash
docker compose exec -u www-data cron php sde.cron.php --dry-run --force
```

To stop the updates, set `SDE_AUTO_REFRESH=false` in `.env` and run
`docker compose up -d`.

## Security

What this setup does for you:

- The database isn't reachable from your network or the internet. Only the
  Tripwire containers can talk to it.
- The website connects with a limited database user. The MySQL root password
  is only given to the one-off setup and update jobs and the backup job.
- Passwords are long and random, and `.env` is readable only by your login and
  never committed to git.
- With the tunnel or Tailscale, nothing on your router is opened, and your home
  IP isn't published.

What's up to you:

- Keep the computer updated (on Ubuntu, `sudo apt update && sudo apt upgrade`),
  and update Tripwire now and then.
- Don't share `.env` or post it anywhere.
- The database UI (`docker compose --profile tools up -d adminer`, then
  <http://localhost:8081>) only answers on the computer itself. Stop it when
  you're done: `docker compose stop adminer`.

## Troubleshooting

- **EVE login says the callback or redirect is wrong.** The Callback URL on
  your EVE application must be exactly `https://` + `TRIPWIRE_DOMAIN` from
  `.env` + `/index.php?mode=sso`. After editing `.env`, run
  `docker compose up -d`.
- **The site doesn't load from outside.** Run `curl -I http://localhost:8080`
  on the computer. If that works, the problem is the way in. Check
  `docker compose logs cloudflared` (or `tailscale`, or `caddy`). For Caddy,
  check the port forward and that the domain points at your current IP.
- **"Database unavailable" or nothing starts.** Run `docker compose ps` and
  `docker compose logs mysql migrate`. If you changed the passwords in `.env`
  after the first start, the database still has the old ones: put the old
  `.env` back.
- **No kill badges on the map, or the Route panel says the live feed is
  down.** Run `docker compose logs killfeed`. It should log stored kills every
  10 minutes.
- **The universe data update logs `cannot write`.** The `migrate` step didn't
  get to hand `public/js/combine.js` to the web server user. Run
  `docker compose up -d` again and check `docker compose logs migrate`.
- **Start completely fresh (deletes all data):** `docker compose down -v`.
