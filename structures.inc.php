<?php
// Corporation structures and their timers, shared with a mask.
//
// Two ESI sources, read by structures.cron.php with the tokens of tracked
// characters (the `esi` table):
//
//   GET /corporations/{id}/structures/   esi-corporations.read_structures.v1
//       Every Upwell structure the corp owns: state, reinforce timer, fuel,
//       reinforce hour, services. The character needs the Station_Manager
//       role in game (Directors have it). ESI caches it for an hour.
//   GET /characters/{id}/notifications/  esi-characters.read_notifications.v1
//       "Under attack", "lost shields/armor" (with the timer), destroyed, low
//       fuel, customs office reinforced, moon extraction... ESI caches it for
//       ten minutes, so it is the fast alarm and the list fills in the rest.
//
// Which mask sees what: refresh.php records, for each of a user's ESI
// characters, the mask the user is on (structure_sources). A mask sees the
// structures and events of every corporation one of its sources belongs to,
// so one tracked director per corp is enough, and alliance coverage is one
// character with roles in each member corp (ESI has no alliance endpoint).
//
// The pure helpers at the top are unit tested (tests/php/structures.test.php).

if (!defined('TP_STRUCT_SCOPES')) {
	define('TP_STRUCT_SCOPES', 'esi-corporations.read_structures.v1 esi-characters.read_notifications.v1');
}
if (!defined('TP_STRUCT_STRUCTURES_TTL')) define('TP_STRUCT_STRUCTURES_TTL', 3600);     // ESI cache for corp structures
if (!defined('TP_STRUCT_NOTIFICATIONS_TTL')) define('TP_STRUCT_NOTIFICATIONS_TTL', 600); // ESI cache for notifications
if (!defined('TP_STRUCT_EVENT_MAX_AGE')) define('TP_STRUCT_EVENT_MAX_AGE', 7 * 86400);   // ignore and prune older events
if (!defined('TP_STRUCT_COMPAT_DATE')) define('TP_STRUCT_COMPAT_DATE', '2025-11-06');

/** Seconds between 1601-01-01 (Windows FILETIME epoch) and 1970-01-01. */
define('TP_STRUCT_FILETIME_OFFSET', 11644473600);

// --- Pure helpers ----------------------------------------------------------

/**
 * Notification types we keep, with how they read and how loud they are.
 * level: attack (red), timer (orange), warn (yellow), info (grey).
 */
function tp_struct_notification_types() {
	return array(
		'StructureUnderAttack'         => array('label' => 'Under attack', 'level' => 'attack'),
		'StructureLostShields'         => array('label' => 'Shields down, armor timer', 'level' => 'timer'),
		'StructureLostArmor'           => array('label' => 'Armor down, hull timer', 'level' => 'timer'),
		'StructureDestroyed'           => array('label' => 'Destroyed', 'level' => 'attack'),
		'StructureFuelAlert'           => array('label' => 'Low fuel', 'level' => 'warn'),
		'StructureLowReinforcement'    => array('label' => 'Low reinforcement', 'level' => 'warn'),
		'StructureServicesOffline'     => array('label' => 'Services offline', 'level' => 'warn'),
		'StructureWentLowPower'        => array('label' => 'Went low power', 'level' => 'warn'),
		'StructureWentHighPower'       => array('label' => 'Back to high power', 'level' => 'info'),
		'StructureAnchoring'           => array('label' => 'Anchoring', 'level' => 'info'),
		'StructureUnanchoring'         => array('label' => 'Unanchoring', 'level' => 'warn'),
		'StructureOnline'              => array('label' => 'Online', 'level' => 'info'),
		'OrbitalAttacked'              => array('label' => 'Customs office under attack', 'level' => 'attack'),
		'OrbitalReinforced'            => array('label' => 'Customs office reinforced', 'level' => 'timer'),
		'TowerAlertMsg'                => array('label' => 'Control tower under attack', 'level' => 'attack'),
		'TowerResourceAlertMsg'        => array('label' => 'Control tower low on fuel', 'level' => 'warn'),
		'MoonminingExtractionStarted'  => array('label' => 'Moon extraction started', 'level' => 'info'),
		'MoonminingExtractionFinished' => array('label' => 'Moon chunk ready', 'level' => 'info'),
		'MoonminingAutomaticFracture'  => array('label' => 'Moon chunk auto-fractured', 'level' => 'info'),
		'MoonminingLaserFired'         => array('label' => 'Moon laser fired', 'level' => 'info'),
		'MoonminingExtractionCancelled'=> array('label' => 'Moon extraction cancelled', 'level' => 'info'),
		'SovStructureReinforced'       => array('label' => 'Sov structure reinforced', 'level' => 'timer'),
		'EntosisCaptureStarted'        => array('label' => 'Entosis capture started', 'level' => 'attack'),
		'SovCommandNodeEventStarted'   => array('label' => 'Command nodes spawned', 'level' => 'timer'),
		'SkyhookUnderAttack'           => array('label' => 'Skyhook under attack', 'level' => 'attack'),
		'SkyhookLostShields'           => array('label' => 'Skyhook shields down', 'level' => 'timer'),
		'SkyhookDestroyed'             => array('label' => 'Skyhook destroyed', 'level' => 'attack'),
	);
}

