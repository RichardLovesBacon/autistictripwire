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
	// Kill reports, chat lines and links become plain lines; links also give IDs.
	$prep = tp_intel_prepare($text);
	$lines = tp_intel_lines($prep['text']);
	$cells = array();
	foreach ($lines as $l) foreach ($l['cells'] as $c) $cells[] = $c;
	$cells = array_slice(array_values(array_unique($cells)), 0, 2000);
	// The system the paste was taken in (for structure owners): an ID, or a name resolved with the rest.
	$systemIn = trim(tp_request_text('system'));
	if ($systemIn !== '' && !ctype_digit($systemIn)) $cells[] = $systemIn;
	$resolved = tp_esi_ids($cells);
	if (!$resolved && !empty($GLOBALS['tp_esi_error'])) tp_json_out(array('error' => $GLOBALS['tp_esi_error']), 502);

	// Which named types are structures (cached a month per type).
	$typeIDs = array();
	foreach (isset($resolved['inventory_types']) ? $resolved['inventory_types'] : array() as $t) $typeIDs[] = $t['id'];
	foreach ($lines as $l) if (isset($l['typeID'])) $typeIDs[] = $l['typeID'];
	$typeInfo = tp_esi_type_info(array_slice(array_values(array_unique($typeIDs)), 0, 300));
	$structureTypes = array();
	foreach ($typeInfo as $t => $info) if (tp_intel_is_structure($info)) $structureTypes[$t] = true;
	$structures = $structureTypes ? tp_intel_structures($lines, $resolved, $typeInfo) : array();

	$system = null;
	if ($systemIn !== '') {
		if (ctype_digit($systemIn)) {
			$sid = (int) $systemIn;
			$sn = tp_esi_names(array($sid));
			if (isset($sn[$sid])) $system = array('id' => $sid, 'name' => $sn[$sid]);
		} elseif (isset($resolved['systems'][mb_strtolower($systemIn)])) {
			$system = $resolved['systems'][mb_strtolower($systemIn)];
		}
	}

	$pilots = tp_intel_pilots($lines, $resolved, TP_INTEL_MAX_PILOTS, $structureTypes);
	$orgs = tp_intel_orgs($lines, $resolved, $structureTypes);

	// People and groups that came as IDs (chat links, zKillboard / EVE Who URLs).
	if ($prep['refs']) {
		$have = array();
		foreach ($pilots as $p) $have['character:' . $p['id']] = true;
		foreach ($orgs as $o) $have[$o['kind'] . ':' . $o['id']] = true;
		$refNames = tp_esi_names(array_column($prep['refs'], 'id'));
		foreach ($prep['refs'] as $r) {
			$k = $r['kind'] . ':' . $r['id'];
			if (isset($have[$k]) || !isset($refNames[$r['id']])) continue;
			$have[$k] = true;
			if ($r['kind'] === 'character') {
				if (count($pilots) < TP_INTEL_MAX_PILOTS) $pilots[] = array('id' => $r['id'], 'name' => $refNames[$r['id']], 'ships' => array(), 'lines' => 1);
			} else {
				$orgs[] = array('kind' => $r['kind'], 'id' => $r['id'], 'name' => $refNames[$r['id']]);
			}
		}
	}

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
	tp_json_out(array('source' => $prep['kind'], 'killmail' => $prep['killmail'], 'pilots' => $pilots, 'orgs' => $orgs, 'structures' => $structures, 'system' => $system, 'systemAsked' => $systemIn, 'lines' => count($lines), 'max' => TP_INTEL_MAX_PILOTS));
}

