<?php
// Server-side access to the third-party EVE services the intel and appraisal
// tools use: ESI (name -> ID lookups, affiliations), zKillboard (character
// stats) and Fuzzwork (market aggregates).
//
// Every request goes out from PHP rather than the browser so that it can
// carry our User-Agent (browsers drop it from fetch), is cached on disk, and
// zKillboard requests are spaced out across all users of this install, as
// zKillboard's API rules ask: identify yourself, send Accept-Encoding: gzip,
// don't hammer, cache locally.

if (!defined('TP_ESI_COMPAT_DATE')) {
	// ESI behaves as it did on this date (unversioned routes, see
	// developers.eveonline.com/blog/changing-versions-v42-was-getting-out-of-hand).
	define('TP_ESI_COMPAT_DATE', '2025-11-06');
}

function tp_user_agent() {
	$base = defined('USER_AGENT') ? USER_AGENT : 'Tripwire';
	return $base . ' (+https://github.com/RichardLovesBacon/autistictripwire)';
}

function tp_cache_dir() {
	static $dir = null;
	if ($dir !== null) return $dir;
	$candidates = array(dirname(__FILE__) . '/cache/thirdparty', sys_get_temp_dir() . '/tripwire-thirdparty');
	foreach ($candidates as $c) {
		if (!is_dir($c)) @mkdir($c, 0775, true);
		if (is_dir($c) && is_writable($c)) return $dir = $c;
	}
	return $dir = sys_get_temp_dir();
}

/**
 * HTTP request with a disk cache. Returns array('status' => int, 'json' => mixed, 'cached' => bool, 'error' => ?string).
 * Only 200 responses are cached. A failed refresh falls back to a stale copy when one exists.
 */
function tp_http($method, $url, $body = null, $ttl = 300, $headers = array()) {
	$key = sha1($method . ' ' . $url . ' ' . ($body === null ? '' : $body));
	$file = tp_cache_dir() . '/' . $key . '.json';
	if ($ttl > 0 && is_file($file) && time() - filemtime($file) < $ttl) {
		$json = json_decode((string) file_get_contents($file), true);
		if ($json !== null) return array('status' => 200, 'json' => $json, 'cached' => true, 'error' => null);
	}

	$curl = curl_init();
	curl_setopt($curl, CURLOPT_URL, $url);
	curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($curl, CURLOPT_USERAGENT, tp_user_agent());
	curl_setopt($curl, CURLOPT_ENCODING, ''); // sends Accept-Encoding: gzip, deflate and decodes
	curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
	curl_setopt($curl, CURLOPT_TIMEOUT, 15);
	curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
	curl_setopt($curl, CURLOPT_MAXREDIRS, 3);
	$headers[] = 'Accept: application/json';
	if ($method === 'POST') {
		curl_setopt($curl, CURLOPT_POST, true);
		curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		$headers[] = 'Content-Type: application/json';
	}
	curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
	$raw = curl_exec($curl);
	$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
	$error = $raw === false ? curl_error($curl) : null;

	if ($raw !== false && $status === 200) {
		$json = json_decode($raw, true);
		if ($ttl > 0 && $json !== null) @file_put_contents($file, $raw, LOCK_EX);
		return array('status' => 200, 'json' => $json, 'cached' => false, 'error' => null);
	}
	if (is_file($file)) {
		$json = json_decode((string) file_get_contents($file), true);
		if ($json !== null) return array('status' => 200, 'json' => $json, 'cached' => true, 'error' => 'stale: upstream ' . $status);
	}
	return array('status' => $status, 'json' => null, 'cached' => false, 'error' => $error ?: ('HTTP ' . $status));
}

function tp_esi($method, $path, $payload = null, $ttl = 3600) {
	$body = $payload === null ? null : json_encode($payload);
	return tp_http($method, 'https://esi.evetech.net' . $path, $body, $ttl, array('X-Compatibility-Date: ' . TP_ESI_COMPAT_DATE));
}