/** A Windows FILETIME (100 ns ticks since 1601) as a Unix time. */
function tp_struct_filetime_to_unix($v) {
	if (!is_numeric($v) || $v <= 0) return null;
	return (int) round($v / 10000000 - TP_STRUCT_FILETIME_OFFSET);
}

/** A duration in 100 ns ticks as seconds. */
function tp_struct_ticks_to_seconds($v) {
	if (!is_numeric($v) || $v < 0) return null;
	return (int) round($v / 10000000);
}

/**
 * The top-level scalar keys of a notification's YAML text. Lists and nested
 * maps are skipped (nothing we use needs them), YAML anchors/aliases
 * (`&id001 123`, `*id001`) are dropped, numbers come back as numbers.
 */
function tp_struct_parse_yaml($text) {
	$out = array();
	$anchors = array();
	foreach (preg_split('/\r?\n/', (string) $text) as $line) {
		if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*):\s*(.*)$/', $line, $m)) continue;
		$key = $m[1];
		$v = trim($m[2]);
		if ($v === '' || $v === '[]' || $v === '{}') { $out[$key] = null; continue; }
		if (preg_match('/^&(\S+)\s+(.*)$/', $v, $a)) { $v = trim($a[2]); $anchorName = $a[1]; } else { $anchorName = null; }
		if (preg_match('/^\*(\S+)$/', $v, $a)) { $v = isset($anchors[$a[1]]) ? $anchors[$a[1]] : null; }
		if (is_string($v)) {
			if (preg_match('/^-?\d+$/', $v)) $v = (int) $v;
			else if (preg_match('/^-?\d*\.\d+(e[+-]?\d+)?$/i', $v)) $v = (float) $v;
			else if ($v === 'true' || $v === 'false') $v = $v === 'true';
			else if ($v === 'null' || $v === '~') $v = null;
			else if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = stripcslashes(substr($v, 1, -1));
		}
		if ($anchorName !== null) $anchors[$anchorName] = $v;
		$out[$key] = $v;
	}
	return $out;
}

/** First non-null of several possible keys (CCP isn't consistent about solarsystemID vs solarSystemID). */
function tp_struct_pick(array $data, array $keys) {
	foreach ($keys as $k) if (isset($data[$k]) && $data[$k] !== null) return $data[$k];
	return null;
}

/**
 * One ESI notification as the event we store, or null if it isn't one we keep.
 * $n: array with type, notification_id, timestamp (ISO 8601), text.
 */
