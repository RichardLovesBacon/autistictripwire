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

// ---- Deep profile from killmails ----
$me = 500;
function km($time, $system, $victim, $attackers) {
	return array('killmail_time' => $time, 'solar_system_id' => $system, 'victim' => $victim, 'attackers' => $attackers);
}
function att($char, $corp, $alliance = null, $ship = 0, $weapon = 0) {
	return array('character_id' => $char, 'corporation_id' => $corp, 'alliance_id' => $alliance, 'ship_type_id' => $ship, 'weapon_type_id' => $weapon);
}
$names = array(21096 => 'Cynosural Field Generator I', 28646 => 'Covert Cynosural Field Generator I', 3520 => 'Large Shield Extender II', 43552 => 'Shield Command Burst II', 14 => 'Small Smartbomb I');
$groups = array(22428 => 'Black Ops', 11202 => 'Heavy Interdiction Cruiser', 587 => 'Frigate', 12034 => 'Stealth Bomber');
$losses = array(
	9001 => km('2026-12-01T10:00:00Z', 30000142, array('character_id' => $me, 'ship_type_id' => 587, 'items' => array(array('item_type_id' => 21096))), array(att(1, 10), att(2, 10), att(3, 10), att(4, 10), att(5, 10))),
	9002 => km('2026-12-02T10:00:00Z', 30000144, array('character_id' => $me, 'ship_type_id' => 22428, 'items' => array(array('item_type_id' => 28646), array('item_type_id' => 3520))), array(att(1, 10))),
	9003 => km('2026-12-03T10:00:00Z', 30000145, array('character_id' => $me, 'ship_type_id' => 587, 'items' => array(array('item_type_id' => 43552))), array(att(1, 10))),
	// Crowd loss five minutes after their kill 8002 in the same system: second bait-like fight.
	9004 => km('2026-12-02T09:05:00Z', 30000150, array('character_id' => $me, 'ship_type_id' => 587), array(att(1, 10), att(2, 10), att(3, 10), att(4, 10), att(5, 10), att(6, 10))),
);
$kills = array(
	// Same system as loss 9001, five minutes before it: bait pattern.
	8001 => km('2026-12-01T09:55:00Z', 30000142, array('character_id' => 7), array(att($me, 100, 200, 11202), att(600, 300, 400), att(601, 301, 400))),
	8002 => km('2026-12-02T09:00:00Z', 30000150, array('character_id' => 8), array(att($me, 100, 200, 11202), att(600, 300, 400), att(0, 1000125))),
	8003 => km('2026-12-03T09:00:00Z', 30000151, array('character_id' => 9), array(att($me, 100, 200, 12034, 14), att(602, 100, 200))),
);
$zkb = array(8003 => array('labels' => array('awox', 'solo')), 8002 => array('labels' => array('ganked')));
$prof = tp_intel_profile($me, $kills, $losses, $zkb, $names, $groups);
$tagKeys = array_column($prof['tags'], 'count', 'key');
check(isset($tagKeys['cyno']) && isset($tagKeys['covert-cyno']), 'cyno and covert cyno from one loss each', json_encode($tagKeys));
check(isset($tagKeys['blops']), 'black ops hull from one loss');
check(isset($tagKeys['hic']) && $tagKeys['hic'] === 2, 'HIC flown on two kills');
check(!isset($tagKeys['booster']) && !isset($tagKeys['bomber']) && !isset($tagKeys['smartbomb']), 'single weak signals ignored', json_encode($tagKeys));
check(isset($tagKeys['bait']) && $tagKeys['bait'] === 2, 'bait: two crowd losses next to own kills', json_encode($tagKeys));
$one = tp_intel_profile($me, $kills, array_diff_key($losses, array(9004 => 1)), $zkb, $names, $groups);
check(!in_array('bait', array_column($one['tags'], 'key'), true), 'bait: one such loss is not enough');
check(isset($tagKeys['awox']) && !isset($tagKeys['ganker']), 'awox from label; one gank is not enough');
check($prof['flyWith']['alliances'][0]['id'] === 400 && $prof['flyWith']['alliances'][0]['kills'] === 2, 'flies with alliance 400 on 2 kills', json_encode($prof['flyWith']));
check(abs($prof['flyWith']['alliances'][0]['share'] - 0.67) < 0.01, 'share of kills');
check(!in_array(1000125, array_column($prof['flyWith']['corporations'], 'id'), true), 'NPC attackers ignored');
check($prof['sample'] === array('kills' => 3, 'losses' => 4) && $prof['avgFleet'] === 2.7, 'sample and fleet size', json_encode($prof));
$empty = tp_intel_profile($me, array(), array(), array(), array(), array());
check($empty['tags'] === array() && $empty['avgFleet'] === null, 'no mails, no tags');

