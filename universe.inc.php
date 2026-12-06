<?php
// Public ESI intel that needs no login: who holds sovereignty, sov fights
// (campaigns), incursions, wars, and a pilot's corporation history and age.
//
//   /sovereignty/map         system -> alliance/corp/faction holding it   (cached 1 hour)
//   /sovereignty/campaigns   TCU/IHub/station defense timers and scores     (cached 5 minutes)
//   /incursions              infested systems, staging system, state        (cached 5 minutes)
//   /skyhooks/raidable       Equinox skyhooks whose reagent silo can be raided (cached 5 minutes)
//   /wars, /wars/{id}        read hourly by wars.cron.php into a cache file
//   /characters/{id}/, /characters/{id}/corporationhistory/   for Intel     (cached 1 day)
//
// The browser gets one compact overlay (universe_api.php?action=overlay) for
// the chain map and System panel; the war list marks war targets in Intel.

if (!defined('TP_ESI_SKYHOOK_DATE')) define('TP_ESI_SKYHOOK_DATE', '2026-05-19'); // /skyhooks/raidable needs this compatibility date or newer
if (!defined('TP_SKYHOOK_NAME_LOOKUPS')) define('TP_SKYHOOK_NAME_LOOKUPS', 40); // new planet name lookups per overlay request (cached a week)
if (!defined('TP_WARS_PAGES')) define('TP_WARS_PAGES', 3); // /wars pages read (2000 newest war IDs each)

/** /sovereignty/map rows -> systemID => array(allianceID|null, corporationID|null, factionID|null), held systems only. */
function tp_uni_sov(array $rows) {
	$out = array();
	foreach ($rows as $r) {
		if (!isset($r['system_id'])) continue;
		$a = isset($r['alliance_id']) ? (int) $r['alliance_id'] : null;
		$c = isset($r['corporation_id']) ? (int) $r['corporation_id'] : null;
		$f = isset($r['faction_id']) ? (int) $r['faction_id'] : null;
		if ($a || $c || $f) $out[(int) $r['system_id']] = array($a, $c, $f);
	}
	return $out;
}

/** /sovereignty/campaigns rows -> list of array(systemID, type, label, start, defenderID, defenderScore, attackersScore). */
function tp_uni_campaigns(array $rows) {
	$labels = array('tcu_defense' => 'TCU', 'ihub_defense' => 'Sov hub', 'station_defense' => 'Station', 'station_freeport' => 'Freeport');
	$out = array();
	foreach ($rows as $r) {
		if (!isset($r['solar_system_id'], $r['event_type'])) continue;
		$t = isset($r['start_time']) ? strtotime($r['start_time']) : false;
		$out[] = array(
			'systemID' => (int) $r['solar_system_id'],
			'type' => (string) $r['event_type'],
			'label' => isset($labels[$r['event_type']]) ? $labels[$r['event_type']] : ucwords(str_replace('_', ' ', (string) $r['event_type'])),
			'start' => $t === false ? null : (int) $t,
			'defenderID' => isset($r['defender_id']) ? (int) $r['defender_id'] : null,
			'defenderScore' => isset($r['defender_score']) ? round((float) $r['defender_score'], 2) : null,
			'attackersScore' => isset($r['attackers_score']) ? round((float) $r['attackers_score'], 2) : null,
		);
	}
	usort($out, function($a, $b) { return (int) $a['start'] - (int) $b['start']; });
	return $out;
}

/** /incursions rows -> list of array(constellationID, factionID, state, influence 0-1, boss, staging, systems[]). */
function tp_uni_incursions(array $rows) {
	$out = array();
	foreach ($rows as $r) {
		if (empty($r['infested_solar_systems']) || !is_array($r['infested_solar_systems'])) continue;
		$out[] = array(
			'constellationID' => isset($r['constellation_id']) ? (int) $r['constellation_id'] : null,
			'factionID' => isset($r['faction_id']) ? (int) $r['faction_id'] : null,
			'state' => isset($r['state']) ? (string) $r['state'] : 'unknown',
			'influence' => isset($r['influence']) ? round((float) $r['influence'], 3) : 0,
			'boss' => !empty($r['has_boss']),
			'staging' => isset($r['staging_solar_system_id']) ? (int) $r['staging_solar_system_id'] : null,
			'systems' => array_values(array_map('intval', $r['infested_solar_systems'])),
		);
	}
	return $out;
}

/**
 * /skyhooks/raidable answer -> systemID => list of array(planetID, start, end), soonest window first.
 * Windows that have already closed are dropped.
 */
