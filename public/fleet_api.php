<?php
// JSON backend for the Fleet panel (app/js/fleet.js); see fleet.inc.php.
//   GET  ?action=roster                                   -> your characters' fleet status, and the fleets shared with this mask
//   GET  ?action=templates                                -> fleet templates of this mask
//   POST ?action=save      {"id": n|0, "template": {...}} -> {id, template, warnings}
//   POST ?action=delete    {"id": n}
//   POST ?action=capture   {"fleetID": "...", "name": ""} -> a new template from a fleet as it is now
//   POST ?action=apply     {"id": n, "characterID": n}    -> build the template into the fleet that character bosses

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
$userID = (int) $_SESSION['userID'];
$maskID = isset($_SESSION['mask']) ? $_SESSION['mask'] : null;
$byName = isset($_SESSION['characterName']) ? $_SESSION['characterName'] : null;
session_write_close();

require_once('../config.php');
require_once('../db.php');
require_once('../esi.class.php');
require_once('../thirdparty.inc.php');
require_once('../fleet.inc.php');

if ($maskID === null) tp_json_out(array('error' => 'No mask'), 400);
$action = isset($_GET['action']) ? $_GET['action'] : '';
$raw = $_SERVER['REQUEST_METHOD'] === 'POST' ? json_decode((string) file_get_contents('php://input'), true) : null;
$raw = is_array($raw) ? $raw : array();
$scopesEnabled = defined('ENABLE_FLEET_SCOPES') && ENABLE_FLEET_SCOPES;

try {
	if ($action === 'roster') {
		$chars = tp_fleet_refresh_user($mysql, $userID, $maskID);
		tp_json_out(array(
			'now' => time(),
			'scopesEnabled' => $scopesEnabled,
			'characters' => $chars,
			'fleets' => tp_fleet_with_gear($mysql, $maskID, tp_fleet_mask_snapshots($mysql, $maskID)),
		));
	}

	if ($action === 'templates') {
		tp_json_out(array('templates' => tp_fleet_templates($mysql, $maskID)));
	}

	if ($_SERVER['REQUEST_METHOD'] !== 'POST') tp_json_out(array('error' => 'Unknown action'), 400);

	if ($action === 'save') {
		$warnings = array();
		$t = tp_fleet_template_normalize(isset($raw['template']) ? $raw['template'] : null, $warnings);
		$id = tp_fleet_save_template($mysql, $maskID, isset($raw['id']) ? (int) $raw['id'] : 0, $t, $byName);
		if (!$id) tp_json_out(array('error' => 'That template is gone or belongs to another mask'), 404);
		tp_json_out(array('id' => $id, 'template' => tp_fleet_template($mysql, $maskID, $id), 'warnings' => $warnings));
	}

	if ($action === 'delete') {
		$stmt = $mysql->prepare('DELETE FROM fleet_templates WHERE id = :id AND maskID = :m');
		$stmt->execute(array(':id' => isset($raw['id']) ? (int) $raw['id'] : 0, ':m' => $maskID));
		tp_json_out(array('result' => $stmt->rowCount() > 0));
	}

	if ($action === 'capture') {
		$snap = tp_fleet_mask_snapshot($mysql, $maskID, isset($raw['fleetID']) ? (string) $raw['fleetID'] : '');
		if (!$snap) tp_json_out(array('error' => 'That fleet is no longer shared with this mask'), 404);
		$name = tp_fleet_clean_text(isset($raw['name']) ? $raw['name'] : '', TP_FLEET_TEMPLATE_NAME_MAX);
		$t = tp_fleet_template_from_snapshot($snap, $name !== '' ? $name : (($snap['bossName'] ?: 'Fleet') . ' ' . gmdate('M d')));
		$id = tp_fleet_save_template($mysql, $maskID, 0, $t, $byName);
		tp_json_out(array('id' => $id, 'template' => tp_fleet_template($mysql, $maskID, $id)));
	}

	if ($action === 'apply') {
		@set_time_limit(180);
		$t = tp_fleet_template($mysql, $maskID, isset($raw['id']) ? (int) $raw['id'] : 0);
		if (!$t) tp_json_out(array('error' => 'That template is gone or belongs to another mask'), 404);
		$cid = isset($raw['characterID']) ? (int) $raw['characterID'] : 0;
		$chars = tp_fleet_user_characters($mysql, $userID);
		if (!isset($chars[$cid])) tp_json_out(array('error' => 'Pick one of your own characters as the fleet boss'), 400);
		$row = $chars[$cid];
		if ($row['token'] === null) tp_json_out(array('error' => $row['characterName'] . ': ' . $row['tokenError']), 400);
		$access = tp_fleet_token_access($row['token']);
		if (!$access['write']) tp_json_out(array('error' => $row['characterName'] . ' has no fleet write scope. ' . ($scopesEnabled ? 'Remove and re-add the character.' : 'Turn on ENABLE_FLEET_SCOPES first (see README).')), 400);
		$error = null;
		$fleet = tp_fleet_character_fleet($cid, $row['token'], $error);
		if ($error !== null) tp_json_out(array('error' => $error), 502);
		if (!$fleet || !isset($fleet['fleet_id'])) tp_json_out(array('error' => $row['characterName'] . ' is not in a fleet. Form one in game first.'), 400);
		if (isset($fleet['fleet_boss_id']) && (int) $fleet['fleet_boss_id'] !== $cid) tp_json_out(array('error' => $row['characterName'] . ' is not the fleet boss. Only the boss can build the fleet.'), 400);

		$steps = tp_fleet_apply($fleet['fleet_id'], $row['token'], $t, function($names) {
			$out = array();
			$found = tp_esi_ids($names);
			foreach (isset($found['characters']) ? $found['characters'] : array() as $lower => $c) $out[$lower] = $c['id'];
			return $out;
		});
		// Show the result straight away rather than on the next poll, checked against this template.
		tp_fleet_store_snapshot($mysql, $fleet['fleet_id'], $cid, $userID, $maskID, $row['token']);
		$mysql->prepare('UPDATE fleet_snapshots SET templateID = :t WHERE fleetID = :f')->execute(array(':t' => $t['id'], ':f' => $fleet['fleet_id']));
		tp_json_out(array('steps' => $steps, 'fleetID' => (string) $fleet['fleet_id']));
	}

	tp_json_out(array('error' => 'Unknown action'), 400);
} catch (PDOException $e) {
	if (strpos($e->getMessage(), "doesn't exist") !== false) tp_json_out(array('error' => 'Fleet tables not created yet; reload Tripwire'), 503);
	error_log('fleet_api: ' . $e->getMessage());
	tp_json_out(array('error' => 'Database error'), 500);
}
