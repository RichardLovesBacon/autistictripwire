<?php
// What a tracked character's current ship has fitted, for wormhole mass
// (app/js/rolling.js). ESI has no "current fit" endpoint: the fitted modules
// are in the character's assets, located in the ship's item ID with a slot
// flag. Assets are cached by ESI for up to an hour, so a fit can lag a refit,
// and ESI never says whether a module is active, so hot or cold stays manual.
//
// Needs esi-assets.read_assets.v1, opt-in (ENABLE_ASSET_SCOPE) like the
// structure and fleet scopes. Module types come from ESI /universe/types/
// (group and the massAddition dogma attribute), cached 30 days.

require_once(__DIR__ . '/thirdparty.inc.php');
require_once(__DIR__ . '/structures.inc.php'); // tp_struct_esi_get, tp_struct_token_scopes, tp_struct_access_token

if (!defined('TP_FIT_SCOPE')) define('TP_FIT_SCOPE', 'esi-assets.read_assets.v1');
if (!defined('TP_FIT_PROP_GROUP')) define('TP_FIT_PROP_GROUP', 46);     // Propulsion Module
if (!defined('TP_FIT_ENTANGLER_GROUP')) define('TP_FIT_ENTANGLER_GROUP', 2008); // Mass Entanglers (Zero-Point Mass Entangler, HICs)
if (!defined('TP_FIT_MASS_ADDITION')) define('TP_FIT_MASS_ADDITION', 796); // dogma attribute massAddition (kg)
if (!defined('TP_FIT_MAX_PAGES')) define('TP_FIT_MAX_PAGES', 50);
if (!defined('TP_FIT_MIN_TTL')) define('TP_FIT_MIN_TTL', 300);

/** Is this asset location flag a fitting slot? */
function tp_fit_is_slot($flag) {
	return (bool) preg_match('/^(HiSlot|MedSlot|LoSlot|RigSlot|SubSystemSlot)\d$/', (string) $flag);
}

/** Type IDs fitted to one ship, from a character's asset list. */
function tp_fit_fitted(array $assets, $shipItemID) {
	$out = array();
	foreach ($assets as $a) {
		if (!isset($a['location_id'], $a['type_id'], $a['location_flag'])) continue;
		if ((string) $a['location_id'] !== (string) $shipItemID) continue;
		if (!tp_fit_is_slot($a['location_flag'])) continue;
		$out[] = (int) $a['type_id'];
	}
	return $out;
}

/** A dogma attribute value from an ESI type, or null. */
function tp_fit_attribute(array $type, $attributeID) {
	foreach (isset($type['dogma_attributes']) && is_array($type['dogma_attributes']) ? $type['dogma_attributes'] : array() as $d) {
		if (isset($d['attribute_id']) && (int) $d['attribute_id'] === (int) $attributeID) return (float) $d['value'];
	}
	return null;
}

/**
 * What the fit means for jump mass. $types: typeID => ESI type (name,
 * group_id, dogma_attributes). Returns prop: the heaviest prop mod (name,
 * mass in kg) or null, higgs: the Higgs Anchor rig's name or null, and
 * entanglers: how many Zero-Point Mass Entanglers are fitted (threading HICs).
 */
function tp_fit_classify(array $typeIDs, array $types) {
	$prop = null; $higgs = null; $entanglers = 0;
	foreach ($typeIDs as $t) {
		if (!isset($types[$t]) || !is_array($types[$t])) continue;
		$type = $types[$t];
		$name = isset($type['name']) ? (string) $type['name'] : ('Type ' . $t);
		if (isset($type['group_id']) && (int) $type['group_id'] === TP_FIT_PROP_GROUP) {
			$mass = tp_fit_attribute($type, TP_FIT_MASS_ADDITION);
			if ($mass !== null && ($prop === null || $mass > $prop['mass'])) $prop = array('name' => $name, 'mass' => $mass, 'typeID' => (int) $t);
		}
		if (stripos($name, 'Higgs Anchor') !== false) $higgs = $name;
		if (isset($type['group_id']) && (int) $type['group_id'] === TP_FIT_ENTANGLER_GROUP) $entanglers++;
	}
	return array('prop' => $prop, 'higgs' => $higgs, 'entanglers' => $entanglers);
}

/** Seconds until an ESI response expires, from its headers (at least TP_FIT_MIN_TTL). */
function tp_fit_ttl(array $headers) {
	$exp = isset($headers['expires']) ? strtotime($headers['expires']) : false;
	return max(TP_FIT_MIN_TTL, $exp ? $exp - time() : 3600);
}

/**
 * A character's assets, cached until ESI's own expiry. Returns
 * array(assets, readAt (unix, when ESI last built the data), error).
 */
