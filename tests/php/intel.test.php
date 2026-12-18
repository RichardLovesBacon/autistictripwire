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

// ---- Structures from D-Scan and the overview ----
$ti = array(
	35833 => array('name' => 'Fortizar', 'groupID' => 1657, 'group' => 'Citadel', 'categoryID' => 65),
	35832 => array('name' => 'Astrahus', 'groupID' => 1657, 'group' => 'Citadel', 'categoryID' => 65),
	587 => array('name' => 'Rifter', 'groupID' => 25, 'group' => 'Frigate', 'categoryID' => 6),
	2233 => array('name' => 'Customs Office', 'groupID' => 1025, 'group' => 'Orbital Infrastructure', 'categoryID' => 46),
	16213 => array('name' => 'Caldari Control Tower', 'groupID' => 365, 'group' => 'Control Tower', 'categoryID' => 23),
	16694 => array('name' => 'Small Railgun Battery', 'groupID' => 430, 'group' => 'Hybrid Sentry', 'categoryID' => 23),
);
$res = array(
	'inventory_types' => array('fortizar' => r(35833, 'Fortizar'), 'astrahus' => r(35832, 'Astrahus'), 'rifter' => r(587, 'Rifter'), 'customs office' => r(2233, 'Customs Office')),
	'corporations' => array('some corp' => r(98000001, 'Some Corp')),
	'alliances' => array('some alliance' => r(99000001, 'Some Alliance')),
	'characters' => array('fort' => r(5, 'Fort'), 'fortizar' => r(6, 'Fortizar')),
);
check(tp_intel_is_structure($ti[35833]) && tp_intel_is_structure($ti[2233]) && tp_intel_is_structure($ti[16213]), 'structures: citadel, customs office, control tower');
check(tp_intel_structure_family($ti[35833]) === 'upwell' && tp_intel_structure_family(array('name' => 'Standup Einherji I', 'categoryID' => 87)) === 'upwell'
	&& tp_intel_structure_family(array('name' => 'Standup Multirole Missile Launcher I', 'categoryID' => 66)) === 'upwell', 'structures: citadels, their modules and fighters are one family');
check(tp_intel_structure_family($ti[16694]) === 'pos' && tp_intel_structure_family($ti[2233]) === 'orbital' && tp_intel_structure_family($ti[587]) === null, 'structures: POS, orbital, ships');
check(!tp_intel_is_structure($ti[587]) && !tp_intel_is_structure($ti[16694]) && !tp_intel_is_structure(null), 'structures: not ships or POS guns');

$dscan = "35833\tJ123456 - Home\tFortizar\t-\n587\tSome Rifter\tRifter\t1.2 AU\n2233\tCustoms Office (J123456 V)\tCustoms Office\t3.1 AU\n35833\tJ123456 - Home\tFortizar\t-\n";
$dl = tp_intel_lines($dscan);
check($dl[0]['typeID'] === 35833 && !isset(tp_intel_lines("12 km\tChribba\tLoki")[0]['typeID']), 'structures: D-Scan lines carry their typeID', json_encode($dl[0]));
check(tp_intel_pilots($dl, $res + array('characters' => array('rifter' => r(1003, 'Rifter')))) === array(), 'structures: D-Scan lines are never pilots');
// ESI can't resolve every structure name (it doesn't know "Customs Office"); D-Scan's typeID still works.
$noCo = $res;
unset($noCo['inventory_types']['customs office']);
$s = tp_intel_structures($dl, $noCo, $ti);
check(count($s) === 2 && $s[1]['type']['id'] === 2233 && $s[1]['type']['name'] === 'Customs Office', 'structures: D-Scan type from its ID', json_encode($s));
$s = tp_intel_structures($dl, $res, $ti);
check(count($s) === 2, 'structures: dscan finds two, not the Rifter', json_encode($s));
check($s[0]['type']['id'] === 35833 && $s[0]['name'] === 'J123456 - Home' && $s[0]['count'] === 2 && $s[0]['type']['group'] === 'Citadel' && $s[0]['type']['family'] === 'upwell', 'structures: dscan Fortizar named, counted twice', json_encode($s[0]));
check($s[1]['type']['id'] === 2233 && $s[1]['name'] === 'Customs Office (J123456 V)', 'structures: customs office keeps its planet name', json_encode($s[1]));
check($s[0]['corporation'] === null && $s[0]['tickers'] === array('corporation' => null, 'alliance' => null), 'structures: dscan has no owner');

