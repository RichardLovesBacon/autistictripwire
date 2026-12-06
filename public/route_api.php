<?php
// JSON backend for the Route panel (app/js/route-planner.js); see route.inc.php.
//   GET  ?action=evescout                    -> {signatures: [...]} EVE-Scout's Thera/Turnur connections
//   GET  ?action=activity                    -> {systems: {systemID: [shipKills, podKills]}} for the last hour
//   POST ?action=live   {"systems": [ids]}   -> {live, systems: {systemID: verdict}} from the live kill feed, every system asked
//   POST ?action=scan   {"systems": [ids]}   -> {systems: {systemID: verdict}} from zKillboard, at most 12 systems
//   POST ?action=cargo  {"text": "..."}      -> blue/red loot and the market value of the rest at each hub

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
session_write_close();

require_once('../config.php');
require_once('../thirdparty.inc.php');
require_once('../route.inc.php');

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'activity') {
	$r = tp_esi('GET', '/universe/system_kills/', null, 600);
	if (!is_array($r['json'])) tp_json_out(array('error' => 'ESI system kills unavailable: ' . $r['error']), 502);
	tp_json_out(array('systems' => (object) tp_route_activity($r['json'])));
}

if ($action === 'evescout') {
	// EVE-Scout's public Thera and Turnur connections, cached 5 minutes. Sent with our User-Agent, as EVE-Scout asks.
	$r = tp_http('GET', 'https://api.eve-scout.com/v2/public/signatures', null, 300);
	if (!is_array($r['json'])) tp_json_out(array('error' => 'EVE-Scout unavailable: ' . $r['error']), 502);
	tp_json_out(array('signatures' => $r['json'], 'stale' => $r['error'] !== null));
}

if ($action === 'live') {
	// Camp/gank verdicts for every system on a route from the live kill feed
	// (killfeed.worker.php): fresher than ESI's hourly numbers and no
	// zKillboard request per system. {live: false} when the worker isn't
	// running; the panel then falls back to action=scan.
	require_once('../db.php');
	require_once('../killfeed.inc.php');
	$raw = json_decode((string) file_get_contents('php://input'), true);
	$ids = tp_killfeed_system_ids(isset($raw['systems']) ? $raw['systems'] : array(), 400);
	$state = tp_killfeed_state($mysql);
	if (!$state['live']) tp_json_out(array('live' => false, 'systems' => new stdClass()));
	try {
		$out = tp_killfeed_verdicts($mysql, $ids, time(), 'tp_esi_type_groups');
	} catch (PDOException $e) {
		tp_json_out(array('live' => false, 'systems' => new stdClass()));
	}
	tp_json_out(array('live' => true, 'polledAt' => $state['polledAt'], 'systems' => (object) $out));
}

if ($action === 'scan') {
	@set_time_limit(90);
	$raw = json_decode((string) file_get_contents('php://input'), true);
	$ids = isset($raw['systems']) && is_array($raw['systems']) ? $raw['systems'] : array();
	$ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), function($id) {
		return $id >= 30000000 && $id < 33000000;
	}))), 0, 12);

	$out = array();
	$errors = array();
	foreach ($ids as $id) {
		$r = tp_zkill('/kills/solarSystemID/' . $id . '/pastSeconds/3600/', 300);
		if (!is_array($r['json'])) { $errors[] = $r['error']; continue; }
		$list = array_slice($r['json'], 0, 10);
		// zKillboard may hand back only killmail_id + zkb; the rest comes from ESI.
		$refs = array();
		foreach ($list as $k) {
			if (is_array($k) && !isset($k['victim']) && isset($k['killmail_id'], $k['zkb']['hash'])) $refs[] = array($k['killmail_id'], $k['zkb']['hash']);
		}
		$full = $refs ? tp_esi_killmails($refs) : array();
		foreach ($list as $i => $k) {
			if (is_array($k) && !isset($k['victim']) && isset($k['killmail_id'], $full[(int) $k['killmail_id']])) {
				$list[$i] = $full[(int) $k['killmail_id']] + array('zkb' => $k['zkb']);
			}
		}
		$groups = tp_esi_type_groups(tp_route_kill_type_ids($list));
		$out[$id] = tp_route_classify_kills($list, $groups, time());
	}
	tp_json_out(array('systems' => (object) $out, 'errors' => array_values(array_unique(array_filter($errors)))));
}

if ($action === 'cargo') {
	$text = tp_request_text('text');
	if (strlen($text) > 200000) tp_json_out(array('error' => 'Paste is too long'), 413);
	$parsed = tp_appraisal_parse($text);
	$resolved = tp_esi_ids(tp_appraisal_names($parsed['readings']));
	if (!$resolved && !empty($GLOBALS['tp_esi_error'])) tp_json_out(array('error' => $GLOBALS['tp_esi_error']), 502);
	$types = isset($resolved['inventory_types']) ? $resolved['inventory_types'] : array();
	$matched = tp_appraisal_match($parsed['lines'], $parsed['readings'], $types);
	$split = tp_route_split_cargo($matched['items']);

	$hubs = array();
	$systems = tp_route_hub_systems();
	if ($split['market']) {
		foreach (tp_appraisal_hubs() as $key => $hub) {
			$agg = tp_fuzzwork_aggregates($hub['station'], array_keys($split['market']));
			$priced = tp_appraisal_price($split['market'], $agg, array());
			$missing = 0;
			foreach ($priced['items'] as $row) if ($row['buy'] <= 0) $missing++;
			$hubs[] = array(
				'key' => $key, 'name' => $hub['short'], 'station' => $hub['station'], 'systemID' => $systems[$key],
				'buy' => round($priced['totals']['buy'], 2), 'sell' => round($priced['totals']['sell'], 2),
				'noBuyers' => $missing,
			);
		}
	}

	$marketItems = array();
	foreach ($split['market'] as $it) $marketItems[] = array('id' => (int) $it['id'], 'name' => $it['name'], 'qty' => (int) $it['qty']);

	tp_json_out(array(
		'blue' => $split['blue'],
		'red' => $split['red'],
		'market' => $marketItems,
		'hubs' => $hubs,
		'unmatched' => $matched['unmatched'],
	));
}

tp_json_out(array('error' => 'Unknown action'), 400);