function tp_struct_event_from_notification(array $n) {
	$types = tp_struct_notification_types();
	$type = isset($n['type']) ? $n['type'] : '';
	if (!isset($types[$type])) return null;
	$data = tp_struct_parse_yaml(isset($n['text']) ? $n['text'] : '');
	$time = isset($n['timestamp']) ? strtotime($n['timestamp']) : false;
	if ($time === false) return null;

	$event = array(
		'type' => $type,
		'label' => $types[$type]['label'],
		'level' => $types[$type]['level'],
		'notificationID' => isset($n['notification_id']) ? (int) $n['notification_id'] : null,
		'time' => $time,
		'structureID' => tp_struct_pick($data, array('structureID')),
		'systemID' => tp_struct_pick($data, array('solarsystemID', 'solarSystemID')),
		'typeID' => tp_struct_pick($data, array('structureTypeID', 'typeID')),
		'locationID' => tp_struct_pick($data, array('planetID', 'moonID')),
		'timerEnd' => null,
		'details' => array(),
	);

	// Timers. timeLeft is a duration from the notification; the others are absolute FILETIMEs.
	if (isset($data['timeLeft'])) {
		$s = tp_struct_ticks_to_seconds($data['timeLeft']);
		if ($s !== null) $event['timerEnd'] = $time + $s;
	}
	foreach (array('reinforceExitTime', 'decloakTime', 'readyTime') as $k) {
		if ($event['timerEnd'] === null && isset($data[$k])) $event['timerEnd'] = tp_struct_filetime_to_unix($data[$k]);
	}
	if (isset($data['autoTime'])) $event['details']['autoFracture'] = tp_struct_filetime_to_unix($data['autoTime']);
	if (isset($data['vulnerableTime'])) $event['details']['vulnerableFor'] = tp_struct_ticks_to_seconds($data['vulnerableTime']);

	// Hit points, as percentages.
	foreach (array('shieldPercentage' => 'shield', 'armorPercentage' => 'armor', 'hullPercentage' => 'hull') as $k => $as) {
		if (isset($data[$k]) && is_numeric($data[$k])) $event['details'][$as] = round((float) $data[$k], 1);
	}
	// Towers and customs offices report 0..1.
	foreach (array('shieldValue' => 'shield', 'armorValue' => 'armor', 'hullValue' => 'hull', 'shieldLevel' => 'shield') as $k => $as) {
		if (isset($data[$k]) && is_numeric($data[$k])) $event['details'][$as] = round((float) $data[$k] * 100, 1);
	}

	// Who did it.
	$attacker = array();
	foreach (array('charID' => 'characterID', 'aggressorID' => 'characterID', 'corpName' => 'corporation', 'aggressorCorpID' => 'corporationID',
		'allianceName' => 'alliance', 'allianceID' => 'allianceID', 'aggressorAllianceID' => 'allianceID') as $k => $as) {
		if (isset($data[$k]) && $data[$k] !== '' && $data[$k] !== 0) $attacker[$as] = $data[$k];
	}
	if ($attacker && ($event['level'] === 'attack' || $type === 'OrbitalReinforced')) $event['details']['attacker'] = $attacker;
	if (isset($data['structureName']) && is_string($data['structureName'])) $event['details']['structureName'] = $data['structureName'];
	if (isset($data['campaignEventType'])) $event['details']['campaignEventType'] = (int) $data['campaignEventType'];

	// What it is about, for de-duplication: the same attack reaches every
	// director in the corp as a separate notification with its own ID.
	$subject = $event['structureID'] ?: ($event['locationID'] ?: $event['systemID']);
	$event['dedupe'] = sha1($type . '|' . $subject . '|' . $time);
	return $event;
}

/** Scopes granted to an EVE SSO access token (JWT `scp`), without verifying it: we only read our own stored tokens. */
function tp_struct_token_scopes($accessToken) {
	$parts = explode('.', (string) $accessToken);
	if (count($parts) < 2) return array();
	$payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/') . str_repeat('=', (4 - strlen($parts[1]) % 4) % 4)), true);
	if (!is_array($payload) || !isset($payload['scp'])) return array();
	return is_array($payload['scp']) ? $payload['scp'] : array($payload['scp']);
}

/** Which of our scopes a token is missing. */
function tp_struct_missing_scopes(array $granted) {
	return array_values(array_diff(explode(' ', TP_STRUCT_SCOPES), $granted));
}

