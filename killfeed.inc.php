<?php
// Live killmail feed from zKillboard's R2Z2 stream.
//
// zKillboard publishes every killmail it learns about as a numbered file:
//   https://r2z2.zkillboard.com/ephemeral/sequence.json -> {"sequence": N}
//   https://r2z2.zkillboard.com/ephemeral/{N}.json      -> {killmail_id, hash, esi, zkb, sequence_id, uploaded_at}
// Files are kept for at least 24 hours. A reader walks the numbers upward:
// a 200 is a killmail (take the next number after ~100 ms), a 404 means it
// has caught up (wait at least 6 s and ask again). R2Z2 replaced RedisQ,
// which zKillboard shut down on 31 May 2026.
// Docs: https://github.com/zKillboard/zKillboard/wiki/API-(R2Z2)
// Limits: 15 requests a second per IP (over it: banned for an hour); a blank
// User-Agent is refused by Cloudflare.
//
// killfeed.worker.php runs the loop and stores a slim copy of every kill in
// live_kills for KILLFEED_KEEP_HOURS (default 24). The chain map
// (killfeed_api.php) and the Route panel's camp check (route_api.php
// action=live) read from there instead of asking zKillboard per system.

if (!defined('TP_KILLFEED_BASE')) define('TP_KILLFEED_BASE', 'https://r2z2.zkillboard.com/ephemeral');
// How long after its last successful poll the worker still counts as running.
if (!defined('TP_KILLFEED_LIVE_SECONDS')) define('TP_KILLFEED_LIVE_SECONDS', 120);
// Attackers kept per kill: enough to read a camp or a gank, small enough
// that a 500-pilot fight doesn't put a megabyte in one row.
if (!defined('TP_KILLFEED_MAX_ATTACKERS')) define('TP_KILLFEED_MAX_ATTACKERS', 40);
// When the stored sequence is this far behind the tip (a long outage), jump to the tip.
if (!defined('TP_KILLFEED_MAX_LAG')) define('TP_KILLFEED_MAX_LAG', 100000);

/**
 * One R2Z2 file -> the row stored in live_kills, or null if it isn't a usable killmail.
 * The row's 'data' is a trimmed ESI killmail plus its zkb block, in the shape
 * tp_route_classify_kills() reads.
 */
function tp_killfeed_row($pkg) {
	if (!is_array($pkg) || !isset($pkg['esi']) || !is_array($pkg['esi'])) return null;
	$esi = $pkg['esi'];
	$zkb = isset($pkg['zkb']) && is_array($pkg['zkb']) ? $pkg['zkb'] : array();
	$id = isset($pkg['killmail_id']) ? (int) $pkg['killmail_id'] : (isset($esi['killmail_id']) ? (int) $esi['killmail_id'] : 0);
	$system = isset($esi['solar_system_id']) ? (int) $esi['solar_system_id'] : 0;
	$time = isset($esi['killmail_time']) ? strtotime($esi['killmail_time']) : false;
	if ($id <= 0 || $system <= 0 || $time === false) return null;

	$victimIn = isset($esi['victim']) && is_array($esi['victim']) ? $esi['victim'] : array();
	$victim = array();
	foreach (array('ship_type_id', 'character_id', 'corporation_id', 'alliance_id') as $k) {
		if (isset($victimIn[$k])) $victim[$k] = (int) $victimIn[$k];
	}

	$attackersIn = isset($esi['attackers']) && is_array($esi['attackers']) ? $esi['attackers'] : array();
	// Final blow first, so it survives the cut on a big fight.
	usort($attackersIn, function($a, $b) { return (empty($b['final_blow']) ? 0 : 1) - (empty($a['final_blow']) ? 0 : 1); });
	$attackers = array();
	foreach (array_slice($attackersIn, 0, TP_KILLFEED_MAX_ATTACKERS) as $a) {
		if (!is_array($a)) continue;
		$keep = array();
		foreach (array('character_id', 'corporation_id', 'alliance_id', 'ship_type_id', 'weapon_type_id') as $k) {
			if (isset($a[$k])) $keep[$k] = (int) $a[$k];
		}
		if (!empty($a['final_blow'])) $keep['final_blow'] = true;
		$attackers[] = $keep;
	}

	$zkbKeep = array();
	foreach (array('locationID' => 'int', 'totalValue' => 'float', 'npc' => 'bool', 'solo' => 'bool', 'awox' => 'bool', 'hash' => 'string') as $k => $type) {
		if (!isset($zkb[$k])) continue;
		$v = $zkb[$k];
		$zkbKeep[$k] = $type === 'int' ? (int) $v : ($type === 'float' ? (float) $v : ($type === 'bool' ? (bool) $v : (string) $v));
	}
	if (isset($zkb['labels']) && is_array($zkb['labels'])) $zkbKeep['labels'] = array_values(array_map('strval', $zkb['labels']));
	if (!isset($zkbKeep['hash']) && isset($pkg['hash'])) $zkbKeep['hash'] = (string) $pkg['hash'];

	$ship = isset($victim['ship_type_id']) ? $victim['ship_type_id'] : 0;
	$location = isset($zkbKeep['locationID']) ? $zkbKeep['locationID'] : 0;
	return array(
		'killID' => $id,
		'systemID' => $system,
		'killTime' => (int) $time,
		'shipTypeID' => $ship,
		'value' => isset($zkbKeep['totalValue']) ? $zkbKeep['totalValue'] : 0.0,
		'npc' => !empty($zkbKeep['npc']) ? 1 : 0,
		'pod' => in_array($ship, array(670, 33328), true) ? 1 : 0,
		'onGate' => $location >= 50000000 && $location < 60000000 ? 1 : 0,
		'attackers' => count($attackersIn),
		'data' => array(
			'killmail_id' => $id,
			'killmail_time' => gmdate('Y-m-d\TH:i:s\Z', (int) $time),
			'solar_system_id' => $system,
			'victim' => $victim,
			'attackers' => $attackers,
			'attacker_count' => count($attackersIn),
			'zkb' => $zkbKeep,
		),
	);
}