if ($action === 'structures') {
	// Who owns the structures in a system, and who is active there, from its
	// newest killmails on zKillboard (one call, cached for an hour).
	$sid = isset($_GET['system']) ? (int) $_GET['system'] : 0;
	if ($sid <= 0) tp_json_out(array('error' => 'Bad system'), 400);
	$r = tp_zkill('/solarSystemID/' . $sid . '/', 3600);
	if ($r['json'] === null && $r['status'] !== 200) tp_json_out(array('error' => 'zKillboard: ' . $r['error']), $r['status'] === 429 ? 429 : 502);
	$mails = tp_zkill_mails($r['json'], 200);
	$ev = tp_intel_system_evidence($mails);

	$ids = array();
	$typeIDs = array();
	foreach ($ev['sightings'] as $s) { $ids[] = $s['corporationID']; $ids[] = $s['allianceID']; $typeIDs[] = $s['typeID']; }
	foreach ($ev['residents'] as $x) $ids[] = $x['id'];
	$names = tp_esi_names(array_merge(array_filter($ids), array($sid)));
	$typeInfo = tp_esi_type_info($typeIDs);
	$ref = function($id) use ($names) { return $id ? array('id' => (int) $id, 'name' => isset($names[$id]) ? $names[$id] : '') : null; };

	$owners = array();
	foreach ($ev['sightings'] as $s) {
		$ti = isset($typeInfo[$s['typeID']]) ? $typeInfo[$s['typeID']] : array('name' => '', 'group' => '', 'groupID' => 0, 'categoryID' => 0);
		$owners[] = array(
			'type' => array('id' => $s['typeID'], 'name' => $ti['name'], 'group' => $ti['group'], 'family' => tp_intel_structure_family($ti)),
			'structure' => tp_intel_is_structure($ti),
			'corporation' => $ref($s['corporationID']), 'alliance' => $ref($s['allianceID']),
			'shot' => $s['shot'], 'lost' => $s['lost'], 'last' => $s['last'], 'first' => $s['first'], 'killmailID' => $s['killmailID'],
		);
	}
	$residents = array_map(function($x) use ($names) {
		return $x + array('name' => isset($names[$x['id']]) ? $names[$x['id']] : '');
	}, $ev['residents']);

	// Who likely runs each structure-owning corp's structures here: the owner
	// may be a holding corp. Owners from the paste (owners=corpID,...) first,
	// then structure owners on the killmails; at most three.
	@set_time_limit(90);
	$ownerIDs = array();
	foreach (explode(',', isset($_GET['owners']) ? (string) $_GET['owners'] : '') as $o) if ((int) $o > 0 && !tp_intel_npc_corp((int) $o)) $ownerIDs[(int) $o] = true;
	// Structures still shooting before ones only seen dying
	$live = array_filter($ev['sightings'], function($s) { return $s['shot'] > 0; });
	$dead = array_filter($ev['sightings'], function($s) { return $s['shot'] === 0; });
	foreach (array_merge($live, $dead) as $s) {
		$ti = isset($typeInfo[$s['typeID']]) ? $typeInfo[$s['typeID']] : null;
		if ($ti && tp_intel_structure_family($ti)) $ownerIDs[(int) $s['corporationID']] = true;
	}
	$ownerIDs = array_slice(array_keys($ownerIDs), 0, 3);
	$roam = array();	// "kind:id" => tp_intel_roaming(), for the most active groups only (one zKillboard call each)
	foreach (array_slice($ev['residents'], 0, 3) as $x) {
		if (!$x['kills']) continue;
		$k = tp_zkill('/kills/' . ($x['kind'] === 'alliance' ? 'allianceID' : 'corporationID') . '/' . $x['id'] . '/', 3600);
		if ($k['json'] !== null) $roam[$x['kind'] . ':' . $x['id']] = tp_intel_roaming(tp_zkill_mails($k['json'], 100), $sid);
	}
	$withRoam = array_map(function($x) use ($roam) { $k = $x['kind'] . ':' . $x['id']; return isset($roam[$k]) ? $x + array('roam' => $roam[$k]) : $x; }, $residents);
	$operators = array();
	$moreNames = array();
	foreach ($ownerIDs as $oid) {
		$c = tp_esi('GET', '/corporations/' . $oid . '/', null, 86400);
		if (!is_array($c['json'])) continue;
		$owner = array('id' => $oid, 'alliance' => isset($c['json']['alliance_id']) ? (int) $c['json']['alliance_id'] : null,
			'members' => isset($c['json']['member_count']) ? (int) $c['json']['member_count'] : null, 'ceoCorps' => array(), 'ceoAlliances' => array());
		$ceo = isset($c['json']['ceo_id']) ? (int) $c['json']['ceo_id'] : 0;
		if ($ceo) {
			// The corps the CEO was in before (newest first) and the alliances they are in now
			$h = tp_esi('GET', '/characters/' . $ceo . '/corporationhistory/', null, 86400);
			foreach (is_array($h['json']) ? $h['json'] : array() as $row) {
				$hc = isset($row['corporation_id']) ? (int) $row['corporation_id'] : 0;
				if (!$hc || $hc === $oid || tp_intel_npc_corp($hc) || in_array($hc, $owner['ceoCorps'], true)) continue;
				$owner['ceoCorps'][] = $hc;
				if (count($owner['ceoCorps']) >= 5) break;
			}
			foreach ($owner['ceoCorps'] as $hc) {
				$hi = tp_esi('GET', '/corporations/' . $hc . '/', null, 86400);
				if (is_array($hi['json']) && !empty($hi['json']['alliance_id'])) $owner['ceoAlliances'][] = (int) $hi['json']['alliance_id'];
			}
		}
		$op = tp_intel_operator($owner, $withRoam, tp_intel_nomads());
		$op['members'] = $owner['members'];
		$op['alliance'] = $owner['alliance'];
		if ($owner['alliance']) $moreNames[] = $owner['alliance'];
		$operators[(string) $oid] = $op;
	}
	if ($moreNames) {
		$an = tp_esi_names($moreNames);
		foreach ($operators as &$op) if ($op['alliance']) $op['alliance'] = array('id' => $op['alliance'], 'name' => isset($an[$op['alliance']]) ? $an[$op['alliance']] : '');
		unset($op);
	}

	tp_json_out(array(
		'system' => $ref($sid), 'owners' => $owners, 'residents' => $residents, 'operators' => $operators,
		'sample' => $ev['sample'], 'cached' => $r['cached'],
	));
}

