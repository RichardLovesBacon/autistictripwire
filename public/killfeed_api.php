<?php
// JSON backend for the live kill feed (killfeed.inc.php; filled by killfeed.worker.php).
//   GET ?action=recent&systems=31000005,30000142&window=3600
//       -> {live, polledAt, now, kills: [{id, systemID, time, shipTypeID, value, npc, pod, onGate, attackers, solo, ours, victim}]}
//          ours: an attacker is a member of the session's mask (its corp/alliance/owner,
//          anyone invited to it, or a character tracked on it).
//          newest first, at most 300, for at most 400 systems and a window of at most 24 hours.
//   GET ?action=status -> {live, polledAt, lastKillAt, sequence}
// "live" is false when the worker hasn't polled in the last two minutes:
// the browser then shows nothing rather than a quiet chain that isn't.

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
session_write_close();

require_once('../config.php');
require_once('../db.php');
require_once('../thirdparty.inc.php');
require_once('../killfeed.inc.php');

$action = isset($_GET['action']) ? $_GET['action'] : '';
$state = tp_killfeed_state($mysql);

if ($action === 'status') {
	tp_json_out($state);
}

if ($action === 'recent') {
	$systems = tp_killfeed_system_ids(isset($_GET['systems']) ? (string) $_GET['systems'] : '', 400);
	$window = isset($_GET['window']) ? (int) $_GET['window'] : 3600;
	$window = max(60, min(86400, $window));
	$now = time();
	$kills = array();
	if ($state['live'] || $state['polledAt'] > 0) {
		try {
			$members = isset($_SESSION['mask']) ? tp_killfeed_mask_members($mysql, $_SESSION['mask']) : null;
			foreach (tp_killfeed_recent($mysql, $systems, $now - $window, 300) as $r) $kills[] = tp_killfeed_public($r, $members);
		} catch (PDOException $e) {
			tp_json_out(array('error' => 'Live kills table missing: reload Tripwire once so it can update its database'), 503);
		}
	}
	tp_json_out(array('live' => $state['live'], 'polledAt' => $state['polledAt'], 'now' => $now, 'kills' => $kills));
}

tp_json_out(array('error' => 'Unknown action'), 400);
