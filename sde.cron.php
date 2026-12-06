<?php
// Keeps public/js/combine.js in step with EVE's Static Data Export: new
// systems, regions, stargates and ship hulls show up without anyone
// rebuilding the bundle by hand. Run daily; each run asks sde.evetech.net
// whether the tables changed (ETag) and only downloads the ones that did.
//
//   php sde.cron.php              check, download what changed, rewrite combine.js if the data differs
//   php sde.cron.php --dry-run    the same, but only say what would change
//   php sde.cron.php --dir=PATH   build from <table>.jsonl files already in PATH (no downloads)
//
// Set SDE_AUTO_REFRESH to false in config.php to turn it off.

ini_set('display_errors', 'On');
ini_set('memory_limit', '1024M');
date_default_timezone_set('UTC');

require('config.php');
require_once('thirdparty.inc.php');
require_once('sde.inc.php');

$opts = getopt('', array('dry-run', 'dir:', 'force'));
$dry = isset($opts['dry-run']);
$say = function($m) { echo gmdate('Y-m-d H:i:s') . ' sde: ' . $m . PHP_EOL; };

if (defined('SDE_AUTO_REFRESH') && !SDE_AUTO_REFRESH && !isset($opts['dir']) && !isset($opts['force'])) {
	$say('SDE_AUTO_REFRESH is off');
	exit(0);
}

$target = dirname(__FILE__) . '/public/js/combine.js';
$dir = isset($opts['dir']) ? rtrim($opts['dir'], '/') : tp_sde_dir();

if (!isset($opts['dir'])) {
	$lock = fopen($dir . '/.lock', 'c');
	if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { $say('another run is in progress'); exit(0); }
	$changed = array();
	foreach (explode(',', TP_SDE_TABLES) as $t) {
		$r = tp_sde_fetch($t, $dir);
		if ($r === 'changed') $changed[] = $t;
		elseif ($r !== 'unchanged') { $say('download failed, combine.js left as it is: ' . $r); exit(1); }
	}
	if (!$changed && !isset($opts['force']) && is_file($dir . '/built')) { $say('no SDE tables changed'); exit(0); }
	@unlink($dir . '/built'); // rebuilt until a run gets all the way through
	$say('changed tables: ' . ($changed ? implode(', ', $changed) : 'none (rebuilding anyway)'));
}

$build = tp_sde_build($dir);
if (is_string($build)) { $say('build failed: ' . $build); exit(1); }
if ($why = tp_sde_sane($build)) { $say('build looks wrong (' . $why . '), combine.js left as it is'); exit(1); }

$current = tp_sde_read_appdata((string) @file_get_contents($target));
if ($current === null) { $say('cannot read ' . $target); exit(1); }
$statics = json_decode((string) @file_get_contents(dirname(__FILE__) . '/tools/statics.json'), true);
$next = tp_sde_merge($current, $build, is_array($statics) ? $statics : array());

$diff = tp_sde_diff($current, $next);
$done = function() use ($opts, $dir, $dry) { if (!isset($opts['dir']) && !$dry) @touch($dir . '/built'); };
if (!$diff) { $done(); $say('universe data unchanged'); exit(0); }
$say(($dry ? 'would change: ' : 'changes: ') . implode('; ', $diff));
if ($dry) exit(0);

$tmp = $target . '.tmp';
if (@file_put_contents($tmp, tp_sde_js($next)) === false || !@rename($tmp, $target)) {
	@unlink($tmp);
	$say('cannot write ' . $target . ' (is public/js writable by this user?)');
	exit(1);
}
$done();
$say('wrote ' . $target);
