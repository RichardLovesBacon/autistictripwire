<?php
// Fleet templates, plans and applying them to a fleet (fleet.inc.php).
// Run: php tests/php/fleet.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/thirdparty.inc.php';
require $root . '/fleet.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}

// --- Normalising a template ---
$w = null;
$t = tp_fleet_template_normalize(array(
	'name' => "  Armor \n doctrine  ",
	'commander' => array('name' => 'Boss Man', 'characterID' => '90000001'),
	'wings' => array(
		array('name' => 'Mainline wing name too long', 'commander' => 'Wing Lead', 'squads' => array(
			array('name' => '', 'commander' => array('name' => 'Squad Lead'), 'members' => array('Pilot A', array('name' => 'pilot a'), '', array('name' => 'Pilot B', 'characterID' => 90000005))),
		)),
		array('name' => 'Logi', 'squads' => array(array('name' => 'Reps', 'members' => array('Boss Man')))),
	),
), $w);
check($t['name'] === 'Armor doctrine', 'template name trimmed and folded', $t['name']);
check($t['commander'] === array('name' => 'Boss Man', 'characterID' => 90000001), 'fleet commander kept with its ID');
check($t['wings'][0]['name'] === 'Mainline w', 'wing name cut to 10 characters', $t['wings'][0]['name']);
check($t['wings'][0]['commander'] === array('name' => 'Wing Lead', 'characterID' => null), 'a bare name is a pilot');
check($t['wings'][0]['squads'][0]['name'] === 'Squad 1', 'an empty squad name gets a default');
check(count($t['wings'][0]['squads'][0]['members']) === 2, 'duplicate (any case) and empty members dropped', json_encode($t['wings'][0]['squads'][0]['members']));
check(count($t['wings'][1]['squads'][0]['members']) === 0, 'a pilot already in a commander slot is not placed twice');
check(count($w) === 2, 'two warnings for the two duplicates', json_encode($w));
check(tp_fleet_template_normalize(null)['name'] === 'Fleet' && tp_fleet_template_normalize(null)['wings'] === array(), 'garbage becomes an empty template');

$many = array('wings' => array_fill(0, 30, array('name' => 'W')));
check(count(tp_fleet_template_normalize($many)['wings']) === TP_FLEET_MAX_WINGS, 'wing count capped');

$slots = tp_fleet_template_slots($t);
check(count($slots) === 5, 'five pilot slots', json_encode($slots));
check($slots[0]['role'] === 'fleet_commander' && $slots[1]['role'] === 'wing_commander' && $slots[2]['role'] === 'squad_commander' && $slots[3]['role'] === 'squad_member', 'slots in invitation order with roles');
check($slots[1]['wing'] === 0 && $slots[1]['squad'] === null && $slots[3]['squad'] === 0, 'slot wing and squad indexes');

// --- Planning wings and squads ---
$fleetWings = array(
	array('id' => 2002, 'name' => 'Wing 2', 'squads' => array()),
	array('id' => 2001, 'name' => 'Wing 1', 'squads' => array(array('id' => 3002, 'name' => 'Squad 2'), array('id' => 3001, 'name' => 'Squad 1'))),
);
$ops = tp_fleet_plan_wings($t, $fleetWings);
check(count($ops) === 2, 'two wing ops', json_encode($ops));
check($ops[0] === array('op' => 'rename_wing', 'wing' => 0, 'wingID' => 2001, 'name' => 'Mainline w'), 'template wing 1 is the oldest fleet wing, renamed');
check($ops[1] === array('op' => 'rename_wing', 'wing' => 1, 'wingID' => 2002, 'name' => 'Logi'), 'template wing 2 renames the second');
check(tp_fleet_plan_wings($t, array())[1]['op'] === 'create_wing', 'missing wings are created');
$same = tp_fleet_plan_wings(array('wings' => array(array('name' => 'Wing 1', 'squads' => array()))), $fleetWings);
check($same === array(), 'a wing that already has the name is left alone; extra fleet wings too');

$sq = tp_fleet_plan_squads($t, array(0 => $fleetWings[1], 1 => $fleetWings[0]));
check(count($sq) === 1, 'squad ops: the matching squad already has its name', json_encode($sq));
check($sq[0] === array('op' => 'create_squad', 'wing' => 1, 'squad' => 0, 'wingID' => 2002, 'name' => 'Reps'), 'a wing without squads gets one');
$sqr = tp_fleet_plan_squads(array('wings' => array(array('name' => 'W', 'squads' => array(array('name' => 'Tackle', 'members' => array()))))), array(0 => $fleetWings[1]));
check($sqr === array(array('op' => 'rename_squad', 'wing' => 0, 'squad' => 0, 'squadID' => 3001, 'name' => 'Tackle')), 'the oldest squad is renamed', json_encode($sqr));
$sqNone = tp_fleet_plan_squads(array('wings' => array(array('name' => 'W', 'squads' => array(array('name' => 'Squad 1', 'members' => array()))))), array(0 => $fleetWings[1]));
check($sqNone === array(), 'squad with the same name is left alone');

