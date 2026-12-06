<?php
// Public ESI intel (universe.inc.php): sovereignty, campaigns, incursions, wars, pilot history.
// Run: php tests/php/universe.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/universe.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}
$now = strtotime('2026-12-06T08:00:00Z');

// --- Sovereignty map ---
$sov = tp_uni_sov(array(
	array('system_id' => 30004759, 'alliance_id' => 1354830081, 'corporation_id' => 98000001),
	array('system_id' => 30000142),                                   // highsec: nobody
	array('system_id' => 30003135, 'faction_id' => 500010),          // NPC null
	array('alliance_id' => 1),                                         // junk
));
check($sov === array(30004759 => array(1354830081, 98000001, null), 30003135 => array(null, null, 500010)), 'sov: held systems only', json_encode($sov));

// --- Campaigns ---
$c = tp_uni_campaigns(array(
	array('campaign_id' => 2, 'solar_system_id' => 30004759, 'event_type' => 'ihub_defense', 'start_time' => '2026-12-06T20:00:00Z', 'defender_id' => 1354830081, 'defender_score' => 0.6, 'attackers_score' => 0.4),
	array('campaign_id' => 1, 'solar_system_id' => 30004760, 'event_type' => 'tcu_defense', 'start_time' => '2026-12-06T10:00:00Z', 'defender_id' => 99000001),
	array('campaign_id' => 3, 'event_type' => 'tcu_defense'),
));
check(count($c) === 2 && $c[0]['systemID'] === 30004760 && $c[1]['label'] === 'Sov hub', 'campaigns: sorted by start, labelled', json_encode($c));
check($c[1]['defenderScore'] === 0.6 && $c[0]['defenderScore'] === null, 'campaigns: scores when given');
check(tp_uni_name_ids($sov, $c) === array(1354830081, 99000001), 'names wanted: alliances and defenders (factions come from app data)', json_encode(tp_uni_name_ids($sov, $c)));

// --- Incursions ---
$inc = tp_uni_incursions(array(
	array('constellation_id' => 20000001, 'faction_id' => 500019, 'has_boss' => true, 'influence' => 0.4567, 'staging_solar_system_id' => 30000001, 'state' => 'established', 'infested_solar_systems' => array(30000001, 30000002)),
	array('constellation_id' => 20000002, 'state' => 'mobilizing', 'infested_solar_systems' => array()),
));
check(count($inc) === 1 && $inc[0]['systems'] === array(30000001, 30000002) && $inc[0]['boss'] === true && $inc[0]['influence'] === 0.457 && $inc[0]['staging'] === 30000001, 'incursions', json_encode($inc));

// --- Wars ---
$war = function($id, $agg, $def, $allies = array(), $extra = array()) {
	return array_merge(array('id' => $id, 'aggressor' => $agg, 'defender' => $def, 'allies' => $allies, 'declared' => '2026-12-01T00:00:00Z', 'started' => '2026-12-02T00:00:00Z', 'mutual' => false), $extra);
};
$active = array_values(array_filter(array(
	tp_wars_slim($war(1, array('corporation_id' => 10), array('alliance_id' => 20, 'corporation_id' => 21), array(array('corporation_id' => 30))), $now),
	tp_wars_slim($war(2, array('alliance_id' => 40), array('corporation_id' => 10)), $now),
	tp_wars_slim($war(3, array('corporation_id' => 50), array('corporation_id' => 10), array(), array('finished' => '2026-12-05T00:00:00Z')), $now),  // over
	tp_wars_slim($war(4, array('corporation_id' => 60), array('corporation_id' => 10), array(), array('finished' => '2026-12-07T00:00:00Z')), $now),  // retracted, still running a day
	tp_wars_slim($war(5, array('corporation_id' => 70), array('corporation_id' => 80), array(array('alliance_id' => 90))), $now),
	tp_wars_slim($war(6, array('corporation_id' => 75), array('corporation_id' => 10), array(), array('started' => '2026-12-07T00:00:00Z')), $now),  // declared, not started
	tp_wars_slim(array('id' => 7), $now),
)));
check(array_column($active, 'id') === array(1, 2, 4, 5, 6), 'wars: finished and broken ones dropped', json_encode(array_column($active, 'id')));

