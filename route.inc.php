<?php
// Server side of the Route panel (app/js/route-planner.js, public/route_api.php).
//
// The planner itself runs in the browser, where the gate map, the mask's
// wormholes and EVE-Scout's Thera/Turnur holes already are. The server does
// the three things that need a third party:
//   - activity: ESI's ship and pod kills per system in the last hour, the
//     whole map in one call;
//   - scan: a zKillboard look at the few hottest systems on a route, read for
//     the shape of a gate camp (kills on a gate, smartbombs, interdictors) or
//     a highsec gank (CONCORD on the mail);
//   - cargo: what a pasted cargo hold is worth at each trade hub, with blue
//     and red loot set aside for their NPC buyers.

require_once(__DIR__ . '/appraisal.inc.php');

// Loot bought by NPC orders at fixed prices, never sold on the market.
// Prices are what the NPC buy orders pay per unit.
function tp_route_npc_loot() {
	return array(
		'blue' => array(
			'neural network analyzer' => 200000,
			'sleeper data library' => 500000,
			'ancient coordinates database' => 1500000,
			'sleeper drone ai nexus' => 5000000,
		),
		'red' => array(
			'triglavian survey database' => 100000,
		),
	);
}

// The hubs a "sell" route can end at, with their solar systems.
function tp_route_hub_systems() {
	return array('jita' => 30000142, 'amarr' => 30002187, 'dodixie' => 30002659, 'rens' => 30002510, 'hek' => 30002053);
}

/**
 * Split matched items (typeID => id, name, qty) into blue loot, red loot and
 * goods for the market. Returns array('blue' => [...], 'red' => [...], 'market' => [...])
 * where blue/red are array('items' => [...], 'value' => isk).
 */
function tp_route_split_cargo(array $items) {
	$npc = tp_route_npc_loot();
	$out = array(
		'blue' => array('items' => array(), 'value' => 0.0),
		'red' => array('items' => array(), 'value' => 0.0),
		'market' => array(),
	);
	foreach ($items as $id => $it) {
		$key = mb_strtolower($it['name']);
		$kind = isset($npc['blue'][$key]) ? 'blue' : (isset($npc['red'][$key]) ? 'red' : null);
		if ($kind === null) { $out['market'][$id] = $it; continue; }
		$each = $npc[$kind][$key];
		$out[$kind]['items'][] = array('id' => (int) $id, 'name' => $it['name'], 'qty' => (int) $it['qty'], 'each' => $each, 'total' => $each * (int) $it['qty']);
		$out[$kind]['value'] += $each * (int) $it['qty'];
	}
	return $out;
}

// --- Route danger from zKillboard ---

// ESI IDs for the things that mark a camp or a gank.
define('TP_ROUTE_CONCORD_CORP', 1000125);
function tp_route_is_capsule($typeID) { return in_array((int) $typeID, array(670, 33328), true); }
function tp_route_is_stargate_location($locationID) { return $locationID >= 50000000 && $locationID < 60000000; }

/**
 * Read one system's recent kills for the shape of a camp or a gank.
 *
 * $kills are ESI killmails with a zkb block (zKillboard's own shape, or an ESI
 * killmail we fetched with zKillboard's hash). $typeGroups maps type IDs to
 * their ESI group name ("Smart Bomb", "Interdictor", ...). $now is a unix time.
 *
 * Returns array('verdict' => smartbomb|gatecamp|gank|pvp|quiet, 'label' => text,
 *   'score' => jumps of detour worth taking to avoid it, 'kills' => n, 'gateKills' => n,
 *   'pods' => n, 'latest' => unix|null, 'attackers' => most attackers on one kill)
 */