// --- Planning pilots ---
$members = array(
	array('character_id' => 90000001, 'role' => 'fleet_commander', 'wing_id' => -1, 'squad_id' => -1),
	array('character_id' => 90000005, 'role' => 'squad_commander', 'wing_id' => 2001, 'squad_id' => 3001),
	array('character_id' => 90000009, 'role' => 'squad_member', 'wing_id' => 2001, 'squad_id' => 3001),
);
$wingIDs = array(0 => 2001, 1 => 2002);
$squadIDs = array(0 => array(0 => 3001), 1 => array(0 => 3005));
$ids = array('wing lead' => 90000002, 'pilot a' => 90000004); // Squad Lead is unknown
$p = tp_fleet_plan_pilots($t, $members, $wingIDs, $squadIDs, $ids);
$byName = array();
foreach ($p as $op) $byName[$op['name']] = $op;
check($byName['Boss Man']['op'] === 'skip', 'fleet commander already in place', json_encode($byName['Boss Man']));
check($byName['Wing Lead'] === array('name' => 'Wing Lead', 'characterID' => 90000002, 'role' => 'wing_commander', 'wingID' => 2001, 'squadID' => null, 'op' => 'invite'), 'wing commander invited by resolved name', json_encode($byName['Wing Lead']));
check($byName['Squad Lead']['op'] === 'fail' && strpos($byName['Squad Lead']['reason'], 'No EVE character') === 0, 'unknown name fails');
check($byName['Pilot B']['op'] === 'move' && $byName['Pilot B']['role'] === 'squad_member' && $byName['Pilot B']['squadID'] === 3001, 'squad commander in the fleet moved to member');
check($p[0]['name'] === 'Pilot B', 'a pilot leaving a commander slot moves first');
$order = array_map(function($op) { return $op['op']; }, $p);
check(array_search('invite', $order) > array_search('move', $order), 'moves before invitations');

$p2 = tp_fleet_plan_pilots($t, $members, array(0 => 2001), array(), $ids);
$f2 = array();
foreach ($p2 as $op) $f2[$op['name']] = $op;
check($f2['Pilot A']['op'] === 'fail' && $f2['Pilot A']['reason'] === 'Their squad could not be created', 'missing squad is reported per pilot');

check(tp_fleet_member_body(array('op' => 'invite', 'characterID' => 5, 'role' => 'fleet_commander', 'wingID' => null, 'squadID' => null)) === array('character_id' => 5, 'role' => 'fleet_commander'), 'fleet commander invite has no wing or squad');
check(tp_fleet_member_body(array('op' => 'invite', 'characterID' => 5, 'role' => 'wing_commander', 'wingID' => 7, 'squadID' => null)) === array('character_id' => 5, 'role' => 'wing_commander', 'wing_id' => 7), 'wing commander invite has a wing');
check(tp_fleet_member_body(array('op' => 'move', 'characterID' => 5, 'role' => 'squad_member', 'wingID' => 7, 'squadID' => 8)) === array('role' => 'squad_member', 'wing_id' => 7, 'squad_id' => 8), 'move body has no character_id');

// --- Snapshot and template from a fleet ---
$snap = tp_fleet_snapshot(1234567890123, 90000001, $fleetWings, array(
	array('character_id' => 90000001, 'role' => 'fleet_commander', 'wing_id' => -1, 'squad_id' => -1, 'ship_type_id' => 17740, 'solar_system_id' => 30000142, 'join_time' => '2026-12-06T10:00:00Z', 'takes_fleet_warp' => true),
	array('character_id' => 90000005, 'role' => 'squad_commander', 'wing_id' => 2001, 'squad_id' => 3001, 'ship_type_id' => 11987, 'solar_system_id' => 30000142, 'station_id' => 60003760),
	array('character_id' => 90000009, 'role' => 'squad_member', 'wing_id' => 2001, 'squad_id' => 3002, 'solar_system_id' => 31000005),
), array(90000001 => 'Boss Man', 90000005 => 'Pilot B', 17740 => 'Vindicator', 11987 => 'Guardian'), array(17740 => 'Battleship', 11987 => 'Logistics'));
check($snap['fleetID'] === '1234567890123' && $snap['bossName'] === 'Boss Man', 'snapshot fleet and boss');
check($snap['wings'][0]['id'] === 2001 && $snap['wings'][0]['squads'][0]['id'] === 3001, 'snapshot wings and squads in creation order');
check($snap['members'][0]['name'] === '90000009' && $snap['members'][1]['name'] === 'Boss Man', 'unknown names fall back to the ID; sorted by name');
$boss = $snap['members'][1];
check($boss['wingID'] === null && $boss['shipName'] === 'Vindicator' && $boss['systemID'] === 30000142 && $boss['warp'] === true && $boss['joined'] === strtotime('2026-12-06T10:00:00Z'), 'member fields', json_encode($boss));
check($snap['members'][2]['stationID'] === 60003760, 'docked station kept');

