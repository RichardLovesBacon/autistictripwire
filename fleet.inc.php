<?php
// Fleet management: the live roster of a fleet one of your characters bosses,
// shared with the mask, and editable fleet templates that build a fleet's
// wings and squads and invite each pilot into their slot.
//
// ESI only shows a fleet to its boss. With esi-fleets.read_fleet.v1 the
// boss's character can read the members (ship, system, wing, squad, role) and
// the wings and squads; with esi-fleets.write_fleet.v1 it can create and name
// wings and squads, invite pilots straight into a slot and move members.
// Both scopes are opt-in (ENABLE_FLEET_SCOPES), like the structure ones.
//
//   GET  /characters/{id}/fleet/            which fleet a character is in, and who bosses it
//   GET  /fleets/{id}/members/              boss only; ESI caches it 5 seconds
//   GET  /fleets/{id}/wings/                boss only
//   POST /fleets/{id}/wings/                -> {wing_id}
//   PUT  /fleets/{id}/wings/{wing}/         {name}
//   POST /fleets/{id}/wings/{wing}/squads/  -> {squad_id}
//   PUT  /fleets/{id}/squads/{squad}/       {name}
//   POST /fleets/{id}/members/              {character_id, role, wing_id, squad_id}: an invitation
//   PUT  /fleets/{id}/members/{member}/     {role, wing_id, squad_id}: a move
//
// Who sees what: fleet_api.php reads the fleet of every character of the
// current user that bosses one, and stores a snapshot for the mask the user
// is on (fleet_snapshots). Everyone on the mask gets the snapshots updated in
// the last two minutes, for the Fleet panel and the chain map markers.
// Templates (fleet_templates) belong to a mask and anyone on it can edit them.
//
// The pure helpers at the top are unit tested (tests/php/fleet.test.php).

require_once(__DIR__ . '/structures.inc.php'); // tp_struct_token_scopes, tp_struct_access_token

if (!defined('TP_FLEET_READ_SCOPE')) define('TP_FLEET_READ_SCOPE', 'esi-fleets.read_fleet.v1');
if (!defined('TP_FLEET_WRITE_SCOPE')) define('TP_FLEET_WRITE_SCOPE', 'esi-fleets.write_fleet.v1');
if (!defined('TP_FLEET_COMPAT_DATE')) define('TP_FLEET_COMPAT_DATE', '2025-11-06');
if (!defined('TP_FLEET_SNAPSHOT_TTL')) define('TP_FLEET_SNAPSHOT_TTL', 120);   // a snapshot nobody refreshed for this long is gone
if (!defined('TP_FLEET_REFRESH_EVERY')) define('TP_FLEET_REFRESH_EVERY', 6);   // ESI caches fleet members for 5 seconds
if (!defined('TP_FLEET_CHAR_TTL')) define('TP_FLEET_CHAR_TTL', 10);             // how long a "which fleet am I in" answer is reused

// EVE's own limits. Wing and squad names are at most 10 characters (ESI
// refuses longer), a fleet holds 256 pilots.
define('TP_FLEET_NAME_MAX', 10);
define('TP_FLEET_MAX_WINGS', 25);
define('TP_FLEET_MAX_SQUADS', 25);
define('TP_FLEET_MAX_PILOTS', 256);
define('TP_FLEET_TEMPLATE_NAME_MAX', 60);

// --- Pure helpers ----------------------------------------------------------

/** Trim, fold whitespace, drop control characters, cut to $max characters. */
function tp_fleet_clean_text($s, $max) {
	$s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $s);
	$s = trim(preg_replace('/\s+/u', ' ', (string) $s));
	return mb_substr($s, 0, $max);
}

/** A pilot slot as stored: array(name, characterID|null), or null if empty. */
function tp_fleet_pilot($p) {
	if (is_string($p)) $p = array('name' => $p);
	if (!is_array($p)) return null;
	$name = tp_fleet_clean_text(isset($p['name']) ? $p['name'] : '', 37); // EVE names are at most 37 characters
	$id = isset($p['characterID']) && is_numeric($p['characterID']) && (int) $p['characterID'] > 0 ? (int) $p['characterID'] : null;
	if ($name === '' && $id === null) return null;
	return array('name' => $name, 'characterID' => $id);
}

/** A doctrine's ship list: distinct hull names, case kept from the first mention. */
function tp_fleet_ships($list) {
	$out = array(); $seen = array();
	foreach (is_array($list) ? $list : array() as $name) {
		if (!is_string($name)) continue;
		$name = tp_fleet_clean_text($name, 50);
		$key = mb_strtolower($name);
		if ($name === '' || isset($seen[$key])) continue;
		$seen[$key] = true;
		$out[] = $name;
		if (count($out) >= 60) break;
	}
	return $out;
}

/**
 * A template as sent by the browser, cleaned up:
 *   {name, commander: pilot|null, ships: [hull], wings: [{name, commander, squads: [{name, commander, ships, members: [pilot]}]}]}
 * ships is the doctrine: the hulls allowed in the fleet, and per squad (a
 * squad's list, when it has one, replaces the fleet's for its pilots).
 * A pilot named twice keeps the first slot. $warnings collects what was dropped.
 */
