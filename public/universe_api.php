<?php
// JSON backend for the sovereignty/incursion overlay (app/js/system-mutators/sovereignty.js); see universe.inc.php.
//   GET ?action=overlay -> {sov: {systemID: [allianceID, corporationID, factionID]}, campaigns: [...],
//                           incursions: [...], names: {id: name}, errors: [...], now}

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
session_write_close();

require_once('../config.php');
require_once('../thirdparty.inc.php');
require_once('../universe.inc.php');

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'overlay') {
	tp_json_out(tp_uni_overlay());
}

tp_json_out(array('error' => 'Unknown action'), 400);