$ft = tp_fleet_template_from_snapshot($snap, 'Tonight');
check($ft['name'] === 'Tonight' && $ft['commander']['characterID'] === 90000001, 'template from a fleet: name and commander');
check($ft['wings'][0]['squads'][0]['commander']['name'] === 'Pilot B' && $ft['wings'][0]['squads'][1]['members'][0]['characterID'] === 90000009, 'template from a fleet: who sits where');
check(count($ft['wings']) === 2 && $ft['wings'][1]['squads'] === array(), 'template from a fleet keeps empty wings');
check($boss['shipRole'] === 'dps' && $boss['shipGroup'] === 'Battleship' && $snap['members'][2]['shipRole'] === 'logi', 'snapshot members carry ship group and role');
check($snap['members'][0]['shipRole'] === 'unknown', 'no ship is an unknown role');
check($ft['ships'] === array('Vindicator') && $ft['wings'][0]['squads'][0]['ships'] === array('Guardian') && $ft['wings'][0]['squads'][1]['ships'] === array(), 'hulls flown now become the doctrine', json_encode(array($ft['ships'], $ft['wings'][0]['squads'])));

// --- Roles and doctrine ships ---
check(tp_fleet_role_for_group('Logistics') === 'logi' && tp_fleet_role_for_group('Force Auxiliary') === 'logi', 'logistics hulls');
check(tp_fleet_role_for_group('Heavy Interdiction Cruiser') === 'tackle' && tp_fleet_role_for_group('Interceptor') === 'tackle', 'tackle hulls');
check(tp_fleet_role_for_group('Force Recon Ship') === 'ewar' && tp_fleet_role_for_group('Command Ship') === 'links' && tp_fleet_role_for_group('Covert Ops') === 'scout', 'ewar, links, scout');
check(tp_fleet_role_for_group('Battleship') === 'dps' && tp_fleet_role_for_group('Heavy Assault Cruiser') === 'dps' && tp_fleet_role_for_group('Marauder') === 'dps', 'damage hulls');
check(tp_fleet_role_for_group('Dreadnought') === 'capital' && tp_fleet_role_for_group('Capsule') === 'pod' && tp_fleet_role_for_group('Freighter') === 'support', 'capitals, pods, support');
check(tp_fleet_role_for_group(null) === 'unknown' && tp_fleet_role_for_group('Space Llama') === 'unknown', 'unknown groups');
check(tp_fleet_ships(array(' Guardian ', 'guardian', 'Kronos', 5, '')) === array('Guardian', 'Kronos'), 'doctrine ship list cleaned and deduplicated');
$dt = tp_fleet_template_normalize(array('ships' => array('Damnation'), 'wings' => array(array('squads' => array(array('ships' => array('Guardian', 'Oneiros')))))));
check($dt['ships'] === array('Damnation') && $dt['wings'][0]['squads'][0]['ships'] === array('Guardian', 'Oneiros'), 'template keeps fleet and squad ship lists');
check(tp_fleet_template_normalize(array('wings' => array(array('squads' => array(array())))))['wings'][0]['squads'][0]['ships'] === array(), 'no ship list is an empty one');

// --- Token scopes ---
$jwt = 'x.' . rtrim(strtr(base64_encode(json_encode(array('scp' => array('esi-fleets.read_fleet.v1', 'esi-location.read_location.v1')))), '+/', '-_'), '=') . '.y';
check(tp_fleet_token_access($jwt) === array('read' => true, 'write' => false), 'scopes read from the token');

