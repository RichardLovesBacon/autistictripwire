<?php
// Wars still running, for Intel's war-target flag (universe.inc.php).
// Reads the newest war IDs from ESI (/wars, up to TP_WARS_PAGES pages of
// 2000) and each war's details, and keeps the unfinished ones in
// cache/thirdparty/wars-active.json. Run hourly; the first run reads a few
// thousand war details, later runs mostly hit the cache.
//   php wars.cron.php

ini_set('display_errors', 'On');
date_default_timezone_set('UTC');

require('config.php');
require_once('thirdparty.inc.php');
require_once('universe.inc.php');

$n = tp_wars_refresh();
echo gmdate('Y-m-d H:i:s') . ' wars: ' . ($n === null ? 'ESI /wars unavailable, kept the previous list' : $n . ' wars running') . PHP_EOL;