function tp_fleet_template_normalize($t, &$warnings = null) {
	$warnings = array();
	$t = is_array($t) ? $t : array();
	$seen = array();
	$count = 0;
	$take = function($p, $where) use (&$seen, &$warnings, &$count) {
		$p = tp_fleet_pilot($p);
		if ($p === null) return null;
		$key = $p['characterID'] ? 'id:' . $p['characterID'] : 'name:' . mb_strtolower($p['name']);
		$nameKey = 'name:' . mb_strtolower($p['name']);
		if (isset($seen[$key]) || ($p['name'] !== '' && isset($seen[$nameKey]))) {
			$warnings[] = ($p['name'] ?: $p['characterID']) . ' is already in the template; dropped from ' . $where;
			return null;
		}
		if ($count >= TP_FLEET_MAX_PILOTS) {
			$warnings[] = 'A fleet holds at most ' . TP_FLEET_MAX_PILOTS . ' pilots; ' . ($p['name'] ?: $p['characterID']) . ' dropped';
			return null;
		}
		$seen[$key] = true;
		if ($p['name'] !== '') $seen[$nameKey] = true;
		$count++;
		return $p;
	};

	$out = array(
		'name' => tp_fleet_clean_text(isset($t['name']) ? $t['name'] : '', TP_FLEET_TEMPLATE_NAME_MAX),
		'commander' => $take(isset($t['commander']) ? $t['commander'] : null, 'fleet commander'),
		'ships' => tp_fleet_ships(isset($t['ships']) ? $t['ships'] : null),
		'wings' => array(),
	);
	if ($out['name'] === '') $out['name'] = 'Fleet';

	$wings = isset($t['wings']) && is_array($t['wings']) ? array_values($t['wings']) : array();
	if (count($wings) > TP_FLEET_MAX_WINGS) {
		$warnings[] = 'Only the first ' . TP_FLEET_MAX_WINGS . ' wings are kept';
		$wings = array_slice($wings, 0, TP_FLEET_MAX_WINGS);
	}
	foreach ($wings as $wi => $w) {
		$w = is_array($w) ? $w : array();
		$wname = tp_fleet_clean_text(isset($w['name']) ? $w['name'] : '', TP_FLEET_NAME_MAX);
		$wing = array(
			'name' => $wname !== '' ? $wname : 'Wing ' . ($wi + 1),
			'commander' => $take(isset($w['commander']) ? $w['commander'] : null, 'wing ' . ($wi + 1) . ' commander'),
			'squads' => array(),
		);
		$squads = isset($w['squads']) && is_array($w['squads']) ? array_values($w['squads']) : array();
		if (count($squads) > TP_FLEET_MAX_SQUADS) {
			$warnings[] = 'Only the first ' . TP_FLEET_MAX_SQUADS . ' squads of ' . $wing['name'] . ' are kept';
			$squads = array_slice($squads, 0, TP_FLEET_MAX_SQUADS);
		}
		foreach ($squads as $si => $s) {
			$s = is_array($s) ? $s : array();
			$sname = tp_fleet_clean_text(isset($s['name']) ? $s['name'] : '', TP_FLEET_NAME_MAX);
			$squad = array(
				'name' => $sname !== '' ? $sname : 'Squad ' . ($si + 1),
				'commander' => $take(isset($s['commander']) ? $s['commander'] : null, $wing['name'] . ' squad ' . ($si + 1) . ' commander'),
				'ships' => tp_fleet_ships(isset($s['ships']) ? $s['ships'] : null),
				'members' => array(),
			);
			foreach (isset($s['members']) && is_array($s['members']) ? $s['members'] : array() as $m) {
				$p = $take($m, $wing['name'] . ' / ' . $squad['name']);
				if ($p !== null) $squad['members'][] = $p;
			}
			$wing['squads'][] = $squad;
		}
		$out['wings'][] = $wing;
	}
	return $out;
}

/**
 * Every pilot slot of a template, in the order the invitations go out:
 * fleet commander, then for each wing its commander, then each squad's
 * commander and members. wing/squad are template indexes (null where the
 * role has none).
 */
function tp_fleet_template_slots(array $t) {
	$slots = array();
	if (!empty($t['commander'])) $slots[] = $t['commander'] + array('role' => 'fleet_commander', 'wing' => null, 'squad' => null);
	foreach ($t['wings'] as $wi => $w) {
		if (!empty($w['commander'])) $slots[] = $w['commander'] + array('role' => 'wing_commander', 'wing' => $wi, 'squad' => null);
		foreach ($w['squads'] as $si => $s) {
			if (!empty($s['commander'])) $slots[] = $s['commander'] + array('role' => 'squad_commander', 'wing' => $wi, 'squad' => $si);
			foreach ($s['members'] as $m) $slots[] = $m + array('role' => 'squad_member', 'wing' => $wi, 'squad' => $si);
		}
	}
	return $slots;
}

/** ESI wings (or squads) in creation order, which is how template wing N finds fleet wing N. */
function tp_fleet_sorted(array $list) {
	$list = array_values(array_filter($list, function($x) { return is_array($x) && isset($x['id']); }));
	usort($list, function($a, $b) { return $a['id'] <=> $b['id']; });
	return $list;
}

/**
 * What to do to the fleet's wings. $wings: ESI GET /fleets/{id}/wings/.
 * Template wing N is fleet wing N (by creation order); missing ones are
 * created, ones with another name renamed. Wings the template doesn't have
 * are left alone. Returns a list of ops:
 *   {op: create_wing, wing: N, name}  /  {op: rename_wing, wing: N, wingID, name}
 */
function tp_fleet_plan_wings(array $t, array $wings) {
	$ops = array();
	$have = tp_fleet_sorted($wings);
	foreach ($t['wings'] as $wi => $w) {
		if (!isset($have[$wi])) { $ops[] = array('op' => 'create_wing', 'wing' => $wi, 'name' => $w['name']); continue; }
		if ((string) $have[$wi]['name'] !== $w['name']) $ops[] = array('op' => 'rename_wing', 'wing' => $wi, 'wingID' => (int) $have[$wi]['id'], 'name' => $w['name']);
	}
	return $ops;
}

/**
 * What to do to the squads, once every template wing has a fleet wing.
 * $wingsByIndex: template wing index => ESI wing ({id, name, squads}).
 *   {op: create_squad, wing, squad, wingID, name}  /  {op: rename_squad, wing, squad, squadID, name}
 */
