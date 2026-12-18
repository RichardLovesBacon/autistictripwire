<?php

// Place all app configs here
date_default_timezone_set('UTC');

// Application name
define('APP_NAME', 'Tripwire');

// Content file server (Use CDN here if you have one) - used for serving images, css, js files
define('CDN_DOMAIN', 'your domain');

// EVE SDE table name
define('EVE_DUMP', 'eve_dump');

// Rebuild the universe data in public/js/combine.js from EVE's Static Data
// Export once a day (sde.cron.php). On by default; false keeps the shipped file.
// define('SDE_AUTO_REFRESH', false);
// Known nomad / roaming hunter groups for structure intel (alliance or corp IDs). Default: WiNGSPAN.
// define('TP_INTEL_NOMADS', '99006319,98330748');

// Enable Tripwire API?
define('TRIPWIRE_API', true);

// EVE API userAgent
define('USER_AGENT', 'Tripwire Server - adminEmail@example.com');

// EVE SSO info
define('EVE_SSO_CLIENT', 'client');
define('EVE_SSO_SECRET', 'secret');
define('EVE_SSO_REDIRECT', 'https://yourdomain/index.php?mode=sso');

// As of 2022-07-12, searching via the ESI API uses an endpoint that requires an
// authentication token. In order to use the new search functionality, you will
// need to add the `esi-search.search_structures.v1` scope to your application
// in the `developers.eveonline.com` portal. Once you have done that, this
// value can be changed from 'false' to 'true'.
define('ENABLE_SEARCH_SCOPE', true);

// Structure timers (the Structures panel). Adds esi-corporations.read_structures.v1
// and esi-characters.read_notifications.v1 to the scopes asked for when a
// character is added for tracking. Add both scopes to your EVE application
// first, or SSO refuses the login. Characters added before this was turned on
// must be removed and added again.
define('ENABLE_STRUCTURE_SCOPES', false);

// Fleet management (the Fleet panel). Adds esi-fleets.read_fleet.v1 and
// esi-fleets.write_fleet.v1 to the scopes asked for when a character is added
// for tracking, so a fleet boss's character can show the fleet to the mask and
// build it from a template. Add both scopes to your EVE application first, or
// SSO refuses the login. Characters added before this was turned on must be
// removed and added again.
define('ENABLE_FLEET_SCOPES', false);

// Fit detection for wormhole rolling. Adds esi-assets.read_assets.v1 to the
// scopes asked for when a character is added for tracking, so Tripwire can see
// whether the current ship has a prop mod or a Higgs Anchor fitted. Add the
// scope to your EVE application first, or SSO refuses the login. Characters
// added before this was turned on must be removed and added again.
define('ENABLE_ASSET_SCOPE', false);

// Optional third-party integrations. These are disabled by default so a new
// installation does not contact Google Analytics or PayPal merely because the
// corresponding include files are present.
define('ENABLE_ANALYTICS', false);
define('ENABLE_DONATIONS', false);

// Discord integration
/*define('DISCORD_WEB_HOOK', array(
	'maskID' => 'https://discord.com/api/webhooks/[discord web hook url]'
));*/
