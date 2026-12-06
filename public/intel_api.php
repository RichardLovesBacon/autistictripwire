<?php
// JSON backend for intel.php.
//   POST ?action=resolve  body {"text": "..."}  -> pilots found in the paste
//   GET  ?action=stats&id=<characterID>         -> zKillboard summary for one pilot
//   GET  ?action=org&corp=<id>[&alliance=<id>]  -> EVE Who: members, recent joins and departures
// Stats are asked for one pilot at a time so the page fills in as answers
// arrive, and so zKillboard sees spaced, cached requests rather than a burst.

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
session_write_close(); // don't hold the session lock while we wait on zKillboard

require_once('../config.php');
require_once('../thirdparty.inc.php');
require_once('../intel.inc.php');
require_once('../universe.inc.php');
require_once('../evewho.inc.php');

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'resolve') {
	$text = tp_request_text('text');
	if (strlen($text) > 200000) tp_json_out(array('error' => 'Paste is too long'), 413);
	$lines = tp_intel_lines($text);
	$cells = array();
	foreach ($lines as $l) foreach ($l['cells'] as $c) $cells[] = $c;
	$cells = array_slice(array_values(array_unique($cells)), 0, 2000);
	$resolved = tp_esi_ids($cells);
	if (!$resolved && !empty($GLOBALS['tp_esi_error'])) tp_json_out(array('error' => $GLOBALS['tp_esi_error']), 502);
	$pilots = tp_intel_pilots($lines, $resolved);

	$aff = tp_esi_affiliation(array_column($pilots, 'id'));
	$orgIDs = array();
	foreach ($aff as $a) { $orgIDs[] = $a['corporation_id']; $orgIDs[] = $a['alliance_id']; }
	$names = tp_esi_names(array_filter($orgIDs));
	foreach ($pilots as &$p) {
		$a = isset($aff[$p['id']]) ? $aff[$p['id']] : array('corporation_id' => null, 'alliance_id' => null);
		$p['corporation'] = $a['corporation_id'] ? array('id' => $a['corporation_id'], 'name' => isset($names[$a['corporation_id']]) ? $names[$a['corporation_id']] : '') : null;
		$p['alliance'] = $a['alliance_id'] ? array('id' => $a['alliance_id'], 'name' => isset($names[$a['alliance_id']]) ? $names[$a['alliance_id']] : '') : null;
	}
	unset($p);
	// War targets: pilots whose corp or alliance is at war with yours (wars.cron.php keeps the list).
	$enemies = tp_wars_enemies(tp_wars_active(), isset($_SESSION['corporationID']) ? (int) $_SESSION['corporationID'] : 0, isset($_SESSION['allianceID']) ? (int) $_SESSION['allianceID'] : 0);
	foreach ($pilots as &$p) {
		$hit = null;
		if ($p['alliance'] && isset($enemies[$p['alliance']['id']])) $hit = $enemies[$p['alliance']['id']];
		elseif ($p['corporation'] && isset($enemies[$p['corporation']['id']])) $hit = $enemies[$p['corporation']['id']];
		if ($hit) $p['war'] = array('id' => $hit['war'], 'live' => $hit['started'] !== null && $hit['started'] <= time());
	}
	unset($p);
	tp_json_out(array('pilots' => $pilots, 'lines' => count($lines), 'max' => TP_INTEL_MAX_PILOTS));
}

if ($action === 'stats') {
	$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
	if ($id <= 0) tp_json_out(array('error' => 'Bad character ID'), 400);
	$r = tp_zkill('/stats/characterID/' . $id . '/', 3600);
	if ($r['json'] === null && $r['status'] !== 200) {
		tp_json_out(array('error' => 'zKillboard: ' . $r['error']), $r['status'] === 429 ? 429 : 502);
	}
	// Age and corp history from ESI (cached a day): a new character, or one new in its corp, is often an alt.
	$info = tp_esi('GET', '/characters/' . $id . '/', null, 86400);
	$hist = tp_esi('GET', '/characters/' . $id . '/corporationhistory/', null, 86400);
	$history = tp_pilot_history($info['json'], $hist['json'], time());
	$prevNames = tp_esi_names($history['previous']);
	$history['previous'] = array_map(function($c) use ($prevNames) { return array('id' => $c, 'name' => isset($prevNames[$c]) ? $prevNames[$c] : ''); }, $history['previous']);
	tp_json_out(array('id' => $id, 'stats' => tp_intel_summarise_stats($r['json']), 'history' => $history, 'cached' => $r['cached']));
}