// --- Applying a template against a fake fleet ---
class FakeFleet {
	public $wings = array();
	public $members = array();
	public $calls = array();
	public $nextID = 5000;
	public $refuse = array(); // characterID => error
	public $autoSquad = true; // a new wing comes with a squad, as in game
	function handle($method, $path, $body) {
		$this->calls[] = $method . ' ' . $path . ($body !== null ? ' ' . json_encode($body) : '');
		if (!preg_match('#^/fleets/(\d+)(/.*)$#', $path, $m)) return array('status' => 404, 'json' => null, 'error' => 'HTTP 404');
		$p = $m[2];
		if ($method === 'GET' && $p === '/wings/') return array('status' => 200, 'json' => array_values($this->wings), 'error' => null);
		if ($method === 'GET' && $p === '/members/') return array('status' => 200, 'json' => array_values($this->members), 'error' => null);
		if ($method === 'POST' && $p === '/wings/') {
			$id = $this->nextID++;
			$this->wings[$id] = array('id' => $id, 'name' => 'Wing', 'squads' => array());
			if ($this->autoSquad) { $sid = $this->nextID++; $this->wings[$id]['squads'][] = array('id' => $sid, 'name' => 'Squad'); }
			return array('status' => 201, 'json' => array('wing_id' => $id), 'error' => null);
		}
		if ($method === 'PUT' && preg_match('#^/wings/(\d+)/$#', $p, $x)) { $this->wings[(int) $x[1]]['name'] = $body['name']; return array('status' => 204, 'json' => null, 'error' => null); }
		if ($method === 'POST' && preg_match('#^/wings/(\d+)/squads/$#', $p, $x)) {
			$sid = $this->nextID++;
			$this->wings[(int) $x[1]]['squads'][] = array('id' => $sid, 'name' => 'Squad');
			return array('status' => 201, 'json' => array('squad_id' => $sid), 'error' => null);
		}
		if ($method === 'PUT' && preg_match('#^/squads/(\d+)/$#', $p, $x)) {
			foreach ($this->wings as &$w) foreach ($w['squads'] as &$s) if ($s['id'] === (int) $x[1]) $s['name'] = $body['name'];
			return array('status' => 204, 'json' => null, 'error' => null);
		}
		if ($method === 'POST' && $p === '/members/') {
			if (isset($this->refuse[$body['character_id']])) return array('status' => 422, 'json' => array('error' => $this->refuse[$body['character_id']]), 'error' => $this->refuse[$body['character_id']]);
			return array('status' => 204, 'json' => null, 'error' => null);
		}
		if ($method === 'PUT' && preg_match('#^/members/(\d+)/$#', $p, $x)) return array('status' => 204, 'json' => null, 'error' => null);
		return array('status' => 400, 'json' => null, 'error' => 'unexpected ' . $method . ' ' . $p);
	}
}
$fake = new FakeFleet();
$fake->members = array(90000001 => array('character_id' => 90000001, 'role' => 'fleet_commander', 'wing_id' => -1, 'squad_id' => -1));
$fake->refuse = array(90000004 => 'Character is not online');
$GLOBALS['tp_fleet_esi_stub'] = array($fake, 'handle');
$slept = 0;
$steps = tp_fleet_apply('777', 'token', $t, function($names) { return array('wing lead' => 90000002, 'pilot a' => 90000004); }, function($s) use (&$slept) { $slept += $s; });
$wingNames = array_map(function($w) { return $w['name']; }, array_values($fake->wings));
check($wingNames === array('Mainline w', 'Logi'), 'both wings created and named', json_encode($wingNames));
$firstWing = reset($fake->wings);
check(count($firstWing['squads']) === 1 && $firstWing['squads'][0]['name'] === 'Squad 1', "a new wing's own squad is reused and renamed, not doubled", json_encode($firstWing['squads']));
check($slept >= 5, 'waited for ESI to show the new wings');
$w = array();
foreach ($steps as $s) $w[] = ($s['ok'] ? '+' : '-') . $s['what'] . ':' . $s['name'];
check(in_array('+Already in place:Boss Man', $w, true), 'boss already in place', json_encode($w));
check(in_array('+Invite as wing commander:Wing Lead', $w, true), 'wing commander invited');
check(in_array('-Invite:Squad Lead', $w, true), 'unknown pilot reported');
check(in_array('-Invite as squad member:Pilot A', $w, true), 'a refused invitation is reported, the rest carry on');
check(in_array('+Invite as squad member:Pilot B', $w, true), 'pilot with an ID invited');
$invite = array_values(array_filter($fake->calls, function($c) { return strpos($c, 'POST /fleets/777/members/ {"character_id":90000002') === 0; }));
check(count($invite) === 1 && strpos($invite[0], '"role":"wing_commander","wing_id":5000}') !== false, 'invitation names the slot', json_encode($invite));
$errText = '';
foreach ($steps as $s) if ($s['name'] === 'Pilot A') $errText = $s['error'];
check($errText === 'Character is not online', 'ESI error text passed through', $errText);