/**
 * Resolve exact names (case-insensitive) to IDs with one ESI call per 500 names.
 * Returns array('characters' => [lower name => [id, name]], 'inventory_types' => [...], ...).
 */
function tp_esi_ids(array $names) {
	$names = array_values(array_unique(array_filter(array_map('trim', $names), function($n) {
		$len = mb_strlen($n);
		return $len >= 2 && $len <= 100;
	})));
	$out = array();
	foreach (array_chunk($names, 500) as $chunk) {
		sort($chunk); // stable cache key for the same set of names
		$r = tp_esi('POST', '/universe/ids/', $chunk, 3600);
		if (!is_array($r['json'])) {
			// 404 just means none of the names exist; anything else is ESI being unreachable.
			if ($r['status'] !== 404) $GLOBALS['tp_esi_error'] = 'ESI name lookup failed: ' . $r['error'];
			continue;
		}
		foreach ($r['json'] as $category => $rows) {
			if (!is_array($rows)) continue;
			foreach ($rows as $row) {
				if (!isset($row['id'], $row['name'])) continue;
				$out[$category][mb_strtolower($row['name'])] = array('id' => (int) $row['id'], 'name' => $row['name']);
			}
		}
	}
	return $out;
}

/** Character ID -> array('corporation_id' => , 'alliance_id' => ) */
function tp_esi_affiliation(array $characterIDs) {
	$out = array();
	$ids = array_values(array_unique(array_map('intval', $characterIDs)));
	foreach (array_chunk($ids, 1000) as $chunk) {
		sort($chunk);
		$r = tp_esi('POST', '/characters/affiliation/', $chunk, 3600);
		if (!is_array($r['json'])) continue;
		foreach ($r['json'] as $row) {
			if (!isset($row['character_id'])) continue;
			$out[(int) $row['character_id']] = array(
				'corporation_id' => isset($row['corporation_id']) ? (int) $row['corporation_id'] : null,
				'alliance_id' => isset($row['alliance_id']) ? (int) $row['alliance_id'] : null,
			);
		}
	}
	return $out;
}

/** ID -> name for corporations, alliances, types, etc. */
function tp_esi_names(array $ids) {
	$out = array();
	$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
	foreach (array_chunk($ids, 1000) as $chunk) {
		sort($chunk);
		$r = tp_esi('POST', '/universe/names/', $chunk, 86400);
		if (!is_array($r['json'])) continue;
		foreach ($r['json'] as $row) {
			if (isset($row['id'], $row['name'])) $out[(int) $row['id']] = $row['name'];
		}
	}
	return $out;
}

/**
 * zKillboard requests from this install are serialised and spaced at least
 * TP_ZKILL_SPACING_MS apart, whoever makes them, with a file lock.
 */
if (!defined('TP_ZKILL_SPACING_MS')) define('TP_ZKILL_SPACING_MS', 1000);

function tp_zkill($path, $ttl = 3600) {
	$url = 'https://zkillboard.com/api' . $path;
	$key = tp_cache_dir() . '/' . sha1('GET ' . $url . ' ') . '.json';
	if (is_file($key) && time() - filemtime($key) < $ttl) {
		return tp_http('GET', $url, null, $ttl); // cache hit, no lock needed
	}

	$lockFile = tp_cache_dir() . '/zkill.lock';
	$lock = fopen($lockFile, 'c+');
	if ($lock) flock($lock, LOCK_EX);
	try {
		// Back off entirely while zKillboard has told us to slow down.
		$backoffUntil = (float) @file_get_contents(tp_cache_dir() . '/zkill.backoff');
		if ($backoffUntil > microtime(true)) {
			return array('status' => 429, 'json' => null, 'cached' => false, 'error' => 'zKillboard asked us to slow down; try again in ' . ceil($backoffUntil - microtime(true)) . 's');
		}
		$last = $lock ? (float) stream_get_contents($lock, -1, 0) : 0;
		$wait = $last + TP_ZKILL_SPACING_MS / 1000 - microtime(true);
		if ($wait > 0) usleep((int) ($wait * 1e6));
		$r = tp_http('GET', $url, null, $ttl);
		if ($lock) { ftruncate($lock, 0); rewind($lock); fwrite($lock, (string) microtime(true)); fflush($lock); }
		if ($r['status'] === 429 || $r['status'] === 420) {
			@file_put_contents(tp_cache_dir() . '/zkill.backoff', (string) (microtime(true) + 60));
		}
		return $r;
	} finally {
		if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
	}
}