/**
 * One step of the reader. $seq is the next sequence to read (null: not
 * started). $get($url) returns array(httpStatus, decodedJson|null).
 *
 * Returns array('seq' => next sequence, 'kill' => R2Z2 file or null,
 *   'sleep' => milliseconds to wait before the next step, 'event' => what happened).
 * Events: start, kill, caught-up, gap, skip-ahead, error.
 */
function tp_killfeed_step($seq, $get, $errors = 0) {
	if ($seq === null) {
		list($status, $json) = $get(TP_KILLFEED_BASE . '/sequence.json');
		if ($status !== 200 || !isset($json['sequence'])) return array('seq' => null, 'kill' => null, 'sleep' => tp_killfeed_backoff($status, $errors), 'event' => 'error', 'status' => $status);
		return array('seq' => (int) $json['sequence'], 'kill' => null, 'sleep' => 0, 'event' => 'start');
	}

	list($status, $json) = $get(TP_KILLFEED_BASE . '/' . (int) $seq . '.json');
	if ($status === 200 && is_array($json)) {
		return array('seq' => $seq + 1, 'kill' => $json, 'sleep' => 100, 'event' => 'kill');
	}
	if ($status === 404) {
		// Caught up, or a hole in the numbering. The tip tells them apart:
		// if it is already past us, this number is never coming.
		list($tipStatus, $tip) = $get(TP_KILLFEED_BASE . '/sequence.json');
		if ($tipStatus === 200 && isset($tip['sequence'])) {
			$tip = (int) $tip['sequence'];
			if ($tip - $seq > TP_KILLFEED_MAX_LAG) return array('seq' => $tip, 'kill' => null, 'sleep' => 0, 'event' => 'skip-ahead');
			if ($tip > $seq) return array('seq' => $seq + 1, 'kill' => null, 'sleep' => 100, 'event' => 'gap');
		}
		return array('seq' => $seq, 'kill' => null, 'sleep' => 6000, 'event' => 'caught-up');
	}
	return array('seq' => $seq, 'kill' => null, 'sleep' => tp_killfeed_backoff($status, $errors), 'event' => 'error', 'status' => $status);
}

/** Wait after a failed request: longer each time, and long after a 403 (R2Z2 bans for an hour). */
function tp_killfeed_backoff($status, $errors) {
	if ($status === 403) return 10 * 60 * 1000;
	return (int) min(5 * 60 * 1000, 6000 * pow(2, min((int) $errors, 6)));
}

// --- Storage ---