function tp_uni_skyhooks($json, $now) {
	$rows = is_array($json) && isset($json['skyhooks']) && is_array($json['skyhooks']) ? $json['skyhooks'] : array();
	$out = array();
	foreach ($rows as $r) {
		if (!isset($r['planet_id'], $r['solar_system_id'])) continue;
		$v = isset($r['theft_vulnerability']) && is_array($r['theft_vulnerability']) ? $r['theft_vulnerability'] : array();
		$start = isset($v['start']) ? strtotime($v['start']) : false;
		$end = isset($v['end']) ? strtotime($v['end']) : false;
		if ($end !== false && $end < $now) continue;
		$out[(int) $r['solar_system_id']][] = array(
			'planetID' => (int) $r['planet_id'],
			'start' => $start === false ? null : (int) $start,
			'end' => $end === false ? null : (int) $end,
		);
	}
	foreach ($out as &$list) usort($list, function($a, $b) { return (int) $a['start'] - (int) $b['start']; });
	unset($list);
	return $out;
}

/** Planet names for the skyhook overlay: one ESI call per planet, cached a week, at most $budget uncached calls per request. */
function tp_uni_planet_names(array $skyhooks, $budget) {
	$names = array();
	foreach ($skyhooks as $list) foreach ($list as $h) {
		$id = $h['planetID'];
		if (isset($names[$id])) continue;
		$file = tp_cache_dir() . '/' . sha1('GET https://esi.evetech.net/universe/planets/' . $id . '/ ') . '.json';
		if (!is_file($file)) { if ($budget <= 0) continue; $budget--; }
		$r = tp_esi('GET', '/universe/planets/' . $id . '/', null, 7 * 86400);
		if (is_array($r['json']) && isset($r['json']['name'])) $names[$id] = $r['json']['name'];
	}
	return $names;
}

/** Alliance, corporation and faction IDs the overlay names. */
function tp_uni_name_ids(array $sov, array $campaigns) {
	$ids = array();
	foreach ($sov as $o) { if ($o[0]) $ids[$o[0]] = true; elseif ($o[1]) $ids[$o[1]] = true; }
	foreach ($campaigns as $c) if ($c['defenderID']) $ids[$c['defenderID']] = true;
	return array_keys($ids);
}

/** The overlay for the browser: sov holders, campaigns, incursions and the names they need. */
function tp_uni_overlay() {
	$errors = array();
	$sovR = tp_esi('GET', '/sovereignty/map/', null, 3600);
	$campR = tp_esi('GET', '/sovereignty/campaigns/', null, 300);
	$incR = tp_esi('GET', '/incursions/', null, 300);
	$hookR = tp_http('GET', 'https://esi.evetech.net/skyhooks/raidable', null, 300, array('X-Compatibility-Date: ' . TP_ESI_SKYHOOK_DATE));
	foreach (array('sovereignty' => $sovR, 'campaigns' => $campR, 'incursions' => $incR, 'skyhooks' => $hookR) as $k => $r) {
		if (!is_array($r['json'])) $errors[] = $k . ': ' . $r['error'];
	}
	$sov = is_array($sovR['json']) ? tp_uni_sov($sovR['json']) : array();
	$campaigns = is_array($campR['json']) ? tp_uni_campaigns($campR['json']) : array();
	$incursions = is_array($incR['json']) ? tp_uni_incursions($incR['json']) : array();
	$now = time();
	$skyhooks = is_array($hookR['json']) ? tp_uni_skyhooks($hookR['json'], $now) : array();
	$names = tp_esi_names(tp_uni_name_ids($sov, $campaigns)) + tp_uni_planet_names($skyhooks, TP_SKYHOOK_NAME_LOOKUPS);
	return array('sov' => (object) $sov, 'campaigns' => $campaigns, 'incursions' => $incursions, 'skyhooks' => (object) $skyhooks, 'names' => (object) $names, 'errors' => $errors, 'now' => $now);
}

// --- Wars ---

/** One /wars/{id} answer -> the parts Intel needs, or null if the war is over. Wars start 24 hours after they are declared. */
function tp_wars_slim($w, $now) {
	if (!is_array($w) || !isset($w['id'], $w['aggressor'], $w['defender'])) return null;
	$finished = isset($w['finished']) ? strtotime($w['finished']) : false;
	if ($finished !== false && $finished <= $now) return null;
	$side = function($s) {
		return array(
			'corporation' => isset($s['corporation_id']) ? (int) $s['corporation_id'] : null,
			'alliance' => isset($s['alliance_id']) ? (int) $s['alliance_id'] : null,
		);
	};
	$allies = array();
	foreach (isset($w['allies']) && is_array($w['allies']) ? $w['allies'] : array() as $a) $allies[] = $side($a);
	$started = isset($w['started']) ? strtotime($w['started']) : false;
	return array(
		'id' => (int) $w['id'],
		'aggressor' => $side($w['aggressor']),
		'defender' => $side($w['defender']),
		'allies' => $allies,
		'mutual' => !empty($w['mutual']),
		'started' => $started === false ? null : (int) $started,
		'finished' => $finished === false ? null : (int) $finished,
	);
}

