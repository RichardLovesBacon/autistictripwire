<?php
// The universe data in public/js/combine.js (systems, regions, factions, the
// stargate map and ship masses), rebuilt from CCP's Static Data Export over
// HTTP (sde.evetech.net) instead of a MySQL dump. sde.cron.php runs it once a
// day: it downloads only the tables that changed (ETag / If-None-Match) and
// rewrites combine.js only when the result differs. Wormhole types, effects
// and statics still come from tools/*.json and the current combine.js.
//
// Tables used, each one JSON object per line, gzip on the wire:
//   mapSolarSystems, mapConstellations, mapRegions, mapStargates,
//   mapSecondarySuns (wormhole effects), factions, groups, types.

if (!defined('TP_SDE_BASE')) define('TP_SDE_BASE', 'https://sde.evetech.net/tranquility/latest/');
if (!defined('TP_SDE_TABLES')) define('TP_SDE_TABLES', 'mapSolarSystems,mapConstellations,mapRegions,mapStargates,mapSecondarySuns,factions,groups,types');
if (!defined('TP_SDE_SHIP_CATEGORY')) define('TP_SDE_SHIP_CATEGORY', 6);

function tp_sde_dir() {
	$dir = dirname(__FILE__) . '/cache/sde';
	if (!is_dir($dir)) @mkdir($dir, 0775, true);
	return $dir;
}

/** Each row of a JSONL file (plain or gzip), as an array. Lines that aren't JSON objects are skipped. */
function tp_sde_rows($file) {
	$h = @gzopen($file, 'rb');
	if (!$h) return;
	while (($line = gzgets($h)) !== false) {
		$line = trim($line);
		if ($line === '') continue;
		$row = json_decode($line, true);
		if (is_array($row)) yield $row;
	}
	gzclose($h);
}

/**
 * The rows of a table with each row's own ID in _key. CCP's JSONL used to
 * key every row by _key; the current export names it (typeID, groupID,
 * solarSystemID...), so take whichever the row has.
 */
function tp_sde_keyed($file, $idField) {
	foreach (tp_sde_rows($file) as $r) {
		if (!isset($r['_key']) && isset($r[$idField])) $r['_key'] = $r[$idField];
		yield $r;
	}
}

/** The English name of a row, whichever shape it has. */
function tp_sde_name($row) {
	if (!isset($row['name'])) return null;
	if (is_array($row['name'])) return isset($row['name']['en']) ? (string) $row['name']['en'] : null;
	return (string) $row['name'];
}

/**
 * Build the SDE-derived parts of appData from a directory of table files
 * (<table>.jsonl.gz or <table>.jsonl). Returns array of systems, regions,
 * factions, map and mass, or a string saying what is missing.
 */