function tp_fleet_plan_squads(array $t, array $wingsByIndex) {
	$ops = array();
	foreach ($t['wings'] as $wi => $w) {
		if (!isset($wingsByIndex[$wi])) continue; // the wing couldn't be created; its pilots report that
		$have = tp_fleet_sorted(isset($wingsByIndex[$wi]['squads']) && is_array($wingsByIndex[$wi]['squads']) ? $wingsByIndex[$wi]['squads'] : array());
		foreach ($w['squads'] as $si => $s) {
			if (!isset($have[$si])) { $ops[] = array('op' => 'create_squad', 'wing' => $wi, 'squad' => $si, 'wingID' => (int) $wingsByIndex[$wi]['id'], 'name' => $s['name']); continue; }
			if ((string) $have[$si]['name'] !== $s['name']) $ops[] = array('op' => 'rename_squad', 'wing' => $wi, 'squad' => $si, 'squadID' => (int) $have[$si]['id'], 'name' => $s['name']);
		}
	}
	return $ops;
}

/**
 * Invitations and moves for every pilot of the template.
 * $members: ESI GET /fleets/{id}/members/. $wingIDs[wing] and $squadIDs[wing][squad]
 * are the fleet's IDs for each template slot. $ids: lower-case name => characterID
 * for pilots stored by name only.
 *   {op: move|invite, name, characterID, role, wingID, squadID}
 *   {op: skip, name, characterID, reason}   already there
 *   {op: fail, name, reason}                no such pilot, or the wing/squad is missing
 * Moves come first, those of pilots holding a commander slot before the rest,
 * so a slot is freed before someone else is moved into it.
 */
function tp_fleet_plan_pilots(array $t, array $members, array $wingIDs, array $squadIDs, array $ids) {
	$inFleet = array();
	foreach ($members as $m) if (isset($m['character_id'])) $inFleet[(int) $m['character_id']] = $m;

	$moves = array(); $invites = array(); $other = array();
	foreach (tp_fleet_template_slots($t) as $slot) {
		$cid = $slot['characterID'];
		if (!$cid && isset($ids[mb_strtolower($slot['name'])])) $cid = (int) $ids[mb_strtolower($slot['name'])];
		$label = $slot['name'] !== '' ? $slot['name'] : (string) $cid;
		if (!$cid) { $other[] = array('op' => 'fail', 'name' => $label, 'reason' => 'No EVE character by that name'); continue; }

		$wingID = null; $squadID = null;
		if ($slot['wing'] !== null) {
			if (!isset($wingIDs[$slot['wing']])) { $other[] = array('op' => 'fail', 'name' => $label, 'reason' => 'Their wing could not be created'); continue; }
			$wingID = (int) $wingIDs[$slot['wing']];
		}
		if ($slot['squad'] !== null) {
			if (!isset($squadIDs[$slot['wing']][$slot['squad']])) { $other[] = array('op' => 'fail', 'name' => $label, 'reason' => 'Their squad could not be created'); continue; }
			$squadID = (int) $squadIDs[$slot['wing']][$slot['squad']];
		}

		$op = array('name' => $label, 'characterID' => $cid, 'role' => $slot['role'], 'wingID' => $wingID, 'squadID' => $squadID);
		if (isset($inFleet[$cid])) {
			$m = $inFleet[$cid];
			$same = isset($m['role']) && $m['role'] === $slot['role']
				&& ($wingID === null || (isset($m['wing_id']) && (int) $m['wing_id'] === $wingID))
				&& ($squadID === null || (isset($m['squad_id']) && (int) $m['squad_id'] === $squadID));
			if ($same) { $other[] = array('op' => 'skip', 'name' => $label, 'characterID' => $cid, 'reason' => 'Already in place'); continue; }
			$op['op'] = 'move';
			$op['fromCommand'] = isset($m['role']) && $m['role'] !== 'squad_member';
			$moves[] = $op;
		} else {
			$op['op'] = 'invite';
			$invites[] = $op;
		}
	}
	// Commanders who are moving free their slot first; otherwise template order.
	$order = array_flip(array_keys($moves));
	uksort($moves, function($a, $b) use ($moves, $order) {
		return ($moves[$b]['fromCommand'] <=> $moves[$a]['fromCommand']) ?: ($order[$a] <=> $order[$b]);
	});
	$out = array();
	foreach (array_merge(array_values($moves), $invites, $other) as $op) { unset($op['fromCommand']); $out[] = $op; }
	return $out;
}

/** The ESI request body for an invitation or move. */
function tp_fleet_member_body(array $op) {
	$body = array('role' => $op['role']);
	if ($op['op'] === 'invite') $body = array('character_id' => (int) $op['characterID']) + $body;
	if ($op['role'] !== 'fleet_commander') $body['wing_id'] = (int) $op['wingID'];
	if ($op['role'] === 'squad_commander' || $op['role'] === 'squad_member') $body['squad_id'] = (int) $op['squadID'];
	return $body;
}

/**
 * What a hull does in a fleet, from its group (ESI group names, as
 * tp_esi_type_groups returns them):
 * logi, tackle, ewar, links, scout, capital, dps, support, pod, or unknown.
 */
function tp_fleet_role_for_group($group) {
	static $map = null;
	if ($map === null) $map = array(
		'Logistics' => 'logi', 'Logistics Frigate' => 'logi', 'Force Auxiliary' => 'logi',
		'Interceptor' => 'tackle', 'Interdictor' => 'tackle', 'Heavy Interdiction Cruiser' => 'tackle',
		'Electronic Attack Ship' => 'ewar', 'Force Recon Ship' => 'ewar', 'Combat Recon Ship' => 'ewar', 'Recon Ship' => 'ewar',
		'Command Ship' => 'links', 'Command Destroyer' => 'links',
		'Covert Ops' => 'scout', 'Expedition Frigate' => 'scout',
		'Carrier' => 'capital', 'Dreadnought' => 'capital', 'Lancer Dreadnought' => 'capital', 'Supercarrier' => 'capital', 'Titan' => 'capital',
		'Capsule' => 'pod',
		'Industrial' => 'support', 'Deep Space Transport' => 'support', 'Blockade Runner' => 'support', 'Freighter' => 'support', 'Jump Freighter' => 'support',
		'Industrial Command Ship' => 'support', 'Capital Industrial Ship' => 'support', 'Mining Barge' => 'support', 'Exhumer' => 'support', 'Shuttle' => 'support',
		'Black Ops' => 'dps', 'Stealth Bomber' => 'dps', 'Marauder' => 'dps', 'Tactical Destroyer' => 'dps', 'Strategic Cruiser' => 'dps',
	);
	if (!is_string($group) || $group === '') return 'unknown';
	if (isset($map[$group])) return $map[$group];
	if (preg_match('/^(Frigate|Destroyer|Cruiser|Battlecruiser|Battleship|Assault Frigate|Heavy Assault Cruiser|Attack Battlecruiser|Combat Battlecruiser|Flag Cruiser)$/', $group)) return 'dps';
	return 'unknown';
}

