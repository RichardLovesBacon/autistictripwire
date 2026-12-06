<?php
// Paste-to-intel parsing: which cells are pilots, which are ships, how they pair.
// Run: php tests/php/intel.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/intel.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}
function r($id, $name) { return array('id' => $id, 'name' => $name); }

// What ESI would say about these names.
$resolved = array(
	'characters' => array(
		'chribba' => r(196379789, 'Chribba'),
		'some pilot' => r(1001, 'Some Pilot'),
		'other guy' => r(1002, 'Other Guy'),
		'rifter' => r(1003, 'Rifter'),          // a pilot named after a ship
	),
	'inventory_types' => array(
		'rifter' => r(587, 'Rifter'),
		'loki' => r(29990, 'Loki'),
		'sabre' => r(22456, 'Sabre'),
	),
);

// Local member list: one name per line.
$p = tp_intel_pilots(tp_intel_lines("Chribba\nSome Pilot\n\nOther Guy\n"), $resolved);
check(count($p) === 3, 'local: three pilots', json_encode($p));
check($p[0]['name'] === 'Chribba' && $p[0]['ships'] === array(), 'local: no ships');

// Overview copy: columns in any order, distances ignored, ticker suffix stripped.
$overview = "12 km\tChribba\tLoki\n"
	. "Sabre\t3,400 m\tSome Pilot [ABC] <XYZ>\n"
	. "45 km\tLoki\tOther Guy\n";
$p = tp_intel_pilots(tp_intel_lines($overview), $resolved);
check(count($p) === 3, 'overview: three pilots', json_encode($p));
check($p[0]['ships'][0]['name'] === 'Loki', 'overview: Chribba in a Loki');
check($p[1]['name'] === 'Some Pilot' && $p[1]['ships'][0]['name'] === 'Sabre', 'overview: ticker stripped, ship found', json_encode($p[1]));

// A pilot called "Rifter" alone on a line is the pilot; next to another pilot it is the ship.
$p = tp_intel_pilots(tp_intel_lines("Rifter\nChribba\tRifter"), $resolved);
check(count($p) === 2 && $p[0]['id'] === 1003, 'ambiguous name alone is a pilot', json_encode($p));
check($p[1]['id'] === 196379789 && $p[1]['ships'][0]['id'] === 587, 'ambiguous name beside a pilot is a ship', json_encode($p[1]));

// Same pilot seen twice in two ships: one row, both ships.
$p = tp_intel_pilots(tp_intel_lines("Chribba\tLoki\nChribba\tSabre"), $resolved);
check(count($p) === 1 && count($p[0]['ships']) === 2 && $p[0]['lines'] === 2, 'repeat pilot merges ships', json_encode($p));

// Two pilots on one line: no ship guessed.
$p = tp_intel_pilots(tp_intel_lines("Chribba\tOther Guy\tLoki"), $resolved);
check(count($p) === 2 && !$p[0]['ships'] && !$p[1]['ships'], 'two pilots on a line get no ship');

// Cap.
$p = tp_intel_pilots(tp_intel_lines("Chribba\nSome Pilot\nOther Guy"), $resolved, 2);
check(count($p) === 2, 'pilot cap');

// Cells that can never be names.
check(tp_intel_cell_candidates('1,234 km') === array(), 'distance is not a name');
check(tp_intel_cell_candidates('  ') === array(), 'blank is not a name');
check(tp_intel_cell_candidates('Some Pilot [ABC]') === array('Some Pilot [ABC]', 'Some Pilot'), 'ticker variant');

// zKillboard stats summary.
$stats = array(
	'shipsDestroyed' => 120, 'shipsLost' => 30, 'iskDestroyed' => 9.5e9, 'iskLost' => 1.2e9,
	'soloKills' => 12, 'dangerRatio' => 80, 'gangRatio' => 90,
	'activepvp' => array('kills' => array('type' => 'Total Kills', 'count' => 7)),
	'info' => array('secStatus' => -4.987),
	'months' => array('202611' => array('year' => 2026, 'month' => 11), '202512' => array('year' => 2025, 'month' => 12)),
	'topLists' => array(
		array('type' => 'character', 'values' => array()),
		array('type' => 'shipType', 'values' => array(array('shipTypeID' => 29990, 'shipName' => 'Loki', 'kills' => 5))),
	),
);
$s = tp_intel_summarise_stats($stats);
check($s['known'] && $s['kills'] === 120 && $s['losses'] === 30 && $s['danger'] === 80, 'stats: counts');
check($s['recentKills'] === 7 && $s['secStatus'] === -5.0 && $s['lastActiveMonth'] === '2026-11', 'stats: recent, sec, month', json_encode($s));
check($s['topShips'][0]['name'] === 'Loki' && $s['topShips'][0]['kills'] === 5, 'stats: top ship');
$s = tp_intel_summarise_stats(null);
check(!$s['known'] && $s['kills'] === 0 && $s['topShips'] === array(), 'stats: unknown pilot');
$s = tp_intel_summarise_stats(array());
check(!$s['known'], 'stats: empty answer');

echo $failures ? "$failures failure(s)" . PHP_EOL : 'all passed' . PHP_EOL;
exit($failures ? 1 : 0);
