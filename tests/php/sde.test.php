<?php
// Universe data from the Static Data Export over HTTP (sde.inc.php).
// Run: php tests/php/sde.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/sde.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}
function sde_fixture($dir, $table, array $rows, $gzip = false) {
	$body = implode("\n", array_map('json_encode', $rows)) . "\n";
	if ($gzip) file_put_contents($dir . '/' . $table . '.jsonl.gz', gzencode($body));
	else file_put_contents($dir . '/' . $table . '.jsonl', $body);
}
$n = function($en) { return array('en' => $en, 'de' => $en . ' (de)'); };

$dir = sys_get_temp_dir() . '/tw-sde-test-' . getmypid();
@mkdir($dir);
check(tp_sde_build($dir) === 'missing table mapSolarSystems', 'build: says which table is missing');

sde_fixture($dir, 'mapRegions', array(
	array('_key' => 10000002, 'name' => $n('The Forge')),
	array('_key' => 11000001, 'name' => $n('A-R00001'), 'wormholeClassID' => 1),
	array('_key' => 11000033, 'name' => $n('K-R00033'), 'wormholeClassID' => 14),
), true);
sde_fixture($dir, 'mapConstellations', array(
	array('_key' => 21000001, 'regionID' => 11000001, 'name' => $n('A-C00001')),
	array('_key' => 21000002, 'regionID' => 11000001, 'name' => $n('A-C00002'), 'wormholeClassID' => 2),
));
sde_fixture($dir, 'mapSolarSystems', array(
	array('_key' => 30000142, 'name' => $n('Jita'), 'securityStatus' => 0.9459131360054016, 'constellationID' => 20000020, 'regionID' => 10000002, 'factionID' => 500001, 'stargateIDs' => array(50001248)),
	array('_key' => 30000144, 'name' => $n('Perimeter'), 'securityStatus' => 0.95, 'constellationID' => 20000020, 'regionID' => 10000002, 'factionID' => 500001),
	array('_key' => 31000005, 'name' => $n('J100005'), 'securityStatus' => -0.99, 'constellationID' => 21000001, 'regionID' => 11000001),
	array('_key' => 31000006, 'name' => $n('J100006'), 'securityStatus' => -0.99, 'constellationID' => 21000002, 'regionID' => 11000001),
	array('_key' => 31000001, 'name' => $n('Sentinel MZ'), 'securityStatus' => -0.99, 'constellationID' => 21000334, 'regionID' => 11000033, 'wormholeClassID' => 14, 'factionID' => 500027),
	array('name' => $n('broken')),
), true);
sde_fixture($dir, 'mapStargates', array(
	array('_key' => 50001248, 'solarSystemID' => 30000142, 'destination' => array('solarSystemID' => 30000144, 'stargateID' => 50001249)),
	array('_key' => 50001249, 'solarSystemID' => 30000144, 'destination' => array('solarSystemID' => 30000142, 'stargateID' => 50001248)),
	array('_key' => 50001250, 'solarSystemID' => 30000144, 'destination' => array('stargateID' => 50001248)),  // destination by gate only
));
sde_fixture($dir, 'mapSecondarySuns', array(
	array('_key' => 40000001, 'solarSystemID' => 31000005, 'typeID' => 30574, 'effectBeaconTypeID' => 30669),
	array('_key' => 40000002, 'solarSystemID' => 31000001, 'typeID' => 45041, 'effectBeaconTypeID' => 30883),
));
sde_fixture($dir, 'factions', array(array('_key' => 500001, 'name' => $n('Caldari State')), array('_key' => 500027, 'name' => $n('Drifters'))));
sde_fixture($dir, 'groups', array(array('_key' => 25, 'categoryID' => 6, 'name' => $n('Frigate')), array('_key' => 995, 'categoryID' => 2, 'name' => $n('Secondary Sun'))));
sde_fixture($dir, 'types', array(
	array('_key' => 587, 'groupID' => 25, 'name' => $n('Rifter'), 'mass' => 1067000.0, 'published' => true),
	array('_key' => 582, 'groupID' => 25, 'name' => $n('Bantam'), 'mass' => 1480000, 'published' => true),
	array('_key' => 30574, 'groupID' => 995, 'name' => $n('Magnetar')),
	array('_key' => 45041, 'groupID' => 995, 'name' => $n('Red Giant')),
	array('_key' => 34, 'groupID' => 18, 'name' => $n('Tritanium'), 'mass' => 0),
), true);
file_put_contents($dir . '/types.jsonl.gz', gzencode("not json\n"), FILE_APPEND); // a junk line in a second gzip member is skipped