$s = tp_intel_structures(tp_intel_lines("12 km\tKeepstar Name\tAstrahus\tCitadel\tSome Corp\tSome Alliance"), $res, $ti);
check(count($s) === 1 && $s[0]['name'] === 'Keepstar Name' && $s[0]['corporation']['id'] === 98000001 && $s[0]['alliance']['id'] === 99000001, 'structures: overview owner columns, group column skipped', json_encode($s));

$s = tp_intel_structures(tp_intel_lines("Astrahus\tMy Hole\t[ABC]\t<XYZ>\t25 km"), $res, $ti);
check(count($s) === 1 && $s[0]['name'] === 'My Hole' && $s[0]['tickers'] === array('corporation' => 'ABC', 'alliance' => 'XYZ') && $s[0]['corporation'] === null, 'structures: overview tickers', json_encode($s));

$s = tp_intel_structures(tp_intel_lines("35832\tA\tAstrahus\t-\n35832\tA\tAstrahus\t-\tSome Corp"), $res, $ti);
check(count($s) === 1 && $s[0]['count'] === 2 && $s[0]['corporation']['id'] === 98000001, 'structures: owner from a later line of the same structure', json_encode($s));

check(tp_intel_pilots(tp_intel_lines("Fort\tFortizar\t12 km"), $res, 100, array(35833 => true)) === array(), 'structures: a structure line is not a pilot');
$p = tp_intel_pilots(tp_intel_lines("Fort\tFortizar\t12 km"), $res);
check(count($p) === 1, 'structures: without skip types it would have been', json_encode($p));
$p = tp_intel_pilots(tp_intel_lines("Fortizar"), $res, 100, array(35833 => true));
check(count($p) === 1 && $p[0]['id'] === 6, 'structures: a Local line named like a structure stays a pilot', json_encode($p));

// ---- Structure owners and residents from a system's killmails ----
$fort = array('corporation_id' => 98000001, 'alliance_id' => 99000001, 'ship_type_id' => 35833, 'damage_done' => 100);
$mails = array(
	array('killmail_id' => 101, 'killmail_time' => '2026-11-01T10:00:00Z',
		'victim' => array('character_id' => 1, 'corporation_id' => 98000002, 'alliance_id' => 99000002, 'ship_type_id' => 587),
		'attackers' => array($fort,
			array('character_id' => 2, 'corporation_id' => 98000001, 'alliance_id' => 99000001, 'ship_type_id' => 587),
			array('character_id' => 4, 'corporation_id' => 98000001, 'alliance_id' => 99000001, 'ship_type_id' => 587),
			array('corporation_id' => 1000125, 'ship_type_id' => 999))),
	array('killmail_id' => 102, 'killmail_time' => '2026-11-02T10:00:00Z',
		'victim' => array('corporation_id' => 98000003, 'ship_type_id' => 35832),
		'attackers' => array(array('character_id' => 2, 'corporation_id' => 98000001, 'alliance_id' => 99000001, 'ship_type_id' => 587))),
	array('killmail_id' => 103, 'killmail_time' => '2026-11-03T10:00:00Z',
		'victim' => array('character_id' => 3, 'corporation_id' => 98000002, 'alliance_id' => 99000002, 'ship_type_id' => 587),
		'attackers' => array($fort, $fort)),
	array('killmail_id' => 104, 'killmail_time' => '2026-11-04T10:00:00Z',
		'victim' => array('character_id' => 5, 'corporation_id' => 1000167, 'ship_type_id' => 587),
		'attackers' => array(array('corporation_id' => 500021, 'ship_type_id' => 30000))),
);
$ev = tp_intel_system_evidence($mails);
check(count($ev['sightings']) === 2, 'evidence: Fortizar and Astrahus, no NPCs', json_encode($ev['sightings']));
$f = $ev['sightings'][0];
check($f['typeID'] === 35833 && $f['corporationID'] === 98000001 && $f['allianceID'] === 99000001 && $f['shot'] === 2 && $f['lost'] === 0, 'evidence: Fortizar shot twice (once per mail)', json_encode($f));
check($f['last'] === strtotime('2026-11-03T10:00:00Z') && $f['first'] === strtotime('2026-11-01T10:00:00Z') && $f['killmailID'] === 103, 'evidence: newest first, links its newest mail', json_encode($f));
$a = $ev['sightings'][1];
check($a['typeID'] === 35832 && $a['corporationID'] === 98000003 && $a['allianceID'] === null && $a['lost'] === 1 && $a['shot'] === 0, 'evidence: Astrahus lost', json_encode($a));
// Both alliances have two mails; the tie goes to the one seen most recently.
$r0 = $ev['residents'][0];
check($r0['kind'] === 'alliance' && $r0['id'] === 99000002 && $r0['losses'] === 2 && $r0['kills'] === 0, 'evidence: victims counted, newest first on a tie', json_encode($ev['residents']));
$r1 = $ev['residents'][1];
check($r1['id'] === 99000001 && $r1['kills'] === 2 && $r1['losses'] === 0 && count($ev['residents']) === 2, 'evidence: attackers once per kill, NPC-corp pilot left out', json_encode($ev['residents']));
check($r1['days'] === 2 && $r1['withStructure'] === array(98000001 => 1) && $r0['withStructure'] === array(), 'evidence: days seen, and kills the Fortizar shot on too', json_encode($ev['residents']));
check($ev['sample'] === array('mails' => 4, 'from' => strtotime('2026-11-01T10:00:00Z'), 'to' => strtotime('2026-11-04T10:00:00Z')), 'evidence: sample', json_encode($ev['sample']));
check(tp_intel_system_evidence(array())['sample'] === array('mails' => 0, 'from' => null, 'to' => null), 'evidence: no mails');

