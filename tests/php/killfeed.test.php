<?php
// Live kill feed (killfeed.inc.php): R2Z2 reading, slim rows, verdicts from stored kills.
// Run: php tests/php/killfeed.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/route.inc.php';
require $root . '/killfeed.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}

$now = strtotime('2026-12-06T08:00:00Z');

// An R2Z2 file as zKillboard publishes it: {killmail_id, hash, esi, zkb, sequence_id, uploaded_at}.
function kf_pkg($id, $system, $minutesAgo, array $attackers, $opts = array()) {
	global $now;
	return array(
		'killmail_id' => $id,
		'hash' => 'abc' . $id,
		'sequence_id' => 96000000 + $id,
		'uploaded_at' => $now,
		'esi' => array(
			'killmail_id' => $id,
			'killmail_time' => gmdate('Y-m-d\TH:i:s\Z', $now - $minutesAgo * 60),
			'solar_system_id' => $system,
			'victim' => array('ship_type_id' => isset($opts['ship']) ? $opts['ship'] : 587, 'character_id' => 9001, 'corporation_id' => 98000001, 'damage_taken' => 1234, 'items' => array(array('item_type_id' => 1)), 'position' => array('x' => 1)),
			'attackers' => $attackers,
		),
		'zkb' => array(
			'locationID' => isset($opts['location']) ? $opts['location'] : 40000001,
			'hash' => 'abc' . $id, 'fittedValue' => 1, 'totalValue' => isset($opts['value']) ? $opts['value'] : 15000000.5,
			'points' => 1, 'npc' => !empty($opts['npc']), 'solo' => count($attackers) === 1, 'awox' => false, 'labels' => array('pvp', 'loc:w-space'),
		),
	);
}
function kf_att($corp, $ship, $weapon, $final = false) {
	$a = array('character_id' => 1, 'corporation_id' => $corp, 'ship_type_id' => $ship, 'weapon_type_id' => $weapon, 'damage_done' => 10, 'security_status' => 0.5);
	if ($final) $a['final_blow'] = true;
	return $a;
}

// --- Slim rows ---

$row = tp_killfeed_row(kf_pkg(101, 31000005, 3, array(kf_att(98000002, 587, 2873, true))));
check($row !== null && $row['killID'] === 101 && $row['systemID'] === 31000005, 'row: ids');
check($row['killTime'] === $now - 180, 'row: time');
check($row['shipTypeID'] === 587 && abs($row['value'] - 15000000.5) < 0.01 && $row['npc'] === 0 && $row['pod'] === 0 && $row['onGate'] === 0, 'row: summary columns', json_encode($row));
check(!isset($row['data']['victim']['items']) && !isset($row['data']['victim']['position']) && !isset($row['data']['victim']['damage_taken']), 'row: victim trimmed');
check($row['data']['zkb']['labels'] === array('pvp', 'loc:w-space') && !isset($row['data']['zkb']['fittedValue']), 'row: zkb trimmed');
check($row['data']['attackers'][0] === array('character_id' => 1, 'corporation_id' => 98000002, 'ship_type_id' => 587, 'weapon_type_id' => 2873, 'final_blow' => true), 'row: attacker trimmed');

$big = array();
for ($i = 0; $i < 100; $i++) $big[] = kf_att(98000003, 587, 2873, $i === 77);
$row = tp_killfeed_row(kf_pkg(102, 30000142, 1, $big, array('ship' => 670, 'location' => 50000001)));
check(count($row['data']['attackers']) === TP_KILLFEED_MAX_ATTACKERS && $row['attackers'] === 100 && $row['data']['attacker_count'] === 100, 'row: big fight capped, count kept');
check(!empty($row['data']['attackers'][0]['final_blow']), 'row: final blow kept on a big fight');
check($row['pod'] === 1 && $row['onGate'] === 1, 'row: pod on a gate');

check(tp_killfeed_row(array('killmail_id' => 5)) === null, 'row: no esi block');
check(tp_killfeed_row(array('killmail_id' => 5, 'esi' => array('solar_system_id' => 1))) === null, 'row: no time');
check(tp_killfeed_row('nonsense') === null, 'row: not an array');

// --- Reading the stream ---

function kf_fake(array $responses) {
	$calls = array();
	$fn = function($url) use (&$responses, &$calls) {
		$calls[] = $url;
		foreach ($responses as $pattern => $resp) if (substr($url, -strlen($pattern)) === $pattern) return $resp;
		return array(404, null);
	};
	return array($fn, function() use (&$calls) { return $calls; });
}

list($get) = kf_fake(array('sequence.json' => array(200, array('sequence' => 500))));
$s = tp_killfeed_step(null, $get);
check($s['event'] === 'start' && $s['seq'] === 500, 'step: starts at the tip');