if ($action === 'org') {
	// EVE Who: corp members, joins and departures in the last 30 days (with
	// where the leavers went), and the alliance's member count.
	@set_time_limit(60);
	$corp = isset($_GET['corp']) ? (int) $_GET['corp'] : 0;
	$alliance = isset($_GET['alliance']) ? (int) $_GET['alliance'] : 0;
	if ($corp <= 0) tp_json_out(array('error' => 'Bad corporation ID'), 400);
	$out = array('corporation' => tp_evewho_corp_summary($corp));
	if ($alliance > 0) $out['alliance'] = tp_evewho_alliance_summary($alliance);
	tp_json_out($out);
}

if ($action === 'deep') {
	// Tags and "flies with": the pilot's newest kills and losses from
	// zKillboard (two throttled, hour-cached calls), full killmails from ESI
	// (cached for a year: they never change), item and hull names from ESI.
	$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
	if ($id <= 0) tp_json_out(array('error' => 'Bad character ID'), 400);
	$k = tp_zkill('/kills/characterID/' . $id . '/', 3600);
	$l = tp_zkill('/losses/characterID/' . $id . '/', 3600);
	if ($k['json'] === null && $k['status'] !== 200) tp_json_out(array('error' => 'zKillboard: ' . $k['error']), $k['status'] === 429 ? 429 : 502);
	$killZkb = tp_intel_newest($k['json'], TP_INTEL_DEEP_KILLS);
	$lossZkb = tp_intel_newest($l['json'], TP_INTEL_DEEP_LOSSES);
	$refs = array();
	foreach ($killZkb + $lossZkb as $kmID => $z) $refs[] = array($kmID, $z['hash']);
	$mails = tp_esi_killmails($refs);
	$kills = array_intersect_key($mails, $killZkb);
	$losses = array_intersect_key($mails, $lossZkb);

	$itemIDs = array();
	$shipIDs = array();
	foreach ($losses as $km) {
		if (isset($km['victim']['ship_type_id'])) $shipIDs[] = $km['victim']['ship_type_id'];
		foreach (isset($km['victim']['items']) ? $km['victim']['items'] : array() as $it) if (isset($it['item_type_id'])) $itemIDs[] = $it['item_type_id'];
	}
	foreach ($kills as $km) {
		foreach (isset($km['attackers']) ? $km['attackers'] : array() as $a) {
			if (!isset($a['character_id']) || (int) $a['character_id'] !== $id) continue;
			if (isset($a['ship_type_id'])) $shipIDs[] = $a['ship_type_id'];
			if (isset($a['weapon_type_id'])) $itemIDs[] = $a['weapon_type_id'];
		}
	}
	$names = tp_esi_names($itemIDs);
	$groups = tp_esi_type_groups($shipIDs);
	$profile = tp_intel_profile($id, $kills, $losses, $killZkb + $lossZkb, $names, $groups);

	$orgIDs = array();
	foreach ($profile['flyWith'] as $list) foreach ($list as $o) $orgIDs[] = $o['id'];
	$orgNames = tp_esi_names($orgIDs);
	foreach ($profile['flyWith'] as &$list) {
		foreach ($list as &$o) $o['name'] = isset($orgNames[$o['id']]) ? $orgNames[$o['id']] : '';
		unset($o);
	}
	unset($list);
	tp_json_out(array('id' => $id, 'profile' => $profile));
}

