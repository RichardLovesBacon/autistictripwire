<?php
// Who likely runs a structure: holding corps, residents, nomads (intel.inc.php).
// Run: php tests/php/operator.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/intel.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}

// Test tp_intel_roaming
$kills = array(
	array('solar_system_id' => 31000005),
	array('solar_system_id' => 31000005),
	array('solar_system_id' => 30000142),
	array('solar_system_id' => 30000144)
);
$result = tp_intel_roaming($kills, 31000005);
check($result['share'] == 0.5 && $result['systems'] == 3 && $result['kills'] == 4,
	'tp_intel_roaming with 4 kills',
	'share=' . $result['share'] . ', systems=' . $result['systems'] . ', kills=' . $result['kills']);

$result = tp_intel_roaming(array(), 31000005);
check($result['share'] == 0 && $result['systems'] == 0 && $result['kills'] == 0,
	'tp_intel_roaming with empty array',
	'share=' . $result['share'] . ', systems=' . $result['systems'] . ', kills=' . $result['kills']);

// Test tp_intel_operator
$owner = array('id' => 98000010, 'alliance' => null, 'members' => 2, 'ceoCorps' => array(98000020), 'ceoAlliances' => array(99000020));
$residents = array(
	array('kind' => 'alliance', 'id' => 99000020, 'name' => 'Residents', 'kills' => 12, 'losses' => 3, 'last' => 0, 'days' => 6, 'withStructure' => array(98000010 => 2)),
	array('kind' => 'alliance', 'id' => 99006319, 'name' => 'WiNGSPAN Delivery Network', 'kills' => 15, 'losses' => 0, 'last' => 0, 'days' => 2, 'withStructure' => array())
);
$nomads = array(99006319 => true);
$result = tp_intel_operator($owner, $residents, $nomads);
check($result['holding'] === true &&
	$result['candidates'][0]['id'] == 99000020 &&
	$result['candidates'][0]['confidence'] == 'high' &&
	$result['candidates'][1]['id'] == 99006319 &&
	$result['candidates'][1]['nomad'] === true &&
	$result['candidates'][1]['confidence'] == 'low',
	'tp_intel_operator holding corp with nomad',
	'having ' . count($result['candidates']) . ' candidates');

$owner = array('id' => 98000030, 'alliance' => 99000030, 'members' => 40, 'ceoCorps' => array(), 'ceoAlliances' => array());
$residents = array(
	array('kind' => 'alliance', 'id' => 99000030, 'name' => 'Some Alliance', 'kills' => 5, 'losses' => 1, 'last' => 0, 'days' => 3, 'withStructure' => array())
);
$result = tp_intel_operator($owner, $residents, array());
check($result['holding'] === false &&
	(strpos(implode(' ', $result['candidates'][0]['reasons']), 'owner corp is in this alliance') !== false),
	'tp_intel_operator not holding corp',
	'having ' . count($result['candidates']) . ' candidates');

$owner = array('id' => 98000050, 'alliance' => null, 'members' => 1, 'ceoCorps' => array(), 'ceoAlliances' => array());
$residents = array(
	array('kind' => 'alliance', 'id' => 99000040, 'name' => 'Some Alliance', 'kills' => 10, 'losses' => 0, 'last' => 0, 'days' => 2, 'withStructure' => array())
);
$result1 = tp_intel_operator($owner, $residents, array());
$roamingResident = $residents[0];
$roamingResident['roam'] = array('share' => 0.05, 'systems' => 20, 'kills' => 50);
$result2 = tp_intel_operator($owner, array($roamingResident), array());
check($result1['candidates'][0]['score'] == 16 && $result2['candidates'][0]['score'] == 8,
	'tp_intel_operator roaming halves score',
	'plain=' . $result1['candidates'][0]['score'] . ', roaming=' . $result2['candidates'][0]['score']);

$owner = array('id' => 98000060, 'alliance' => null, 'members' => 3, 'ceoCorps' => array(), 'ceoAlliances' => array());
$result = tp_intel_operator($owner, array(), array());
check($result['holding'] === true && count($result['candidates']) == 0,
	'tp_intel_operator no residents',
	'having ' . count($result['candidates']) . ' candidates');

echo PHP_EOL . ($failures ? $failures . ' FAILED' : 'all passed') . PHP_EOL;
exit($failures ? 1 : 0);