// ---- Who a group flies with and shoots ----
$us = array(array('character_id' => 10, 'corporation_id' => 98000001, 'alliance_id' => 99000001), array('character_id' => 11, 'corporation_id' => 98000001, 'alliance_id' => 99000001));
$friend = array('character_id' => 20, 'corporation_id' => 98000009);
$kills = array(
	array('victim' => array('character_id' => 30, 'corporation_id' => 98000050, 'alliance_id' => 99000005), 'attackers' => array_merge($us, array($friend, $friend))),
	array('victim' => array('character_id' => 31, 'corporation_id' => 98000050, 'alliance_id' => 99000005), 'attackers' => array_merge($us, array($friend))),
	array('victim' => array('character_id' => 32, 'corporation_id' => 98000060), 'attackers' => array_merge($us, array(array('corporation_id' => 1000125, 'ship_type_id' => 1)))),
);
$as = tp_intel_org_associates($kills, array('corporation' => array(98000001), 'alliance' => array(99000001)));
check(count($as['flyWith']) === 1 && $as['flyWith'][0] === array('kind' => 'corporation', 'id' => 98000009, 'kills' => 2, 'share' => 0.67), 'associates: friend corp once per kill, own side left out', json_encode($as['flyWith']));
check($as['targets'][0] === array('kind' => 'alliance', 'id' => 99000005, 'kills' => 2) && $as['targets'][1] === array('kind' => 'corporation', 'id' => 98000060, 'kills' => 1), 'associates: targets by alliance, else corp', json_encode($as['targets']));
check($as['avgFleet'] === round(10 / 3, 1) && $as['sample'] === 3, 'associates: average fleet and sample', json_encode($as));
$as = tp_intel_org_associates($kills, array());
check($as['flyWith'][0]['kind'] === 'alliance' && $as['flyWith'][0]['id'] === 99000001 && $as['flyWith'][0]['kills'] === 3, 'associates: an alliance shows when not excluded', json_encode($as['flyWith']));
check(tp_intel_org_associates(array(), array())['avgFleet'] === null, 'associates: no kills');

// ---- Corp / alliance zKillboard stats ----
$os = tp_intel_summarise_org_stats(array('shipsDestroyed' => 10, 'shipsLost' => 5, 'dangerRatio' => 60, 'gangRatio' => 80, 'avgGangSize' => 4.56,
	'activepvp' => array('characters' => array('count' => 7), 'systems' => array('count' => 3), 'kills' => array('count' => 12)),
	'topLists' => array(
		array('type' => 'character', 'values' => array(array('characterID' => 1, 'characterName' => 'A', 'kills' => 3))),
		array('type' => 'solarSystem', 'values' => array(array('solarSystemID' => 31000005, 'solarSystemName' => 'Thera', 'kills' => 9, 'solarSystemSecurity' => '-0.99', 'regionName' => 'G-R00031'))),
	)));