function tp_killfeed_store(PDO $mysql, array $row) {
	$stmt = $mysql->prepare('INSERT INTO live_kills (killID, systemID, killTime, shipTypeID, value, npc, pod, onGate, attackers, data)
		VALUES (:killID, :systemID, :killTime, :shipTypeID, :value, :npc, :pod, :onGate, :attackers, :data)
		ON DUPLICATE KEY UPDATE value = VALUES(value), npc = VALUES(npc), data = VALUES(data)');
	$stmt->execute(array(
		':killID' => $row['killID'], ':systemID' => $row['systemID'], ':killTime' => $row['killTime'],
		':shipTypeID' => $row['shipTypeID'], ':value' => $row['value'], ':npc' => $row['npc'], ':pod' => $row['pod'],
		':onGate' => $row['onGate'], ':attackers' => $row['attackers'], ':data' => json_encode($row['data']),
	));
}

function tp_killfeed_save_state(PDO $mysql, $seq, $gotKill) {
	$stmt = $mysql->prepare('INSERT INTO killfeed_state (id, sequence, polledAt, lastKillAt) VALUES (1, :seq, :now, :killAt)
		ON DUPLICATE KEY UPDATE sequence = VALUES(sequence), polledAt = VALUES(polledAt), lastKillAt = IF(:gotKill, VALUES(lastKillAt), lastKillAt)');
	$now = time();
	$stmt->execute(array(':seq' => $seq, ':now' => $now, ':killAt' => $gotKill ? $now : 0, ':gotKill' => $gotKill ? 1 : 0));
}

/** array('sequence' => int|null, 'polledAt' => unix, 'lastKillAt' => unix, 'live' => bool). */
function tp_killfeed_state(PDO $mysql, $now = null) {
	$now = $now === null ? time() : $now;
	try {
		$row = $mysql->query('SELECT sequence, polledAt, lastKillAt FROM killfeed_state WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
	} catch (PDOException $e) {
		$row = false; // table not created yet
	}
	if (!$row) return array('sequence' => null, 'polledAt' => 0, 'lastKillAt' => 0, 'live' => false);
	return array(
		'sequence' => (int) $row['sequence'],
		'polledAt' => (int) $row['polledAt'],
		'lastKillAt' => (int) $row['lastKillAt'],
		'live' => $now - (int) $row['polledAt'] <= TP_KILLFEED_LIVE_SECONDS,
	);
}

function tp_killfeed_prune(PDO $mysql, $keepHours) {
	$stmt = $mysql->prepare('DELETE FROM live_kills WHERE killTime < :cutoff LIMIT 5000');
	$total = 0;
	do {
		$stmt->execute(array(':cutoff' => time() - (int) $keepHours * 3600));
		$total += $stmt->rowCount();
	} while ($stmt->rowCount() === 5000);
	return $total;
}

/** Clean list of solar system IDs, at most $max. */
function tp_killfeed_system_ids($ids, $max) {
	if (is_string($ids)) $ids = explode(',', $ids);
	if (!is_array($ids)) return array();
	$ids = array_values(array_unique(array_filter(array_map('intval', $ids), function($id) {
		return $id >= 30000000 && $id < 33000000;
	})));
	return array_slice($ids, 0, $max);
}

/** Stored rows for these systems since $since (unix), newest first, with 'data' decoded. */
function tp_killfeed_recent(PDO $mysql, array $systemIDs, $since, $limit = 500) {
	if (!$systemIDs) return array();
	$in = implode(',', array_map('intval', $systemIDs));
	$stmt = $mysql->prepare('SELECT killID, systemID, killTime, shipTypeID, value, npc, pod, onGate, attackers, data
		FROM live_kills WHERE systemID IN (' . $in . ') AND killTime >= :since ORDER BY killTime DESC, killID DESC LIMIT ' . (int) $limit);
	$stmt->execute(array(':since' => (int) $since));
	$out = array();
	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
		$r['data'] = json_decode($r['data'], true);
		$out[] = $r;
	}
	return $out;
}

/**
 * Who counts as "us" on a mask: {character: [ids], corporation: [ids], alliance: [ids]}.
 * The mask's own owner (character .1, corp .2, alliance .3, or a custom
 * mask's owner), everyone invited to a custom mask, and every character
 * tracked on the mask (alts in other corps).
 */
function tp_killfeed_mask_members(PDO $mysql, $maskID) {
	$out = array('character' => array(), 'corporation' => array(), 'alliance' => array());
	$types = array(1373 => 'character', 2 => 'corporation', 3 => 'alliance');
	$parts = explode('.', (string) $maskID);
	$id = (int) $parts[0];
	$suffix = isset($parts[1]) ? (int) $parts[1] : 0;
	$byType = array(1 => 'character', 2 => 'corporation', 3 => 'alliance');
	if ($id > 0 && isset($byType[$suffix])) $out[$byType[$suffix]][] = $id;
	try {
		$stmt = $mysql->prepare('SELECT ownerID, ownerType FROM masks WHERE maskID = :m');
		$stmt->execute(array(':m' => $maskID));
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($types[(int) $r['ownerType']])) $out[$types[(int) $r['ownerType']]][] = (int) $r['ownerID'];
		$stmt = $mysql->prepare('SELECT eveID, eveType FROM `groups` WHERE maskID = :m');
		$stmt->execute(array(':m' => $maskID));
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($types[(int) $r['eveType']])) $out[$types[(int) $r['eveType']]][] = (int) $r['eveID'];
		$stmt = $mysql->prepare('SELECT characterID FROM tracking WHERE maskID = :m');
		$stmt->execute(array(':m' => $maskID));
		foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $c) $out['character'][] = (int) $c;
	} catch (PDOException $e) {
		// Missing tables on an old install: the mask's own owner is still known.
	}
	foreach ($out as $k => $ids) $out[$k] = array_values(array_unique(array_filter($ids)));
	return $out;
}