/**
 * A fleet as the mask sees it. $names: ID => name for characters and ship types.
 * {fleetID, bossID, bossName, wings: [{id, name, squads: [{id, name}]}],
 *  members: [{characterID, name, role, wingID, squadID, shipTypeID, shipName, shipGroup, shipRole, systemID, stationID, joined, warp}]}
 * $groups: ship typeID => group name, for the role.
 */
function tp_fleet_snapshot($fleetID, $bossID, array $wings, array $members, array $names, array $groups = array()) {
	$w = array();
	foreach (tp_fleet_sorted($wings) as $wing) {
		$squads = array();
		foreach (tp_fleet_sorted(isset($wing['squads']) && is_array($wing['squads']) ? $wing['squads'] : array()) as $s) {
			$squads[] = array('id' => (int) $s['id'], 'name' => isset($s['name']) ? (string) $s['name'] : '');
		}
		$w[] = array('id' => (int) $wing['id'], 'name' => isset($wing['name']) ? (string) $wing['name'] : '', 'squads' => $squads);
	}
	$m = array();
	foreach ($members as $row) {
		if (!isset($row['character_id'])) continue;
		$cid = (int) $row['character_id'];
		$ship = isset($row['ship_type_id']) ? (int) $row['ship_type_id'] : null;
		$m[] = array(
			'characterID' => $cid,
			'name' => isset($names[$cid]) ? $names[$cid] : (string) $cid,
			'role' => isset($row['role']) ? (string) $row['role'] : 'squad_member',
			'wingID' => isset($row['wing_id']) && (int) $row['wing_id'] > 0 ? (int) $row['wing_id'] : null,
			'squadID' => isset($row['squad_id']) && (int) $row['squad_id'] > 0 ? (int) $row['squad_id'] : null,
			'shipTypeID' => $ship,
			'shipName' => $ship && isset($names[$ship]) ? $names[$ship] : null,
			'shipGroup' => $ship && isset($groups[$ship]) ? $groups[$ship] : null,
			'shipRole' => $ship ? tp_fleet_role_for_group(isset($groups[$ship]) ? $groups[$ship] : null) : 'unknown',
			'systemID' => isset($row['solar_system_id']) ? (int) $row['solar_system_id'] : null,
			'stationID' => isset($row['station_id']) ? (int) $row['station_id'] : null,
			'joined' => isset($row['join_time']) ? (strtotime($row['join_time']) ?: null) : null,
			'warp' => !empty($row['takes_fleet_warp']),
		);
	}
	usort($m, function($a, $b) { return strcasecmp($a['name'], $b['name']); });
	return array(
		'fleetID' => (string) $fleetID, // past 2^53 in principle; keep it exact for JS
		'bossID' => (int) $bossID,
		'bossName' => isset($names[$bossID]) ? $names[$bossID] : null,
		'wings' => $w,
		'members' => $m,
	);
}

/** A template that rebuilds a fleet as it is now: its wings, squads and who sits where. */
function tp_fleet_template_from_snapshot(array $snap, $name) {
	$t = array('name' => $name, 'commander' => null, 'ships' => array(), 'wings' => array());
	$wingIndex = array(); $squadIndex = array();
	foreach ($snap['wings'] as $wi => $w) {
		$wingIndex[$w['id']] = $wi;
		$wing = array('name' => $w['name'], 'commander' => null, 'squads' => array());
		foreach ($w['squads'] as $si => $s) {
			$squadIndex[$s['id']] = array($wi, $si);
			$wing['squads'][] = array('name' => $s['name'], 'commander' => null, 'ships' => array(), 'members' => array());
		}
		$t['wings'][] = $wing;
	}
	foreach ($snap['members'] as $m) {
		$p = array('name' => $m['name'], 'characterID' => $m['characterID']);
		// The hulls flown now become the doctrine: per squad, and fleet-wide for the commanders.
		$hull = isset($m['shipName']) && $m['shipName'] && (!isset($m['shipRole']) || $m['shipRole'] !== 'pod') ? $m['shipName'] : null;
		if ($m['role'] === 'fleet_commander' || $m['role'] === 'wing_commander' || !isset($squadIndex[$m['squadID']])) { if ($hull) $t['ships'][] = $hull; }
		else if ($hull) { list($wi, $si) = $squadIndex[$m['squadID']]; $t['wings'][$wi]['squads'][$si]['ships'][] = $hull; }
		if ($m['role'] === 'fleet_commander') { $t['commander'] = $p; continue; }
		if ($m['role'] === 'wing_commander' && isset($wingIndex[$m['wingID']])) { $t['wings'][$wingIndex[$m['wingID']]]['commander'] = $p; continue; }
		if (!isset($squadIndex[$m['squadID']])) continue;
		list($wi, $si) = $squadIndex[$m['squadID']];
		if ($m['role'] === 'squad_commander') $t['wings'][$wi]['squads'][$si]['commander'] = $p;
		else $t['wings'][$wi]['squads'][$si]['members'][] = $p;
	}
	return tp_fleet_template_normalize($t);
}