check($os['known'] && $os['kills'] === 10 && $os['danger'] === 60 && $os['recentKills'] === 12, 'org stats: base numbers', json_encode($os));
check($os['activePilots'] === 7 && $os['activeSystems'] === 3 && $os['avgGang'] === 4.6 && !array_key_exists('secStatus', $os), 'org stats: activity', json_encode($os));
check($os['topPilots'] === array(array('id' => 1, 'name' => 'A', 'kills' => 3)), 'org stats: top pilots', json_encode($os['topPilots']));
check($os['topSystems'][0]['id'] === 31000005 && $os['topSystems'][0]['security'] === -1.0 && $os['topSystems'][0]['region'] === 'G-R00031', 'org stats: top systems', json_encode($os['topSystems']));
$os = tp_intel_summarise_org_stats(null);
check(!$os['known'] && $os['topPilots'] === array() && $os['avgGang'] === null, 'org stats: empty answer');


// ---- Corporations and alliances named on their own (Show Info) ----
$or = array(
	'corporations' => array('pandemic horde inc.' => r(98388312, 'Pandemic Horde Inc.'), 'some corp' => r(98000001, 'Some Corp'), 'twin' => r(98000077, 'Twin')),
	'alliances' => array('goonswarm federation' => r(1354830081, 'Goonswarm Federation')),
	'characters' => array('chribba' => r(196379789, 'Chribba'), 'twin' => r(5005, 'Twin')),
	'inventory_types' => array('astrahus' => r(35832, 'Astrahus'), 'loki' => r(29990, 'Loki')),
);
$o = tp_intel_orgs(tp_intel_lines("Pandemic Horde Inc."), $or);
check($o === array(array('kind' => 'corporation', 'id' => 98388312, 'name' => 'Pandemic Horde Inc.')), 'orgs: a corp name on its own', json_encode($o));
$o = tp_intel_orgs(tp_intel_lines("Goonswarm Federation [CONDI]\n  Pandemic Horde Inc.  \nGoonswarm Federation"), $or);
check(count($o) === 2 && $o[0]['kind'] === 'alliance' && $o[0]['id'] === 1354830081 && $o[1]['id'] === 98388312, 'orgs: ticker stripped, list, no duplicates', json_encode($o));
$o = tp_intel_orgs(tp_intel_lines("Chribba\n12 km\tChribba\tLoki\tSome Corp"), $or);
check($o === array(), 'orgs: pilots and their overview corp column are not listed', json_encode($o));
$o = tp_intel_orgs(tp_intel_lines("Astrahus\tMy Hole\tSome Corp\n35832\tA\tAstrahus\t-"), $or, array(35832 => true));
check($o === array(), 'orgs: structure owners and D-Scan lines are not listed', json_encode($o));
$o = tp_intel_orgs(tp_intel_lines("Twin"), $or);
check(count($o) === 1 && $o[0]['id'] === 98000077, 'orgs: a lone name that is also a pilot still counts', json_encode($o));
check(count(tp_intel_pilots(tp_intel_lines("Twin"), $or)) === 1, 'orgs: ...and stays a pilot too');

// ---- Formats EVE copies: kill reports, chat, links ----
$km = "2026.12.06 20:01:02\n\nVictim: Some Pilot\nCorp: Some Corp\nAlliance: None\nFaction: Unknown\nDestroyed: Loki\nSystem: J123456\nSecurity: -1.0\nDamage Taken: 12345\n\n"
	. "Involved parties:\n\nName: Chribba (laid the final blow)\nSecurity: 5.0\nCorp: Pandemic Horde Inc.\nAlliance: Goonswarm Federation\nFaction: None\nShip: Sabre\nWeapon: 125mm Gatling AutoCannon II\nDamage Done: 9000\n\n"
	. "Name: Guristas Destroyer / Guristas Pirates\nDamage Done: 10\n\n"
	. "Destroyed items:\n\nWarp Scrambler II\nLoki Core - Immobility Drivers, Qty: 1\n\nDropped items:\n\nNanite Repair Paste, Qty: 50 (Cargo)\n";
