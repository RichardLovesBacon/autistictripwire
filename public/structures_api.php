<?php
// JSON backend for the Structures panel (app/js/structures.js).
//   GET  ?action=list               -> structures, recent events and sources for the current mask
//   POST ?action=dismiss  {"id": n} -> hide one event for the whole mask ({"all": true} hides every event)
// Data is written by structures.cron.php; see structures.inc.php.

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
session_write_close();

require_once('../config.php');
require_once('../db.php');
require_once('../thirdparty.inc.php');
require_once('../structures.inc.php');

$maskID = isset($_SESSION['mask']) ? $_SESSION['mask'] : null;
if ($maskID === null) tp_json_out(array('error' => 'No mask'), 400);
$action = isset($_GET['action']) ? $_GET['action'] : '';

try {
	$corps = tp_struct_mask_corps($mysql, $maskID);
	$in = $corps ? implode(',', $corps) : '0';

	if ($action === 'dismiss') {
		$raw = json_decode((string) file_get_contents('php://input'), true);
		if (!empty($raw['all'])) {
			$n = $mysql->exec('UPDATE structure_events SET dismissed = 1 WHERE corporationID IN (' . $in . ')');
		} else {
			$id = isset($raw['id']) ? (int) $raw['id'] : 0;
			if ($id <= 0) tp_json_out(array('error' => 'Bad event'), 400);
			$stmt = $mysql->prepare('UPDATE structure_events SET dismissed = 1 WHERE id = :id AND corporationID IN (' . $in . ')');
			$stmt->execute(array(':id' => $id));
			$n = $stmt->rowCount();
		}
		tp_json_out(array('result' => true, 'dismissed' => $n));
	}

	if ($action !== 'list') tp_json_out(array('error' => 'Unknown action'), 400);

	$now = time();
	$structures = array();
	foreach ($mysql->query('SELECT * FROM structures WHERE corporationID IN (' . $in . ') ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $s) {
		foreach (array('structureID', 'corporationID', 'typeID', 'systemID', 'stateTimerStart', 'stateTimerEnd', 'fuelExpires', 'unanchorsAt',
			'reinforceHour', 'nextReinforceHour', 'nextReinforceApply', 'fetchedAt') as $k) {
			$s[$k] = $s[$k] === null ? null : (int) $s[$k];
		}
		$s['structureID'] = (string) $s['structureID']; // past 2^53, keep it exact for JS
		$s['services'] = json_decode((string) $s['services'], true) ?: array();
		$structures[] = $s;
	}

	$stmt = $mysql->prepare('SELECT * FROM structure_events WHERE corporationID IN (' . $in . ') AND dismissed = 0
		AND (COALESCE(timerEnd, 0) > :timerCut OR eventTime > :eventCut) ORDER BY eventTime DESC LIMIT 200');
	$stmt->execute(array(':timerCut' => $now - 3600, ':eventCut' => $now - 2 * 86400));
	$types = tp_struct_notification_types();
	$events = array();
	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
		$t = isset($types[$e['notificationType']]) ? $types[$e['notificationType']] : array('label' => $e['notificationType'], 'level' => 'info');
		$events[] = array(
			'id' => (int) $e['id'], 'corporationID' => (int) $e['corporationID'], 'type' => $e['notificationType'],
			'label' => $t['label'], 'level' => $t['level'],
			'structureID' => $e['structureID'] === null ? null : (string) $e['structureID'],
			'systemID' => $e['systemID'] === null ? null : (int) $e['systemID'],
			'typeID' => $e['typeID'] === null ? null : (int) $e['typeID'],
			'locationID' => $e['locationID'] === null ? null : (int) $e['locationID'],
			'time' => (int) $e['eventTime'], 'timerEnd' => $e['timerEnd'] === null ? null : (int) $e['timerEnd'],
			'details' => json_decode((string) $e['data'], true) ?: array(),
		);
	}

	$stmt = $mysql->prepare('SELECT characterID, characterName, corporationID, corporationName, status, message, structuresMsg, notificationsMsg, structuresAt, notificationsAt
		FROM structure_sources WHERE maskID = :m ORDER BY characterName');
	$stmt->execute(array(':m' => $maskID));
	$sources = $stmt->fetchAll(PDO::FETCH_ASSOC);
	foreach ($sources as &$src) {
		foreach (array('characterID', 'corporationID', 'structuresAt', 'notificationsAt') as $k) $src[$k] = $src[$k] === null ? null : (int) $src[$k];
	}
	unset($src);

	// Names ESI can resolve in one call: structure types, corporations, attackers.
	$ids = array();
	foreach ($structures as $s) { $ids[] = $s['typeID']; $ids[] = $s['corporationID']; }
	foreach ($events as $e) {
		$ids[] = $e['typeID'];
		$ids[] = $e['corporationID'];
		if (isset($e['details']['attacker'])) foreach (array('characterID', 'corporationID', 'allianceID') as $k) {
			if (isset($e['details']['attacker'][$k]) && is_numeric($e['details']['attacker'][$k])) $ids[] = $e['details']['attacker'][$k];
		}
	}
	$names = tp_esi_names(array_filter($ids));

	// Moons and planets (customs offices, towers, moon extractions) need their own call each; cached a week.
	$locations = array();
	foreach ($events as $e) {
		if (!$e['locationID'] || isset($locations[$e['locationID']]) || count($locations) >= 30) continue;
		$kind = in_array($e['type'], array('OrbitalAttacked', 'OrbitalReinforced'), true) ? 'planets' : 'moons';
		$r = tp_esi('GET', '/universe/' . $kind . '/' . $e['locationID'] . '/', null, 7 * 86400);
		if (is_array($r['json']) && isset($r['json']['name'])) $locations[$e['locationID']] = $r['json']['name'];
	}
	foreach ($locations as $id => $n) $names[$id] = $n;

	tp_json_out(array(
		'now' => $now, 'version' => tp_struct_mask_version($mysql, $maskID),
		'structures' => $structures, 'events' => $events, 'sources' => $sources, 'names' => (object) $names,
		'scopesEnabled' => defined('ENABLE_STRUCTURE_SCOPES') && ENABLE_STRUCTURE_SCOPES,
	));
} catch (PDOException $e) {
	if (strpos($e->getMessage(), "doesn't exist") !== false) tp_json_out(array('error' => 'Structure tables not created yet; reload Tripwire'), 503);
	error_log('structures_api: ' . $e->getMessage());
	tp_json_out(array('error' => 'Database error'), 500);
}