function tp_sde_build($dir) {
	$file = function($t) use ($dir) {
		foreach (array($t . '.jsonl.gz', $t . '.jsonl') as $f) if (is_file($dir . '/' . $f)) return $dir . '/' . $f;
		return null;
	};
	foreach (explode(',', TP_SDE_TABLES) as $t) if (!$file($t)) return 'missing table ' . $t;

	// Wormhole class: the system's own, else its constellation's, else its region's.
	// Faction the same way: the current export puts it on the constellation or region only.
	$regionClass = $regions = $regionFaction = $constFaction = array();
	foreach (tp_sde_keyed($file('mapRegions'), 'regionID') as $r) {
		if (!isset($r['_key'])) continue;
		$regions[(int) $r['_key']] = array('name' => tp_sde_name($r));
		if (isset($r['wormholeClassID'])) $regionClass[(int) $r['_key']] = (int) $r['wormholeClassID'];
		if (!empty($r['factionID'])) $regionFaction[(int) $r['_key']] = (int) $r['factionID'];
	}
	$constClass = array();
	foreach (tp_sde_keyed($file('mapConstellations'), 'constellationID') as $r) {
		if (isset($r['_key'], $r['wormholeClassID'])) $constClass[(int) $r['_key']] = (int) $r['wormholeClassID'];
		if (isset($r['_key']) && !empty($r['factionID'])) $constFaction[(int) $r['_key']] = (int) $r['factionID'];
	}

	// Secondary suns are the wormhole effects; their type names come from the types table below.
	$sunType = array();
	foreach (tp_sde_rows($file('mapSecondarySuns')) as $r) {
		if (isset($r['solarSystemID'], $r['typeID'])) $sunType[(int) $r['solarSystemID']] = (int) $r['typeID'];
	}

	$shipGroups = array();
	foreach (tp_sde_keyed($file('groups'), 'groupID') as $r) {
		if (isset($r['_key'], $r['categoryID']) && (int) $r['categoryID'] === TP_SDE_SHIP_CATEGORY) $shipGroups[(int) $r['_key']] = true;
	}
	$wantNames = array_flip($sunType);
	$typeNames = $mass = array();
	foreach (tp_sde_keyed($file('types'), 'typeID') as $r) {
		if (!isset($r['_key'])) continue;
		$id = (int) $r['_key'];
		if (isset($wantNames[$id])) $typeNames[$id] = tp_sde_name($r);
		if (isset($r['groupID']) && isset($shipGroups[(int) $r['groupID']])) {
			$m = isset($r['mass']) ? (float) $r['mass'] : null;
			$mass[$id] = array('typeName' => tp_sde_name($r), 'mass' => $m !== null && $m == floor($m) && $m < PHP_INT_MAX ? (int) $m : $m, 'groupID' => (int) $r['groupID']);
		}
	}
	ksort($mass);

	$systems = array();
	foreach (tp_sde_keyed($file('mapSolarSystems'), 'solarSystemID') as $r) {
		if (!isset($r['_key'], $r['regionID'])) continue;
		$id = (int) $r['_key'];
		$regionID = (int) $r['regionID'];
		$constID = isset($r['constellationID']) ? (int) $r['constellationID'] : null;
		$s = array(
			'name' => tp_sde_name($r),
			'security' => isset($r['securityStatus']) ? round((float) $r['securityStatus'], 6) : 0,
			'constellationID' => $constID,
			'regionID' => $regionID,
		);
		if (!empty($r['factionID'])) $s['factionID'] = (int) $r['factionID'];
		elseif (isset($constFaction[$constID])) $s['factionID'] = $constFaction[$constID];
		elseif (isset($regionFaction[$regionID])) $s['factionID'] = $regionFaction[$regionID];
		if ($regionID > 11000000) {
			$class = isset($r['wormholeClassID']) ? (int) $r['wormholeClassID']
				: (isset($constClass[$constID]) ? $constClass[$constID] : (isset($regionClass[$regionID]) ? $regionClass[$regionID] : null));
			if ($class !== null) $s['class'] = $class;
			if (isset($sunType[$id]) && !empty($typeNames[$sunType[$id]])) $s['effect'] = $typeNames[$sunType[$id]];
		}
		$systems[$id] = $s;
	}
	ksort($systems);

	// Stargate map, keyed by systemID - 30000000 as the route finder expects.
	$gateSystem = $jumps = array();
	$gates = array();
	foreach (tp_sde_keyed($file('mapStargates'), 'stargateID') as $r) {
		if (!isset($r['_key'], $r['solarSystemID'])) continue;
		$gateSystem[(int) $r['_key']] = (int) $r['solarSystemID'];
		if (isset($r['destination']['solarSystemID'])) $gates[] = array((int) $r['solarSystemID'], (int) $r['destination']['solarSystemID']);
		elseif (isset($r['destination']['stargateID'])) $gates[] = array((int) $r['solarSystemID'], -(int) $r['destination']['stargateID']);
	}
	foreach ($gates as $g) {
		$to = $g[1] < 0 ? (isset($gateSystem[-$g[1]]) ? $gateSystem[-$g[1]] : null) : $g[1];
		if (!$to || $to === $g[0]) continue;
		$jumps[(string) ($g[0] - 30000000)][(string) ($to - 30000000)] = 0;
	}
	ksort($jumps, SORT_NUMERIC);
	foreach ($jumps as &$j) ksort($j, SORT_NUMERIC);
	unset($j);

	$factions = array();
	foreach (tp_sde_keyed($file('factions'), 'factionID') as $r) {
		if (isset($r['_key'])) $factions[(int) $r['_key']] = array('name' => tp_sde_name($r));
	}
	ksort($regions);
	ksort($factions);

	return array('systems' => $systems, 'regions' => $regions, 'factions' => $factions, 'map' => array('shortest' => $jumps), 'mass' => $mass);
}

/** Refuse a build that looks broken, so a bad download never replaces working data. Returns null or the reason. */
function tp_sde_sane(array $b, $min = array('systems' => 8000, 'regions' => 100, 'factions' => 20, 'jumps' => 5000, 'mass' => 300)) {
	if (count($b['systems']) < $min['systems']) return 'only ' . count($b['systems']) . ' systems';
	if (count($b['regions']) < $min['regions']) return 'only ' . count($b['regions']) . ' regions';
	if (count($b['factions']) < $min['factions']) return 'only ' . count($b['factions']) . ' factions';
	if (count($b['map']['shortest']) < $min['jumps']) return 'only ' . count($b['map']['shortest']) . ' systems with gates';
	if (count($b['mass']) < $min['mass']) return 'only ' . count($b['mass']) . ' ships';
	foreach ($b['systems'] as $id => $s) if ($s['name'] === null || $s['name'] === '') return 'system ' . $id . ' has no name';
	return null;
}

