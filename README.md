# INFO #
This is a Fork Clone of repo from [Bitbucket](https://bitbucket.org/daimian/tripwire/branch/production)

Some things have changed, read carefully. Docker is the easiest way to run it locally, see the Docker guide below.

The landing page twitter feed won't work since the one I used requires a private token, I will have to find a new way to do it later.

### Tripwire - EVE Online wormhole mapping web tool ###

* MIT license
* [Learn Markdown](https://bitbucket.org/tutorials/markdowndemo)

### Setup guide for Linux ###

Requirements:

* PHP7+ (older requires polyfill for public/login.php as documented in that file)
* php-mbstring must be installed
* MySQL (or some flavor of MySQL - needed because database EVENTS)
* A my.cnf MySQL config file example is located in `.docker/mysql/my.cnf`
* The `sql_mode` and `event_scheduler` my.cnf lines are important, make sure you have them in your my.cnf file & reboot MySQL
* CRON or some other scheduler to execute PHP scripts

Setup:

* Create a `tripwire` database using the export located in `.docker/mysql/tripwire.sql`
* Create an EVE dump database, define its name later in `config.php` (or the `EVE_DUMP` environment variable). Download from: https://www.fuzzwork.co.uk/dump/ To download the latest use the following link: https://www.fuzzwork.co.uk/dump/mysql-latest.tar.bz2
* Clone the Tripwire repo to where you are going to serve to the public OR manually download repo and copy files yourself
* Copy `db.inc.example.php` to `db.inc.php` - modify file per your setup
* Copy `config.example.php` to `config.php` - modify file per your setup
* Create an EVE developer application via https://developers.eveonline.com/applications
* EVE SSO `Callback URL` should be: `https://your-domain.com/index.php?mode=sso`
* Use the following scopes:
esi-location.read_location.v1
esi-location.read_ship_type.v1
esi-ui.open_window.v1
esi-ui.write_waypoint.v1
esi-characters.read_corporation_roles.v1
esi-location.read_online.v1
esi-characters.read_titles.v1
* Settings go in the `config.php` file
* Modify your web server to serve Tripwire from the `tripwire/public` folder so the files like `config.php` and `db.inc.php` are not accessible via URL
* Setup a CRON or schedule for `system_activity.cron.php` to run at the top of every hour. CRON: `0 * * * * php /dir/to/system_activity.cron.php`
* Setup a CRON or schedule for `account_update.cron.php` to run every 3 minutes or however often you want to check for corporation changes. CRON: `*/3 * * * * php /dir/to/account_update.cron.php`

### Setup guide for Docker ###

The Docker setup runs nginx, PHP 7.4, MySQL 5.7 and a small scheduler for the two cron scripts.

1. Install Docker Desktop (or Docker Engine with the compose plugin): https://www.docker.com/
2. Create an EVE developer application at https://developers.eveonline.com/applications
    * Callback URL: `http://localhost/index.php?mode=sso` (change the port if you change `TRIPWIRE_PORT`)
    * Scopes: the seven listed in the Linux guide above
3. `cp .env.example .env` and fill in `EVE_SSO_CLIENT`, `EVE_SSO_SECRET`, your contact in `USER_AGENT`, and new database passwords
4. `docker compose up -d --build`
    * On first start MySQL creates the `tripwire` database from `.docker/mysql/tripwire.sql` and an empty `eve_sde` database
    * `config.php` and `db.inc.php` are created from the example files; they read their values from `.env`
5. Load the EVE static data (one time, downloads the Fuzzwork dump): `docker compose --profile setup run --rm sde-import`
6. Open http://localhost

Useful commands:

* Logs: `docker compose logs -f php-fpm cron`
* Stop: `docker compose down` (data is kept in the `mysql-data` volume)
* Start over with an empty database: `docker compose down -v`
* Refresh the EVE static data after a game update: `docker compose --profile setup run --rm sde-import --refresh`

Notes:

* MySQL 5.7 is used on purpose: the code uses `groups` as an unquoted table name, which is reserved in MySQL 8.
* The MySQL 5.7 image is amd64 only. On Apple Silicon Docker runs it through emulation, which is slower but works.
* Windows: line endings are handled for you (`.gitattributes` plus a clean-up step in the images). If MySQL failed on an earlier first start, reset it with `docker compose down -v` and run `docker compose up -d --build` again.
* Database changes for an existing install live in `.docker/mysql/migrations/`. Apply one with:
  `docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" tripwire' < .docker/mysql/migrations/<file>.sql`
* MySQL is published on `127.0.0.1:3306` only, so you can connect with a local client using the `.env` credentials.

### Contribution guidelines ###

* Base off of production
* Look over issues, branches or get with me to ensure it isn't already being worked on

### Who do I talk to? ###

* Josh Glassmaker AKA Daimian Mercer (Project lead / Creator)
* Tripwire Public in-game channel
* Discord: https://discord.gg/xjFkJAx
