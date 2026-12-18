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
and WSL (Windows Subsystem for Linux):

1. Open PowerShell as administrator and run `wsl --install`. Restart when it
   asks, then open the **Ubuntu** app from the Start menu and pick a Linux
   username and password.
2. In Docker Desktop open **Settings → Resources → WSL integration** and turn
   it on for **Ubuntu**. Click **Apply & restart**.
3. In Docker Desktop's settings turn on **Start Docker Desktop when you sign
   in**, and in Windows set **Sleep** to **Never**.
4. Run every command below in the **Ubuntu** window (or type `wsl` in
   PowerShell to get there). Check it with `docker compose version`.

**Keep the code inside WSL, not on the C: drive.** Clone it from the Ubuntu
window into your Linux home folder (`~`), as step 2 does. If the folder is
under `C:\` (in WSL that's `/mnt/c/...`), Docker has to copy every file across
from Windows on each build, and the build seems to hang for many minutes at a
line like `Image tripwire-local-nginx Building`. If that's already happened,
press Ctrl-C, clone again in `~`, and copy your `.env` across, for example
`cp /mnt/c/Users/YOU/tripwire/.env ~/tripwire/`. From then on, run `git pull`
and every `docker compose` command from `~/tripwire` in WSL. In Windows
Explorer the folder is at `\\wsl$\Ubuntu\home\<you>\tripwire` if you need it.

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
3. Add these scopes. Add all of them, even for features you don't plan to
   use yet: the setup script turns every feature on, and EVE refuses the login
   if Tripwire asks for a scope the application doesn't have.

   ```
   esi-location.read_location.v1
   esi-location.read_ship_type.v1
   esi-location.read_online.v1
   esi-ui.open_window.v1
   esi-ui.write_waypoint.v1
   esi-search.search_structures.v1
   esi-characters.read_corporation_roles.v1
   esi-characters.read_titles.v1
   esi-corporations.read_structures.v1
   esi-characters.read_notifications.v1
   esi-fleets.read_fleet.v1
   esi-fleets.write_fleet.v1
   esi-assets.read_assets.v1
   ```

   What each one is for, and the `.env` switch that makes Tripwire ask for it
   (see [Settings in .env](#settings-in-env)):

   | Scope | Used for | Switch |
   |---|---|---|
   | `esi-location.read_location.v1`, `esi-location.read_ship_type.v1`, `esi-location.read_online.v1` | Tracking: where each character is and what it flies, wormhole jump logging | Always on |
   | `esi-ui.open_window.v1`, `esi-ui.write_waypoint.v1` | Show Info and Set Destination from Tripwire, the Route panel's **Set waypoints** | Always on |
   | `esi-search.search_structures.v1` | Searching EVE for characters, corps and alliances to add to a mask. Asked for when someone logs in to Tripwire | `ENABLE_SEARCH_SCOPE` |
   | `esi-characters.read_corporation_roles.v1`, `esi-characters.read_titles.v1` | Checking a CEO or director's roles when they register a corporation account | Always on, asked only then |
   | `esi-corporations.read_structures.v1`, `esi-characters.read_notifications.v1` | Structures panel: timers, attack alerts, fuel | `ENABLE_STRUCTURE_SCOPES` |
   | `esi-fleets.read_fleet.v1`, `esi-fleets.write_fleet.v1` | Fleet panel: roster, fleet members on the chain map, doctrine check, **Build fleet**; the rolling planner's pilots | `ENABLE_FLEET_SCOPES` |
   | `esi-assets.read_assets.v1` | Wormhole rolling: whether a ship has a prop mod or Higgs Anchor fitted, shared with fleet mates on the mask | `ENABLE_ASSET_SCOPE` |

4. Keep the page open. You need its **Client ID** and **Secret Key** next.

Each hosted Tripwire needs its own EVE application, because the callback URL
has to match its address.

## 5. Run the setup script

```bash
./scripts/hosted-setup.sh
```

It asks which option you picked, your address, the token or key from step 3,
and your EVE Client ID and Secret. It then writes a `.env` file with long
random database passwords and every feature switched on (see
[Settings in .env](#settings-in-env)). **Back up `.env` somewhere safe**, such as a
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

## 7. Show your corp around

Send everyone the address and the [user guide](USER-GUIDE.md). It covers
logging in, adding characters, and how to use each panel: the chain map,
Intel, the Route planner, Fleet, Structures and wormhole rolling.

## Another way: the local stack behind Tailscale Funnel

If you already run Tripwire on the computer with `docker-compose.local.yml`
(the README's local setup) and just want friends to reach it, you can put
Tailscale Funnel in front of it instead of moving to the hosted stack. This is
quicker, but the local stack has no nightly backups and doesn't apply database
updates on its own, so the hosted stack above is the better long-term home.

1. **Get the local stack running.** On Windows, clone inside WSL as described
   in [step 1](#1-install-docker-and-git). Copy `.env.local.example` to `.env`
   and fill in your EVE Client ID and Secret. You don't need to create
   `config.php`: on first start it's copied from
   `.docker/local/config.local.php`, which reads its settings from `.env`.
   Start it with `docker compose -f docker-compose.local.yml up -d --build`
   and check `http://localhost` opens on the computer.
