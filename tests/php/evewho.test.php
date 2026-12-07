<?php
// EVE Who answers (evewho.inc.php): dates, joins/departures, member counts.
// Run: php tests/php/evewho.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/evewho.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}
$now = strtotime('2026-12-06T08:00:00Z');

check(tp_evewho_time('2026/12/01 18:04') === strtotime('2026-12-01T18:04:00Z'), 'time: EVE Who format is UTC');
check(tp_evewho_time('2026/12/01') === strtotime('2026-12-01T00:00:00Z'), 'time: date only');
check(tp_evewho_time('yesterday') === null && tp_evewho_time(null) === null, 'time: junk');

// Departures as corpdeparted returns them: {characters: [{id, start_date, end_date}], pagination}.
$departed = array(
	'characters' => array(
		array('id' => 1, 'start_date' => '2025/01/01 00:00', 'end_date' => '2026/11/20 10:00'),
		array('id' => 2, 'start_date' => '2025/01/01 00:00', 'end_date' => '2026/12/05 22:00'),
		array('id' => 3, 'start_date' => '2025/01/01 00:00', 'end_date' => '2026/09/01 10:00'),
		array('id' => 0, 'end_date' => '2026/12/05 22:00'),
		array('id' => 4, 'end_date' => 'never'),
	),
	'pagination' => array('page' => 1, 'limit' => 500, 'total' => 3, 'pages' => 1, 'has_next' => false, 'has_previous' => false),
);
$m = tp_evewho_moves($departed, 'end_date', $now);
check(array_column($m['recent'], 'id') === array(2, 1, 3), 'moves: newest first, junk dropped', json_encode($m));
check($m['within'] === 2 && $m['more'] === false, 'moves: two in 30 days');
$m = tp_evewho_moves($departed, 'end_date', $now, 30, 1);
check(count($m['recent']) === 1 && $m['within'] === 2, 'moves: keep caps the list, not the count');

// Every move on a full page is recent and there's another page: there may be more.
$busy = array('characters' => array(array('id' => 9, 'start_date' => '2026/12/04 10:00', 'end_date' => null)), 'pagination' => array('has_next' => true));
$m = tp_evewho_moves($busy, 'start_date', $now);
check($m['within'] === 1 && $m['more'] === true, 'moves: more pages of recent joins');
check(tp_evewho_moves(null, 'start_date', $now) === array('recent' => array(), 'within' => 0, 'more' => false), 'moves: no answer');

check(tp_evewho_count(array('info' => array(array('corporation_id' => 1, 'name' => 'X', 'memberCount' => '87')), 'characters' => array())) === 87, 'count: info.memberCount');
check(tp_evewho_count(array('info' => array('memberCount' => 12))) === 12, 'count: info as an object');
check(tp_evewho_count(array('characters' => array(), 'pagination' => array('total' => 1234))) === 1234, 'count: pagination total');
check(tp_evewho_count(null) === null, 'count: no answer');

// NPC corps: EVE Who 404s on them, so we don't ask.
check(tp_evewho_npc_corp(1000125) && tp_evewho_npc_corp(1000167) && !tp_evewho_npc_corp(98000001) && !tp_evewho_npc_corp(667531913), 'npc: ID range');
$u = tp_evewho_corp_summary(1000125, $now);
check($u['tracked'] === false && $u['members'] === null && $u['joined']['count'] === 0 && $u['departed']['recent'] === array() && $u['errors'] === array(), 'npc: summary without asking EVE Who', json_encode($u));

// A corp EVE Who hasn't seen: corplist 404s, we stop there, and the miss is remembered.
$GLOBALS['calls'] = array();
$GLOBALS['cachedir'] = sys_get_temp_dir() . '/evewho-test-' . getmypid();
@mkdir($GLOBALS['cachedir']);
function tp_cache_dir() { return $GLOBALS['cachedir']; }
function tp_http($method, $url, $body = null, $ttl = 0) {
	$GLOBALS['calls'][] = $url;
	return array('status' => 404, 'json' => null, 'cached' => false, 'error' => 'HTTP 404');
}
$u = tp_evewho_corp_summary(98999999, $now);
check($u['tracked'] === false && $GLOBALS['calls'] === array('https://evewho.com/api/corplist/98999999'), 'unknown corp: one call, untracked', json_encode(array($u, $GLOBALS['calls'])));
$a = tp_evewho_alliance_summary(99999999);
check($a['members'] === null && $a['error'] === null, 'unknown alliance: no error shown');
$GLOBALS['calls'] = array();
$u = tp_evewho_corp_summary(98999999, $now);
check($u['tracked'] === false && $GLOBALS['calls'] === array(), 'unknown corp: 404 remembered');
array_map('unlink', glob($GLOBALS['cachedir'] . '/*'));
@rmdir($GLOBALS['cachedir']);

echo PHP_EOL . ($failures ? $failures . ' failed' : 'all passed') . PHP_EOL;
exit($failures ? 1 : 0);