$list = array(array('killmail_id' => 5, 'zkb' => array('hash' => 'a')), array('killmail_id' => 9, 'zkb' => array('hash' => 'b')), array('killmail_id' => 7, 'zkb' => array('hash' => 'c')), array('bad' => 1));
check(array_keys(tp_intel_newest($list, 2)) === array(9, 7), 'newest killmails first, capped');
check(tp_intel_newest(null, 5) === array(), 'newest: no answer');

// ---- Shared pins are rebuilt from scratch ----
$dirty = array(
	array('id' => '42', 'name' => str_repeat('x', 80), 'ships' => array(array('id' => 587, 'name' => 'Rifter'), 'junk'),
		'corporation' => array('id' => 5, 'name' => '<b>Corp</b>'), 'alliance' => array('id' => 0, 'name' => 'none'),
		'stats' => array('known' => 1, 'kills' => '12', 'danger' => 250, 'gang' => -5, 'lastActiveMonth' => '<script>', 'topShips' => array(array('id' => 1, 'name' => 'A', 'kills' => 2)), 'evil' => 'x'),
		'profile' => array('tags' => array(array('key' => 'cyno', 'label' => '<img onerror=alert(1)>', 'level' => 'x" onclick="y', 'count' => 3), array('key' => 'made-up')),
			'flyWith' => array('alliances' => array(array('id' => 9, 'name' => 'Ally', 'kills' => 4, 'share' => 7))), 'avgFleet' => '3.33', 'sample' => array('kills' => 30, 'losses' => 20))),
	array('id' => 'abc'),
	'not a pilot',
);
$clean = tp_intel_clean_pin($dirty);
check(count($clean) === 1 && $clean[0]['id'] === 42, 'pin: only real pilots kept', json_encode($clean));
check(mb_strlen($clean[0]['name']) === 37 && count($clean[0]['ships']) === 1 && $clean[0]['alliance'] === null, 'pin: lengths, ships, empty alliance');
check($clean[0]['stats']['danger'] === 100 && $clean[0]['stats']['gang'] === 0 && $clean[0]['stats']['kills'] === 12 && $clean[0]['stats']['lastActiveMonth'] === null && !isset($clean[0]['stats']['evil']), 'pin: stats clamped and typed');
check(count($clean[0]['profile']['tags']) === 1 && $clean[0]['profile']['tags'][0]['label'] === 'Cyno' && $clean[0]['profile']['tags'][0]['level'] === 'bad', 'pin: tags rebuilt from server meta', json_encode($clean[0]['profile']['tags']));
check($clean[0]['profile']['flyWith']['alliances'][0]['share'] === 1.0 && $clean[0]['profile']['flyWith']['corporations'] === array() && $clean[0]['profile']['avgFleet'] === 3.3, 'pin: flies-with clamped');
check(tp_intel_clean_pin('nope') === array() && count(tp_intel_clean_pin(array_fill(0, 150, array('id' => 1)))) === TP_INTEL_MAX_PILOTS, 'pin: bad input and cap');

echo $failures ? "$failures failure(s)" . PHP_EOL : 'all passed' . PHP_EOL;
exit($failures ? 1 : 0);