/** An ESI corp structure row as we store it. */
function tp_struct_from_esi(array $s, $corporationID) {
	$ts = function($k) use ($s) { return isset($s[$k]) ? (strtotime($s[$k]) ?: null) : null; };
	$services = array();
	foreach (isset($s['services']) && is_array($s['services']) ? $s['services'] : array() as $svc) {
		if (isset($svc['name'])) $services[] = array('name' => (string) $svc['name'], 'state' => isset($svc['state']) ? (string) $svc['state'] : '');
	}
	return array(
		'structureID' => (int) $s['structure_id'],
		'corporationID' => (int) $corporationID,
		'name' => isset($s['name']) ? (string) $s['name'] : null,
		'typeID' => isset($s['type_id']) ? (int) $s['type_id'] : null,
		'systemID' => isset($s['system_id']) ? (int) $s['system_id'] : null,
		'state' => isset($s['state']) ? (string) $s['state'] : null,
		'stateTimerStart' => $ts('state_timer_start'),
		'stateTimerEnd' => $ts('state_timer_end'),
		'fuelExpires' => $ts('fuel_expires'),
		'unanchorsAt' => $ts('unanchors_at'),
		'reinforceHour' => isset($s['reinforce_hour']) ? (int) $s['reinforce_hour'] : null,
		'nextReinforceHour' => isset($s['next_reinforce_hour']) ? (int) $s['next_reinforce_hour'] : null,
		'nextReinforceApply' => $ts('next_reinforce_apply'),
		'services' => $services,
	);
}

// --- ESI with a character token -------------------------------------------

/** Authenticated GET. Returns array(status, json, headers, error). */
function tp_struct_esi_get($path, $accessToken) {
	if (isset($GLOBALS['tp_struct_esi_stub'])) return call_user_func($GLOBALS['tp_struct_esi_stub'], $path, $accessToken); // tests
	$headers = array();
	$curl = curl_init();
	curl_setopt($curl, CURLOPT_URL, 'https://esi.evetech.net' . $path);
	curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($curl, CURLOPT_USERAGENT, defined('USER_AGENT') ? USER_AGENT : 'Tripwire');
	curl_setopt($curl, CURLOPT_ENCODING, '');
	curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
	curl_setopt($curl, CURLOPT_TIMEOUT, 20);
	curl_setopt($curl, CURLOPT_HTTPHEADER, array(
		'Authorization: Bearer ' . $accessToken,
		'Accept: application/json',
		'X-Compatibility-Date: ' . TP_STRUCT_COMPAT_DATE,
	));
	curl_setopt($curl, CURLOPT_HEADERFUNCTION, function($c, $h) use (&$headers) {
		$p = explode(':', $h, 2);
		if (count($p) === 2) $headers[strtolower(trim($p[0]))] = trim($p[1]);
		return strlen($h);
	});
	$raw = curl_exec($curl);
	$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
	$json = $raw === false ? null : json_decode($raw, true);
	$error = null;
	if ($raw === false) $error = curl_error($curl);
	else if ($status !== 200) $error = is_array($json) && isset($json['error']) ? (string) $json['error'] : 'HTTP ' . $status;
	return array('status' => $status, 'json' => $json, 'headers' => $headers, 'error' => $error);
}

// --- Sync (structures.cron.php) -------------------------------------------