if ($action === 'orginfo') {
	// One corp or alliance: who they are (ESI), how they fight (zKillboard
	// stats), and who they fly with and shoot (their newest kills).
	@set_time_limit(60);
	$kind = isset($_GET['kind']) && $_GET['kind'] === 'alliance' ? 'alliance' : 'corporation';
	$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
	if ($id <= 0) tp_json_out(array('error' => 'Bad ID'), 400);
	$plural = $kind === 'alliance' ? 'alliances' : 'corporations';

	$esi = tp_esi('GET', '/' . $plural . '/' . $id . '/', null, 86400);
	if (!is_array($esi['json'])) tp_json_out(array('error' => 'ESI: ' . $esi['error']), $esi['status'] === 404 ? 404 : 502);
	$e = $esi['json'];
	$org = array(
		'kind' => $kind, 'id' => $id,
		'name' => isset($e['name']) ? $e['name'] : '', 'ticker' => isset($e['ticker']) ? $e['ticker'] : '',
		'founded' => isset($e['date_founded']) ? substr($e['date_founded'], 0, 10) : null,
		'npc' => $kind === 'corporation' && tp_intel_npc_corp($id),
	);
	$ids = array();
	$exclude = array('corporation' => array(), 'alliance' => array());
	if ($kind === 'corporation') {
		$org['members'] = isset($e['member_count']) ? (int) $e['member_count'] : null;
		$org['ceo'] = isset($e['ceo_id']) ? (int) $e['ceo_id'] : null;
		$org['alliance'] = isset($e['alliance_id']) ? (int) $e['alliance_id'] : null;
		$org['warEligible'] = isset($e['war_eligible']) ? (bool) $e['war_eligible'] : null;
		$ids[] = $org['ceo'];
		$ids[] = $org['alliance'];
		$exclude['corporation'][] = $id;
		if ($org['alliance']) $exclude['alliance'][] = $org['alliance'];
		// Alliances it has been in: friends it keeps, or a corp that hops around.
		$h = tp_esi('GET', '/corporations/' . $id . '/alliancehistory/', null, 86400);
		$org['history'] = array();
		foreach (is_array($h['json']) ? $h['json'] : array() as $row) {
			if (empty($row['alliance_id']) || (int) $row['alliance_id'] === $org['alliance']) continue;
			$org['history'][] = array('id' => (int) $row['alliance_id'], 'since' => isset($row['start_date']) ? substr($row['start_date'], 0, 10) : null);
			$ids[] = (int) $row['alliance_id'];
			if (count($org['history']) >= 5) break;
		}
	} else {
		$org['executor'] = isset($e['executor_corporation_id']) ? (int) $e['executor_corporation_id'] : null;
		$ids[] = $org['executor'];
		$exclude['alliance'][] = $id;
		$c = tp_esi('GET', '/alliances/' . $id . '/corporations/', null, 86400);
		$org['corporations'] = is_array($c['json']) ? array_map('intval', $c['json']) : array();
		$org['corpCount'] = count($org['corporations']);
		$org['corporations'] = array_slice($org['corporations'], 0, 30);
		foreach ($org['corporations'] as $cid) $ids[] = $cid;
	}

	$zkKind = $kind === 'alliance' ? 'allianceID' : 'corporationID';
	$stats = null;
	$assoc = null;
	$zkError = null;
	if (!$org['npc']) {
		$s = tp_zkill('/stats/' . $zkKind . '/' . $id . '/', 3600);
		if ($s['json'] !== null || $s['status'] === 200) $stats = tp_intel_summarise_org_stats($s['json']);
		else $zkError = $s['error'];
		$k = tp_zkill('/kills/' . $zkKind . '/' . $id . '/', 3600);
		if ($k['json'] !== null || $k['status'] === 200) $assoc = tp_intel_org_associates(tp_zkill_mails($k['json'], 100), $exclude);
		elseif ($zkError === null) $zkError = $k['error'];
		if ($assoc) {
			foreach (array('flyWith', 'targets') as $list) foreach ($assoc[$list] as $o) $ids[] = $o['id'];
		}
	}

	$names = tp_esi_names(array_filter($ids));
	$nm = function($id) use ($names) { return $id ? array('id' => (int) $id, 'name' => isset($names[$id]) ? $names[$id] : '') : null; };
	if ($kind === 'corporation') {
		$org['ceo'] = $nm($org['ceo']);
		$org['alliance'] = $nm($org['alliance']);
		foreach ($org['history'] as &$row) $row['name'] = isset($names[$row['id']]) ? $names[$row['id']] : '';
		unset($row);
	} else {
		$org['executor'] = $nm($org['executor']);
		$org['corporations'] = array_map($nm, $org['corporations']);
		usort($org['corporations'], function($a, $b) { return strcasecmp($a['name'], $b['name']); });
	}
	if ($assoc) {
		foreach (array('flyWith', 'targets') as $list) {
			foreach ($assoc[$list] as &$o) $o['name'] = isset($names[$o['id']]) ? $names[$o['id']] : '';
			unset($o);
		}
	}

	// At war with you? (wars.cron.php keeps the list.)
	$enemies = tp_wars_enemies(tp_wars_active(), isset($_SESSION['corporationID']) ? (int) $_SESSION['corporationID'] : 0, isset($_SESSION['allianceID']) ? (int) $_SESSION['allianceID'] : 0);
	$war = null;
	$check = $kind === 'alliance' ? array($id) : array($id, $org['alliance'] ? $org['alliance']['id'] : 0);
	foreach ($check as $c) {
		if ($c && isset($enemies[$c])) { $war = array('id' => $enemies[$c]['war'], 'live' => $enemies[$c]['started'] !== null && $enemies[$c]['started'] <= time()); break; }
	}

	tp_json_out(array('org' => $org, 'stats' => $stats, 'associates' => $assoc, 'war' => $war, 'zkError' => $zkError));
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
			if (isset($a['ship_type_id'])) $shipIDs[] = $a['ship_type_id'];	// every hull: capitals on the mail matter
			if (!isset($a['character_id']) || (int) $a['character_id'] !== $id) continue;
			if (isset($a['weapon_type_id'])) $itemIDs[] = $a['weapon_type_id'];
		}
	}
	$names = tp_esi_names($itemIDs);
	$groups = tp_esi_type_groups($shipIDs);
	// Pilots online on the mask now, to judge whether a fight is winnable.
	$maskActive = null;
	if (isset($_SESSION['mask'])) {
		require_once('../db.php');
		$stmt = $mysql->prepare('SELECT COUNT(DISTINCT characterID) FROM tracking WHERE maskID = :m AND online = 1');
		if ($stmt->execute(array(':m' => $_SESSION['mask']))) $maskActive = (int) $stmt->fetchColumn();
	}
	$profile = tp_intel_profile($id, $kills, $losses, $killZkb + $lossZkb, $names, $groups, $maskActive);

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