/** Read a JSON request body, or form field `field`, as a string. */
function tp_request_text($field) {
	if (isset($_POST[$field])) return (string) $_POST[$field];
	$raw = file_get_contents('php://input');
	$json = json_decode((string) $raw, true);
	return is_array($json) && isset($json[$field]) ? (string) $json[$field] : '';
}

function tp_json_out($data, $status = 200) {
	http_response_code($status);
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode($data);
	exit();
}

/** Fuzzwork market aggregates for a station: typeID => array('buy' => ..., 'sell' => ...). Cached 15 minutes. */
function tp_fuzzwork_aggregates($stationID, array $typeIDs) {
	$out = array();
	$ids = array_values(array_unique(array_map('intval', $typeIDs)));
	sort($ids);
	foreach (array_chunk($ids, 200) as $chunk) {
		$r = tp_http('GET', 'https://market.fuzzwork.co.uk/aggregates/?station=' . (int) $stationID . '&types=' . implode(',', $chunk), null, 900);
		if (!is_array($r['json'])) continue;
		foreach ($r['json'] as $id => $row) $out[(int) $id] = $row;
	}
	return $out;
}

/** ESI's universe-wide average price per type (typeID => average_price), cached an hour. */
function tp_esi_average_prices() {
	$r = tp_esi('GET', '/markets/prices/', null, 3600);
	$out = array();
	if (is_array($r['json'])) {
		foreach ($r['json'] as $row) {
			if (isset($row['type_id'])) $out[(int) $row['type_id']] = isset($row['average_price']) ? (float) $row['average_price'] : 0.0;
		}
	}
	return $out;
}

/**
 * Many GETs at once (curl_multi, at most $parallel in flight), each cached
 * like tp_http. Returns url => decoded JSON (null on failure).
 */
function tp_http_many(array $urls, $ttl, $headers = array(), $parallel = 8) {
	$out = array();
	$todo = array();
	foreach (array_unique($urls) as $url) {
		$file = tp_cache_dir() . '/' . sha1('GET ' . $url . ' ') . '.json';
		if (is_file($file) && time() - filemtime($file) < $ttl) {
			$json = json_decode((string) file_get_contents($file), true);
			if ($json !== null) { $out[$url] = $json; continue; }
		}
		$todo[] = $url;
	}
	$headers[] = 'Accept: application/json';
	foreach (array_chunk($todo, max(1, (int) $parallel)) as $batch) {
		$mh = curl_multi_init();
		$handles = array();
		foreach ($batch as $url) {
			$c = curl_init($url);
			curl_setopt_array($c, array(
				CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => tp_user_agent(), CURLOPT_ENCODING => '',
				CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers,
			));
			curl_multi_add_handle($mh, $c);
			$handles[$url] = $c;
		}
		do {
			$status = curl_multi_exec($mh, $running);
			if ($running) curl_multi_select($mh, 1.0);
		} while ($running && $status === CURLM_OK);
		foreach ($handles as $url => $c) {
			$raw = curl_multi_getcontent($c);
			$code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
			$json = ($code === 200 && $raw) ? json_decode($raw, true) : null;
			if ($json !== null) @file_put_contents(tp_cache_dir() . '/' . sha1('GET ' . $url . ' ') . '.json', $raw, LOCK_EX);
			$out[$url] = $json;
			curl_multi_remove_handle($mh, $c);
		}
		curl_multi_close($mh);
	}
	return $out;
}