function tp_route_classify_kills(array $kills, array $typeGroups, $now) {
	$n = 0; $gate = 0; $pods = 0; $maxAttackers = 0; $latest = null;
	$smartbomb = false; $gank = false; $dictor = false;
	foreach ($kills as $k) {
		if (!is_array($k)) continue;
		$zkb = isset($k['zkb']) && is_array($k['zkb']) ? $k['zkb'] : array();
		if (!empty($zkb['npc'])) continue; // rats killing ratters says nothing about players
		$n++;
		$t = isset($k['killmail_time']) ? strtotime($k['killmail_time']) : false;
		if ($t !== false && ($latest === null || $t > $latest)) $latest = $t;
		$onGate = isset($zkb['locationID']) && tp_route_is_stargate_location((int) $zkb['locationID']);
		if ($onGate) $gate++;
		if (isset($k['victim']['ship_type_id']) && tp_route_is_capsule($k['victim']['ship_type_id'])) $pods++;
		$attackers = isset($k['attackers']) && is_array($k['attackers']) ? $k['attackers'] : array();
		$maxAttackers = max($maxAttackers, count($attackers));
		foreach ($attackers as $a) {
			if (isset($a['corporation_id']) && (int) $a['corporation_id'] === TP_ROUTE_CONCORD_CORP) $gank = true;
			if (isset($a['weapon_type_id'], $typeGroups[(int) $a['weapon_type_id']]) && preg_match('/smart ?bomb/i', $typeGroups[(int) $a['weapon_type_id']])) $smartbomb = true;
			if ($onGate && isset($a['ship_type_id'], $typeGroups[(int) $a['ship_type_id']]) && preg_match('/^(Interdictor|Heavy Interdiction Cruiser)$/i', $typeGroups[(int) $a['ship_type_id']])) $dictor = true;
		}
	}

	if ($n === 0) {
		return array('verdict' => 'quiet', 'label' => 'No player kills in the last hour', 'score' => 0, 'kills' => 0, 'gateKills' => 0, 'pods' => 0, 'latest' => null, 'attackers' => 0);
	}

	if ($smartbomb) { $verdict = 'smartbomb'; $label = 'Smartbombers'; $score = 10; }
	elseif ($gate >= 2 || ($gate >= 1 && $dictor) || ($gate >= 1 && $pods >= 1 && $maxAttackers >= 3)) { $verdict = 'gatecamp'; $label = 'Gate camp'; $score = 8; }
	elseif ($gank) { $verdict = 'gank'; $label = 'Gankers (CONCORD on the mail)'; $score = 6; }
	else { $verdict = 'pvp'; $label = 'Player kills'; $score = 2 + min($n, 6) * 0.5; }

	if ($dictor && $verdict === 'gatecamp') $label .= ' with bubbles';
	$label .= ': ' . $n . ($n === 1 ? ' kill' : ' kills') . ($gate ? ', ' . $gate . ' on a gate' : '');

	// Older activity counts for less: the camp may have gone home.
	if ($latest !== null) {
		$age = max(0, $now - $latest);
		$score *= $age < 1200 ? 1.0 : ($age < 2400 ? 0.75 : 0.5);
	}

	return array('verdict' => $verdict, 'label' => $label, 'score' => round($score, 2), 'kills' => $n, 'gateKills' => $gate, 'pods' => $pods, 'latest' => $latest, 'attackers' => $maxAttackers);
}

/** Type IDs worth a group lookup in these kills: attacker weapons and ships. */
function tp_route_kill_type_ids(array $kills) {
	$ids = array();
	foreach ($kills as $k) {
		if (!isset($k['attackers']) || !is_array($k['attackers'])) continue;
		foreach ($k['attackers'] as $a) {
			if (!empty($a['weapon_type_id'])) $ids[(int) $a['weapon_type_id']] = true;
			if (!empty($a['ship_type_id'])) $ids[(int) $a['ship_type_id']] = true;
		}
	}
	return array_keys($ids);
}

/** ESI's system_kills rows -> systemID => array(ship, pod). NPC kills are left out. */
function tp_route_activity(array $rows) {
	$out = array();
	foreach ($rows as $r) {
		if (!isset($r['system_id'])) continue;
		$ship = isset($r['ship_kills']) ? (int) $r['ship_kills'] : 0;
		$pod = isset($r['pod_kills']) ? (int) $r['pod_kills'] : 0;
		if ($ship || $pod) $out[(int) $r['system_id']] = array($ship, $pod);
	}
	return $out;
}