$pr = tp_intel_prepare($km);
check($pr['text'] === "Some Pilot\tLoki\tSome Corp\nChribba\tSabre\tPandemic Horde Inc.\tGoonswarm Federation", 'formats: kill report becomes one line per person, items dropped', json_encode($pr['text']));
check($pr['kind'] === 'killmail' && $pr['killmail'] === array('system' => 'J123456', 'time' => '2026-12-06 20:01'), 'formats: kill report says where and when', json_encode($pr));
$kmRes = array('characters' => array('some pilot' => r(1001, 'Some Pilot'), 'chribba' => r(196379789, 'Chribba')),
	'inventory_types' => array('loki' => r(29990, 'Loki'), 'sabre' => r(22456, 'Sabre')),
	'corporations' => array('some corp' => r(98000001, 'Some Corp'), 'pandemic horde inc.' => r(98388312, 'Pandemic Horde Inc.')),
	'alliances' => array('goonswarm federation' => r(1354830081, 'Goonswarm Federation')));
$p = tp_intel_pilots(tp_intel_lines($pr['text']), $kmRes);
check(count($p) === 2 && $p[0]['ships'][0]['name'] === 'Loki' && $p[1]['name'] === 'Chribba' && $p[1]['ships'][0]['name'] === 'Sabre', 'formats: kill report pilots with their ships', json_encode($p));
check(tp_intel_orgs(tp_intel_lines($pr['text']), $kmRes) === array(), 'formats: kill report corps are the pilots\', not listed again');

$pr = tp_intel_prepare("[ 2026.12.06 20:00:00 ] Chribba > red in local\n[ 2026.12.06 20:00:05 ] Some Pilot > o7");
check($pr['text'] === "Chribba\nSome Pilot" && $pr['refs'] === array() && $pr['kind'] === 'chat', 'formats: chat lines give the speaker', json_encode($pr));

$pr = tp_intel_prepare("[ 2026.12.06 20:00:00 ] Some Pilot > <url=showinfo:1377//90000001>Bad Guy</url> in <url=showinfo:5//31000005>Thera</url>, corp <url=showinfo:2//98000009>Bad Corp</url> <url=showinfo:16159//99000009>Bad Alliance</url> <url=showinfo:29990//1234>Loki</url>");
check($pr['refs'] === array(array('kind' => 'character', 'id' => 90000001), array('kind' => 'corporation', 'id' => 98000009), array('kind' => 'alliance', 'id' => 99000009)), 'formats: chat links give character, corp and alliance IDs', json_encode($pr['refs']));
check($pr['text'] === 'Some Pilot', 'formats: a chat line keeps only the speaker', json_encode($pr['text']));
$pr = tp_intel_prepare('<a href="showinfo:1383//2112345678">Linked Pilot</a>');
check($pr['refs'] === array(array('kind' => 'character', 'id' => 2112345678)) && $pr['text'] === 'Linked Pilot', 'formats: an <a href> link keeps its name', json_encode($pr));

$pr = tp_intel_prepare("https://zkillboard.com/character/196379789/\nhttps://evewho.com/corporation/98388312\nhttps://zkillboard.com/alliance/1354830081/losses/");
check($pr['refs'] === array(array('kind' => 'character', 'id' => 196379789), array('kind' => 'corporation', 'id' => 98388312), array('kind' => 'alliance', 'id' => 1354830081)) && trim($pr['text']) === '', 'formats: zKillboard and EVE Who links', json_encode($pr));

$local = "Chribba\nSome Pilot\n12 km\tChribba\tLoki";
check(tp_intel_prepare($local)['text'] === $local && tp_intel_prepare($local)['kind'] === 'paste' && tp_intel_prepare($local)['killmail'] === null, 'formats: Local and overview pass through unchanged, as a paste');
check(tp_intel_prepare("35833\tJ1 - Home\tFortizar\t-\nName of a thing")['text'] === "35833\tJ1 - Home\tFortizar\t-\nName of a thing", 'formats: D-Scan passes through, a lone "Name" word is not a kill report');