/** Which fleet scopes a token has: array(read => bool, write => bool). */
function tp_fleet_token_access($accessToken) {
	$scopes = tp_struct_token_scopes($accessToken);
	return array('read' => in_array(TP_FLEET_READ_SCOPE, $scopes, true), 'write' => in_array(TP_FLEET_WRITE_SCOPE, $scopes, true));
}

// --- ESI with a character token -------------------------------------------

/** Authenticated request. Returns array(status, json, error). */
function tp_fleet_esi($method, $path, $accessToken, $body = null) {
	if (isset($GLOBALS['tp_fleet_esi_stub'])) return call_user_func($GLOBALS['tp_fleet_esi_stub'], $method, $path, $body); // tests
	$curl = curl_init();
	curl_setopt($curl, CURLOPT_URL, 'https://esi.evetech.net' . $path);
	curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($curl, CURLOPT_USERAGENT, defined('USER_AGENT') ? USER_AGENT : 'Tripwire');
	curl_setopt($curl, CURLOPT_ENCODING, '');
	curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
	curl_setopt($curl, CURLOPT_TIMEOUT, 15);
	curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
	$headers = array(
		'Authorization: Bearer ' . $accessToken,
		'Accept: application/json',
		'X-Compatibility-Date: ' . TP_FLEET_COMPAT_DATE,
	);
	if ($body !== null) {
		curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
		$headers[] = 'Content-Type: application/json';
	}
	curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
	$raw = curl_exec($curl);
	$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
	$json = $raw === false || $raw === '' ? null : json_decode($raw, true);
	$error = null;
	if ($raw === false) $error = curl_error($curl);
	else if ($status < 200 || $status >= 300) $error = is_array($json) && isset($json['error']) ? (string) $json['error'] : 'HTTP ' . $status;
	return array('status' => $status, 'json' => $json, 'error' => $error);
}

/** Why an ESI fleet call failed, in words a fleet commander can act on. */
function tp_fleet_error_text(array $r) {
	$e = (string) $r['error'];
	if ($r['status'] === 404) return 'Not in a fleet, or the fleet is gone' . ($e && $e !== 'HTTP 404' ? ' (' . $e . ')' : '');
	if ($r['status'] === 403) return 'ESI refused: only the fleet boss can do this' . ($e && $e !== 'HTTP 403' ? ' (' . $e . ')' : '');
	if ($r['status'] === 420 || $r['status'] === 429) return 'ESI rate limit; try again in a minute';
	return $e !== '' ? $e : 'ESI error';
}

// --- Applying a template ---------------------------------------------------

/**
 * Build a template into the fleet $fleetID bossed by the token's character:
 * wings, then squads, then invitations and moves. $resolve(names) returns
 * lower-case name => characterID. $sleep(seconds) is how to wait for ESI's
 * 5-second cache to show new wings (tests pass a no-op).
 * Returns array of steps: {what, name, ok, error}.
 */
