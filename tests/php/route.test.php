<?php
// Route panel server side (route.inc.php): cargo split, camp/gank reading, ESI activity.
// Run: php tests/php/route.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/route.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}

// Cargo: blue and red loot go to their NPC buyers, the rest to the market.
$split = tp_route_split_cargo(array(
	30745 => array('id' => 30745, 'name' => 'Sleeper Data Library', 'qty' => 10),
	30746 => array('id' => 30746, 'name' => 'Neural Network Analyzer', 'qty' => 5),
	91773 => array('id' => 91773, 'name' => 'Rampancy Data Dump', 'qty' => 3),
	48121 => array('id' => 48121, 'name' => 'Triglavian Survey Database', 'qty' => 2),
	34 => array('id' => 34, 'name' => 'Tritanium', 'qty' => 1000),
));
check(abs($split['blue']['value'] - 6000000) < 1, 'blue loot value', (string) $split['blue']['value']);
check(count($split['blue']['items']) === 2, 'two blue loot lines');
check(abs($split['red']['value'] - 600000) < 1, 'red loot value (Rampancy Data Dump)');
check(array_keys($split['market']) === array(48121, 34), 'the rest is market goods, Triglavian Survey Database included');

$now = strtotime('2026-12-06T08:00:00Z');
$groups = array(3954 => 'Smart Bomb', 22456 => 'Interdictor', 587 => 'Frigate', 2873 => 'Projectile Weapon');
$kill = function($minutesAgo, $location, array $attackers, $victimShip = 587, $npc = false) use ($now) {
	return array(
		'killmail_time' => gmdate('Y-m-d\TH:i:s\Z', $now - $minutesAgo * 60),
		'victim' => array('ship_type_id' => $victimShip),
		'attackers' => $attackers,
		'zkb' => array('locationID' => $location, 'npc' => $npc),
	);
};
$pilot = array('character_id' => 1, 'corporation_id' => 98000001, 'ship_type_id' => 587, 'weapon_type_id' => 2873);

$q = tp_route_classify_kills(array(), $groups, $now);
check($q['verdict'] === 'quiet' && $q['score'] === 0, 'no kills is quiet');

$q = tp_route_classify_kills(array($kill(5, 40000001, array($pilot), 587, true)), $groups, $now);
check($q['verdict'] === 'quiet', 'NPC kills are ignored');

$r = tp_route_classify_kills(array($kill(5, 50001248, array($pilot, $pilot, $pilot)), $kill(6, 50001248, array($pilot), 670)), $groups, $now);
check($r['verdict'] === 'gatecamp' && $r['gateKills'] === 2 && $r['pods'] === 1, 'two kills on a gate is a camp', json_encode($r));
check($r['score'] === 8.0 || $r['score'] === 8, 'fresh camp scores in full');

$sb = $pilot; $sb['weapon_type_id'] = 3954;
$r = tp_route_classify_kills(array($kill(10, 40000001, array($sb))), $groups, $now);
check($r['verdict'] === 'smartbomb', 'smartbomb weapon group');

$dictor = $pilot; $dictor['ship_type_id'] = 22456;
$r = tp_route_classify_kills(array($kill(10, 50001248, array($dictor))), $groups, $now);
check($r['verdict'] === 'gatecamp' && strpos($r['label'], 'bubbles') !== false, 'interdictor on a gate is a bubble camp', $r['label']);

$concord = array('corporation_id' => TP_ROUTE_CONCORD_CORP, 'ship_type_id' => 9999);
$r = tp_route_classify_kills(array($kill(30, 40000001, array($pilot, $concord))), $groups, $now);
check($r['verdict'] === 'gank', 'CONCORD on the mail is a gank');
check($r['score'] === 4.5, 'half-hour-old gank counts three quarters', (string) $r['score']);

$r = tp_route_classify_kills(array($kill(50, 40000001, array($pilot))), $groups, $now);
check($r['verdict'] === 'pvp' && $r['score'] === 1.25, 'one old kill is light pvp', (string) $r['score']);

$ids = tp_route_kill_type_ids(array($kill(1, 1, array($sb, $dictor)))); sort($ids);
check($ids === array(587, 2873, 3954, 22456), 'type ids to look up', json_encode($ids));

// ESI activity: NPC-only systems drop out.
$a = tp_route_activity(array(
	array('system_id' => 30002768, 'ship_kills' => 4, 'pod_kills' => 2, 'npc_kills' => 10),
	array('system_id' => 30000142, 'ship_kills' => 0, 'pod_kills' => 0, 'npc_kills' => 50),
));
check($a === array(30002768 => array(4, 2)), 'activity keeps player kills only', json_encode($a));

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit($failures ? 1 : 0);