// NPSI-style mixed fleets are left out of "Flies with"
$att = function($cid, $corp, $alliance = null) { return array('character_id' => $cid, 'corporation_id' => $corp, 'alliance_id' => $alliance); };
$npsiKm = array('attackers' => array(), 'victim' => array('corporation_id' => 98777777));
for ($i = 0; $i < 12; $i++) $npsiKm['attackers'][] = $att(95000100 + $i, 98100000 + ($i % 8), $i % 8 < 4 ? 99100000 + $i % 8 : null);	// 8 groups, none leading
$npsiKm['attackers'][] = $att(95000001, 98000001, 99000001);	// the pilot
$gangKm = array('attackers' => array(), 'victim' => array('corporation_id' => 98777778));
for ($i = 0; $i < 10; $i++) $gangKm['attackers'][] = $att(95000200 + $i, 98000002, 99000002);	// one alliance's fleet
for ($i = 0; $i < 5; $i++) $gangKm['attackers'][] = $att(95000300 + $i, 98200000 + $i, 99200000 + $i);	// plus third parties
$gangKm['attackers'][] = $att(95000001, 98000001, 99000001);
$smallKm = array('attackers' => array($att(95000001, 98000001, 99000001), $att(95000400, 98300000), $att(95000401, 98300001)), 'victim' => array('corporation_id' => 98777779));
check(tp_intel_mixed_fleet($npsiKm) === true, 'NPSI: many unrelated groups, none leading');
check(tp_intel_mixed_fleet($gangKm) === false, 'NPSI: one group leading a fleet with third parties is not NPSI');
check(tp_intel_mixed_fleet($smallKm) === false, 'NPSI: a small gang is never NPSI');
$npsiNpc = array('attackers' => array());
for ($i = 0; $i < 10; $i++) $npsiNpc['attackers'][] = $att(95000500 + $i, 1000167);	// NPC corp pilots are unaffiliated
check(tp_intel_mixed_fleet($npsiNpc) === true, 'NPSI: NPC-corp pilots count as separate groups');
$pf = tp_intel_profile(95000001, array(1 => $npsiKm, 2 => $gangKm, 3 => $smallKm), array(), array(), array(), array());
check($pf['npsiSkipped'] === 1, 'profile counts skipped NPSI kills', json_encode($pf['npsiSkipped']));
$allyIDs = array_map(function($o) { return $o['id']; }, $pf['flyWith']['alliances']);
check(in_array(99000002, $allyIDs, true) && !in_array(99100000, $allyIDs, true), 'profile: NPSI groups not in Flies with, gang ally is', json_encode($allyIDs));
check($pf['flyWith']['alliances'][0]['share'] === 0.5, 'profile: share is of the kills that count', json_encode($pf['flyWith']['alliances'][0]));
$oa = tp_intel_org_associates(array($npsiKm, $gangKm, $gangKm), array('corporation' => array(98000001), 'alliance' => array(99000001)));
$withIDs = array_map(function($o) { return $o['id']; }, $oa['flyWith']);
check($oa['npsiSkipped'] === 1 && in_array(99000002, $withIDs, true) && !in_array(99100000, $withIDs, true), 'org card: NPSI kill left out of Flies with', json_encode($oa));
check(count($oa['targets']) === 2, 'org card: NPSI victims still count as targets');
check(count(tp_intel_org_associates(array($gangKm), array('corporation' => array(98000001), 'alliance' => array(99000001)))['flyWith']) === 0, 'org card: one shared kill is not "flies with"');
// A small NPSI gang: one of ours and six pilots from five other groups.
$smallNpsi = array('attackers' => array($att(95000001, 98000001, 99000001), $att(95000601, 98400000, 99400000), $att(95000602, 98400000, 99400000), $att(95000603, 98400001), $att(95000604, 98400002), $att(95000605, 98400003, 99400003), $att(95000606, 98400004, 99400004)), 'victim' => array('corporation_id' => 98777780));
check(tp_intel_mixed_fleet($smallNpsi) === true, 'NPSI: a 7-pilot gang from 6 groups counts');
$ownSeven = array('attackers' => array(), 'victim' => array('corporation_id' => 98777781));
for ($i = 0; $i < 5; $i++) $ownSeven['attackers'][] = $att(95000700 + $i, 98000001, 99000001);
$ownSeven['attackers'][] = $att(95000710, 98500000); $ownSeven['attackers'][] = $att(95000711, 98500001);
check(tp_intel_mixed_fleet($ownSeven) === false, 'NPSI: a corp\'s own 7-pilot gang with third parties is not');