function tp_fleet_apply($fleetID, $token, array $t, callable $resolve, ?callable $sleep = null) {
	$sleep = $sleep ?: function($s) { sleep($s); };
	$steps = array();
	$f = '/fleets/' . $fleetID;

	$wr = tp_fleet_esi('GET', $f . '/wings/', $token);
	if ($wr['status'] !== 200 || !is_array($wr['json'])) return array(array('what' => 'Read the fleet', 'name' => '', 'ok' => false, 'error' => tp_fleet_error_text($wr)));
	$mr = tp_fleet_esi('GET', $f . '/members/', $token);
	if ($mr['status'] !== 200 || !is_array($mr['json'])) return array(array('what' => 'Read the fleet', 'name' => '', 'ok' => false, 'error' => tp_fleet_error_text($mr)));

	// 1. Wings.
	$have = tp_fleet_sorted($wr['json']);
	$byIndex = array();
	foreach ($t['wings'] as $wi => $w) if (isset($have[$wi])) $byIndex[$wi] = $have[$wi];
	$created = array();
	foreach (tp_fleet_plan_wings($t, $wr['json']) as $op) {
		if ($op['op'] === 'create_wing') {
			$r = tp_fleet_esi('POST', $f . '/wings/', $token);
			$ok = $r['status'] >= 200 && $r['status'] < 300 && isset($r['json']['wing_id']);
			$steps[] = array('what' => 'Create wing', 'name' => $op['name'], 'ok' => $ok, 'error' => $ok ? null : tp_fleet_error_text($r));
			if (!$ok) continue;
			$id = (int) $r['json']['wing_id'];
			$created[$op['wing']] = $id;
			$byIndex[$op['wing']] = array('id' => $id, 'name' => '', 'squads' => array());
			$op = array('op' => 'rename_wing', 'wing' => $op['wing'], 'wingID' => $id, 'name' => $op['name']);
		}
		$r = tp_fleet_esi('PUT', $f . '/wings/' . $op['wingID'] . '/', $token, array('name' => $op['name']));
		$ok = $r['status'] >= 200 && $r['status'] < 300;
		$steps[] = array('what' => 'Name wing', 'name' => $op['name'], 'ok' => $ok, 'error' => $ok ? null : tp_fleet_error_text($r));
	}

	// A new wing may come with a squad of its own. ESI caches the wing list
	// for 5 seconds, so wait until it shows the new wings before planning squads.
	if ($created) {
		for ($try = 0; $try < 4; $try++) {
			$sleep($try === 0 ? 5 : 2);
			$wr = tp_fleet_esi('GET', $f . '/wings/', $token);
			if ($wr['status'] !== 200 || !is_array($wr['json'])) continue;
			$fresh = array();
			foreach ($wr['json'] as $w) if (isset($w['id'])) $fresh[(int) $w['id']] = $w;
			$all = true;
			foreach ($created as $id) if (!isset($fresh[$id])) $all = false;
			if (!$all) continue;
			foreach ($byIndex as $wi => $w) if (isset($fresh[(int) $w['id']])) $byIndex[$wi]['squads'] = isset($fresh[(int) $w['id']]['squads']) ? $fresh[(int) $w['id']]['squads'] : array();
			break;
		}
	}

	// 2. Squads.
	$wingIDs = array(); $squadIDs = array();
	foreach ($byIndex as $wi => $w) {
		$wingIDs[$wi] = (int) $w['id'];
		foreach (tp_fleet_sorted(isset($w['squads']) && is_array($w['squads']) ? $w['squads'] : array()) as $si => $s) {
			if (isset($t['wings'][$wi]['squads'][$si])) $squadIDs[$wi][$si] = (int) $s['id'];
		}
	}
	foreach (tp_fleet_plan_squads($t, $byIndex) as $op) {
		if ($op['op'] === 'create_squad') {
			$r = tp_fleet_esi('POST', $f . '/wings/' . $op['wingID'] . '/squads/', $token);
			$ok = $r['status'] >= 200 && $r['status'] < 300 && isset($r['json']['squad_id']);
			$steps[] = array('what' => 'Create squad', 'name' => $op['name'], 'ok' => $ok, 'error' => $ok ? null : tp_fleet_error_text($r));
			if (!$ok) continue;
			$squadIDs[$op['wing']][$op['squad']] = (int) $r['json']['squad_id'];
			$op = array('op' => 'rename_squad', 'squadID' => (int) $r['json']['squad_id'], 'name' => $op['name']);
		}
		$r = tp_fleet_esi('PUT', $f . '/squads/' . $op['squadID'] . '/', $token, array('name' => $op['name']));
		$ok = $r['status'] >= 200 && $r['status'] < 300;
		$steps[] = array('what' => 'Name squad', 'name' => $op['name'], 'ok' => $ok, 'error' => $ok ? null : tp_fleet_error_text($r));
	}

	// 3. Pilots.
	$names = array();
	foreach (tp_fleet_template_slots($t) as $slot) if (!$slot['characterID'] && $slot['name'] !== '') $names[] = $slot['name'];
	$ids = $names ? $resolve($names) : array();
	$roleWords = array('fleet_commander' => 'fleet commander', 'wing_commander' => 'wing commander', 'squad_commander' => 'squad commander', 'squad_member' => 'squad member');
	foreach (tp_fleet_plan_pilots($t, $mr['json'], $wingIDs, $squadIDs, $ids) as $op) {
		if ($op['op'] === 'skip') { $steps[] = array('what' => 'Already in place', 'name' => $op['name'], 'ok' => true, 'error' => null); continue; }
		if ($op['op'] === 'fail') { $steps[] = array('what' => 'Invite', 'name' => $op['name'], 'ok' => false, 'error' => $op['reason']); continue; }
		$body = tp_fleet_member_body($op);
		$r = $op['op'] === 'invite'
			? tp_fleet_esi('POST', $f . '/members/', $token, $body)
			: tp_fleet_esi('PUT', $f . '/members/' . $op['characterID'] . '/', $token, $body);
		$ok = $r['status'] >= 200 && $r['status'] < 300;
		$steps[] = array('what' => ($op['op'] === 'invite' ? 'Invite as ' : 'Move to ') . $roleWords[$op['role']], 'name' => $op['name'], 'ok' => $ok, 'error' => $ok ? null : tp_fleet_error_text($r));
	}
	return $steps;
}

// --- Characters, snapshots and templates (fleet_api.php) ------------------

/** The current user's ESI characters, with a usable token each (refreshed when close to expiry). */
function tp_fleet_user_characters(PDO $db, $userID) {
	$stmt = $db->prepare('SELECT characterID, characterName, accessToken, refreshToken, tokenExpire FROM esi WHERE userID = :u ORDER BY characterName');
	$stmt->execute(array(':u' => $userID));
	$out = array();
	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$why = '';
		$row['token'] = tp_struct_access_token($db, $row, $why);
		$row['tokenError'] = $why;
		$out[(int) $row['characterID']] = $row;
	}
	return $out;
}

/** GET /characters/{id}/fleet/, reused for TP_FLEET_CHAR_TTL seconds. null when not in a fleet. */
function tp_fleet_character_fleet($characterID, $token, &$error) {
	$error = null;
	$file = tp_cache_dir() . '/fleet-char-' . (int) $characterID . '.json';
	if (!isset($GLOBALS['tp_fleet_esi_stub']) && is_file($file) && time() - filemtime($file) < TP_FLEET_CHAR_TTL) {
		$c = json_decode((string) file_get_contents($file), true);
		if (is_array($c)) return $c['fleet'];
	}
	$r = tp_fleet_esi('GET', '/characters/' . (int) $characterID . '/fleet/', $token);
	if ($r['status'] === 404) $fleet = null;
	else if ($r['status'] === 200 && is_array($r['json'])) $fleet = $r['json'];
	else { $error = tp_fleet_error_text($r); return null; }
	@file_put_contents($file, json_encode(array('fleet' => $fleet)), LOCK_EX);
	return $fleet;
}

/**
 * Status of each of the user's characters, and fresh snapshots of the
 * fleets they boss, stored for the mask. Returns the characters list.
 */