function tp_wars_side_has(array $side, $corpID, $allianceID) {
	return ($corpID && $side['corporation'] === (int) $corpID) || ($allianceID && $side['alliance'] === (int) $allianceID);
}

/**
 * Who a corp/alliance is at war with: array(entityID => array('war' => id, 'started' => unix|null)).
 * Aggressors fight the defender and its allies; the defender and allies fight the aggressor.
 */
function tp_wars_enemies(array $wars, $corpID, $allianceID) {
	$out = array();
	$add = function(array $side, $w) use (&$out) {
		foreach (array('alliance', 'corporation') as $k) {
			if ($side[$k]) $out[$side[$k]] = array('war' => $w['id'], 'started' => $w['started']);
		}
	};
	foreach ($wars as $w) {
		if (tp_wars_side_has($w['aggressor'], $corpID, $allianceID)) {
			$add($w['defender'], $w);
			foreach ($w['allies'] as $a) $add($a, $w);
		} else {
			$onDefence = tp_wars_side_has($w['defender'], $corpID, $allianceID);
			foreach ($w['allies'] as $a) if (tp_wars_side_has($a, $corpID, $allianceID)) $onDefence = true;
			if ($onDefence) $add($w['aggressor'], $w);
		}
	}
	return $out;
}

function tp_wars_file() { return tp_cache_dir() . '/wars-active.json'; }

/** Read the newest wars from ESI and write the ones still running to the cache file. Returns the count kept. */
function tp_wars_refresh($now = null) {
	$now = $now === null ? time() : $now;
	$h = array('X-Compatibility-Date: ' . TP_ESI_COMPAT_DATE);
	$ids = array();
	$max = null;
	for ($page = 0; $page < TP_WARS_PAGES; $page++) {
		$r = tp_esi('GET', '/wars/' . ($max ? '?max_war_id=' . $max : ''), null, 3600);
		if (!is_array($r['json']) || !$r['json']) break;
		foreach ($r['json'] as $id) $ids[] = (int) $id;
		$max = min($r['json']) - 1;
		if ($max <= 0) break;
	}
	if (!$ids) return null;
	$urls = array();
	foreach (array_unique($ids) as $id) $urls[$id] = 'https://esi.evetech.net/wars/' . $id . '/';
	// An hour for war details: ESI caches them about that long, and a finished war never changes.
	$got = tp_http_many(array_values($urls), 3600, $h, 10);
	$active = array();
	foreach ($urls as $id => $u) {
		$w = tp_wars_slim(isset($got[$u]) ? $got[$u] : null, $now);
		if ($w) $active[] = $w;
	}
	@file_put_contents(tp_wars_file(), json_encode(array('at' => $now, 'wars' => $active)), LOCK_EX);
	return count($active);
}

/** Wars still running, from the last refresh (empty when wars.cron.php hasn't run). */
function tp_wars_active() {
	$raw = @file_get_contents(tp_wars_file());
	$d = $raw ? json_decode($raw, true) : null;
	return is_array($d) && isset($d['wars']) && is_array($d['wars']) ? $d['wars'] : array();
}

// --- Pilot history ---

/**
 * A pilot's age and corp history, from /characters/{id}/ and
 * /characters/{id}/corporationhistory/. Returns array(born, ageDays,
 * corpDays, corps, previous => [corporationIDs, newest first, at most 3]).
 */
function tp_pilot_history($info, $history, $now) {
	$out = array('born' => null, 'ageDays' => null, 'corpDays' => null, 'corps' => 0, 'previous' => array());
	if (is_array($info) && isset($info['birthday']) && ($b = strtotime($info['birthday'])) !== false) {
		$out['born'] = gmdate('Y-m-d', $b);
		$out['ageDays'] = (int) floor(($now - $b) / 86400);
	}
	if (is_array($history) && $history) {
		usort($history, function($a, $b) { return strcmp(isset($b['start_date']) ? $b['start_date'] : '', isset($a['start_date']) ? $a['start_date'] : ''); });
		$distinct = array();
		foreach ($history as $h) if (isset($h['corporation_id'])) $distinct[(int) $h['corporation_id']] = true;
		$out['corps'] = count($distinct);
		if (isset($history[0]['start_date']) && ($s = strtotime($history[0]['start_date'])) !== false) $out['corpDays'] = (int) floor(($now - $s) / 86400);
		foreach (array_slice($history, 1, 3) as $h) if (isset($h['corporation_id'])) $out['previous'][] = (int) $h['corporation_id'];
	}
	return $out;
}
