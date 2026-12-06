<?php
// Structure notifications and corp structure rows (structures.inc.php).
// Run: php tests/php/structures.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/structures.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}

// FILETIME and tick conversions.
check(tp_struct_filetime_to_unix(116444736000000000) === 0, 'FILETIME epoch is 1970-01-01');
check(tp_struct_filetime_to_unix(133500000000000000) === 1705526400, 'FILETIME to unix');
check(tp_struct_ticks_to_seconds(864000000000) === 86400, 'one day in ticks');
check(tp_struct_filetime_to_unix(0) === null, 'zero FILETIME is no time');

// YAML: anchors, aliases, numbers, lists skipped.
$y = tp_struct_parse_yaml("solarsystemID: &id001 30000142\nstructureID: &id002 1035466617946\nstructureShowInfoData:\n- showinfo\n- 35832\n- *id002\nother: *id001\nshieldPercentage: 94.88\nname: 'Fort Knox'\nempty: []\n");
check($y['solarsystemID'] === 30000142, 'anchored value', var_export($y['solarsystemID'], true));
check($y['structureID'] === 1035466617946, 'large structure ID stays an int');
check($y['other'] === 30000142, 'alias resolves to the anchored value');
check($y['shieldPercentage'] === 94.88, 'float');
check($y['name'] === 'Fort Knox', 'quoted string');
check(!isset($y['showinfo']) && array_key_exists('structureShowInfoData', $y), 'list items are not keys');

// Lost shields: timer = notification time + timeLeft.
$e = tp_struct_event_from_notification(array(
	'notification_id' => 1001, 'type' => 'StructureLostShields', 'timestamp' => '2026-12-01T10:00:00Z',
	'text' => "solarsystemID: 30000142\nstructureID: &id001 1035466617946\nstructureShowInfoData:\n- showinfo\n- 35832\n- *id001\nstructureTypeID: 35832\ntimeLeft: 1728000000000\ntimestamp: 134090856000000000\nvulnerableTime: 9000000000\n",
));
check($e !== null && $e['type'] === 'StructureLostShields', 'lost shields kept');
check($e['level'] === 'timer', 'lost shields is a timer');
check($e['timerEnd'] === strtotime('2026-12-01T10:00:00Z') + 172800, 'armor timer two days after the notification', var_export($e['timerEnd'], true));
check($e['structureID'] === 1035466617946 && $e['systemID'] === 30000142 && $e['typeID'] === 35832, 'structure, system, type');
check($e['details']['vulnerableFor'] === 900, 'vulnerable window');

// Under attack: hit points and attacker.
$e = tp_struct_event_from_notification(array(
	'notification_id' => 1002, 'type' => 'StructureUnderAttack', 'timestamp' => '2026-12-01T09:55:00Z',
	'text' => "allianceID: 99000001\nallianceName: Some Alliance\narmorPercentage: 100.0\ncharID: 2112000000\ncorpName: Some Corp\nhullPercentage: 100.0\nshieldPercentage: 41.52\nsolarsystemID: 30000142\nstructureID: 1035466617946\nstructureTypeID: 35832\n",
));
check($e['level'] === 'attack', 'under attack is an attack');
check($e['details']['shield'] === 41.5 && $e['details']['armor'] === 100.0, 'hit points', json_encode($e['details']));
check($e['details']['attacker']['characterID'] === 2112000000 && $e['details']['attacker']['corporation'] === 'Some Corp', 'attacker', json_encode($e['details']));
check($e['timerEnd'] === null, 'no timer on an attack');

// Customs office reinforced: absolute FILETIME exit time, planet.
$e = tp_struct_event_from_notification(array(
	'notification_id' => 1003, 'type' => 'OrbitalReinforced', 'timestamp' => '2026-12-01T09:00:00Z',
	'text' => "aggressorAllianceID: 99000001\naggressorCorpID: 98000001\naggressorID: 2112000000\nplanetID: 40009077\nplanetTypeID: 2016\nreinforceExitTime: 134091864000000000\nsolarSystemID: 30000142\ntypeID: 2233\n",
));
check($e['timerEnd'] === tp_struct_filetime_to_unix(134091864000000000), 'customs office exit time');
check($e['locationID'] === 40009077 && $e['systemID'] === 30000142, 'planet and system (solarSystemID spelling)');
check(isset($e['details']['attacker']['corporationID']), 'customs office aggressor kept');