// ---- How hard a pilot's group hits back ----
$f = tp_intel_force(array(2, 3, 3, 4, 5, 4), 0, 5);
check($f['verdict'] === 'fair-fight' && $f['typical'] === 4 && $f['support'] === 6, 'force: small gangs vs 5 online is a fair fight', json_encode($f));
$f = tp_intel_force(array(20, 25, 30, 18, 22, 3), 0, 6);
check($f['verdict'] === 'escalates' && $f['typical'] === 22 && $f['support'] === 5, 'force: 22-pilot gangs vs 6 online escalates', json_encode($f));
$f = tp_intel_force(array(20, 25, 30, 18, 22, 3), 0, 15);
check($f['verdict'] === 'outnumbers', 'force: 22 vs 15 online outnumbers', json_encode($f));
$f = tp_intel_force(array(7, 7, 6, 5, 7, 3), 0, 2);
check($f['verdict'] === 'outnumbers' && $f['typical'] === 7, 'force: 7-pilot gangs vs 2 online outnumbers', json_encode($f));
check(tp_intel_force(array(7, 7, 6, 5, 7, 3), 0, 5)['verdict'] === 'fair-fight', 'force: 7-pilot gangs vs 5 online is a fair fight');
$f = tp_intel_force(array(4, 4, 5, 5, 6, 6, 3, 3, 2, 2), 2, 10);
check($f['verdict'] === 'escalates' && $f['support'] === 2, 'force: capitals on 2 of 10 kills escalates', json_encode($f));
$f = tp_intel_force(array(4, 4, 5, 5, 6, 6, 3, 3, 2, 2, 2, 2, 2, 2), 1, 10);
check($f['verdict'] === 'outnumbers', 'force: one capital kill is no fair fight, not escalation either', json_encode($f));
check(tp_intel_force(array(3, 3, 3, 3), 0, 5)['verdict'] === null, 'force: under 5 kills says nothing');
check(tp_intel_force(array(3, 3, 3, 3, 3), 0, null)['verdict'] === null && tp_intel_force(array(16, 16, 16, 16, 16), 0, null)['verdict'] === 'escalates', 'force: mask size unknown: only escalation, from 15 pilots');
check(tp_intel_force(array(), 0, 3)['typical'] === null, 'force: no kills');
$capKm = function($n, $cap) use ($att) {
	$km = array('attackers' => array(), 'victim' => array('corporation_id' => 98777790));
	for ($i = 0; $i < $n; $i++) $km['attackers'][] = $att(95000001 + $i, 98000001, 99000001) + array('ship_type_id' => $cap && $i === 1 ? 19720 : 587);
	return $km;
};
$capKills = array();
for ($i = 0; $i < 6; $i++) $capKills[100 + $i] = $capKm(4, $i < 2);
$pf = tp_intel_profile(95000001, $capKills, array(), array(), array(), array(19720 => 'Dreadnought', 587 => 'Frigate'), 8);
$keys = array_column($pf['tags'], 'key');
check(in_array('escalates', $keys, true) && $pf['force']['capKills'] === 2, 'profile: dreads on 2 of 6 kills tag Escalates', json_encode($pf['tags']));
$pf = tp_intel_profile(95000001, array_map(function() use ($capKm) { return $capKm(4, false); }, range(1, 6)), array(), array(), array(), array(587 => 'Frigate'), 8);
check(in_array('fair-fight', array_column($pf['tags'], 'key'), true), 'profile: 4-pilot frigate gangs vs 8 online tag Fair fight', json_encode($pf['tags']));
$pin = tp_intel_clean_pin(array(array('id' => 95000001, 'name' => 'X', 'profile' => array('tags' => array(array('key' => 'escalates')), 'force' => array('typical' => 25, 'kills' => 6, 'capKills' => -3, 'maskActive' => 4), 'flyWith' => array(), 'sample' => array('kills' => 6, 'losses' => 0)))));
check($pin[0]['profile']['tags'][0]['label'] === 'Escalates' && $pin[0]['profile']['force'] === array('typical' => 25, 'kills' => 6, 'capKills' => 0, 'maskActive' => 4), 'pin: force kept and clamped', json_encode($pin[0]['profile']));

echo $failures ? "$failures failure(s)" . PHP_EOL : 'all passed' . PHP_EOL;
exit($failures ? 1 : 0);
