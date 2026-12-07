<?php
// EVE Who (evewho.com, run by zKillboard's author): who is in a corporation
// or alliance, and who joined or left a corporation recently.
//   /api/corplist/{corp}       {info: [{corporation_id, name, memberCount}], characters: [{character_id, name}], pagination}
//   /api/allilist/{alliance}   {info, characters, pagination}
//   /api/corpjoined/{corp}     {characters: [{id, start_date, end_date}], pagination}   newest first, dates "Y/m/d H:i"
//   /api/corpdeparted/{corp}   same shape
// 500 rows a page; pagination = {page, limit, total, pages, has_next, has_previous}.
// Docs: https://github.com/zKillboard/evewho
// EVE Who answers 404 with an empty body for NPC corporations (it doesn't
// track their members) and for corps or alliances it hasn't seen yet.
// Limit: 10 requests per 30 seconds, so requests from the whole install are
// serialised and spaced TP_EVEWHO_SPACING_MS apart, and answers are cached.

if (!defined('TP_EVEWHO_SPACING_MS')) define('TP_EVEWHO_SPACING_MS', 3100);
if (!defined('TP_EVEWHO_TTL')) define('TP_EVEWHO_TTL', 6 * 3600);
if (!defined('TP_EVEWHO_MISS_TTL')) define('TP_EVEWHO_MISS_TTL', 3600);

/** NPC corporations (starter, school and faction corps) have IDs 1,000,000 to 1,999,999. */
function tp_evewho_npc_corp($id) {
	$id = (int) $id;
	return $id >= 1000000 && $id < 2000000;
}

/** One EVE Who API call, spaced and cached like tp_zkill(). */
function tp_evewho($path, $ttl = TP_EVEWHO_TTL) {
	$url = 'https://evewho.com/api' . $path;
	$key = tp_cache_dir() . '/' . sha1('GET ' . $url . ' ') . '.json';
	if (is_file($key) && time() - filemtime($key) < $ttl) return tp_http('GET', $url, null, $ttl);
	// A 404 is remembered for an hour, so asking again doesn't wait in the queue.
	$miss = tp_cache_dir() . '/' . sha1('GET ' . $url . ' ') . '.404';
	if (is_file($miss) && time() - filemtime($miss) < TP_EVEWHO_MISS_TTL) return array('status' => 404, 'json' => null, 'cached' => true, 'error' => 'not on EVE Who');

	$lock = fopen(tp_cache_dir() . '/evewho.lock', 'c+');
	if ($lock) flock($lock, LOCK_EX);
	try {
		$backoffUntil = (float) @file_get_contents(tp_cache_dir() . '/evewho.backoff');
		if ($backoffUntil > microtime(true)) {
			return array('status' => 429, 'json' => null, 'cached' => false, 'error' => 'EVE Who asked us to slow down; try again in ' . ceil($backoffUntil - microtime(true)) . 's');
		}
		$last = $lock ? (float) stream_get_contents($lock, -1, 0) : 0;
		$wait = $last + TP_EVEWHO_SPACING_MS / 1000 - microtime(true);
		if ($wait > 0) usleep((int) ($wait * 1e6));
		$r = tp_http('GET', $url, null, $ttl);
		if ($lock) { ftruncate($lock, 0); rewind($lock); fwrite($lock, (string) microtime(true)); fflush($lock); }
		if ($r['status'] === 429) @file_put_contents(tp_cache_dir() . '/evewho.backoff', (string) (microtime(true) + 60));
		if ($r['status'] === 404) { @touch($miss); $r['error'] = 'not on EVE Who'; }
		return $r;
	} finally {
		if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
	}
}