list($get) = kf_fake(array('/500.json' => array(200, kf_pkg(1, 30000142, 0, array()))));
$s = tp_killfeed_step(500, $get);
check($s['event'] === 'kill' && $s['seq'] === 501 && $s['kill']['killmail_id'] === 1 && $s['sleep'] === 100, 'step: a kill, then the next number ~100 ms later');

list($get, $calls) = kf_fake(array('sequence.json' => array(200, array('sequence' => 500))));
$s = tp_killfeed_step(501, $get);
check($s['event'] === 'caught-up' && $s['seq'] === 501 && $s['sleep'] >= 6000, 'step: 404 at the tip waits 6 s on the same number', json_encode($s));

list($get) = kf_fake(array('sequence.json' => array(200, array('sequence' => 520))));
$s = tp_killfeed_step(501, $get);
check($s['event'] === 'gap' && $s['seq'] === 502, 'step: 404 below the tip is a hole, skipped');

list($get) = kf_fake(array('sequence.json' => array(200, array('sequence' => 501 + TP_KILLFEED_MAX_LAG + 5))));
$s = tp_killfeed_step(501, $get);
check($s['event'] === 'skip-ahead' && $s['seq'] === 501 + TP_KILLFEED_MAX_LAG + 5, 'step: far behind jumps to the tip');

list($get) = kf_fake(array('/501.json' => array(429, null)));
$s = tp_killfeed_step(501, $get, 0);
$s2 = tp_killfeed_step(501, $get, 3);
check($s['event'] === 'error' && $s['seq'] === 501 && $s2['sleep'] > $s['sleep'], 'step: errors keep the number and back off further each time');
list($get) = kf_fake(array('/501.json' => array(403, null)));
check(tp_killfeed_step(501, $get)['sleep'] >= 600000, 'step: 403 (banned) waits ten minutes');
list($get) = kf_fake(array('sequence.json' => array(0, null)));
$s = tp_killfeed_step(null, $get);
check($s['event'] === 'error' && $s['seq'] === null, 'step: no tip yet is an error, not a start');

// --- System lists ---

check(tp_killfeed_system_ids('31000005,30000142,abc,5,30000142', 10) === array(31000005, 30000142), 'system ids: clean, unique');
check(count(tp_killfeed_system_ids(range(30000001, 30000500), 400)) === 400, 'system ids: capped');

// --- Verdicts from stored kills (SQLite stands in for MySQL) ---

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE live_kills (killID INTEGER PRIMARY KEY, systemID INT, killTime INT, shipTypeID INT, value REAL, npc INT, pod INT, onGate INT, attackers INT, data TEXT)');
$db->exec('CREATE TABLE killfeed_state (id INT PRIMARY KEY, sequence INT, polledAt INT, lastKillAt INT)');
$ins = $db->prepare('INSERT INTO live_kills VALUES (:killID, :systemID, :killTime, :shipTypeID, :value, :npc, :pod, :onGate, :attackers, :data)');
function kf_put($ins, $row) {
	$ins->execute(array(':killID' => $row['killID'], ':systemID' => $row['systemID'], ':killTime' => $row['killTime'], ':shipTypeID' => $row['shipTypeID'],
		':value' => $row['value'], ':npc' => $row['npc'], ':pod' => $row['pod'], ':onGate' => $row['onGate'], ':attackers' => $row['attackers'], ':data' => json_encode($row['data'])));
}
// A gate camp in Rancer: two kills on the gate, one by a bubbling dictor.
kf_put($ins, tp_killfeed_row(kf_pkg(201, 30003504, 4, array(kf_att(98000004, 22456, 2873, true), kf_att(98000004, 587, 2873)), array('location' => 50000010))));
kf_put($ins, tp_killfeed_row(kf_pkg(202, 30003504, 6, array(kf_att(98000004, 587, 2873, true)), array('location' => 50000010, 'ship' => 670))));
// Smartbombs in Uedama.
kf_put($ins, tp_killfeed_row(kf_pkg(203, 30002768, 2, array(kf_att(98000005, 24690, 3954, true)))));
// Rats killing a ratter in a hole: says nothing about players.
kf_put($ins, tp_killfeed_row(kf_pkg(204, 31000005, 1, array(kf_att(500021, 30001, 0, true)), array('npc' => true))));
// An old kill, outside the hour.
kf_put($ins, tp_killfeed_row(kf_pkg(205, 30000142, 90, array(kf_att(98000006, 587, 2873, true)))));

