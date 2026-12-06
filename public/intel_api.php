<?php
// JSON backend for intel.php.
//   POST ?action=resolve  body {"text": "..."}  -> pilots found in the paste
//   GET  ?action=stats&id=<characterID>         -> zKillboard summary for one pilot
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

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'resolve') {
	$text = tp_request_text('text');
	if (strlen($text) > 200000) tp_json_out(array('error' => 'Paste is too long'), 413);
	$lines = tp_intel_lines($text);
	$cells = array();
	foreach ($lines as $l) foreach ($l['cells'] as $c) $cells[] = $c;
	$cells = array_slice(array_values(array_unique($cells)), 0, 2000);
	$resolved = tp_esi_ids($cells);
	if (!$resolved && !empty($GLOBALS['tp_esi_error'])) tp_json_out(array('error' => $GLOBALS['tp_esi_error']), 502);
	$pilots = tp_intel_pilots($lines, $resolved);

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
	tp_json_out(array('pilots' => $pilots, 'lines' => count($lines), 'max' => TP_INTEL_MAX_PILOTS));
}

if ($action === 'stats') {
	$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
	if ($id <= 0) tp_json_out(array('error' => 'Bad character ID'), 400);
	$r = tp_zkill('/stats/characterID/' . $id . '/', 3600);
	if ($r['json'] === null && $r['status'] !== 200) {
		tp_json_out(array('error' => 'zKillboard: ' . $r['error']), $r['status'] === 429 ? 429 : 502);
	}
	tp_json_out(array('id' => $id, 'stats' => tp_intel_summarise_stats($r['json']), 'cached' => $r['cached']));
}

tp_json_out(array('error' => 'Unknown action'), 400);
