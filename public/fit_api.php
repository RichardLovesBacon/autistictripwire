<?php
// JSON backend for fitted prop mod and Higgs detection (fit.inc.php, app/js/rolling.js).
//   POST {"ships": {"characterID": "shipItemID", ...}}
//     -> {scopeEnabled, now, characters: {characterID: {status, prop, higgs, readAt, message}}}

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
$userID = (int) $_SESSION['userID'];
$maskID = isset($_SESSION['mask']) ? $_SESSION['mask'] : null;
session_write_close();

require_once('../config.php');
require_once('../db.php');
require_once('../esi.class.php');
require_once('../fit.inc.php');

$scopeEnabled = defined('ENABLE_ASSET_SCOPE') && ENABLE_ASSET_SCOPE;
if (!$scopeEnabled) tp_json_out(array('scopeEnabled' => false, 'now' => time(), 'characters' => new stdClass()));

$raw = json_decode((string) file_get_contents('php://input'), true);
$ships = array();
if (is_array($raw) && isset($raw['ships']) && is_array($raw['ships'])) {
	foreach ($raw['ships'] as $cid => $shipID) {
		if (ctype_digit((string) $cid) && ctype_digit((string) $shipID)) $ships[(int) $cid] = (string) $shipID;
	}
}

try {
	$chars = tp_fit_for_user($mysql, $userID, $ships);
	try { tp_fit_share($mysql, $maskID, $chars); } catch (Throwable $e) { error_log('fit_api share: ' . $e->getMessage()); }	// db-update.php not run yet
	tp_json_out(array('scopeEnabled' => true, 'now' => time(), 'characters' => $chars ? $chars : new stdClass()));
} catch (Throwable $e) {
	error_log('fit_api: ' . $e->getMessage());
	tp_json_out(array('error' => 'Could not read fits'), 500);
}