/** Log line for the cron output. */
function tp_struct_log($msg) {
	echo gmdate('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL;
}

function tp_struct_set_status(PDO $db, $characterID, $status, $message) {
	$db->prepare('UPDATE structure_sources SET status = :s, message = :m WHERE characterID = :c')
		->execute(array(':s' => $status, ':m' => mb_substr((string) $message, 0, 255), ':c' => $characterID));
}

/**
 * A usable access token for an `esi` row, refreshing and saving it when it is
 * close to expiry. Returns the token or null (and why in $why).
 */
function tp_struct_access_token(PDO $db, $row, &$why) {
	if (strtotime($row['tokenExpire']) > time() + 120) return $row['accessToken'];
	$esi = new esi();
	if (!$esi->refresh($row['refreshToken'])) {
		$why = $esi->httpCode >= 400 && $esi->httpCode < 500 ? 'Token refused by EVE SSO; re-add the character' : 'EVE SSO unreachable';
		return null;
	}
	$db->prepare('UPDATE esi SET accessToken = :a, refreshToken = :r, tokenExpire = :e WHERE characterID = :c')->execute(array(
		':a' => $esi->accessToken, ':r' => $esi->refreshToken,
		':e' => date('Y-m-d H:i:s', strtotime($esi->tokenExpire)), ':c' => $row['characterID'],
	));
	return $esi->accessToken;
}

/** Fetch and store one corp's structures. Returns true, or an error string. */
function tp_struct_sync_structures(PDO $db, $characterID, $corporationID, $token) {
	$all = array();
	$page = 1;
	do {
		$r = tp_struct_esi_get('/corporations/' . (int) $corporationID . '/structures/?page=' . $page, $token);
		if ($r['status'] !== 200 || !is_array($r['json'])) {
			// Don't ask again every run: a 403 (no role) waits the full hour, other errors five minutes.
			$retry = $r['status'] === 403 ? time() : time() - TP_STRUCT_STRUCTURES_TTL + 300;
			$db->prepare('UPDATE structure_sources SET structuresAt = :t WHERE characterID = :c')->execute(array(':t' => $retry, ':c' => $characterID));
			return $r['status'] === 403 ? 'no_role' : 'ESI: ' . $r['error'];
		}
		foreach ($r['json'] as $s) if (isset($s['structure_id'])) $all[] = tp_struct_from_esi($s, $corporationID);
		$pages = isset($r['headers']['x-pages']) ? (int) $r['headers']['x-pages'] : 1;
		$page++;
	} while ($page <= $pages && $page <= 20);

	$now = time();
	$up = $db->prepare('INSERT INTO structures (structureID, corporationID, name, typeID, systemID, state, stateTimerStart, stateTimerEnd, fuelExpires, unanchorsAt, reinforceHour, nextReinforceHour, nextReinforceApply, services, fetchedAt)
		VALUES (:structureID, :corporationID, :name, :typeID, :systemID, :state, :stateTimerStart, :stateTimerEnd, :fuelExpires, :unanchorsAt, :reinforceHour, :nextReinforceHour, :nextReinforceApply, :services, :fetchedAt)
		ON DUPLICATE KEY UPDATE corporationID = VALUES(corporationID), name = VALUES(name), typeID = VALUES(typeID), systemID = VALUES(systemID), state = VALUES(state),
		stateTimerStart = VALUES(stateTimerStart), stateTimerEnd = VALUES(stateTimerEnd), fuelExpires = VALUES(fuelExpires), unanchorsAt = VALUES(unanchorsAt),
		reinforceHour = VALUES(reinforceHour), nextReinforceHour = VALUES(nextReinforceHour), nextReinforceApply = VALUES(nextReinforceApply), services = VALUES(services), fetchedAt = VALUES(fetchedAt)');
	foreach ($all as $s) {
		$row = array();
		foreach ($s as $k => $v) $row[':' . $k] = $k === 'services' ? json_encode($v) : $v;
		$row[':fetchedAt'] = $now;
		$up->execute($row);
	}
	// Gone from the list: unanchored, destroyed or transferred.
	$ids = array_map(function($s) { return (int) $s['structureID']; }, $all);
	$sql = 'DELETE FROM structures WHERE corporationID = ' . (int) $corporationID . ($ids ? ' AND structureID NOT IN (' . implode(',', $ids) . ')' : '');
	$db->exec($sql);
	$db->prepare('UPDATE structure_sources SET structuresAt = :t WHERE characterID = :c')->execute(array(':t' => $now, ':c' => $characterID));
	return true;
}

/** Fetch one character's notifications and store the structure ones as corp events. Returns the number of new events, or an error string. */
function tp_struct_sync_notifications(PDO $db, $characterID, $corporationID, $token, $lastNotificationID) {
	$r = tp_struct_esi_get('/characters/' . (int) $characterID . '/notifications/', $token);
	if ($r['status'] !== 200 || !is_array($r['json'])) {
		$db->prepare('UPDATE structure_sources SET notificationsAt = :t WHERE characterID = :c')->execute(array(':t' => time() - TP_STRUCT_NOTIFICATIONS_TTL + 300, ':c' => $characterID));
		return 'ESI: ' . $r['error'];
	}

	$ins = $db->prepare('INSERT IGNORE INTO structure_events (corporationID, dedupe, notificationType, structureID, systemID, typeID, locationID, eventTime, timerEnd, data, created)
		VALUES (:corp, :dedupe, :type, :structureID, :systemID, :typeID, :locationID, :time, :timerEnd, :data, :created)');
	$added = 0;
	$maxID = (int) $lastNotificationID;
	foreach ($r['json'] as $n) {
		$id = isset($n['notification_id']) ? (int) $n['notification_id'] : 0;
		if ($id > $maxID) $maxID = $id;
		if ($id <= $lastNotificationID) continue;
		$e = tp_struct_event_from_notification($n);
		if (!$e || $e['time'] < time() - TP_STRUCT_EVENT_MAX_AGE) continue;
		$ins->execute(array(
			':corp' => $corporationID, ':dedupe' => $e['dedupe'], ':type' => $e['type'],
			':structureID' => $e['structureID'], ':systemID' => $e['systemID'], ':typeID' => $e['typeID'], ':locationID' => $e['locationID'],
			':time' => $e['time'], ':timerEnd' => $e['timerEnd'], ':data' => json_encode($e['details']), ':created' => time(),
		));
		$added += $ins->rowCount();
	}
	$db->prepare('UPDATE structure_sources SET notificationsAt = :t, lastNotificationID = :n WHERE characterID = :c')
		->execute(array(':t' => time(), ':n' => $maxID, ':c' => $characterID));
	return $added;
}

/** One pass over every source. Called by structures.cron.php every few minutes. */
function tp_struct_sync_all(PDO $db) {
	// Sources whose ESI character was removed go too.
	$db->exec('DELETE s FROM structure_sources s LEFT JOIN esi e ON e.characterID = s.characterID AND e.userID = s.userID WHERE e.characterID IS NULL');

	$rows = $db->query('SELECT s.characterID, s.corporationID, s.structuresAt, s.notificationsAt, s.lastNotificationID,
			e.characterName, e.accessToken, e.refreshToken, e.tokenExpire
		FROM structure_sources s INNER JOIN esi e ON e.characterID = s.characterID AND e.userID = s.userID')->fetchAll(PDO::FETCH_ASSOC);
	if (!$rows) { tp_struct_log('no structure sources yet (open Tripwire with a tracked character)'); tp_struct_housekeeping($db); return; }

	// Current corporation of every source, in one public call.
	$esi = new esi();
	$aff = $esi->getAffilitation(array_map(function($r) { return (int) $r['characterID']; }, $rows));
	$corpNames = array();
	$corpIDs = array();
	foreach ($aff as $a) $corpIDs[] = $a->corporation_id;
	if ($corpIDs) foreach ($esi->getNames(array_values(array_unique($corpIDs))) as $id => $n) $corpNames[$id] = $n->name;

	$setCorp = $db->prepare('UPDATE structure_sources SET corporationID = :corp, corporationName = :name, characterName = :char WHERE characterID = :c');
	foreach ($rows as $row) {
		$cid = (int) $row['characterID'];
		$label = $row['characterName'];
		if (!isset($aff[$cid])) { tp_struct_log($label . ': affiliation lookup failed, skipped'); continue; }
		$corp = (int) $aff[$cid]->corporation_id;
		if ($corp < 2000000) { // NPC corp: nothing to own
			$setCorp->execute(array(':corp' => null, ':name' => isset($corpNames[$corp]) ? $corpNames[$corp] : null, ':char' => $label, ':c' => $cid));
			tp_struct_set_status($db, $cid, 'npc_corp', 'In an NPC corporation');
			continue;
		}
		$setCorp->execute(array(':corp' => $corp, ':name' => isset($corpNames[$corp]) ? $corpNames[$corp] : null, ':char' => $label, ':c' => $cid));

		// Scopes are read from the token itself, so look at a current one.
		$why = '';
		$token = tp_struct_access_token($db, $row, $why);
		if ($token === null) { tp_struct_set_status($db, $cid, 'token', $why); tp_struct_log($label . ': ' . $why); continue; }
		$missing = tp_struct_missing_scopes(tp_struct_token_scopes($token));
		if ($missing) {
			tp_struct_set_status($db, $cid, 'no_scope', 'Missing scope ' . implode(', ', $missing) . '; re-add the character');
			continue;
		}

		tp_struct_set_status($db, $cid, 'ok', '');
		// A corp switch makes the last fetch meaningless.
		$corpChanged = (int) $row['corporationID'] !== $corp;
		if ($corpChanged || (int) $row['structuresAt'] < time() - TP_STRUCT_STRUCTURES_TTL) {
			$res = tp_struct_sync_structures($db, $cid, $corp, $token);
			$msg = $res === true ? '' : ($res === 'no_role' ? 'No Station Manager or Director role: no structure list, only notifications' : $res);
			$db->prepare('UPDATE structure_sources SET structuresMsg = :m WHERE characterID = :c')->execute(array(':m' => mb_substr($msg, 0, 255), ':c' => $cid));
			tp_struct_log($label . ': structures ' . ($res === true ? 'updated' : $res));
		}
		if ($corpChanged || (int) $row['notificationsAt'] < time() - TP_STRUCT_NOTIFICATIONS_TTL) {
			$res = tp_struct_sync_notifications($db, $cid, $corp, $token, $corpChanged ? 0 : (int) $row['lastNotificationID']);
			$db->prepare('UPDATE structure_sources SET notificationsMsg = :m WHERE characterID = :c')->execute(array(':m' => is_string($res) ? mb_substr($res, 0, 255) : '', ':c' => $cid));
			tp_struct_log($label . ': notifications ' . (is_string($res) ? $res : $res . ' new'));
		}
	}

	tp_struct_housekeeping($db);
}

/** Old events, and data no source covers any more. */
function tp_struct_housekeeping(PDO $db) {
	$db->prepare('DELETE FROM structure_events WHERE GREATEST(eventTime, COALESCE(timerEnd, 0)) < :t')->execute(array(':t' => time() - TP_STRUCT_EVENT_MAX_AGE));
	$db->exec('DELETE st FROM structures st LEFT JOIN structure_sources s ON s.corporationID = st.corporationID WHERE s.characterID IS NULL');
	$db->exec('DELETE ev FROM structure_events ev LEFT JOIN structure_sources s ON s.corporationID = ev.corporationID WHERE s.characterID IS NULL');
}

// --- Reading for a mask (structures_api.php, refresh.php) ------------------

/** Corporations whose structures a mask sees. */
function tp_struct_mask_corps(PDO $db, $maskID) {
	$stmt = $db->prepare('SELECT DISTINCT corporationID FROM structure_sources WHERE maskID = :m AND corporationID IS NOT NULL');
	$stmt->execute(array(':m' => $maskID));
	return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** A cheap fingerprint of what a mask sees, so refresh.php can say when to re-fetch. */
function tp_struct_mask_version(PDO $db, $maskID) {
	$corps = tp_struct_mask_corps($db, $maskID);
	$src = $db->prepare('SELECT COUNT(*), COALESCE(MAX(structuresAt), 0), GROUP_CONCAT(status ORDER BY characterID) FROM structure_sources WHERE maskID = :m');
	$src->execute(array(':m' => $maskID));
	$s = $src->fetch(PDO::FETCH_NUM);
	if (!$corps) return sha1(json_encode($s));
	$in = implode(',', $corps);
	$st = $db->query('SELECT COUNT(*), COALESCE(MAX(fetchedAt), 0) FROM structures WHERE corporationID IN (' . $in . ')')->fetch(PDO::FETCH_NUM);
	$ev = $db->query('SELECT COUNT(*), COALESCE(MAX(id), 0), COALESCE(SUM(dismissed), 0) FROM structure_events WHERE corporationID IN (' . $in . ')')->fetch(PDO::FETCH_NUM);
	return sha1(json_encode(array($s, $st, $ev)));
}