function tp_fleet_refresh_user(PDO $db, $userID, $maskID) {
	$chars = array();
	$now = time();
	foreach (tp_fleet_user_characters($db, $userID) as $cid => $row) {
		$c = array('characterID' => $cid, 'characterName' => $row['characterName'], 'status' => 'not_in_fleet', 'message' => '',
			'fleetID' => null, 'role' => null, 'canRead' => false, 'canWrite' => false);
		if ($row['token'] === null) { $c['status'] = 'token'; $c['message'] = $row['tokenError']; $chars[] = $c; continue; }
		$access = tp_fleet_token_access($row['token']);
		$c['canRead'] = $access['read'];
		$c['canWrite'] = $access['write'];
		if (!$access['read']) { $c['status'] = 'no_scope'; $c['message'] = 'No fleet scope; remove and re-add the character'; $chars[] = $c; continue; }

		$error = null;
		$fleet = tp_fleet_character_fleet($cid, $row['token'], $error);
		if ($error !== null) { $c['status'] = 'error'; $c['message'] = $error; $chars[] = $c; continue; }
		if ($fleet === null || !isset($fleet['fleet_id'])) {
			$db->prepare('DELETE FROM fleet_snapshots WHERE bossID = :c')->execute(array(':c' => $cid));
			$chars[] = $c;
			continue;
		}
		$c['fleetID'] = (string) $fleet['fleet_id'];
		$c['role'] = isset($fleet['role']) ? $fleet['role'] : null;
		$isBoss = isset($fleet['fleet_boss_id']) ? (int) $fleet['fleet_boss_id'] === $cid : null; // null: ESI didn't say; try reading the fleet
		if ($isBoss === false) {
			$db->prepare('DELETE FROM fleet_snapshots WHERE bossID = :c')->execute(array(':c' => $cid));
			$c['status'] = 'member';
			$chars[] = $c;
			continue;
		}

		$stmt = $db->prepare('SELECT updatedAt FROM fleet_snapshots WHERE fleetID = :f AND bossID = :c');
		$stmt->execute(array(':f' => $fleet['fleet_id'], ':c' => $cid));
		$at = (int) $stmt->fetchColumn();
		if ($at > $now - TP_FLEET_REFRESH_EVERY) {
			$db->prepare('UPDATE fleet_snapshots SET maskID = :m WHERE fleetID = :f')->execute(array(':m' => $maskID, ':f' => $fleet['fleet_id']));
			$c['status'] = 'boss';
			$chars[] = $c;
			continue;
		}
		$err = tp_fleet_store_snapshot($db, $fleet['fleet_id'], $cid, $userID, $maskID, $row['token']);
		if ($err === 'not_boss') { $c['status'] = 'member'; }
		else if ($err !== null) { $c['status'] = 'error'; $c['message'] = $err; }
		else { $c['status'] = 'boss'; }
		$chars[] = $c;
	}
	$db->prepare('DELETE FROM fleet_snapshots WHERE updatedAt < :t')->execute(array(':t' => $now - 3600));
	return $chars;
}

/** Read a fleet with its boss's token and store it for the mask. Returns null, 'not_boss' or an error. */
function tp_fleet_store_snapshot(PDO $db, $fleetID, $bossID, $userID, $maskID, $token) {
	$mr = tp_fleet_esi('GET', '/fleets/' . $fleetID . '/members/', $token);
	if ($mr['status'] === 403 || $mr['status'] === 404) {
		$db->prepare('DELETE FROM fleet_snapshots WHERE bossID = :c')->execute(array(':c' => $bossID));
		return 'not_boss';
	}
	if ($mr['status'] !== 200 || !is_array($mr['json'])) return tp_fleet_error_text($mr);
	$wr = tp_fleet_esi('GET', '/fleets/' . $fleetID . '/wings/', $token);
	if ($wr['status'] !== 200 || !is_array($wr['json'])) return tp_fleet_error_text($wr);

	$ids = array((int) $bossID);
	foreach ($mr['json'] as $m) {
		if (isset($m['character_id'])) $ids[] = (int) $m['character_id'];
		if (isset($m['ship_type_id'])) $ids[] = (int) $m['ship_type_id'];
	}
	$names = tp_esi_names($ids);
	$shipIDs = array();
	foreach ($mr['json'] as $m) if (isset($m['ship_type_id'])) $shipIDs[] = (int) $m['ship_type_id'];
	$groups = $shipIDs ? tp_esi_type_groups($shipIDs) : array(); // cached 30 days
	$snap = tp_fleet_snapshot($fleetID, $bossID, $wr['json'], $mr['json'], $names, $groups);
	$db->prepare('INSERT INTO fleet_snapshots (fleetID, maskID, bossID, userID, data, updatedAt) VALUES (:f, :m, :b, :u, :d, :t)
		ON DUPLICATE KEY UPDATE maskID = VALUES(maskID), bossID = VALUES(bossID), userID = VALUES(userID), data = VALUES(data), updatedAt = VALUES(updatedAt)')
		->execute(array(':f' => $fleetID, ':m' => $maskID, ':b' => $bossID, ':u' => $userID, ':d' => json_encode($snap), ':t' => time()));
	return null;
}

/** Fleets shared with a mask, refreshed in the last TP_FLEET_SNAPSHOT_TTL seconds. */
function tp_fleet_mask_snapshots(PDO $db, $maskID) {
	$stmt = $db->prepare('SELECT data, updatedAt, templateID FROM fleet_snapshots WHERE maskID = :m AND updatedAt >= :t ORDER BY updatedAt DESC');
	$stmt->execute(array(':m' => $maskID, ':t' => time() - TP_FLEET_SNAPSHOT_TTL));
	$out = array();
	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$snap = json_decode((string) $row['data'], true);
		if (!is_array($snap)) continue;
		$snap['updatedAt'] = (int) $row['updatedAt'];
		$snap['templateID'] = $row['templateID'] === null ? null : (int) $row['templateID']; // the template last built into it
		$out[] = $snap;
	}
	return $out;
}

/**
 * The jump-mass flags in a tracking row's ship type name ("Megathron|hp50"):
 * h = Higgs Anchor, p = jumping hot, then the prop mod's mass in tonnes when
 * its fit was read. Same format as rolling.js parseFlags.
 */
function tp_fleet_mass_flags($shipTypeName) {
	$s = (string) $shipTypeName;
	$f = strpos($s, '|') !== false ? substr($s, strpos($s, '|') + 1) : '';
	$m = array();
	return array('hot' => strpos($f, 'p') !== false, 'higgs' => strpos($f, 'h') !== false,
		'propMass' => preg_match('/p(\d+)/', $f, $m) ? (int) $m[1] * 1000 : null);
}