function tp_fit_assets($characterID, $token) {
	$file = tp_cache_dir() . '/fit-assets-' . (int) $characterID . '.json';
	$stub = isset($GLOBALS['tp_struct_esi_stub']);
	if (!$stub && is_file($file)) {
		$c = json_decode((string) file_get_contents($file), true);
		if (is_array($c) && isset($c['until']) && $c['until'] > time()) return array('assets' => $c['assets'], 'readAt' => $c['readAt'], 'error' => null);
	}
	$assets = array(); $pages = 1; $headers = array();
	for ($p = 1; $p <= $pages && $p <= TP_FIT_MAX_PAGES; $p++) {
		$r = tp_struct_esi_get('/characters/' . (int) $characterID . '/assets/?page=' . $p, $token);
		if ($r['status'] !== 200 || !is_array($r['json'])) {
			return array('assets' => null, 'readAt' => null, 'error' => $r['status'] === 403 ? 'no_scope' : ($r['error'] ?: 'HTTP ' . $r['status']));
		}
		if ($p === 1) {
			$headers = $r['headers'];
			$pages = isset($headers['x-pages']) ? max(1, (int) $headers['x-pages']) : 1;
		}
		foreach ($r['json'] as $a) $assets[] = array(
			'location_id' => isset($a['location_id']) ? $a['location_id'] : null,
			'location_flag' => isset($a['location_flag']) ? $a['location_flag'] : null,
			'type_id' => isset($a['type_id']) ? $a['type_id'] : null,
		);
	}
	$readAt = isset($headers['last-modified']) ? strtotime($headers['last-modified']) : time();
	if (!$stub) @file_put_contents($file, json_encode(array('until' => time() + tp_fit_ttl($headers), 'readAt' => $readAt, 'assets' => $assets)), LOCK_EX);
	return array('assets' => $assets, 'readAt' => $readAt, 'error' => null);
}

/** ESI type data for module type IDs, cached 30 days. typeID => type. */
function tp_fit_types(array $typeIDs) {
	if (isset($GLOBALS['tp_fit_types_stub'])) return call_user_func($GLOBALS['tp_fit_types_stub'], $typeIDs); // tests
	$urls = array();
	foreach (array_unique(array_map('intval', $typeIDs)) as $t) if ($t > 0) $urls[$t] = 'https://esi.evetech.net/universe/types/' . $t . '/';
	$got = tp_http_many(array_values($urls), 30 * 86400, array('X-Compatibility-Date: ' . TP_ESI_COMPAT_DATE));
	$out = array();
	foreach ($urls as $t => $u) if (!empty($got[$u])) $out[$t] = $got[$u];
	return $out;
}

/**
 * The fits of the user's characters' current ships. $ships: characterID =>
 * ship item ID (from the client's ESI ship poll). Only the user's own
 * characters are read. Returns characterID => status (ok, no_scope,
 * not_found, error), prop, higgs, readAt.
 */
function tp_fit_for_user(PDO $db, $userID, array $ships) {
	$stmt = $db->prepare('SELECT characterID, characterName, accessToken, refreshToken, tokenExpire FROM esi WHERE userID = :u');
	$stmt->execute(array(':u' => $userID));
	$out = array();
	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$cid = (int) $row['characterID'];
		if (!isset($ships[$cid]) || !$ships[$cid]) continue;
		$why = '';
		$token = tp_struct_access_token($db, $row, $why);
		if (!$token) { $out[$cid] = array('status' => 'error', 'message' => $why); continue; }
		if (!in_array(TP_FIT_SCOPE, tp_struct_token_scopes($token), true)) {
			$out[$cid] = array('status' => 'no_scope', 'message' => 'No assets scope; remove and re-add the character');
			continue;
		}
		$out[$cid] = tp_fit_character($cid, $token, $ships[$cid]);
	}
	return $out;
}

/** One character's fit for one ship. */
function tp_fit_character($characterID, $token, $shipItemID) {
	$a = tp_fit_assets($characterID, $token);
	if ($a['error'] === 'no_scope') return array('status' => 'no_scope', 'message' => 'No assets scope; remove and re-add the character');
	if ($a['error']) return array('status' => 'error', 'message' => 'ESI assets: ' . $a['error']);
	$fitted = tp_fit_fitted($a['assets'], $shipItemID);
	if (!$fitted) {
		return array('status' => 'not_found', 'shipID' => (string) $shipItemID, 'readAt' => $a['readAt'],
			'message' => 'This ship has no fitted modules in ESI assets yet (they can be up to an hour old)');
	}
	$fit = tp_fit_classify($fitted, tp_fit_types($fitted));
	return array('status' => 'ok', 'shipID' => (string) $shipItemID, 'readAt' => $a['readAt'], 'prop' => $fit['prop'], 'higgs' => $fit['higgs'], 'entanglers' => $fit['entanglers']);
}

/**
 * Share the user's fit reads with the mask they have open (table
 * character_fits), so fleet members on other accounts see them. Only
 * reads that say something about the ship (ok, not_found) are kept.
 */
function tp_fit_share(PDO $db, $maskID, array $chars) {
	if ($maskID === null || $maskID === '') return;
	$stmt = $db->prepare('INSERT INTO character_fits (maskID, characterID, shipID, status, propName, propMass, higgs, entanglers, readAt, updatedAt)
		VALUES (:m, :c, :s, :st, :pn, :pm, :h, :e, :r, :u)
		ON DUPLICATE KEY UPDATE shipID = :s, status = :st, propName = :pn, propMass = :pm, higgs = :h, entanglers = :e, readAt = :r, updatedAt = :u');
	foreach ($chars as $cid => $f) {
		if (!is_array($f) || !isset($f['status'], $f['shipID']) || !in_array($f['status'], array('ok', 'not_found'), true)) continue;
		$prop = isset($f['prop']) && is_array($f['prop']) ? $f['prop'] : null;
		$stmt->execute(array(':m' => $maskID, ':c' => (int) $cid, ':s' => (string) $f['shipID'], ':st' => $f['status'],
			':pn' => $prop ? mb_substr((string) $prop['name'], 0, 100) : null, ':pm' => $prop ? (int) $prop['mass'] : null,
			':h' => isset($f['higgs']) && $f['higgs'] !== null ? mb_substr((string) $f['higgs'], 0, 100) : null,
			':e' => isset($f['entanglers']) ? (int) $f['entanglers'] : null,
			':r' => isset($f['readAt']) ? (int) $f['readAt'] : null, ':u' => time()));
	}
}
