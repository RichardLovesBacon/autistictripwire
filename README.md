# README  

### Tripwire - EVE Online wormhole mapping web tool  
- MIT license

![Tripwire's main view: System, Signatures and Price check on the left, the chain map over Intel in the middle, Route, Fleet and Structures on the right](docs/screenshots/main-view.png)

**Hosting a shared Tripwire for your group** (on a NUC, home PC or VPS, with HTTPS, backups and a setup script): see [HOSTING.md](HOSTING.md).

**Using Tripwire** (a guide to each panel for the people you host it for): see [USER-GUIDE.md](USER-GUIDE.md).

### Setup guide for Linux  

**Requirements:**  

- PHP 8+ (php-jwt 7 needs it; the Docker image is `php:8-fpm-alpine`)
- php-mbstring must be installed
- MySQL (or some flavor of MySQL - needed because database EVENTS)
- A my.cnf MySQL config file example is located in `.docker/mysql/my.cnf`
- The `sql_mode` and `event_scheduler` my.cnf lines are important, make sure you have them in your my.cnf file & reboot MySQL
- CRON or some other scheduler to execute PHP scripts

**Setup: (Bare Metal, for docker see below)** 

- Create a `tripwire` database using the export located in `.docker/mysql/tripwire.sql`
- Upgrading an existing Tripwire database: back it up, then run `mysql --database=tripwire < tripwire_update.sql`. The script is cumulative and non-destructive (it never drops, truncates or recreates application tables) and can be re-run safely.
- You do not need an EVE dump database (SDE) to run Tripwire. The universe data in `public/js/combine.js` (systems, regions, stargates, ship masses) refreshes itself from CCP's Static Data Export over HTTP once a day; see [Universe data from the SDE](#universe-data-from-the-sde). The old route, a Fuzzwork MySQL dump (https://www.fuzzwork.co.uk/dump/) named in `config.php` as `EVE_DUMP` and `tools/json_builder.php`, is only needed if you want to rebuild `combine.js` by hand.
- Clone the Tripwire repo to where you are going to serve to the public OR manually download repo and copy files yourself
- Copy `db.inc.example.php` to `db.inc.php` - modify file per your setup
- Copy `config.example.php` to `config.php` - modify file per your setup
- Create an EVE developer application via https://developers.eveonline.com/applications
- EVE SSO `Callback URL` should be: `https://your-domain.com/index.php?mode=sso`
- Use the following scopes:
  esi-location.read_location.v1
  esi-location.read_ship_type.v1
  esi-ui.open_window.v1
  esi-ui.write_waypoint.v1
  esi-characters.read_corporation_roles.v1
  esi-location.read_online.v1
  esi-characters.read_titles.v1
  esi-search.search_structures.v1
  esi-corporations.read_structures.v1 (optional, structure timers)
  esi-characters.read_notifications.v1 (optional, structure timers)
  esi-fleets.read_fleet.v1 (optional, fleet panel)
  esi-fleets.write_fleet.v1 (optional, fleet panel)
- Settings go in the `config.php` file
- Modify your web server to serve Tripwire from the `tripwire/public` folder so the files like `config.php` and `db.inc.php` are not accessible via URL
- Set up the scheduled jobs. `crontab-tw.txt` has all of them with comments (written for Docker; drop the `docker exec -t php-fpm` part on bare metal):
  - `system_activity.cron.php` at the top of every hour: `0 * * * * php /dir/to/system_activity.cron.php`
  - `account_update.cron.php` every 3 minutes, or however often you want to check for corporation changes: `*/3 * * * * php /dir/to/account_update.cron.php`
  - `structures.cron.php` every 3 minutes, if you use [structure timers](#structure-timers): `*/3 * * * * php /dir/to/structures.cron.php`
  - `wars.cron.php` hourly, for war targets in Intel: `23 * * * * php /dir/to/wars.cron.php`
  - `sde.cron.php` daily after downtime, to keep the universe data current: `37 11 * * * php /dir/to/sde.cron.php`. `public/js/combine.js` must be writable by the user cron runs it as.
  - `system_activity_prune.cron.php` daily: `17 4 * * * php /dir/to/system_activity_prune.cron.php`
- Run `php killfeed.worker.php` as a long-running service (systemd, supervisor, or the Docker `killfeed` service) for live kills on the chain map and in the Route panel. It is not a cron job: it reads zKillboard's stream continuously. See [Live kill feed](#live-kill-feed).
- If you are using SELinux: Tripwire needs access to the 'cache' directory inside the deployment directory, usually /var/www/tripwire. You need to make this a write-access directory via SELinux labelling: `semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/tripwire/cache(/.*)?"` - then relabel the directory `restorecon -R -v /var/www/tripwire`



### Running locally with Docker (your own PC)

`docker-compose.local.yml` runs Tripwire at `http://localhost` without Traefik, a domain or HTTPS. It works on Windows, macOS and Linux.

1. Create an EVE developer application at https://developers.eveonline.com/applications with the callback URL `http://localhost/index.php?mode=sso` and the scopes listed above.
2. Copy `.env.local.example` to `.env` and fill in `EVE_SSO_CLIENT`, `EVE_SSO_SECRET`, `USER_AGENT` and new database passwords.
3. `docker compose -f docker-compose.local.yml up -d --build`
4. Open http://localhost

On first start the `db-seed` container loads the schema, `config.php` and `db.inc.php` are created from `.docker/local/` (they read `.env`), a `cron` container runs the scheduled jobs from `crontab-tw.txt` (account and structure updates, activity, wars, and the daily universe data refresh), and a `killfeed` container reads zKillboard's live kill stream.

- Logs: `docker compose -f docker-compose.local.yml logs -f php-fpm cron killfeed`
- Stop: `docker compose -f docker-compose.local.yml down` (data is kept)
- Start over with an empty database: `docker compose -f docker-compose.local.yml down -v`
- Database UI: `docker compose -f docker-compose.local.yml --profile tools up -d adminer`, then http://localhost:8081 (server `mysql`)

### Where the intel comes from

Tripwire pulls public EVE data from these sources. None of them need extra EVE scopes, and all requests go out from the server, cached, with your `USER_AGENT`.

| Source | What it gives you | Where you see it | Runs from |
|---|---|---|---|
| zKillboard R2Z2 stream | Kills within seconds of happening | Chain map ☠ kills and alerts, Route panel camp check | `killfeed.worker.php` (the `killfeed` container) |
| zKillboard API | Pilot kill stats; killmails for structure owners, who is active in a system (and who likely runs a holding corp's structures), and corp/alliance cards | Intel | On demand, stats cached an hour |
| ESI sovereignty, campaigns, incursions, raidable skyhooks | Who holds sov, sov fights, incursions, skyhooks open to theft | Chain map and System panel | On demand, cached 5 minutes to an hour |
| ESI wars | Running wars | War target tags in Intel | `wars.cron.php`, hourly |
| ESI character info and corp history | Character age, time in corp, previous corps; a structure owner's member count and its CEO's past corps | Intel | On demand, cached a day |
| EVE Who | Corp member lists, recent joins and departures | Intel's **members** button | On demand, about one request every 3 seconds |
| CCP Static Data Export | Systems, regions, stargates, ship masses and ship groups | Everywhere (`public/js/combine.js`) | `sde.cron.php`, daily |

Each one has its own section below.

### Panel layout

The default layout fits every panel in the window: System, Signatures and Price check on the left, the chain map over Intel in the middle, Route, Fleet and Structures on the right. The grid stretches with the window, so a layout you arrange keeps its shape on a bigger or smaller screen.

Click the layout icon (top right, "Customize layout") to drag panels by their header and resize them from the corner. While it's open, a menu lets you show or hide each panel and **Reset to default layout**. Click the icon again to save. The Comments panel is off by default; tick it in that menu to bring it back (its comments are kept either way).

![The Customize layout menu, with a checkbox for each panel and Reset to default layout](docs/screenshots/layout-menu.jpg)

A layout saved before this grid (50px cells) is ignored once, so everyone starts from the fitted default.

The Signatures list sorts itself by Type (sites A-Z by kind, then unscanned sigs, then all wormholes together whatever their hole type) and then by sig ID after every paste, and keeps that order as sigs are added or edited until you click another column.

### Tracking your characters

The dropdown under the header portrait has a card for each linked character. Its icons: **Visible on chain**, **Ship shown on chain**, **Tracked** (in group Set Destination / Add Waypoint, and its jumps are automapped) and **Scout** (intel pastes pin to its system). At the top, **Unselect all** turns Tracked off on every character, and **Track all online characters** (a checkbox, saved with your options) makes Tracked follow each character's online status: ticking it tracks the online characters and untracks the rest, and after that a character is tracked when it logs in and untracked when it logs off (from the online check Tripwire runs every minute). A manual click on Tracked holds until that character's next log-in or log-off.

![The Tracking dropdown: Track all online characters and Unselect all above the character cards](docs/screenshots/guide/tracking.png)

### Chain map status tag

Everything the chain map knows about a system goes into one small **status tag** on the node's top-left corner, just outside the box, clear of the system's class, name and icons (`app/js/node-status.js`). Each item is a segment with a glyph and a count, coloured by urgency (red, amber, green, blue, grey): ☠ live kills, ◉ scout intel, ⇅ hole mass and ⚑ fleet members. Up to three segments show, most urgent first (kills, then intel, mass and fleet when equally urgent), and "+n" stands for the rest. Each segment keeps its own tooltip and click (open the intel, open zKillboard), and right-clicking an intel segment clears it. When a new kill lands in the system, the whole tag flashes a border for 15 seconds: green for a kill by the mask's own pilots, red for any other (see [Live kill feed](#live-kill-feed)). Features report into the tag with `tripwire.nodeStatus.set(source, items)`.

### Wormhole expiry

Wormholes leave the chain map by themselves when their life runs out: at the end of their full life, 4 hours after someone marks them EOL (under 4 hours), or 1 hour after a `<1h` mark. Later edits (mass, name, type) don't restart the countdown; marking a hole stable again puts it back to its full life. The MySQL event `wormholeClean` does the deleting, once a minute, so `event_scheduler` must be on. `SHOW VARIABLES LIKE 'event_scheduler'` says whether it is.

### Chain map shortcuts

`app/js/chain-shortcuts.js`. The map toolbar's **undo / redo** buttons (`#chain-undo`, `#chain-redo`) click the Signatures panel's `#undo` / `#redo`, so both work the same per-system stack, and a MutationObserver copies those buttons' enabled state. **Class hotkeys:** clicking a node whose far-side signature has no real system (unset, or a class / security type) picks it (dashed outline); then 1-6 set Class-1 to Class-6, q High-Sec, w Low-Sec, e Null-Sec. With Shift held the hole is also marked EOL (`life` critical, so the server starts its 4-hour countdown; a `<1h` hole keeps its mark), and the key is read from `e.code` so Shift's different characters on each layout don't matter. The far signature's `systemID` becomes the type's index in `appData.genericSystemTypes`, sent as a wormhole update built with `tripwire.signaturePayload` and recorded for undo. Keys are ignored while typing in a field or with Ctrl/Alt/Cmd held, and Esc or a click elsewhere drops the pick.

### Pilot intel and price check

Two panels in the main view, **Intel** and **Price check** (Intel under the chain map and Price check on the left by default; move or resize them with "Customize layout"). The ↗ in each panel's header opens the same tool as its own page, `intel.php` / `appraisal.php`, handy on a second monitor:

- **Intel**: paste anything EVE copies. That includes Local, the overview, D-Scan, a fleet window, chat lines and links, and a kill report. It also takes a single pilot, corp or alliance name from Show Info or Character Information, and zKillboard and EVE Who links. `tp_intel_prepare()` in `intel.inc.php` works out what kind of paste it is, and names are resolved with ESI.
  - **Pilots:** a ship on the same line is paired with its pilot. Each pilot's zKillboard record fills in: danger, kills, losses, solo, gang, kills in the past 7 days and most-flown ships. **Flies with** lists the corps and alliances most often on the same kills, from their recent killmails. Kills by NPSI-style mixed fleets (public roams such as Spectre Fleet or Bombers Bar) are left out, because they say nothing about who someone flies with: a kill with at least 7 player attackers from at least 6 groups (alliance, or corp without one; NPC-corp pilots each count alone) where no group has 40% of the pilots (`tp_intel_mixed_fleet()` in `intel.inc.php`). The panel says how many were left out. **Escalates**, **Outnumbers you** and **Fair fight** judge how hard the pilot's group hits back, from the same kills (NPSI left out, at least 5 needed): the usual gang is the 75th percentile of player attackers on a kill, and capitals means a carrier, dread, FAX, super or titan anywhere on the mail. Escalates: capitals on at least 2 kills and 15% of them, or a usual gang of 15+ pilots and at least twice the pilots online on your mask (tracked characters, `tracking.online`). Fair fight: no capitals and a usual gang no bigger than the mask's online pilots plus 2 (or plus a quarter, whichever is more). Outnumbers you (amber): anything in between, so every pilot with 5 counted kills gets one of the three (only Escalates when the mask's size isn't known). See `tp_intel_force()`. The same goes for a corp or alliance card's **Flies with**, which also needs a group on at least 2 kills, since one shared kill is usually a third party on the mail; its **Shoots** list still counts those victims. D-Scan lines are never read as pilots, even when a character shares a ship's name.
  - **Structures:** structures from the overview or D-Scan are listed with their owner. These are citadels, engineering complexes, refineries, control towers, customs offices and sov structures. The owner comes from the overview's Corporation/Alliance columns when the paste has them. Otherwise it comes from the system's recent killmails on zKillboard, matched by structure type, or by family, since a citadel often appears on killmails as its weapons or fighters. Which system: the **System** box, else the scout's system, else the one being viewed. The corps and alliances active there are listed too.
  - **Likely run by** (holding corps): `tp_intel_operator()` in `intel.inc.php`. For up to three structure owners (the paste's first, then owners of structures that shot on recent killmails), the `structures` action of `intel_api.php` reads the corp (ESI: member count, alliance, CEO), the CEO's corporation history and those corps' alliances, and the three most active groups' recent kills on zKillboard (one call each, cached an hour). The owner is a likely holding corp at 10 members or fewer with no pilots on kills or losses in the system. Each active group scores +100 for being the owner or its alliance, +45 when the CEO was in it, up to +45 for kills the owner's structure shot on too (`withStructure` from `tp_intel_system_evidence()`), up to +20 for kills there and +3 per day seen (up to 10). It gets +15 when at least 30% of its recent kills are there, half when under 10% across 15+ systems, and ×0.3 for a known nomad group (`TP_INTEL_NOMADS` in `config.php`, or `INTEL_NOMADS` in `.env` for Docker, alliance or corp IDs; WiNGSPAN Delivery Network 99006319 and WiNGSPAN Delivery Services 98330748 by default). 80+ is high, 40+ medium.
  - **Corps and alliances:** those in the paste are listed. Clicking one, or pasting a name on its own, opens its card (`intel_api.php?action=orginfo`). The card shows members, CEO or executor, founding date, war status and danger. It lists kills this week by how many pilots, top pilots, where it hunts and what it flies. It also shows who it flies with and who it shoots, from its recent killmails, plus earlier alliances and member corps. NPC corps get a short card.
  **Intel on the chain map:** flag one tracked character as the scout (the magnifier on its card under the header portrait; one scout at a time). Every paste of who's around (Local, overview, D-Scan, fleet) is then pinned to the system the scout is in, and that system's status tag on the chain map gets a ◉ segment with the pilot count: red when any pilot looks dangerous (high danger ratio and kills this week, or a Cyno / Covert cyno / Bait? / Black Ops / Capitals / Supers / Awoxer / Escalates tag), amber for active PvP pilots, green when nothing looks scary (likely targets). Hover for the list, click to open it in the Intel pane again. Pins are shared with everyone on the mask (stored in the `system_intel` table, created automatically by `db-update.php`, and picked up on the normal refresh), so the chain map works as a shared intel map. They last two hours, fade after 30 minutes, and a new paste in the same system replaces the old one. A kill report or chat paste is looked up but never pinned: a kill report is a past fight, maybe elsewhere, with the pilots' current corps, and chat names the people reporting as well as the hostiles. To clear pins for everyone on the mask, right-click the ◉ segment, or right-click a system name and use Intel > Clear intel here / Clear all intel (whole mask).
- **Price check**: paste items (inventory, container, contract, cargo scan, EFT fit, or `Item x 5` lines) and get sell, buy and split values at Jita, Amarr, Dodixie, Rens or Hek from Fuzzwork market data, with ESI average prices for anything not traded at the hub.

All third-party calls go out from PHP (`thirdparty.inc.php`) with the `USER_AGENT` from `config.php`, gzip, and a disk cache in `cache/thirdparty/`. zKillboard requests from the whole install are serialised and spaced at least a second apart, stats are cached for an hour, and a 429 from zKillboard pauses lookups for a minute. Put contact details in `USER_AGENT` (zKillboard and ESI both ask for them).

### Live kill feed

Every kill in New Eden reaches Tripwire within seconds, from zKillboard's [R2Z2 stream](https://github.com/zKillboard/zKillboard/wiki/API-(R2Z2)) (the replacement for RedisQ, which zKillboard shut down on 31 May 2026). It drives three things:

- **Kills on the chain map**: each system on the chain with player kills in the last hour gets a ☠ segment in its status tag with the count, red when the newest is under 10 minutes old, amber under 30, grey after. Hover for the ships, values and ages; click for the system on zKillboard. When a new player kill (ship, pod or structure) lands, the system's whole status tag flashes a border for 15 seconds, green when the kill is the mask's own (an attacker on the mail is the mask's corp, alliance or owner, anyone invited to a custom mask, or a character tracked on the mask; `tp_killfeed_mask_members()`) and red otherwise, red winning when both land together (not for kills already there when the page loads; with "reduce motion" on, the border stays solid instead of blinking).
- **Kill alerts**: a kill in any system on your chain after you open Tripwire pops a red notice that stays up for an hour (`ALERT_MS` in `app/js/live-kills.js`), or until clicked, with at most the five newest on screen, and a desktop notification when the tab is in the background (the browser asks once for permission when you save Options with alerts on).
- **Route panel**: every system on a planned route is checked against the last hour of kills for camps, smartbombers, bubbles and ganks, instead of asking zKillboard about the 12 hottest. Reasons say "(live kill feed)".

Both chain map features can be turned off in Options > Chain Map ("Show Live Kills on Chain Map", "Alert on New Kills in Chain").

How it works: `killfeed.worker.php` runs continuously (the `killfeed` service in all three Docker stacks), reads the stream one file at a time (about 100 ms apart while catching up, every 6 seconds once current, with backoff on errors), and stores a trimmed copy of each kill in the `live_kills` table for `KILLFEED_KEEP_HOURS` (default 24). Its position is saved in `killfeed_state`, so a restart picks up where it stopped. Both tables are created by `db-update.php`: open Tripwire once after updating, and the worker waits until they exist. The browser asks `killfeed_api.php` for the chain's systems every 20 seconds.

If the worker isn't running, nothing is drawn (an empty chain never reads as quiet when the feed is down) and the Route panel goes back to asking zKillboard. Check it with `docker compose -f docker-compose.local.yml logs killfeed`: it logs how many kills it stored every 10 minutes. `php killfeed.worker.php --once` reads until caught up and exits, for a quick test. The stored kills use roughly 30-60 MB for 24 hours.

### Sovereignty, incursions, skyhooks, wars and pilot history

Public ESI data, no login or scopes needed (`universe.inc.php`):

- **Sovereignty**: in player-held nullsec the System panel's faction line names the alliance (or corporation) holding sov, linked to its Dotlan page. From `/sovereignty/map`, cached an hour.
- **Sov fights**: a ⚔ beside the system type on the chain map and in the System panel when a TCU, sov hub or station timer is running or coming up. Hover for the defender, the start time in EVE time and how long until it, and the scores. From `/sovereignty/campaigns`, cached 5 minutes.
- **Incursions**: a ☣ on every infested system (★ on the staging system), with the state, influence and whether the mothership is up. From `/incursions`, cached 5 minutes.
- **Raidable skyhooks**: a ⛏ on systems with an Equinox skyhook whose reagent silo can be raided, listing each planet and its theft window (EVE time). It turns red while a window is open. From `/skyhooks/raidable` (needs ESI compatibility date 2026-05-19, set separately from the rest), cached 5 minutes; planet names come from `/universe/planets/{id}`, cached a week, at most 40 new lookups per refresh.
- **War targets** in Intel: a pilot whose corp or alliance is at war with yours gets a red **War target** tag (amber **War soon** for a war that hasn't started yet), and counts as dangerous in the chain map's scout intel. `wars.cron.php` reads the newest wars from ESI every hour (the Docker `cron` container and `crontab-tw.txt` run it) and keeps the running ones in `cache/thirdparty/wars-active.json`. It reads up to 6,000 of the newest wars, so a very old war that is still running can be missed. The first run reads a few thousand war details; later runs mostly hit the cache.
- **Pilot history** in Intel: under each pilot, how old the character is, how long they have been in their current corp and how many corps they've been in (hover for the last three). **New char** (under 90 days) and **New in corp** (under 14 days) tags flag likely alts and recent joiners. From `/characters/{id}/` and its corporation history, cached a day, fetched with each pilot's zKillboard stats.

The browser loads the sov, incursion and skyhook overlay from `universe_api.php` at start and every 10 minutes.

### Corp members, joins and departures (EVE Who)

In Intel, the **members** button beside a pilot's corp opens a row under the pilot with what [EVE Who](https://evewho.com) knows about the corp: how many members it has (and its alliance), how many pilots joined and left in the last 30 days, the newest ten of each with when, and for each leaver the corp they're in now. "Full list on EVE Who" opens the whole member list. Useful for "who else is in the corp that lives in this hole?" and for spotting a corp that is bleeding members or recruiting fast.

EVE Who allows 10 requests per 30 seconds, so calls from the whole install are queued about 3 seconds apart (`evewho.inc.php`) and each corp is cached for 6 hours. A corp takes three calls the first time, so the first look can take around 10 seconds.

### Universe data from the SDE

The systems, regions, factions, stargate map and ship masses in `public/js/combine.js` now refresh themselves from EVE's Static Data Export over HTTP (`sde.evetech.net`), so a new region, system or hull shows up without anyone rebuilding the bundle from a MySQL dump.

- `sde.cron.php` runs once a day (the Docker `cron` container after the activity prune, `crontab-tw.txt` at 11:37 UTC). It asks for eight tables with the ETag it saved last time, so an unchanged table costs one small request. Downloads are kept gzipped in `cache/sde/`.
- When something changed it rebuilds the SDE parts and rewrites `combine.js` only if the data differs. Wormhole types, effects and anything else in the file are kept as they are, and statics still come from `tools/statics.json`. A build with too few systems, regions, gates or ships is refused and the old file stays. Rows are read whether a table keys them by `_key` (the older export) or by their own ID field (`typeID`, `solarSystemID` and so on, the current one), and a system without its own faction takes its constellation's or region's. Each ship's entry has its `groupID`, which the rolling planner uses for ship roles.
- `php sde.cron.php --dry-run` says what would change without writing; `--dir=PATH` builds from `<table>.jsonl` files you already have; `--force` rebuilds even when nothing was downloaded.
- Docker needs nothing extra: the local `cron` container runs as root, and the hosted stack's `migrate` step hands `public/js/combine.js` to `www-data` on every start. The file is rewritten in place, so it keeps that owner. Without Docker, make `public/js/combine.js` writable by the user cron runs PHP as; if it isn't, the log says so and nothing else breaks.
- Rewriting the file leaves it modified in your git checkout. If a `git pull` complains about it, `git checkout public/js/combine.js` and let the next run redo it.
- Turn it off with `SDE_AUTO_REFRESH=false` in `.env` (Docker) or `define('SDE_AUTO_REFRESH', false);` in `config.php`.

### Structure timers

The **Structures** panel shows, for the corporations of the tracked characters on your mask: every reinforcement timer counting down (with EVE time), structure alerts (under attack with shield/armor/hull and who, lost shields/armor, destroyed, low fuel, services offline, customs office and control tower attacks, sov reinforcements, moon extractions), and each structure's state, fuel left, reinforce hour and services. Everyone on the mask sees it; a new "under attack" alert pops up a red notice for anyone with Tripwire open. Alerts can be cleared for the whole mask with the × on each row.

How it works: `structures.cron.php` (every 3 minutes, from `crontab-tw.txt` and the Docker `cron` container) reads ESI with the tokens of tracked characters (Characters > Add):

- `GET /corporations/{id}/structures/` (scope `esi-corporations.read_structures.v1`): state, reinforce timer, fuel, reinforce hour, services. The character needs the **Station Manager** role in game (Directors have it). ESI refreshes it once an hour per character.
- `GET /characters/{id}/notifications/` (scope `esi-characters.read_notifications.v1`): the alerts and their timers, about 10 minutes behind. Characters receive structure notifications according to their corp roles, so use a director or station manager.

Each tracked character shares with the mask its user has open (the `structure_sources` table). There is no alliance-wide ESI endpoint: for alliance coverage, track one character with roles in each corp. More characters in the same corp give fresher data. The footer of the panel says which characters are being read and why any are not (missing scope, missing role, NPC corp, refused token).

To turn it on:

1. Add `esi-corporations.read_structures.v1` and `esi-characters.read_notifications.v1` to your EVE application at https://developers.eveonline.com/applications.
2. Set `ENABLE_STRUCTURE_SCOPES` to true: `ENABLE_STRUCTURE_SCOPES=true` in `.env` for Docker, or `define('ENABLE_STRUCTURE_SCOPES', true);` in `config.php`. A `config.php` created by an earlier Docker start doesn't have the line: add it by hand, or delete `config.php` and run `docker compose -f docker-compose.local.yml restart php-fpm cron` so it is recreated from `.env`. Until that restart every page is a 500, because `config.php` is missing.
3. Reload Tripwire once (creates the tables), then remove and re-add the characters you want read, so their tokens carry the new scopes.

### Fleet management

The **Fleet** panel shows the fleet your boss's character is running, puts it on the chain map, and builds fleets from templates.

ESI shows a fleet only to its **boss**, so everything here works through a tracked character that is fleet boss in game. Other pilots in the fleet see nothing from their own characters ("In a fleet, not the boss"), but everyone on the mask sees the boss's view. The status lines at the top (Fleet boss, Not in a fleet, and so on) leave out your characters EVE says are offline, with a count of how many were hidden.

Every fleet bossed by someone on the mask is listed and shown on the chain map, but the doctrine tools work only with **your own fleet**, the one one of your characters is boss of. That fleet is listed first and marked **(yours)**, with its composition, Doctrine box and **save as template**. Other fleets are shown roster-only ("view only"). The template editor offers your tracked characters and the members of your own fleet, and the rolling planner (below) rolls with your fleet's pilots.

- **Roster**: every member's ship and system, grouped by wing and squad with commanders marked, and an anchor for docked pilots. Click a system to view it. The boss's character reads the fleet about every 15 seconds while Tripwire is open; the roster is shared with everyone on the mask and drops off two minutes after the boss closes Tripwire or leaves the fleet.
- **On the chain map**: a blue ⚑ segment in the status tag of each system with fleet members in it, with the count. Hover for who is there and in what.
- **Templates**: saved per mask, so anyone on the mask can use and edit them. A template has wings and squads with names (EVE allows 10 characters), and pilots in the fleet commander, wing commander, squad commander and member slots. **new** starts one, **save as template** on a running fleet copies its layout and who sits where, **copy** makes a variant (one per doctrine, say). In the editor, drag pilots between slots (dropping onto a filled commander slot swaps the two), drag in tracked characters and your own fleet's members from the list at the bottom, or type any character name into a squad's box and press Enter.
- **Composition**: above your fleet's roster, pilots counted by role (DPS, Logi, Tackle, EWAR, Links, Scouts, Capitals, Support, Pods), from each hull's group in ESI. **hulls** opens the count per ship type. Each ship in the roster is labelled with its role.
- **Doctrine check**: a template can list doctrine ships, for the whole fleet and per squad (a squad with its own list uses that instead of the fleet's). Type hulls into the boxes in the editor; **save as template** fills them in from what each squad flies now. Pick a template in your fleet's **Doctrine** box (it starts on the template last built into that fleet) and the roster tags each pilot who is **off doctrine** (a ship their slot doesn't list, pods included), **out of place** (in another wing, squad or role than the template says) or **not in template**. A summary counts these, and template pilots who are not in the fleet yet (hover for names). The choice of template is remembered in your browser.
- **Build fleet**: one click, with your boss character in a fleet you've formed in game. Template wing 1 becomes the fleet's first wing, wing 2 its second, and so on: missing wings and squads are created, and existing ones renamed to match. Wings and squads the template doesn't have are left alone. Then every pilot in the template is invited straight into their slot, or moved there if already in the fleet. Pilots still have to accept the invitation in game, and EVE only lets you invite characters that are online. The panel lists every step and anything that failed (unknown name, offline pilot, slot taken), and building again only does what is still missing. If you have more than one boss character, pick which one builds.

To turn it on:

1. Add `esi-fleets.read_fleet.v1` and `esi-fleets.write_fleet.v1` to your EVE application at https://developers.eveonline.com/applications.
2. Set `ENABLE_FLEET_SCOPES` to true: `ENABLE_FLEET_SCOPES=true` in `.env` for Docker, or `define('ENABLE_FLEET_SCOPES', true);` in `config.php`. As with the structure scopes, a `config.php` created by an earlier Docker start doesn't have the line: add it by hand, or delete `config.php` and restart `php-fpm` and `cron` so it is recreated from `.env`.
3. Reload Tripwire once (creates the `fleet_snapshots` and `fleet_templates` tables), then remove and re-add the characters you boss fleets with, so their tokens carry the new scopes. A character with only the read scope shows the roster but can't build.

### Rolling wormholes and mass

Tripwire logs a jump whenever a tracked character moves between the two systems of a mapped wormhole, with the character's ship. ESI shows the ship but not its modules, so set **jumping hot** (prop mod on) and **Higgs Anchor** by hand on each character's Tracking card, next to the ship name. The two buttons on the chain map toolbar set them for every linked character at once. Both reset when that character changes ship.

- **On the chain map**: a hole with logged jumps gets a ⇅ segment in its system's status tag with the share of its nominal mass used, coloured by the stage it should have reached. It appears once the hole is past half, or is (or should be) destab or crit; lower figures stay in the Mass dialog. Hover for the logged mass, the remaining range and a nudge when the records say the hole should be destab or crit by now.
- **Mass dialog** (right click a system, Mass): the jump log, the remaining mass and a rolling plan. The remaining mass is a range: the total is the nominal mass ±10%, and the stage set on the signature (stable over 50% left, destab 10–50%, crit under 10%) narrows it. If the records can't match the stage, some jumps weren't logged and the stage alone is used.
- **Rolling plan**: the pilots are the members of the fleet you're boss of (fleet members are logged in), not every linked character, and not other fleets on the mask. Your own characters in that fleet use their Tracking-card **jumping hot** / **Higgs** settings and detected fit. Members on other accounts use the fitting status their owner's Tripwire shares on the same mask, marked "shared": their Tracking-card flags and, with fit detection on, the fit read from their ESI assets (prop mod and its mass, Higgs rig), as long as it's for the ship they fly now. Members whose owner doesn't have Tripwire open on the mask are planned with no Higgs and a prop mod, marked "fleet". The Fleet roster shows the shared fit after each ship. With no fleet of yours, the list says so. Pick the home side and untick anyone who isn't rolling. Pilots on the far side come home first. Each wave sends pilots out and back, choosing hot or cold for each jump, and keeps every jump but the last one of the wave under the smallest remaining mass, so the hole can only close on a pilot's jump home. Ships over the hole's jump limit are left out. Waves are shown per pass through the hole: everyone going out is one wave, everyone coming home the next. After a wave that may close the hole, check Show Info, set the stage, and the plan updates.
- **Fleet comp and threaders**: each pilot's role comes from the ship's group in the SDE (`groupID` in the ship mass data): **Battleship** (battleships, Black Ops, Marauders), **Hauler** (industrials such as the Sigil, Deep Space Transports, Blockade Runners) or **Threader** (a Heavy Interdiction Cruiser), and the plan names the comp: **Battleship roll**, **Hauler fleet** or mixed. Haulers on accounts without Tripwire open on the mask are planned with a Higgs and a 100MN prop mod, the usual rolling fit (heavier is the safe guess). The fit reader counts Zero-Point Mass Entanglers; a HIC whose fit is read without any is a normal roller. The threader is kept out of the waves until the hole is critical (stage set to critical, or the logged mass leaves under 10% of the smallest possible total). Then each threading wave is the HIC jumping out with its entanglers on, planned at a fifth of its mass (one entangler's -80%: more only make it lighter), and home with them off, hot when it can, so the hole closes on its return.
- **Rolling HUD**: **Open HUD** in the rolling plan opens a small window that stays open over the map while you roll. It shows the remaining mass, the **next jump** (who, which way, **HOT** or **COLD**, how much mass), and each wave as a table with every pilot's jump in order, hot, cold or **ZPME** (entanglers on), and any jump that may close the hole. Three buttons set the hole's stage from Show Info (**Stable**, **Reduced**, **Critical**) for the whole mask, and the plan updates at once. While it's open, logged jumps are read every 8 seconds (even with the tab in the background), and it plans again whenever a jump is logged, a pilot moves or the stage changes, so it always shows what to do from where everyone is now.

![The Mass dialog for a wormhole: remaining mass, each pilot's ship and fit, and a rolling plan in waves](docs/screenshots/rolling-plan.png)

**Fit detection (optional).** With `esi-assets.read_assets.v1` Tripwire reads what each tracked character's current ship has fitted. It sets the Higgs toggle from the fit, uses the fitted prop mod's real mass (a 10MN AB adds 5kt, not 50kt), and leaves hot jumps out of the plan for a ship with no prop mod. The card shows the fit and when it was read. ESI caches assets for up to an hour, so a fresh refit can take a while to show; clicking the Higgs toggle overrides the fit for that ship. Hot or cold stays manual, because ESI never says whether a module is running. To turn it on:

1. Add `esi-assets.read_assets.v1` to your EVE application at https://developers.eveonline.com/applications.
2. Set `ENABLE_ASSET_SCOPE=true` in `.env` for Docker, or `define('ENABLE_ASSET_SCOPE', true);` in `config.php`. A `config.php` created by an earlier Docker start doesn't have the line: add it by hand, or delete `config.php` and restart `php-fpm` so it is recreated from `.env`.
3. Remove and re-add your tracked characters so their tokens carry the new scope.

Each fit read is also kept for the mask you have open (table `character_fits`, created by `db-update.php`), so fleet members on other accounts see it in the roster and the rolling planner. Only fits of ships the character is flying now are used.

Without fit detection, prop mods are counted as a 100MN (50kt), or 500MN (500kt) on capitals. Polarization stops a pilot jumping out again for 5 minutes after their last jump out.

### Route planner

The **Route** panel plans routes through k-space gates, every wormhole on your mask (all chain tabs, not only the open one) and EVE-Scout's public Thera and Turnur connections, and steers round danger. Holes past their life are left out: the database deletes them within about a minute (see [Wormhole expiry](#wormhole-expiry)), and until then a hole counts only while at least one of its sides is within its life (`lifeLeft`, or a life length of 0 for never), and an EVE-Scout connection only until its `expires_at`. The status line says how many expired holes were left out:

- **ESI kills**: ship and pod kills per system in the last hour, for the whole map in one call (cached 10 minutes).
- **Live kill feed**: when the `killfeed` worker is running, every system on the route is read from the last hour of live kills for the shape of a camp (below), minutes old rather than ESI's hourly numbers, and the route is planned again round what was found. zKillboard is then not asked at all.
- **zKillboard** (when the live feed isn't running): after planning, the hottest systems on the route (up to 12) are read on zKillboard for the shape of a camp: kills on a stargate, smartbombs, interdictors/HICs on a gate, or CONCORD on the mail (a highsec gank). The route is then planned again round what was found.
- **Scout intel**: systems with danger/caution scout intel on the chain map.
- The avoid list from Options (when on) and Zarzakh, as the chain map's own routing does.

Under each route the panel says why it chose it: what the fastest route would have been and which dangerous systems it avoids, how many lowsec/nullsec systems it passes and what an all-highsec route would cost, and whether an EVE-Scout Thera/Turnur connection was used (and how many jumps it saves) or none helped. The last line shows what the plan had to go on: ESI kill data, zKillboard checks, EVE-Scout connections and chain holes. If two modes give the same route, that line and the "why" say whether that's because nothing on the way is dangerous or because there's no data. A route through Uedama, Sivala, Ahbazon, Ohide, Odin or Esescama also gets a link to the [UedamaScout](https://www.twitch.tv/uedamascout) Twitch stream, which keeps live cameras on those chokes (`GATE_CAM` in `app/js/route-planner.js`).

Lowsec and nullsec systems carry a small danger of their own even with no recent kills, so Safest leans away from them when the highsec way isn't much longer.

**Ship** leaves out holes too small for the hull (Gates only uses no holes at all). EOL, under-1-hour, destab and crit holes cost a little extra. **Mode** is how much a detour is worth to stay out of trouble: Fastest ignores danger, Balanced weighs it, Safest goes a long way round. **Space** can prefer or insist on highsec.

- **Plan**: from your active character's location (or the From box) to the To box.
- **Sell**: paste your cargo hold once (Ctrl+A, Ctrl+C in the hold, Ctrl+V in the box, it is kept for next time). Blue loot goes to the nearest Sleeper buyer, red loot (Rampancy Data Dumps) to the nearest NPC buyer (CreoDron, DED and empire security stations), and everything else to the hub that pays most on buy orders (Fuzzwork data, as in Price check). A hub within 3% of the best that is quicker to reach wins. Mixed cargo becomes one route with the stops in the quickest order, the hub last.
- **RTB** (return to base): a way home to the active chain tab's system (the one the chain map is drawn from) for each linked pilot whose location is known, from wherever each one is. Each pilot gets their own section with their route and wormhole hops; a pilot already home, or with no way home for the Ship setting, is shown as such. Nothing is sent to the game until you tick pilots on the checklist (nobody is ticked to start with; **online** / **all** / **none** for quick picks) and click **Set destination**, which sends each ticked pilot their own route. Reload (↻) reads where everyone is again.
- **Set waypoints** (Plan and Sell): sends the route to the characters ticked in the list under the route (tracked characters are ticked to start with; ticks are remembered). **online** ticks only the characters EVE says are logged in, **all** everyone, **none** clears the list. Only the waypoints the autopilot needs: a stretch is skipped when it is the only shortest gate path and stays in highsec (so EVE flies it the same way on "shorter" and "safer"). Waypoints go on each stop, at its station when known (the hub's, and the NPC buyer's for blue and red loot), where a wormhole is taken, on every lowsec/nullsec system, and wherever another path of the same length exists. Jita to Amarr through highsec (34 jumps) is 5 waypoints. The loot buyer stations come from the same CCP standing buy orders as the systems (`tools/build-loot-buyers.js`). Wormhole hops are listed as "Take ABC-123 in X to Y".

### Setup guide for Docker  

- Install Docker for your environment: https://www.docker.com/
- Setup Developer application on Eve developers
- Configure your domain registrar with a record pointed to the vm you are using -- ensure port 80/443 are open (80 can be closed after traefik setup)
- Clone repo and change directory into it

**EVE SSO**
```
  - Create an EVE developer application via https://developers.eveonline.com/applications
  - EVE SSO `Callback URL` should be: `https://your-domain.com/index.php?mode=sso`
  - Use the following scopes:
    - esi-location.read_location.v1
    - esi-location.read_ship_type.v1
    - esi-ui.open_window.v1
    - esi-ui.write_waypoint.v1
    - esi-characters.read_corporation_roles.v1
    - esi-location.read_online.v1
    - esi-characters.read_titles.v1
    - esi-search.search_structures.v1
    - esi-fleets.read_fleet.v1 (optional, fleet panel)
    - esi-fleets.write_fleet.v1 (optional, fleet panel)
```
 
### QUICK SETUP

A setup script is provided `./scripts/setup.sh`
This script will request all needed information and modify settings, then offer the option to start the build  
Once complete, your tripwire instance will be up and running.

### Manual Docker Setup

- Copy db.inc.docker.example.php to db.inc.php
`cp db.inc.docker.example.php db.inc.php`
- Copy config.example.php to config.php
`cp config.example.php config.php`
- Modify the constants with your own settings in both files
- Prep traefik acme file


Required changes for setup:

**docker-compose.yml**
Create a .env file 
`touch .env`

Add the following variables to the .env using your text editor of choice: (and define them ovbiously)
```
ADM_EMAIL=
TRDOMAIN=
MYSQL_ROOT_PASSWORD=
MYSQL_USER=
MYSQL_PASSWORD=
SSO_CLIENT=
SSO_SECRET=
```

**db.inc.php**
```
  - `host=` should be `mysql`
  - `dbname=` should be `tripwire_database`
  - `update `username` and `password` with the user name and password from docker-compose.yml
```

**config.php**
```
  - `EVE_DUMP` matches SDE_DB in docker-compose
  - `CDN_DOMAIN` this should match the domain name in your docker-compose
  - `EVE_SSO_CLIENT`, `EVE_SSO_SECRET`, and `EVE_SSO_REDIRECT` should be updated to match the EVE SSO application
```

**Traefik Acme**
```
mkdir -p traefik-data
touch traefik-data/acme.json
chmod 600 traefik-data/acme.json
```

**CRON**
```
crontab -l | cat - crontab-tw.txt >/tmp/crontab.txt && crontab /tmp/crontab.txt
```

**DOCKER BUILD**

To start the stack run `docker compose up -d --build`
To view logs in real time run `docker compose logs -f`

If you see that the .env file is not being loaded, run the stack with 
`docker-compose --env-file .env up -d --build`


### Contribution guidelines
- Base off of production or development
- Create PRs into development
- Look over issues, branches or get with me to ensure it isn't already being worked on

### Who do I talk to?
- Astriania / Kariyo Astrien (Main contributor/maintainer)
- Tripwire Public in-game channel
- Discord: https://discord.gg/xjFkJAx
- Josh Glassmaker AKA Daimian Mercer (Creator)

## End-to-end tests

`npm run e2e` drives a real browser (Playwright) against a running Tripwire
-- by default `http://localhost:8080`, the OrbStack preview through the SSH
tunnel -- and exercises the ways signatures get in: typed into the dialog and
saved with Enter or the Add button, pasted with Ctrl-V, pasted with the
Paste-scan button, re-pasted (update, not duplicate), and undone. It also
covers the traps a person hits: Tab after the id auto-advances, a whole
`ABC-123` typed into the first field, and Ctrl-V while the search box has
focus. Each test creates and removes its own `ZZQ-*` signatures.

    E2E_BASE_URL=https://host:port E2E_USER=... E2E_PASS=... npm run e2e
    npm run e2e:headed          # watch it

The suite signs in once (Tripwire rate-limits logins to one per IP per 30s)
and keeps the session in `e2e/.auth/`, which is git-ignored.