$e = tp_wars_enemies($active, 10, null);
ksort($e);
check(array_keys($e) === array(20, 21, 30, 40, 60, 75), 'wars: corp 10 fights defenders+allies it attacked and its aggressors', json_encode(array_keys($e)));
check($e[40]['war'] === 2 && $e[75]['started'] > $now, 'wars: enemy carries its war and start');
$e = tp_wars_enemies($active, 999, 90);   // an ally of the defender in war 5
check(array_keys($e) === array(70), 'wars: allies fight the aggressor', json_encode(array_keys($e)));
check(tp_wars_enemies($active, 12345, 67890) === array(), 'wars: no wars, no enemies');

// --- Raidable skyhooks ---
$hooks = tp_uni_skyhooks(array('skyhooks' => array(
	array('planet_id' => 40000002, 'solar_system_id' => 30000003, 'theft_vulnerability' => array('start' => '2026-12-06T10:00:00Z', 'end' => '2026-12-06T10:30:00Z')),
	array('planet_id' => 40000001, 'solar_system_id' => 30000003, 'theft_vulnerability' => array('start' => '2026-12-06T07:50:00Z', 'end' => '2026-12-06T08:20:00Z')),
	array('planet_id' => 40000009, 'solar_system_id' => 30000005, 'theft_vulnerability' => array('start' => '2026-12-06T06:00:00Z', 'end' => '2026-12-06T06:30:00Z')),  // closed
	array('planet_id' => 40000010, 'solar_system_id' => 30000006),
	array('solar_system_id' => 30000007),
)), $now);
ksort($hooks);
check(array_keys($hooks) === array(30000003, 30000006), 'skyhooks: closed windows and broken rows dropped', json_encode(array_keys($hooks)));
check(array_column($hooks[30000003], 'planetID') === array(40000001, 40000002), 'skyhooks: soonest window first');
check($hooks[30000003][0]['start'] === strtotime('2026-12-06T07:50:00Z') && $hooks[30000006][0]['start'] === null, 'skyhooks: window times, none when missing');
check(tp_uni_skyhooks(null, $now) === array() && tp_uni_skyhooks(array('error' => 'x'), $now) === array(), 'skyhooks: bad answer, nothing');

// --- Pilot history ---
$h = tp_pilot_history(
	array('birthday' => '2026-10-07T12:00:00Z', 'name' => 'x'),
	array(
		array('corporation_id' => 1000167, 'record_id' => 1, 'start_date' => '2026-10-07T12:00:00Z'),
		array('corporation_id' => 98000002, 'record_id' => 3, 'start_date' => '2026-12-01T00:00:00Z'),
		array('corporation_id' => 98000001, 'record_id' => 2, 'start_date' => '2026-11-01T00:00:00Z'),
		array('corporation_id' => 1000167, 'record_id' => 4, 'start_date' => '2026-10-20T00:00:00Z'),
	),
	$now
);
check($h['born'] === '2026-10-07' && $h['ageDays'] === 59, 'history: age', json_encode($h));
check($h['corpDays'] === 5 && $h['corps'] === 3, 'history: days in current corp, distinct corps');
check($h['previous'] === array(98000001, 1000167, 1000167), 'history: previous corps newest first');
$h = tp_pilot_history(null, null, $now);
check($h['ageDays'] === null && $h['corps'] === 0 && $h['previous'] === array(), 'history: nothing known');

echo PHP_EOL . ($failures ? $failures . ' failed' : 'all passed') . PHP_EOL;
exit($failures ? 1 : 0);