// Tower shield level is 0..1.
$e = tp_struct_event_from_notification(array(
	'notification_id' => 1004, 'type' => 'TowerAlertMsg', 'timestamp' => '2026-12-01T09:00:00Z',
	'text' => "aggressorID: 1\narmorValue: 1.0\nhullValue: 1.0\nmoonID: 40009080\nshieldValue: 0.4523\nsolarSystemID: 30000142\ntypeID: 12235\n",
));
check($e['details']['shield'] === 45.2, 'tower shield as a percentage', json_encode($e['details']));

// Moon extraction: ready time and auto fracture.
$e = tp_struct_event_from_notification(array(
	'notification_id' => 1005, 'type' => 'MoonminingExtractionStarted', 'timestamp' => '2026-12-01T09:00:00Z',
	'text' => "autoTime: 134095000000000000\nmoonID: 40009080\noreVolumeByType:\n  45490: 1000000.0\nreadyTime: 134094900000000000\nsolarSystemID: 30000142\nstartedBy: 2112000000\nstructureID: 1035466617947\nstructureName: Some Athanor\nstructureTypeID: 35835\n",
));
check($e['timerEnd'] === tp_struct_filetime_to_unix(134094900000000000), 'chunk ready time');
check($e['details']['autoFracture'] === tp_struct_filetime_to_unix(134095000000000000), 'auto fracture time');
check($e['details']['structureName'] === 'Some Athanor', 'structure name from the text');
check(!isset($e['details']['attacker']), 'no attacker on an extraction');

// Types we don't keep, and de-duplication across characters.
check(tp_struct_event_from_notification(array('type' => 'CorpAllBillMsg', 'timestamp' => '2026-12-01T09:00:00Z', 'text' => '')) === null, 'other notification types are dropped');
$a = tp_struct_event_from_notification(array('notification_id' => 1, 'type' => 'StructureFuelAlert', 'timestamp' => '2026-12-01T09:00:00Z', 'text' => "structureID: 5\nsolarsystemID: 7\n"));
$b = tp_struct_event_from_notification(array('notification_id' => 2, 'type' => 'StructureFuelAlert', 'timestamp' => '2026-12-01T09:00:00Z', 'text' => "structureID: 5\nsolarsystemID: 7\n"));
check($a['dedupe'] === $b['dedupe'], 'same alert to two directors is one event');

// Token scopes from the JWT payload.
$jwt = function($payload) { return 'x.' . rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=') . '.y'; };
check(tp_struct_token_scopes($jwt(array('scp' => array('a', 'b')))) === array('a', 'b'), 'scopes list');
check(tp_struct_token_scopes($jwt(array('scp' => 'esi-characters.read_notifications.v1'))) === array('esi-characters.read_notifications.v1'), 'single scope as a string');
check(tp_struct_missing_scopes(array('esi-characters.read_notifications.v1')) === array('esi-corporations.read_structures.v1'), 'missing scope');
check(tp_struct_token_scopes('garbage') === array(), 'not a JWT');

// Corp structure row.
$s = tp_struct_from_esi(array(
	'structure_id' => 1035466617946, 'corporation_id' => 98000001, 'name' => 'Jita - Fort Knox', 'type_id' => 35832, 'system_id' => 30000142,
	'state' => 'armor_reinforce', 'state_timer_start' => '2026-12-01T10:00:00Z', 'state_timer_end' => '2026-12-03T10:00:00Z',
	'fuel_expires' => '2026-12-20T00:00:00Z', 'reinforce_hour' => 19, 'profile_id' => 1,
	'services' => array(array('name' => 'Market', 'state' => 'online'), array('name' => 'Clone Bay', 'state' => 'offline')),
), 98000001);
check($s['stateTimerEnd'] === strtotime('2026-12-03T10:00:00Z') && $s['state'] === 'armor_reinforce', 'reinforce timer from the structure list');
check($s['reinforceHour'] === 19 && $s['unanchorsAt'] === null, 'reinforce hour, no unanchor');
check(count($s['services']) === 2 && $s['services'][1]['state'] === 'offline', 'services');

echo PHP_EOL . ($failures ? $failures . ' failed' : 'all passed') . PHP_EOL;
exit($failures ? 1 : 0);