/** Parse "var appData = {...}" into an array, or null. */
function tp_sde_read_appdata($js) {
	$i = strpos($js, '{');
	if ($i === false) return null;
	$data = json_decode(rtrim(substr($js, $i), " \t\r\n;"), true);
	return is_array($data) ? $data : null;
}

/**
 * Merge a build into the current appData: the SDE parts are replaced, every
 * other key (wormholes, effects, anything added later) is kept in place, and
 * statics come from tools/statics.json, else what the system had before.
 */
function tp_sde_merge(array $current, array $build, array $statics) {
	$old = isset($current['systems']) ? $current['systems'] : array();
	foreach ($build['systems'] as $id => &$s) {
		if ($s['regionID'] <= 11000000) continue;
		if (isset($statics[$s['name']])) $s['statics'] = $statics[$s['name']];
		elseif (isset($old[$id]['statics'])) $s['statics'] = $old[$id]['statics'];
	}
	unset($s);
	$out = $current;
	foreach (array('systems', 'regions', 'factions', 'map', 'mass') as $k) $out[$k] = $build[$k];
	return $out;
}

/**
 * Write the bundle. The file is rewritten in place when it is writable, which
 * keeps its owner (the hosted compose file hands just this file to www-data,
 * not the folder, so git on the host can still update public/js); otherwise
 * a temporary file is renamed over it, which needs the folder to be writable.
 */
function tp_sde_write($target, $js) {
	if (is_file($target) && is_writable($target)) {
		$h = @fopen($target, 'c');
		if (!$h) return false;
		flock($h, LOCK_EX);
		$ok = ftruncate($h, 0) && fwrite($h, $js) === strlen($js) && fflush($h);
		flock($h, LOCK_UN);
		fclose($h);
		return $ok;
	}
	$tmp = $target . '.tmp';
	if (@file_put_contents($tmp, $js) === false || !@rename($tmp, $target)) { @unlink($tmp); return false; }
	return true;
}

function tp_sde_js(array $appData) {
	return 'var appData = ' . json_encode($appData, JSON_PRETTY_PRINT);
}

/** What changed between two appData arrays, in words, for the log. */
function tp_sde_diff(array $a, array $b) {
	$out = array();
	foreach (array('systems', 'regions', 'factions', 'mass') as $k) {
		$x = isset($a[$k]) ? $a[$k] : array();
		$y = isset($b[$k]) ? $b[$k] : array();
		$added = count(array_diff_key($y, $x));
		$removed = count(array_diff_key($x, $y));
		$changed = 0;
		foreach (array_intersect_key($y, $x) as $id => $v) if ($v != $x[$id]) $changed++;
		if ($added || $removed || $changed) $out[] = $k . ' +' . $added . ' -' . $removed . ' ~' . $changed;
	}
	if ((isset($a['map']) ? $a['map'] : null) != $b['map']) $out[] = 'stargate map changed';
	return $out;
}

/**
 * Download one table into $dir as <table>.jsonl.gz, unless the server says it
 * hasn't changed since the ETag saved last time. Returns 'changed',
 * 'unchanged' or an error string.
 */
function tp_sde_fetch($table, $dir, $base = TP_SDE_BASE) {
	$dest = $dir . '/' . $table . '.jsonl.gz';
	$etagFile = $dest . '.etag';
	$etag = is_file($dest) && is_file($etagFile) ? trim((string) file_get_contents($etagFile)) : '';
	$tmp = $dest . '.part';
	$fh = fopen($tmp, 'wb');
	if (!$fh) return 'cannot write ' . $tmp;
	$newEtag = '';
	$curl = curl_init(rtrim($base, '/') . '/' . $table . '.jsonl');
	$headers = array('Accept-Encoding: gzip');
	if ($etag !== '') $headers[] = 'If-None-Match: ' . $etag;
	curl_setopt_array($curl, array(
		CURLOPT_FILE => $fh,
		CURLOPT_USERAGENT => function_exists('tp_user_agent') ? tp_user_agent() : 'Tripwire',
		CURLOPT_HTTPHEADER => $headers,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS => 5,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT => 600,
		CURLOPT_HEADERFUNCTION => function($c, $line) use (&$newEtag) {
			if (stripos($line, 'etag:') === 0) $newEtag = trim(substr($line, 5));
			return strlen($line);
		},
	));
	$ok = curl_exec($curl);
	$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
	$err = curl_error($curl);
	fclose($fh);
	if ($ok && $status === 304) { @unlink($tmp); return 'unchanged'; }
	if (!$ok || $status !== 200) { @unlink($tmp); return $table . ': ' . ($err ?: 'HTTP ' . $status); }
	// The body is stored as it came; gzopen reads gzip and plain text alike.
	if (!@rename($tmp, $dest)) { @unlink($tmp); return 'cannot write ' . $dest; }
	if ($newEtag !== '') @file_put_contents($etagFile, $newEtag); else @unlink($etagFile);
	return 'changed';
}
