<?php
// JSON backend for appraisal.php.
//   POST body {"text": "...", "hub": "jita"} -> priced items, totals and the lines we couldn't read

if (!session_id()) session_start();
if (!isset($_SESSION['userID'])) {
	http_response_code(403);
	exit();
}
session_write_close();

require_once('../config.php');
require_once('../thirdparty.inc.php');
require_once('../appraisal.inc.php');

$text = tp_request_text('text');
$hubKey = tp_request_text('hub');
$hubs = tp_appraisal_hubs();
if (!isset($hubs[$hubKey])) $hubKey = 'jita';
if (strlen($text) > 200000) tp_json_out(array('error' => 'Paste is too long'), 413);

$parsed = tp_appraisal_parse($text);
$resolved = tp_esi_ids(tp_appraisal_names($parsed['readings']));
if (!$resolved && !empty($GLOBALS['tp_esi_error'])) tp_json_out(array('error' => $GLOBALS['tp_esi_error']), 502);
$types = isset($resolved['inventory_types']) ? $resolved['inventory_types'] : array();
$matched = tp_appraisal_match($parsed['lines'], $parsed['readings'], $types);

$aggregates = $matched['items'] ? tp_fuzzwork_aggregates($hubs[$hubKey]['station'], array_keys($matched['items'])) : array();
$needAverage = false;
foreach (array_keys($matched['items']) as $id) {
	if (empty($aggregates[$id]['sell']['percentile']) && empty($aggregates[$id]['buy']['percentile'])) { $needAverage = true; break; }
}
$priced = tp_appraisal_price($matched['items'], $aggregates, $needAverage ? tp_esi_average_prices() : array());

tp_json_out(array(
	'hub' => array('key' => $hubKey, 'name' => $hubs[$hubKey]['short']),
	'items' => $priced['items'],
	'totals' => $priced['totals'],
	'unmatched' => $matched['unmatched'],
	'marketDataMissing' => $matched['items'] && !$aggregates,
));