/** "2026/12/01 18:04" (EVE Who, UTC) -> unix, or null. */
function tp_evewho_time($s) {
	if (!is_string($s) || !preg_match('#^(\d{4})/(\d{2})/(\d{2})(?: (\d{2}):(\d{2}))?#', $s, $m)) return null;
	return gmmktime(isset($m[4]) ? (int) $m[4] : 0, isset($m[5]) ? (int) $m[5] : 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
}

/**
 * Joins or departures from one corpjoined/corpdeparted page:
 * array('recent' => [array(id, time)] newest first (at most $keep),
 *       'within' => how many in the last $days days, 'more' => whether older pages may hold more in that window).
 * $field: 'start_date' for joins, 'end_date' for departures.
 */
function tp_evewho_moves($json, $field, $now, $days = 30, $keep = 10) {
	$rows = is_array($json) && isset($json['characters']) && is_array($json['characters']) ? $json['characters'] : array();
	$list = array();
	foreach ($rows as $r) {
		$id = isset($r['id']) ? (int) $r['id'] : (isset($r['character_id']) ? (int) $r['character_id'] : 0);
		$t = isset($r[$field]) ? tp_evewho_time($r[$field]) : null;
		if ($id > 0 && $t !== null) $list[] = array('id' => $id, 'time' => $t);
	}
	usort($list, function($a, $b) { return $b['time'] - $a['time']; });
	$cut = $now - $days * 86400;
	$within = 0;
	foreach ($list as $x) if ($x['time'] >= $cut) $within++;
	$more = $within === count($list) && !empty($json['pagination']['has_next']);
	return array('recent' => array_slice($list, 0, $keep), 'within' => $within, 'more' => $more);
}

/** Member count from a corplist/allilist answer: info.memberCount, else pagination.total. */
function tp_evewho_count($json) {
	if (!is_array($json)) return null;
	$info = isset($json['info']) ? $json['info'] : null;
	if (is_array($info) && isset($info[0]) && is_array($info[0])) $info = $info[0];
	if (is_array($info) && isset($info['memberCount']) && is_numeric($info['memberCount'])) return (int) $info['memberCount'];
	if (isset($json['pagination']['total']) && is_numeric($json['pagination']['total'])) return (int) $json['pagination']['total'];
	return null;
}

/**
 * First page of a join/departure history, or its last page when the first
 * holds only old moves (the API doesn't say which way it sorts across pages).
 */
function tp_evewho_newest_page($path, $field, $now) {
	$r = tp_evewho($path);
	$pages = isset($r['json']['pagination']['pages']) ? (int) $r['json']['pagination']['pages'] : 1;
	if ($pages > 1) {
		$first = tp_evewho_moves($r['json'], $field, $now, 30, 1);
		if (!$first['recent'] || $first['recent'][0]['time'] < $now - 30 * 86400) {
			$last = tp_evewho($path . '/page/' . $pages);
			if (is_array($last['json'])) return $last;
		}
	}
	return $r;
}

/**
 * A corporation in short: members, joins and departures in the last 30 days
 * with the newest of each named, and where the leavers are now.
 */
function tp_evewho_corp_summary($corpID, $now = null) {
	$now = $now === null ? time() : $now;
	$corpID = (int) $corpID;
	if (tp_evewho_npc_corp($corpID)) return tp_evewho_untracked($corpID, 'NPC corporation: EVE Who doesn\'t track its members');
	$list = tp_evewho('/corplist/' . $corpID);
	if ($list['status'] === 404) return tp_evewho_untracked($corpID, 'EVE Who has no record of this corporation yet');
	$joined = tp_evewho_newest_page('/corpjoined/' . $corpID, 'start_date', $now);
	$left = tp_evewho_newest_page('/corpdeparted/' . $corpID, 'end_date', $now);
	$errors = array();
	foreach (array('members' => $list, 'joins' => $joined, 'departures' => $left) as $k => $r) if (!is_array($r['json'])) $errors[] = $k . ': ' . $r['error'];
	$j = tp_evewho_moves($joined['json'], 'start_date', $now);
	$d = tp_evewho_moves($left['json'], 'end_date', $now);

	// Names for everyone listed, and where each leaver is now.
	$ids = array();
	foreach (array_merge($j['recent'], $d['recent']) as $x) $ids[] = $x['id'];
	$aff = $d['recent'] ? tp_esi_affiliation(array_column($d['recent'], 'id')) : array();
	foreach ($aff as $a) if ($a['corporation_id']) $ids[] = $a['corporation_id'];
	$names = tp_esi_names($ids);
	$name = function($id) use ($names) { return isset($names[$id]) ? $names[$id] : ''; };
	$people = function(array $moves) use ($name) {
		return array_map(function($x) use ($name) { return array('id' => $x['id'], 'name' => $name($x['id']), 'time' => $x['time']); }, $moves);
	};
	$departed = $people($d['recent']);
	foreach ($departed as &$p) {
		$now_corp = isset($aff[$p['id']]['corporation_id']) ? (int) $aff[$p['id']]['corporation_id'] : 0;
		$p['nowCorp'] = $now_corp && $now_corp !== $corpID ? array('id' => $now_corp, 'name' => $name($now_corp)) : null;
	}
	unset($p);

	return array(
		'id' => $corpID,
		'tracked' => true,
		'members' => tp_evewho_count($list['json']),
		'joined' => array('days' => 30, 'count' => $j['within'], 'more' => $j['more'], 'recent' => $people($j['recent'])),
		'departed' => array('days' => 30, 'count' => $d['within'], 'more' => $d['more'], 'recent' => $departed),
		'errors' => $errors,
		'link' => 'https://evewho.com/corporation/' . $corpID,
	);
}

/** A corp summary with nothing in it, for corps EVE Who can't tell us about. */
function tp_evewho_untracked($corpID, $note) {
	$none = array('days' => 30, 'count' => 0, 'more' => false, 'recent' => array());
	return array('id' => (int) $corpID, 'tracked' => false, 'note' => $note, 'members' => null, 'joined' => $none, 'departed' => $none,
		'errors' => array(), 'link' => 'https://evewho.com/corporation/' . (int) $corpID);
}

/** Alliance member count (null, without an error, when EVE Who doesn't know the alliance). */
function tp_evewho_alliance_summary($allianceID) {
	$r = tp_evewho('/allilist/' . (int) $allianceID);
	return array('id' => (int) $allianceID, 'members' => tp_evewho_count($r['json']), 'error' => is_array($r['json']) || $r['status'] === 404 ? null : $r['error'],
		'link' => 'https://evewho.com/alliance/' . (int) $allianceID);
}