// Applying the same template again changes nothing about wings and squads.
$fake->calls = array();
$fake->members[90000002] = array('character_id' => 90000002, 'role' => 'wing_commander', 'wing_id' => 5000, 'squad_id' => -1);
tp_fleet_apply('777', 'token', $t, function($names) { return array('wing lead' => 90000002); }, function($s) {});
$writes = array_filter($fake->calls, function($c) { return strpos($c, 'GET') !== 0 && strpos($c, '/members/') === false; });
check(!$writes, 'second run: no wing or squad changes', json_encode(array_values($writes)));
check(!array_filter($fake->calls, function($c) { return strpos($c, '90000002') !== false; }), 'second run: pilot in place is not invited again');

// The fleet is gone.
$GLOBALS['tp_fleet_esi_stub'] = function($m, $p, $b) { return array('status' => 404, 'json' => array('error' => 'Fleet not found'), 'error' => 'Fleet not found'); };
$steps = tp_fleet_apply('777', 'token', $t, function($n) { return array(); }, function($s) {});
check(count($steps) === 1 && !$steps[0]['ok'] && strpos($steps[0]['error'], 'Not in a fleet') === 0, 'gone fleet: one clear error', json_encode($steps));
unset($GLOBALS['tp_fleet_esi_stub']);

check(tp_fleet_error_text(array('status' => 403, 'error' => 'HTTP 403')) === 'ESI refused: only the fleet boss can do this', 'boss-only error text');

// Shared fitting status from other accounts on the mask
$fl = tp_fleet_mass_flags('Megathron|hp50');
check($fl === array('hot' => true, 'higgs' => true, 'propMass' => 50000), 'mass flags parsed', json_encode($fl));
check(tp_fleet_mass_flags('Megathron') === array('hot' => false, 'higgs' => false, 'propMass' => null), 'no flags');
$snaps = array(array('fleetID' => '1', 'members' => array(
	array('characterID' => 10, 'shipTypeID' => 641),	// tracked, fit read for this ship
	array('characterID' => 11, 'shipTypeID' => 641),	// tracked in another ship type now: stale
	array('characterID' => 12, 'shipTypeID' => 641),	// not tracked on this mask
	array('characterID' => 13, 'shipTypeID' => 641),	// fit read for an older ship
)));
$tracking = array(
	array('characterID' => 10, 'shipID' => '500', 'shipTypeID' => 641, 'shipTypeName' => 'Megathron|hp100', 'online' => 1),
	array('characterID' => 11, 'shipID' => '501', 'shipTypeID' => 24690, 'shipTypeName' => 'Hyperion|h', 'online' => 1),
	array('characterID' => 13, 'shipID' => '503', 'shipTypeID' => 641, 'shipTypeName' => 'Megathron', 'online' => 0),
);
$fits = array(
	array('characterID' => 10, 'shipID' => '500', 'status' => 'ok', 'propName' => '100MN Afterburner II', 'propMass' => 50000000, 'higgs' => 'Large Higgs Anchor I', 'entanglers' => 0, 'readAt' => 1000),
	array('characterID' => 13, 'shipID' => '999', 'status' => 'ok', 'propName' => '500MN Microwarpdrive II', 'propMass' => 50000000, 'higgs' => null, 'readAt' => 900),
);
$g = tp_fleet_attach_gear($snaps, $tracking, $fits)[0]['members'];
check($g[0]['gear']['hot'] && $g[0]['gear']['higgs'] && $g[0]['gear']['propMass'] === 100000 && $g[0]['gear']['online'], 'tracked member gets flags', json_encode($g[0]));
check($g[0]['gear']['fit'] === array('status' => 'ok', 'prop' => array('name' => '100MN Afterburner II', 'mass' => 50000000), 'higgs' => 'Large Higgs Anchor I', 'entanglers' => 0, 'readAt' => 1000), 'fit for the current ship shared');
check(!isset($g[1]['gear']), 'flags for another ship type are not used');
check(!isset($g[2]['gear']), 'untracked member has no gear');
check(isset($g[3]['gear']) && $g[3]['gear']['fit'] === null && !$g[3]['gear']['online'], 'fit for an older ship dropped, flags kept');

echo PHP_EOL . ($failures ? $failures . ' FAILED' : 'all passed') . PHP_EOL;
exit($failures ? 1 : 0);