$groups = function($ids) { return array(3954 => 'Smart Bomb', 22456 => 'Interdictor', 587 => 'Frigate', 2873 => 'Projectile Weapon', 24690 => 'Battleship'); };
$v = tp_killfeed_verdicts($db, array(30003504, 30002768, 31000005, 30000142), $now, $groups);
check($v[30003504]['verdict'] === 'gatecamp' && strpos($v[30003504]['label'], 'bubbles') !== false && $v[30003504]['source'] === 'live', 'verdicts: gate camp with bubbles', json_encode($v[30003504]));
check($v[30002768]['verdict'] === 'smartbomb', 'verdicts: smartbombers');
check($v[31000005]['verdict'] === 'quiet', 'verdicts: NPC kill is quiet');
check($v[30000142]['verdict'] === 'quiet', 'verdicts: kill over an hour old is quiet');

$recent = tp_killfeed_recent($db, array(30003504, 31000005), $now - 3600);
check(count($recent) === 3 && (int) $recent[0]['killID'] === 204, 'recent: newest first');
$pub = tp_killfeed_public($recent[1]);
check($pub['id'] === 201 && $pub['onGate'] === true && $pub['attackers'] === 2 && $pub['victim']['corporationID'] === 98000001 && $pub['value'] === 15000001.0, 'public shape', json_encode($pub));

// State: live only while the worker keeps polling.
check(tp_killfeed_state($db, $now)['live'] === false, 'state: no row is not live');
$db->exec('INSERT INTO killfeed_state VALUES (1, 96000123, ' . ($now - 30) . ', ' . ($now - 40) . ')');
$st = tp_killfeed_state($db, $now);
check($st['live'] === true && $st['sequence'] === 96000123, 'state: polled 30 s ago is live');
check(tp_killfeed_state($db, $now + 600)['live'] === false, 'state: silent for 10 minutes is not live');
$broken = new PDO('sqlite::memory:');
$broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
check(tp_killfeed_state($broken, $now)['live'] === false, 'state: missing table is not live');

// ---- Kills by the mask's own pilots ----
$members = array('character' => array(9001), 'corporation' => array(98000002), 'alliance' => array(99000007));
check(tp_killfeed_ours(array(array('character_id' => 5, 'corporation_id' => 98000002)), $members), 'ours: a corp member on the mail');
check(tp_killfeed_ours(array(array('character_id' => 5, 'corporation_id' => 98111111, 'alliance_id' => 99000007)), $members), 'ours: an alliance member');
check(tp_killfeed_ours(array(array('character_id' => 6, 'corporation_id' => 98222222), array('character_id' => 9001, 'corporation_id' => 98333333)), $members), 'ours: a tracked alt in another corp');
check(!tp_killfeed_ours(array(array('character_id' => 6, 'corporation_id' => 98222222), array('ship_type_id' => 1)), $members), 'ours: nobody of ours, NPC attacker');
check(!tp_killfeed_ours(array(), $members) && !tp_killfeed_ours(array(array('corporation_id' => 98000002)), array()), 'ours: no attackers / no members');
$pubRow = array('killID' => 1, 'systemID' => 31000005, 'killTime' => 1, 'shipTypeID' => 587, 'value' => 1, 'npc' => 0, 'pod' => 0, 'onGate' => 0, 'attackers' => 1, 'data' => array('attackers' => array(array('corporation_id' => 98000002))));
check(tp_killfeed_public($pubRow, $members)['ours'] === true && tp_killfeed_public($pubRow)['ours'] === false, 'public: ours flag only with members');
// Members of a mask: the owner from the mask ID, plus tracked characters.
$mdb = new PDO('sqlite::memory:');
$mdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$mdb->exec('CREATE TABLE masks (maskID TEXT, ownerID INT, ownerType INT); CREATE TABLE `groups` (maskID TEXT, eveID INT, eveType INT); CREATE TABLE tracking (maskID TEXT, characterID INT)');
$mdb->exec("INSERT INTO masks VALUES ('77.0', 98000002, 2); INSERT INTO `groups` VALUES ('77.0', 99000007, 3), ('77.0', 9002, 1373); INSERT INTO tracking VALUES ('77.0', 9001), ('98000002.2', 9003)");
$mm = tp_killfeed_mask_members($mdb, '77.0');
check($mm === array('character' => array(9002, 9001), 'corporation' => array(98000002), 'alliance' => array(99000007)), 'members: custom mask owner, invitees, tracked', json_encode($mm));
$mm = tp_killfeed_mask_members($mdb, '98000002.2');
check($mm === array('character' => array(9003), 'corporation' => array(98000002), 'alliance' => array()), 'members: corp mask', json_encode($mm));
check(tp_killfeed_mask_members($mdb, '0.0') === array('character' => array(), 'corporation' => array(), 'alliance' => array()), 'members: public mask has none');

echo PHP_EOL . ($failures ? $failures . ' failed' : 'all passed') . PHP_EOL;
exit($failures ? 1 : 0);