$b = tp_sde_build($dir);
check(is_array($b), 'build: works from gzip and plain files', is_string($b) ? $b : '');
check(array_keys($b['systems']) === array(30000142, 30000144, 31000001, 31000005, 31000006), 'build: systems sorted, broken rows dropped', json_encode(array_keys($b['systems'])));
check($b['systems'][30000142] === array('name' => 'Jita', 'security' => 0.945913, 'constellationID' => 20000020, 'regionID' => 10000002, 'factionID' => 500001), 'build: k-space system as combine.js has it', json_encode($b['systems'][30000142]));
check($b['systems'][31000005]['class'] === 1 && $b['systems'][31000005]['effect'] === 'Magnetar', 'build: class from the region, effect from the secondary sun');
check($b['systems'][31000006]['class'] === 2 && !isset($b['systems'][31000006]['effect']), 'build: constellation class wins over the region\'s');
check($b['systems'][31000001]['class'] === 14 && $b['systems'][31000001]['effect'] === 'Red Giant' && $b['systems'][31000001]['factionID'] === 500027, 'build: system class wins');
check($b['map']['shortest'] === array('142' => array('144' => 0), '144' => array('142' => 0)), 'build: gates both ways, by systemID - 30000000', json_encode($b['map']));
check($b['mass'] === array(582 => array('typeName' => 'Bantam', 'mass' => 1480000, 'groupID' => 25), 587 => array('typeName' => 'Rifter', 'mass' => 1067000, 'groupID' => 25)), 'build: ship masses and groups only, whole numbers stay whole', json_encode($b['mass']));
check($b['regions'][11000033] === array('name' => 'K-R00033') && $b['factions'][500027] === array('name' => 'Drifters'), 'build: region and faction names in English');

check(tp_sde_sane($b) === 'only 5 systems', 'sane: a thin build is refused', (string) tp_sde_sane($b));
check(tp_sde_sane($b, array('systems' => 1, 'regions' => 1, 'factions' => 1, 'jumps' => 1, 'mass' => 1)) === null, 'sane: passes with low limits');

// The current export names each row's ID (typeID, solarSystemID...) instead of _key,
// and puts a system's faction on its constellation or region
$dir2 = $dir . '/named';
@mkdir($dir2);
sde_fixture($dir2, 'mapRegions', array(array('regionID' => 10000002, 'name' => $n('The Forge'), 'factionID' => 500001)));
sde_fixture($dir2, 'mapConstellations', array(array('constellationID' => 20000020, 'regionID' => 10000002, 'name' => $n('Kimotoro'), 'factionID' => 500001)));
sde_fixture($dir2, 'mapSolarSystems', array(
	array('solarSystemID' => 30000142, 'name' => $n('Jita'), 'securityStatus' => 0.9459131360054016, 'constellationID' => 20000020, 'regionID' => 10000002),
	array('solarSystemID' => 30000144, 'name' => $n('Perimeter'), 'securityStatus' => 0.95, 'constellationID' => 20000020, 'regionID' => 10000002),
));
sde_fixture($dir2, 'mapStargates', array(
	array('stargateID' => 50001248, 'solarSystemID' => 30000142, 'typeID' => 29633, 'destination' => array('solarSystemID' => 30000144, 'stargateID' => 50001249)),
	array('stargateID' => 50001249, 'solarSystemID' => 30000144, 'typeID' => 29633, 'destination' => array('stargateID' => 50001248)),
));
sde_fixture($dir2, 'mapSecondarySuns', array());
sde_fixture($dir2, 'factions', array(array('factionID' => 500001, 'name' => $n('Caldari State'))));
sde_fixture($dir2, 'groups', array(array('groupID' => 894, 'categoryID' => 6, 'name' => $n('Heavy Interdiction Cruiser'))));
sde_fixture($dir2, 'types', array(array('typeID' => 11995, 'groupID' => 894, 'name' => $n('Onyx'), 'mass' => 15400000)));
$b2 = tp_sde_build($dir2);
check(is_array($b2) && count($b2['systems']) === 2 && $b2['regions'][10000002] === array('name' => 'The Forge'), 'build: named IDs read like _key', is_string($b2) ? $b2 : json_encode($b2['systems']));
check(is_array($b2) && $b2['systems'][30000142]['factionID'] === 500001, 'build: faction from the constellation when the system has none');
check(is_array($b2) && $b2['map']['shortest'] === array('142' => array('144' => 0), '144' => array('142' => 0)), 'build: named stargate IDs resolve', is_array($b2) ? json_encode($b2['map']) : '');
check(is_array($b2) && $b2['mass'] === array(11995 => array('typeName' => 'Onyx', 'mass' => 15400000, 'groupID' => 894)), 'build: named type and group IDs', is_array($b2) ? json_encode($b2['mass']) : '');
array_map('unlink', glob($dir2 . '/*'));
@rmdir($dir2);

