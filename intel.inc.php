<?php
// Paste-to-intel: turn text copied from EVE (Local member list, an overview,
// a fleet window, a chat line) into pilots and the ships they were seen in.
//
// Overview columns are whatever the player configured, so nothing here relies
// on column order. Every tab-separated cell of every line is a candidate name;
// one ESI /universe/ids call says which cells are characters and which are
// item types, and each line's character is paired with its ship.

if (!defined('TP_INTEL_MAX_PILOTS')) define('TP_INTEL_MAX_PILOTS', 100);

/**
 * Split pasted text into lines of candidate names.
 * Returns list of array('raw' => line, 'cells' => [candidate, ...]).
 */
function tp_intel_lines($text) {
	$out = array();
	foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
		$line = trim($line);
		if ($line === '') continue;
		$cells = array();
		foreach (explode("\t", $line) as $cell) {
			foreach (tp_intel_cell_candidates($cell) as $c) $cells[] = $c;
		}
		$cells = array_values(array_unique($cells));
		if ($cells) $out[] = array('raw' => $line, 'cells' => $cells);
	}
	return $out;
}

/**
 * Names a single cell could be. "Pilot Name [TICK] <ALLY>" also yields
 * "Pilot Name"; "Rifter (Some ship name)" also yields "Rifter".
 */
function tp_intel_cell_candidates($cell) {
	$cell = trim(preg_replace('/\s+/u', ' ', (string) $cell));
	// Distances, numbers, ISK, percentages are never names.
	if ($cell === '' || preg_match('/^[-+]?[\d.,\s]+\s*(m|km|au|isk|%|m\/s)?$/iu', $cell)) return array();
	$out = array($cell);
	$stripped = trim(preg_replace('/\s*(\[[^\]]*\]|<[^>]*>|\([^)]*\))\s*/u', ' ', $cell));
	$stripped = trim(preg_replace('/\s+/u', ' ', $stripped));
	if ($stripped !== '' && $stripped !== $cell) $out[] = $stripped;
	return array_values(array_filter($out, function($c) {
		$len = mb_strlen($c);
		return $len >= 3 && $len <= 100;
	}));
}

/**
 * Pair characters with ships using a resolved-names map shaped like
 * tp_esi_ids() returns. Returns list of
 * array('id', 'name', 'ships' => [array('id', 'name')], 'lines' => n).
 */
function tp_intel_pilots(array $lines, array $resolved, $max = TP_INTEL_MAX_PILOTS) {
	$chars = isset($resolved['characters']) ? $resolved['characters'] : array();
	$types = isset($resolved['inventory_types']) ? $resolved['inventory_types'] : array();
	$pilots = array();
	foreach ($lines as $line) {
		$charHits = array();
		$typeHits = array();
		$both = array();
		foreach ($line['cells'] as $cell) {
			$k = mb_strtolower($cell);
			$isChar = isset($chars[$k]);
			$isType = isset($types[$k]);
			if ($isChar && $isType) $both[] = $k;
			elseif ($isChar) $charHits[] = $k;
			elseif ($isType) $typeHits[] = $k;
		}
		// A cell that is both a pilot and an item name: a pilot when it stands
		// alone or nothing else on the line is one, otherwise the ship.
		foreach ($both as $k) {
			if (!$charHits) $charHits[] = $k; else $typeHits[] = $k;
		}
		if (!$charHits) continue;
		// "Name [TICK]" and "Name" both resolve to the same pilot; keep one.
		$lineChars = array();
		foreach ($charHits as $k) $lineChars[$chars[$k]['id']] = $chars[$k];
		// Only pair a ship when the line names exactly one pilot.
		$ship = count($lineChars) === 1 && $typeHits ? $types[$typeHits[0]] : null;
		foreach ($lineChars as $c) {
			if (!isset($pilots[$c['id']])) {
				if (count($pilots) >= $max) continue;
				$pilots[$c['id']] = array('id' => $c['id'], 'name' => $c['name'], 'ships' => array(), 'lines' => 0);
			}
			$pilots[$c['id']]['lines']++;
			if ($ship) $pilots[$c['id']]['ships'][$ship['id']] = array('id' => $ship['id'], 'name' => $ship['name']);
		}
	}
	foreach ($pilots as &$p) $p['ships'] = array_values($p['ships']);
	unset($p);
	return array_values($pilots);
}

/**
 * The parts of a zKillboard /api/stats/characterID/ answer the intel table
 * shows. A pilot zKillboard has never seen comes back as an empty record.
 */
function tp_intel_summarise_stats($stats) {
	$s = is_array($stats) ? $stats : array();
	$num = function($k) use ($s) { return isset($s[$k]) && is_numeric($s[$k]) ? $s[$k] + 0 : 0; };
	$topShips = array();
	if (isset($s['topLists']) && is_array($s['topLists'])) {
		foreach ($s['topLists'] as $list) {
			if (!isset($list['type']) || $list['type'] !== 'shipType' || empty($list['values'])) continue;
			foreach (array_slice($list['values'], 0, 5) as $v) {
				if (!isset($v['shipTypeID'])) continue;
				$topShips[] = array('id' => (int) $v['shipTypeID'], 'name' => isset($v['shipName']) ? $v['shipName'] : '', 'kills' => isset($v['kills']) ? (int) $v['kills'] : 0);
			}
			break;
		}
	}
	$recent = 0;
	if (isset($s['activepvp']['kills']['count'])) $recent = (int) $s['activepvp']['kills']['count'];
	$lastMonth = null;
	if (isset($s['months']) && is_array($s['months']) && $s['months']) {
		$keys = array_keys($s['months']);
		rsort($keys);
		$m = $s['months'][$keys[0]];
		if (isset($m['year'], $m['month'])) $lastMonth = sprintf('%04d-%02d', $m['year'], $m['month']);
	}
	return array(
		'known' => $num('shipsDestroyed') + $num('shipsLost') > 0,
		'kills' => (int) $num('shipsDestroyed'),
		'losses' => (int) $num('shipsLost'),
		'iskDestroyed' => (float) $num('iskDestroyed'),
		'iskLost' => (float) $num('iskLost'),
		'solo' => (int) $num('soloKills'),
		'danger' => (int) $num('dangerRatio'),
		'gang' => (int) $num('gangRatio'),
		'recentKills' => $recent,
		'lastActiveMonth' => $lastMonth,
		'topShips' => $topShips,
		'secStatus' => isset($s['info']['secStatus']) ? round((float) $s['info']['secStatus'], 1) : null,
	);
}