2. **Install Tailscale on the computer itself** from
   [tailscale.com/download](https://tailscale.com/download) (on Windows, the
   normal Windows app) and sign in. In the admin console under **DNS**, make
   sure **MagicDNS** and **HTTPS Certificates** are on.
3. **Open the funnel.** In a terminal on that computer (PowerShell on
   Windows), run:

   ```
   tailscale funnel --bg 80
   ```

   If Funnel isn't enabled for your tailnet yet, it prints a link: open it
   and approve. (Or add the `funnel` node attribute in **Access controls**, as
   Tailscale's [Funnel docs](https://tailscale.com/kb/1223/funnel) describe.)
   It then prints your address, like `https://nuc.tail1234.ts.net`.
   `tailscale funnel status` shows it again later. `--bg` keeps it running
   after you close the window and across restarts.
4. **Tell Tripwire its address.** Edit `.env` (`nano .env` in WSL) and set
   both of these, using your own address:

   ```
   EVE_SSO_REDIRECT=https://nuc.tail1234.ts.net/index.php?mode=sso
   CDN_DOMAIN=nuc.tail1234.ts.net
   ```

   `CDN_DOMAIN` is the address the pages load their CSS, scripts and images
   from. It defaults to `localhost`, which works on the computer itself, but
   anyone else sees an unstyled page and `ERR_CONNECTION_REFUSED` errors for
   `localhost/css/...` in the browser console.
5. **Match the EVE application.** At
   <https://developers.eveonline.com/applications>, edit your application and
   set its **Callback URL** to exactly the same
   `https://.../index.php?mode=sso` address.
6. **Restart so the containers read `.env` again:**

   ```bash
   docker compose -f docker-compose.local.yml up -d --force-recreate
   ```

   If this `config.php` was ever edited by hand or came from an older version,
   delete it first (`rm config.php`) so it's created fresh from `.env`.
7. **Test from outside.** On a phone with Wi-Fi off, open the `ts.net`
   address and log in with EVE. If login fails, the two callback addresses
   almost always differ by a character.

For this setup, use `docker compose -f docker-compose.local.yml` wherever the
commands below say `docker compose`.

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

## Settings in .env

Every setting lives in `.env` in the `tripwire` folder. The setup script
writes it; `.env.hosted.example` has the same list with comments. After you
change anything, run `docker compose up -d` so the containers pick it up.

| Setting | What it does | Default |
|---|---|---|
| `COMPOSE_FILE` | Makes plain `docker compose` use the hosted stack. Leave it alone | `docker-compose.hosted.yml` |
| `COMPOSE_PROFILES` | Your way in: `tunnel`, `tailscale` or `caddy` | `tunnel` |
| `TRIPWIRE_DOMAIN` | Your address, without `https://` | (required) |
| `APP_NAME` | The name shown in the browser tab | `Tripwire` |
| `MYSQL_ROOT_PASSWORD`, `MYSQL_USER`, `MYSQL_PASSWORD` | Database logins. Never change them after the first start | (generated) |
| `EVE_SSO_CLIENT`, `EVE_SSO_SECRET` | Your EVE application's Client ID and Secret Key | (required) |
| `ENABLE_SEARCH_SCOPE` | Asks for `esi-search.search_structures.v1` at login, for EVE search in the mask settings | `true` |
| `ENABLE_STRUCTURE_SCOPES` | Asks for the two structure scopes: the Structures panel | `true` from the setup script, `false` if missing |
| `ENABLE_FLEET_SCOPES` | Asks for the two fleet scopes: the Fleet panel | `true` from the setup script, `false` if missing |
| `ENABLE_ASSET_SCOPE` | Asks for `esi-assets.read_assets.v1`: fit detection for wormhole rolling | `true` from the setup script, `false` if missing |
| `USER_AGENT` | Contact details sent to ESI and zKillboard | (required) |
| `CLOUDFLARE_TUNNEL_TOKEN` | Option A only | |
| `TS_AUTHKEY`, `TS_HOSTNAME` | Option B only | `tripwire` |
| `BACKUP_KEEP_DAYS` | Days of nightly backups kept in `backups/` | `14` |
| `LOCAL_PORT` | Port for quick checks on the computer itself | `8080` |
| `KILLFEED_KEEP_HOURS` | Hours of live kills kept for the map and Route panel | `24` |
| `SDE_AUTO_REFRESH` | Daily universe data refresh from CCP | `true` |
| `INTEL_NOMADS` | Alliance or corp IDs (comma-separated) of nomad / hunting groups, which count for less when structure intel guesses who lives in a hole. Setting it replaces the default | WiNGSPAN (`99006319,98330748`) |

Turn an `ENABLE_..._SCOPE(S)` switch on only once the EVE application has the
matching scopes (step 4). Otherwise EVE refuses every **Add character**.

**About `config.php`.** The hosted stack doesn't read a `config.php` file: it
builds the settings from `.env` on every start, and a `config.php` left in the
folder is ignored. You only meet `config.php` if this computer once ran the
local stack (`docker-compose.local.yml`) or a manual install. That file is
written once and never updated, so it is missing the newer switches. Either
add the matching lines by hand:

```php
define('ENABLE_STRUCTURE_SCOPES', true);
define('ENABLE_FLEET_SCOPES', true);
define('ENABLE_ASSET_SCOPE', true);
```

or delete `config.php` and restart, so it is created again from `.env`.

## Turning on new features after an update

The Structures panel, the Fleet panel and fit detection each need EVE scopes.
If your Tripwire was set up before one of them existed, do this once after
`git pull && docker compose up -d --build`:

1. **EVE application.** Open it at
   <https://developers.eveonline.com/applications>, choose to update it, and
   tick any scope from the list in step 4 that it doesn't have yet. Save.
2. **`.env`.** Make sure these lines are there and set to `true` (add any that
   are missing):

   ```
   ENABLE_STRUCTURE_SCOPES=true
   ENABLE_FLEET_SCOPES=true
   ENABLE_ASSET_SCOPE=true
   ```

3. **Restart:** `docker compose up -d`. The database tables these features
   need are created by the `migrate` step on its own.
4. **Everyone re-adds their characters.** A character's EVE login only carries
   the scopes that were asked for when it was added, so turning a switch on
   does nothing for characters already in Tripwire. Each member opens
   **Settings** (the gear, top right) → **Account Settings**, presses
   **Add character**, and logs in with the same character again, approving the
   new list on EVE's page. That replaces the character's old login, so there
   is no need to remove it first. They repeat it for each character. The
   [user guide](USER-GUIDE.md#adding-your-characters) has the same steps for
   them.

Until a character is re-added, the panels say so: the Structures footer lists
characters missing a scope, the Fleet panel says the boss has no fleet write
scope, and a Tracking card says "Fit not read".

The same applies whenever you change scopes later: change the EVE
application first, then `.env`, restart, and re-add characters.

## Structure timers

The Structures panel shows your corps' structure timers, attack alerts, fuel
and services to everyone on the mask (details in the
[README](README.md#structure-timers)). It needs the two structure scopes and
`ENABLE_STRUCTURE_SCOPES=true` (see
[Turning on new features](#turning-on-new-features-after-an-update)).

A corp is covered once someone re-adds a character that holds the
**Station Manager** or **Director** role in game. Without the role, only that
character's notifications are read. One character with roles per corp is
enough; for an alliance, one per member corp.

The `cron` container runs `structures.cron.php` every 3 minutes. Check it
with `docker compose logs cron | grep -i structures`. The panel's footer says
which characters are being read, and why any are not.

## Fleet management

The Fleet panel shows every fleet a tracked boss character is running to
everyone on the mask and marks fleet members on the chain map. For the fleet
a member is bossing themselves, it also counts the fleet by role and hull,
checks it against a doctrine, and builds fleets from shared templates; other
fleets on the mask are view only (details in the
[README](README.md#fleet-management)). It needs the
two fleet scopes and `ENABLE_FLEET_SCOPES=true` (see
[Turning on new features](#turning-on-new-features-after-an-update)). Only the
characters that boss fleets need re-adding.

There is no cron job: the boss's own Tripwire tab reads the fleet while it is
open. Templates and the last roster are kept in the database, so they are in
your backups.

## Wormhole rolling and fit detection

Tripwire logs every jump a tracked character makes through a mapped hole,
shows how much of the hole's mass is used on the chain map, and plans who
jumps hot or cold to close it, with a Rolling HUD to keep open while rolling
(details in the [README](README.md#rolling-wormholes-and-mass)). That part
needs nothing set up. The plan uses the pilots in the fleet the member is
bossing, so it needs the fleet scopes too (see [Fleet management](#fleet-management)).

Fit detection is optional. With the assets scope and
`ENABLE_ASSET_SCOPE=true`, Tripwire reads each tracked character's current
ship fit to tick the Higgs Anchor toggle and use the prop mod's real mass.
Members re-add their characters to turn it on. Without it, they set
**Higgs** by hand and prop mods are counted as a 100MN (500MN on capitals).
ESI caches assets for up to an hour, so a fresh refit can take a while to
show.

Each fit read, and each member's Higgs and jumping-hot settings, are shared
with the mask they have open, so a fleet boss on another account plans their
ship correctly. The fits are kept in the `character_fits` table, which the
`migrate` step creates. Its `entanglers` column comes from a later update and
is added the same way on the next start.

The fit read also counts Zero-Point Mass Entanglers, so a HIC fitted with them
is planned as the **threader**: kept out of the waves until the hole is
critical, then sent out with the entanglers on and home with them off so the
hole closes on its return. Ship roles (battleship, hauler, threader) come
from the ship groups in the universe data, so they need the daily universe
data refresh working (see [Universe data updates](#universe-data-updates)).

## Layout and look

The default layout fits every panel on screen, and each member can hide,
show, move and resize panels or reset to the default from the
**Customize layout** button. The background is a plain dark gradient (a soft
grey one in the light theme); a member who wants a picture sets one in
**Settings**. All of this is kept per member, so there is nothing to set up.
After an update that changes the default layout, a member's old saved layout
is replaced once by the new default.

## Live kill feed

The `killfeed` container reads zKillboard's live kill stream into the
database for the chain map's ☠ kill counts, alerts and new-kill flash (green
for the mask's own kills, red for others) and the Route panel's camp
check. A kill in the chain also pops a red alert that stays up for an hour or
until it's clicked (details in the [README](README.md#live-kill-feed)). It starts with the
stack; there is nothing to configure. It keeps 24 hours of kills; set
`KILLFEED_KEEP_HOURS` in `.env` to change that. Check it with
`docker compose logs killfeed`: every 10 minutes it
logs how many kills it stored.

## Map and pilot intel

Sovereignty, sov fights, incursions and raidable skyhooks on the chain map,
war targets and pilot history in Intel, structure owners and corp/alliance
cards from zKillboard killmails, and corp member lists from EVE Who all come
from public data, so there's nothing to set up (details in the
[README](README.md#where-the-intel-comes-from)). The `cron` container
refreshes the list of running wars every hour. Check it with
`docker compose logs cron | grep wars`.

When a structure's owner looks like a holding corp, Intel guesses who really
lives there from the system's killmails, the corp's CEO history and where the
active groups' kills are. Known nomad groups count for less. WiNGSPAN is
listed by default; set `INTEL_NOMADS` in `.env` to list others (see
[Settings in .env](#settings-in-env)). Each structure lookup makes a few
extra cached calls to ESI and zKillboard for this.

## Universe data updates

Once a day the `cron` container checks CCP's Static Data Export for new
systems, regions, stargates and ships, and updates `public/js/combine.js` when
anything changed (details in the
[README](README.md#universe-data-from-the-sde)). Nothing to set up: the
`migrate` step gives that one file to the web server user on every start so
the job can write it. Check it with
`docker compose logs cron | grep sde`. Most days
it logs `no SDE tables changed`.

To see what the next update would change without writing anything:

```bash
docker compose exec -u www-data cron php sde.cron.php --dry-run --force
```

To stop the updates, set `SDE_AUTO_REFRESH=false` in `.env` and run
`docker compose up -d`.

If the log said `build looks wrong (only 0 systems)` on every run before
December 2026, that was CCP changing their export format. Tripwire reads both
formats now, and the first run after updating fills in what was missed.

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
- **No ☠ kill counts on the map, or the Route panel says the live feed is
  down.** Run `docker compose logs killfeed`. It should log stored kills every
  10 minutes.
- **The universe data update logs `cannot write`.** The `migrate` step didn't
  get to hand `public/js/combine.js` to the web server user. Run
  `docker compose up -d` again and check `docker compose logs migrate`.
- **The page loads without its styling, and the browser console shows
  `ERR_CONNECTION_REFUSED` for `localhost/css/...` and `localhost/js/...`.**
  This is the local stack with `CDN_DOMAIN` still at its default of
  `localhost`. Set `CDN_DOMAIN` in `.env` to your address without `https://`
  and run `docker compose -f docker-compose.local.yml up -d --force-recreate`.
  See [the local stack behind Tailscale Funnel](#another-way-the-local-stack-behind-tailscale-funnel).
- **On Windows, the build sits at `Building` for ages.** The code is on the C:
  drive. Clone it inside WSL instead, as in
  [step 1](#1-install-docker-and-git).
- **Start completely fresh (deletes all data):** `docker compose down -v`.