// Merge into the current appData
$current = array(
	'systems' => array(31000005 => array('name' => 'J100005', 'statics' => array('OLD1')), 31000006 => array('name' => 'J100006', 'statics' => array('KEEP'))),
	'regions' => array(), 'factions' => array(),
	'wormholes' => array('Z142' => array('life' => '16 Hours'), 'A009' => array('life' => '16 Hours')),
	'map' => array(), 'effects' => array('Magnetar' => array()), 'mass' => array(), 'extra' => 1,
);
$m = tp_sde_merge($current, $b, array('J100005' => array('C247'), 'Jita' => array('NOPE')));
check(array_keys($m) === array_keys($current), 'merge: keys stay in their order');
check($m['wormholes'] === $current['wormholes'] && $m['effects'] === $current['effects'] && $m['extra'] === 1, 'merge: wormholes, effects and the rest untouched');
check($m['systems'][31000005]['statics'] === array('C247'), 'merge: statics from tools/statics.json');
check($m['systems'][31000006]['statics'] === array('KEEP'), 'merge: statics kept when the file has none');
check(!isset($m['systems'][30000142]['statics']), 'merge: no statics in k-space');

$d = tp_sde_diff($current, $m);
check(in_array('systems +3 -0 ~2', $d, true) && in_array('stargate map changed', $d, true), 'diff: says what changed', json_encode($d));
check(tp_sde_diff($m, $m) === array(), 'diff: nothing when equal');

// The bundle round-trips byte for byte, so a rebuild with no SDE changes rewrites nothing.
$js = file_get_contents($root . '/public/js/combine.js');
$app = tp_sde_read_appdata($js);
check(is_array($app) && tp_sde_js($app) === $js, 'bundle: combine.js reads and writes back identically');
check(tp_sde_read_appdata('var appData = ;') === null, 'bundle: junk reads as null');

// Writing the bundle
$t = $dir . '/combine.js';
file_put_contents($t, 'var appData = {"old": "a much longer body than the new one"}');
$ino = fileinode($t);
check(tp_sde_write($t, 'var appData = {}') && file_get_contents($t) === 'var appData = {}', 'write: replaces the whole file');
clearstatcache();
check(fileinode($t) === $ino, 'write: in place, so the owner is kept');
@unlink($t);
check(tp_sde_write($t, 'x') && file_get_contents($t) === 'x' && !is_file($t . '.tmp'), 'write: creates it when missing');

array_map('unlink', glob($dir . '/*'));
rmdir($dir);
echo PHP_EOL . ($failures ? $failures . ' failed' : 'all passed') . PHP_EOL;
exit($failures ? 1 : 0);