/** Whether any attacker on a stored kill is one of the mask's members (tp_killfeed_mask_members). */
function tp_killfeed_ours(array $attackers, array $members) {
	$sets = array();
	foreach (array('character', 'corporation', 'alliance') as $k) $sets[$k] = array_flip(isset($members[$k]) ? $members[$k] : array());
	foreach ($attackers as $a) {
		if (!is_array($a)) continue;
		if (!empty($a['character_id']) && isset($sets['character'][(int) $a['character_id']])) return true;
		if (!empty($a['corporation_id']) && isset($sets['corporation'][(int) $a['corporation_id']])) return true;
		if (!empty($a['alliance_id']) && isset($sets['alliance'][(int) $a['alliance_id']])) return true;
	}
	return false;
}

/** What the browser needs to draw and announce one kill. $members: the mask's (for "ours"), or null. */
function tp_killfeed_public(array $r, $members = null) {
	$d = is_array($r['data']) ? $r['data'] : array();
	$v = isset($d['victim']) ? $d['victim'] : array();
	return array(
		'id' => (int) $r['killID'],
		'systemID' => (int) $r['systemID'],
		'time' => (int) $r['killTime'],
		'shipTypeID' => (int) $r['shipTypeID'],
		'value' => round((float) $r['value']),
		'npc' => (bool) $r['npc'],
		'pod' => (bool) $r['pod'],
		'onGate' => (bool) $r['onGate'],
		'attackers' => (int) $r['attackers'],
		'solo' => !empty($d['zkb']['solo']),
		'ours' => $members !== null && tp_killfeed_ours(isset($d['attackers']) && is_array($d['attackers']) ? $d['attackers'] : array(), $members),
		'victim' => array(
			'characterID' => isset($v['character_id']) ? $v['character_id'] : null,
			'corporationID' => isset($v['corporation_id']) ? $v['corporation_id'] : null,
			'allianceID' => isset($v['alliance_id']) ? $v['alliance_id'] : null,
		),
	);
}

/**
 * Camp/gank verdicts for these systems from the last hour of stored kills,
 * read the same way the zKillboard scan reads them (tp_route_classify_kills).
 * Every system asked about gets a verdict; one with no kills is 'quiet'.
 * $typeGroups: callable(typeIDs) -> typeID => group name.
 */
function tp_killfeed_verdicts(PDO $mysql, array $systemIDs, $now, $typeGroups) {
	$bySystem = array();
	foreach ($systemIDs as $id) $bySystem[(int) $id] = array();
	foreach (tp_killfeed_recent($mysql, $systemIDs, $now - 3600, 2000) as $r) {
		if (is_array($r['data'])) $bySystem[(int) $r['systemID']][] = $r['data'];
	}
	$types = array();
	foreach ($bySystem as $kills) foreach (tp_route_kill_type_ids($kills) as $t) $types[$t] = true;
	$groups = $types ? call_user_func($typeGroups, array_keys($types)) : array();
	$out = array();
	foreach ($bySystem as $id => $kills) {
		$v = tp_route_classify_kills($kills, $groups, $now);
		$v['source'] = 'live';
		$out[$id] = $v;
	}
	return $out;
}
