<?php

// Local Docker config: settings come from .env (see .env.local.example).
// Copied to the repo root as config.php on first start of docker-compose.local.yml;
// mounted read-only as config.php by docker-compose.hosted.yml.
date_default_timezone_set('UTC');

function tripwire_env($name, $default) {
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
}

define('APP_NAME', tripwire_env('APP_NAME', 'Tripwire'));
define('CDN_DOMAIN', tripwire_env('CDN_DOMAIN', 'localhost'));
define('EVE_DUMP', tripwire_env('EVE_DUMP', 'eve_dump'));
define('TRIPWIRE_API', filter_var(tripwire_env('TRIPWIRE_API', 'true'), FILTER_VALIDATE_BOOLEAN));
define('USER_AGENT', tripwire_env('USER_AGENT', 'Tripwire local'));

define('EVE_SSO_CLIENT', tripwire_env('EVE_SSO_CLIENT', 'client'));
define('EVE_SSO_SECRET', tripwire_env('EVE_SSO_SECRET', 'secret'));
define('EVE_SSO_REDIRECT', tripwire_env('EVE_SSO_REDIRECT', 'http://localhost/index.php?mode=sso'));

define('ENABLE_SEARCH_SCOPE', filter_var(tripwire_env('ENABLE_SEARCH_SCOPE', 'true'), FILTER_VALIDATE_BOOLEAN));
define('ENABLE_STRUCTURE_SCOPES', filter_var(tripwire_env('ENABLE_STRUCTURE_SCOPES', 'false'), FILTER_VALIDATE_BOOLEAN));
define('ENABLE_FLEET_SCOPES', filter_var(tripwire_env('ENABLE_FLEET_SCOPES', 'false'), FILTER_VALIDATE_BOOLEAN));
define('ENABLE_ASSET_SCOPE', filter_var(tripwire_env('ENABLE_ASSET_SCOPE', 'false'), FILTER_VALIDATE_BOOLEAN));
// Daily universe data refresh from CCP's Static Data Export (sde.cron.php)
define('SDE_AUTO_REFRESH', filter_var(tripwire_env('SDE_AUTO_REFRESH', 'true'), FILTER_VALIDATE_BOOLEAN));
// Known nomad / roaming hunter groups (alliance or corp IDs, comma-separated) for structure intel.
// Empty keeps the default in intel.inc.php (WiNGSPAN Delivery Network and its corp).
if (tripwire_env('INTEL_NOMADS', '') !== '') define('TP_INTEL_NOMADS', tripwire_env('INTEL_NOMADS', ''));
define('ENABLE_ANALYTICS', false);
define('ENABLE_DONATIONS', false);

// Discord integration: uncomment and add a webhook per mask ID.
/*define('DISCORD_WEB_HOOK', array(
	'maskID' => 'https://discord.com/api/webhooks/[discord web hook url]'
));*/
