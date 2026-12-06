<?php
$startTime = microtime(true);

if (!session_id()) session_start();

if(!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}

require_once('../config.php');
require_once('../db.php');

header('Content-Type: application/json');

$maskID = $_SESSION['mask'];
$output = null;

// Every recorded jump on the mask's open wormholes, compact, for the chain map
// mass badges and the rolling planner (rolling.js). Ship masses are looked up
// in the client's SDE data, so only the ship type and its mass flags are sent.
if (isset($_REQUEST['mode']) && $_REQUEST['mode'] === 'summary') {
	$query = 'SELECT j.wormholeID, j.shipTypeID, j.shipType FROM jumps j INNER JOIN wormholes w ON w.id = j.wormholeID WHERE j.maskID = :maskID AND w.maskID = :maskID';
	$stmt = $mysql->prepare($query);
	$stmt->bindValue(':maskID', $maskID);
	$stmt->execute();
	$rows = array();
	while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
		$flags = strpos((string) $row[2], '|') !== false ? substr($row[2], strpos($row[2], '|') + 1) : '';
		$rows[] = array((int) $row[0], $row[1] === null ? null : (int) $row[1], $flags);
	}
	$output['jumps'] = $rows;
	$output['proccessTime'] = sprintf('%.4f', microtime(true) - $startTime);
	echo json_encode($output);
	exit();
}

$wormholeID = isset($_REQUEST['wormholeID']) ? $_REQUEST['wormholeID'] : 0;

$query = 'SELECT characterID, characterName, toID, shipTypeID, shipType, time FROM jumps WHERE maskID = :maskID AND wormholeID = :wormholeID ORDER BY time DESC';
$stmt = $mysql->prepare($query);
$stmt->bindValue(':wormholeID', $wormholeID);
$stmt->bindValue(':maskID', $maskID);
$stmt->execute();

$output['jumps'] = $stmt->fetchAll(PDO::FETCH_CLASS);

$output['proccessTime'] = sprintf('%.4f', microtime(true) - $startTime);

echo json_encode($output);

?>
