<?php

// Place all app configs here. Values come from environment variables (see .env.example)
// with the defaults below used when a variable is not set.
date_default_timezone_set('UTC');

function tripwire_env($name, $default) {
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
}

// Application name
define('APP_NAME', tripwire_env('APP_NAME', 'Tripwire'));

// Content file server (Use CDN here if you have one) - used for serving images, css, js files
define('CDN_DOMAIN', tripwire_env('CDN_DOMAIN', 'localhost'));

// EVE SDE database name
define('EVE_DUMP', tripwire_env('EVE_DUMP', 'eve_sde'));

// Enable Tripwire API?
define('TRIPWIRE_API', filter_var(tripwire_env('TRIPWIRE_API', 'false'), FILTER_VALIDATE_BOOLEAN));

// EVE API userAgent
define('USER_AGENT', tripwire_env('USER_AGENT', 'Tripwire Server - adminEmail@example.com'));

// EVE SSO info (https://developers.eveonline.com/applications)
define('EVE_SSO_CLIENT', tripwire_env('EVE_SSO_CLIENT', 'clientID'));
define('EVE_SSO_SECRET', tripwire_env('EVE_SSO_SECRET', 'secret'));
define('EVE_SSO_REDIRECT', tripwire_env('EVE_SSO_REDIRECT', 'http://localhost/index.php?mode=sso'));