// Shared intel map: a scout's paste, pinned to a system for the whole mask.
if ($action === 'pin' || $action === 'system' || $action === 'clear') {
	require_once('../db.php');
	$maskID = isset($_SESSION['mask']) ? $_SESSION['mask'] : null;
	if ($maskID === null) tp_json_out(array('error' => 'No mask'), 400);

	if ($action === 'clear') {
		// {"systemID": n} clears one system, {"all": true} the whole mask.
		$raw = json_decode((string) file_get_contents('php://input'), true);
		if (!empty($raw['all'])) {
			$stmt = $mysql->prepare('DELETE FROM system_intel WHERE maskID = :maskID');
			$ok = $stmt->execute(array(':maskID' => $maskID));
		} else {
			$systemID = isset($raw['systemID']) ? (int) $raw['systemID'] : 0;
			if ($systemID <= 0) tp_json_out(array('error' => 'Bad system'), 400);
			$stmt = $mysql->prepare('DELETE FROM system_intel WHERE maskID = :maskID AND systemID = :systemID');
			$ok = $stmt->execute(array(':maskID' => $maskID, ':systemID' => $systemID));
		}
		tp_json_out(array('result' => (bool) $ok, 'cleared' => $ok ? $stmt->rowCount() : 0));
	}

	if ($action === 'pin') {
		$raw = json_decode((string) file_get_contents('php://input'), true);
		$systemID = isset($raw['systemID']) ? (int) $raw['systemID'] : 0;
		if ($systemID <= 0) tp_json_out(array('error' => 'Bad system'), 400);
		$pilots = tp_intel_clean_pin(isset($raw['pilots']) ? $raw['pilots'] : array());
		$data = json_encode($pilots);
		if (strlen($data) > 1000000) tp_json_out(array('error' => 'Too much intel'), 413);
		$scout = isset($raw['scout']) && is_string($raw['scout']) ? mb_substr($raw['scout'], 0, 100) : null;

		$mysql->prepare('DELETE FROM system_intel WHERE maskID = :maskID AND time < NOW() - INTERVAL ' . TP_INTEL_PIN_MAX_AGE . ' SECOND')->execute(array(':maskID' => $maskID));
		if (!$pilots) {
			$stmt = $mysql->prepare('DELETE FROM system_intel WHERE maskID = :maskID AND systemID = :systemID');
			$stmt->execute(array(':maskID' => $maskID, ':systemID' => $systemID));
			tp_json_out(array('result' => true, 'cleared' => true));
		}
		$stmt = $mysql->prepare('INSERT INTO system_intel (maskID, systemID, scoutName, createdByID, createdByName, data, time)
			VALUES (:maskID, :systemID, :scout, :byID, :byName, :data, NOW())
			ON DUPLICATE KEY UPDATE scoutName = VALUES(scoutName), createdByID = VALUES(createdByID), createdByName = VALUES(createdByName), data = VALUES(data), time = NOW()');
		$ok = $stmt->execute(array(
			':maskID' => $maskID, ':systemID' => $systemID, ':scout' => $scout,
			':byID' => isset($_SESSION['characterID']) ? (int) $_SESSION['characterID'] : null,
			':byName' => isset($_SESSION['characterName']) ? $_SESSION['characterName'] : null,
			':data' => $data,
		));
		tp_json_out(array('result' => (bool) $ok));
	}

	$systemID = isset($_GET['systemID']) ? (int) $_GET['systemID'] : 0;
	$stmt = $mysql->prepare('SELECT systemID, scoutName, createdByName, data, UNIX_TIMESTAMP(time) AS t, UNIX_TIMESTAMP() AS now FROM system_intel WHERE maskID = :maskID AND systemID = :systemID AND time > NOW() - INTERVAL ' . TP_INTEL_PIN_MAX_AGE . ' SECOND');
	$stmt->execute(array(':maskID' => $maskID, ':systemID' => $systemID));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);
	if (!$row) tp_json_out(array('error' => 'No intel for that system'), 404);
	tp_json_out(array(
		'systemID' => (int) $row['systemID'], 'scout' => $row['scoutName'], 'by' => $row['createdByName'],
		'time' => (int) $row['t'], 'now' => (int) $row['now'], 'pilots' => json_decode($row['data'], true) ?: array(),
	));
}

tp_json_out(array('error' => 'Unknown action'), 400);