/** Full killmails from ESI for array of array(killmail_id, hash). Killmails never change, so they are cached for a year. */
function tp_esi_killmails(array $refs) {
	$urls = array();
	foreach ($refs as $r) {
		$urls[(int) $r[0]] = 'https://esi.evetech.net/killmails/' . (int) $r[0] . '/' . preg_replace('/[^0-9a-f]/i', '', $r[1]) . '/';
	}
	$got = tp_http_many(array_values($urls), 365 * 86400, array('X-Compatibility-Date: ' . TP_ESI_COMPAT_DATE));
	$out = array();
	foreach ($urls as $id => $url) if (!empty($got[$url])) $out[$id] = $got[$url];
	return $out;
}

/** typeID => group name (e.g. "Heavy Interdiction Cruiser"), from ESI, cached 30 days. */
function tp_esi_type_groups(array $typeIDs) {
	$out = array();
	foreach (tp_esi_type_info($typeIDs) as $t => $info) if ($info['group'] !== '') $out[$t] = $info['group'];
	return $out;
}

/**
 * typeID => array('name', 'groupID', 'group', 'categoryID') from ESI, cached 30 days.
 * Types ESI doesn't answer for are left out.
 */
function tp_esi_type_info(array $typeIDs) {
	$h = array('X-Compatibility-Date: ' . TP_ESI_COMPAT_DATE);
	$typeURLs = array();
	foreach (array_unique(array_map('intval', $typeIDs)) as $t) if ($t > 0) $typeURLs[$t] = 'https://esi.evetech.net/universe/types/' . $t . '/';
	$types = tp_http_many(array_values($typeURLs), 30 * 86400, $h);
	$groupOf = array();
	foreach ($typeURLs as $t => $u) if (isset($types[$u]['group_id'])) $groupOf[$t] = (int) $types[$u]['group_id'];
	$groupURLs = array();
	foreach (array_unique($groupOf) as $g) $groupURLs[$g] = 'https://esi.evetech.net/universe/groups/' . $g . '/';
	$groups = tp_http_many(array_values($groupURLs), 30 * 86400, $h);
	$out = array();
	foreach ($groupOf as $t => $g) {
		$grp = isset($groups[$groupURLs[$g]]) ? $groups[$groupURLs[$g]] : array();
		$out[$t] = array(
			'name' => isset($types[$typeURLs[$t]]['name']) ? (string) $types[$typeURLs[$t]]['name'] : '',
			'groupID' => $g,
			'group' => isset($grp['name']) ? (string) $grp['name'] : '',
			'categoryID' => isset($grp['category_id']) ? (int) $grp['category_id'] : 0,
		);
	}
	return $out;
}

/**
 * Full killmails from a zKillboard list answer, newest first, at most $n.
 * zKillboard sends whole killmails today; if it ever sends only
 * killmail_id + zkb.hash again, the mails are read from ESI instead.
 * Each mail keeps its zkb block.
 */
function tp_zkill_mails($list, $n) {
	if (!is_array($list)) return array();
	$byID = array();
	foreach ($list as $row) if (is_array($row) && isset($row['killmail_id'])) $byID[(int) $row['killmail_id']] = $row;
	krsort($byID); // killmail IDs rise with time
	$byID = array_slice($byID, 0, $n, true);
	$refs = array();
	foreach ($byID as $id => $row) {
		if (!isset($row['attackers']) && isset($row['zkb']['hash'])) $refs[] = array($id, $row['zkb']['hash']);
	}
	if ($refs) {
		foreach (tp_esi_killmails($refs) as $id => $km) {
			$byID[$id] = $km + array('zkb' => isset($byID[$id]['zkb']) ? $byID[$id]['zkb'] : array());
		}
	}
	return array_filter($byID, function($km) { return isset($km['attackers'], $km['victim']); });
}