/**
 * Add each member's shared fitting status to fleet snapshots, from what their
 * owner's Tripwire reports on this mask, whichever account that is:
 * $tracking rows (characterID, shipID, shipTypeID, shipTypeName, online) give
 * the Tracking card's jumping-hot and Higgs flags; $fits rows (characterID,
 * shipID, status, propName, propMass, higgs, readAt) the fit read from ESI.
 * Only applied when it is about the ship the member flies now: the tracked
 * ship type must match the fleet's, and a fit must be for the tracked ship.
 * member.gear = {hot, higgs, propMass, online, fit: {status, prop: {name, mass}|null, higgs, readAt}|null}
 */
function tp_fleet_attach_gear(array $snaps, array $tracking, array $fits) {
	$t = array(); $f = array();
	foreach ($tracking as $r) $t[(int) $r['characterID']] = $r;
	foreach ($fits as $r) $f[(int) $r['characterID']] = $r;
	foreach ($snaps as &$snap) {
		if (!isset($snap['members']) || !is_array($snap['members'])) continue;
		foreach ($snap['members'] as &$m) {
			$cid = (int) $m['characterID'];
			if (!isset($t[$cid])) continue;
			$row = $t[$cid];
			if (!empty($m['shipTypeID']) && (int) $row['shipTypeID'] !== (int) $m['shipTypeID']) continue;
			$gear = tp_fleet_mass_flags($row['shipTypeName']);
			$gear['online'] = !empty($row['online']);
			$gear['fit'] = null;
			if (isset($f[$cid]) && $row['shipID'] !== null && (string) $f[$cid]['shipID'] === (string) $row['shipID']) {
				$fr = $f[$cid];
				$gear['fit'] = array('status' => (string) $fr['status'],
					'prop' => $fr['propName'] !== null ? array('name' => (string) $fr['propName'], 'mass' => (int) $fr['propMass']) : null,
					'higgs' => $fr['higgs'] !== null ? (string) $fr['higgs'] : null,
					'entanglers' => isset($fr['entanglers']) ? (int) $fr['entanglers'] : null,
					'readAt' => $fr['readAt'] !== null ? (int) $fr['readAt'] : null);
			}
			$m['gear'] = $gear;
		}
		unset($m);
	}
	unset($snap);
	return $snaps;
}

/** tp_fleet_attach_gear with this mask's tracking and shared fit rows for the fleets' members. */
function tp_fleet_with_gear(PDO $db, $maskID, array $snaps) {
	$ids = array();
	foreach ($snaps as $s) foreach ((isset($s['members']) ? $s['members'] : array()) as $m) $ids[(int) $m['characterID']] = true;
	if (!$ids) return $snaps;
	$in = implode(',', array_map('intval', array_keys($ids)));
	$stmt = $db->prepare('SELECT characterID, shipID, shipTypeID, shipTypeName, online FROM tracking WHERE maskID = :m AND characterID IN (' . $in . ')');
	$stmt->execute(array(':m' => $maskID));
	$tracking = $stmt->fetchAll(PDO::FETCH_ASSOC);
	$fits = array();
	try {
		$stmt = $db->prepare('SELECT characterID, shipID, status, propName, propMass, higgs, entanglers, readAt FROM character_fits WHERE maskID = :m AND characterID IN (' . $in . ')');
		$stmt->execute(array(':m' => $maskID));
		$fits = $stmt->fetchAll(PDO::FETCH_ASSOC);
	} catch (PDOException $e) { /* table not created yet: flags only */ }
	return tp_fleet_attach_gear($snaps, $tracking, $fits);
}

/** A snapshot by fleet ID, if the mask can see it. */
function tp_fleet_mask_snapshot(PDO $db, $maskID, $fleetID) {
	foreach (tp_fleet_mask_snapshots($db, $maskID) as $s) if ((string) $s['fleetID'] === (string) $fleetID) return $s;
	return null;
}

function tp_fleet_templates(PDO $db, $maskID) {
	$stmt = $db->prepare('SELECT id, name, data, updatedByName, updatedAt FROM fleet_templates WHERE maskID = :m ORDER BY name, id');
	$stmt->execute(array(':m' => $maskID));
	$out = array();
	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$t = tp_fleet_template_normalize(json_decode((string) $row['data'], true));
		$t['name'] = $row['name'];
		$out[] = array('id' => (int) $row['id'], 'updatedByName' => $row['updatedByName'], 'updatedAt' => (int) $row['updatedAt']) + $t;
	}
	return $out;
}

function tp_fleet_template(PDO $db, $maskID, $id) {
	foreach (tp_fleet_templates($db, $maskID) as $t) if ($t['id'] === (int) $id) return $t;
	return null;
}

/** Insert ($id 0) or update a template of the mask. Returns its ID, or 0 if $id isn't the mask's. */
function tp_fleet_save_template(PDO $db, $maskID, $id, array $t, $byName) {
	$data = json_encode(array('commander' => $t['commander'], 'ships' => $t['ships'], 'wings' => $t['wings']));
	if ($id > 0) {
		$stmt = $db->prepare('UPDATE fleet_templates SET name = :n, data = :d, updatedByName = :b, updatedAt = :t WHERE id = :id AND maskID = :m');
		$stmt->execute(array(':n' => $t['name'], ':d' => $data, ':b' => $byName, ':t' => time(), ':id' => $id, ':m' => $maskID));
		$check = $db->prepare('SELECT COUNT(*) FROM fleet_templates WHERE id = :id AND maskID = :m');
		$check->execute(array(':id' => $id, ':m' => $maskID));
		return (int) $check->fetchColumn() ? (int) $id : 0;
	}
	$db->prepare('INSERT INTO fleet_templates (maskID, name, data, updatedByName, updatedAt) VALUES (:m, :n, :d, :b, :t)')
		->execute(array(':m' => $maskID, ':n' => $t['name'], ':d' => $data, ':b' => $byName, ':t' => time()));
	return (int) $db->lastInsertId();
}
