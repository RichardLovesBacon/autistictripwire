<?php
// Fitted prop mod and Higgs detection from ESI assets (fit.inc.php).
// Run: php tests/php/fit.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/fit.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}

$ship = 1030000000001;
$assets = array(
	array('location_id' => $ship, 'location_flag' => 'MedSlot0', 'type_id' => 12076),   // 100MN MWD
	array('location_id' => $ship, 'location_flag' => 'MedSlot1', 'type_id' => 12066),   // 10MN AB
	array('location_id' => $ship, 'location_flag' => 'RigSlot0', 'type_id' => 34266),   // Higgs rig
	array('location_id' => $ship, 'location_flag' => 'Cargo', 'type_id' => 12077),      // spare MWD in cargo
	array('location_id' => $ship, 'location_flag' => 'DroneBay', 'type_id' => 2488),
	array('location_id' => 60003760, 'location_flag' => 'Hangar', 'type_id' => 12078),  // another ship's module
	array('location_id' => $ship, 'location_flag' => 'LoSlot7', 'type_id' => 1999),
);
$types = array(
	12076 => array('name' => '100MN Microwarpdrive II', 'group_id' => 46, 'dogma_attributes' => array(array('attribute_id' => 796, 'value' => 50000000.0))),
	12066 => array('name' => '10MN Afterburner II', 'group_id' => 46, 'dogma_attributes' => array(array('attribute_id' => 796, 'value' => 5000000.0))),
	12077 => array('name' => 'Spare MWD', 'group_id' => 46, 'dogma_attributes' => array(array('attribute_id' => 796, 'value' => 500000000.0))),
	34266 => array('name' => 'Large Higgs Anchor I', 'group_id' => 1233, 'dogma_attributes' => array()),
	1999  => array('name' => 'Damage Control II', 'group_id' => 60),
);

check(tp_fit_is_slot('HiSlot7') && tp_fit_is_slot('RigSlot2') && tp_fit_is_slot('SubSystemSlot3'), 'slot flags recognised');
check(!tp_fit_is_slot('Cargo') && !tp_fit_is_slot('Hangar') && !tp_fit_is_slot('DroneBay') && !tp_fit_is_slot('HiSlot'), 'other flags are not slots');

$fitted = tp_fit_fitted($assets, $ship);
sort($fitted);
check($fitted === array(1999, 12066, 12076, 34266), 'only modules fitted to this ship', json_encode($fitted));
check(count(tp_fit_fitted($assets, '1030000000001')) === 4, 'ship ID as a string works');

$fit = tp_fit_classify($fitted, $types);
check($fit['prop'] !== null && $fit['prop']['name'] === '100MN Microwarpdrive II', 'heaviest prop mod picked', json_encode($fit['prop']));
check($fit['prop']['mass'] == 50000000, 'prop mass from massAddition');
check($fit['higgs'] === 'Large Higgs Anchor I', 'Higgs rig found');

$bare = tp_fit_classify(array(1999), $types);
check($bare['prop'] === null && $bare['higgs'] === null, 'no prop, no Higgs');
check(tp_fit_classify(array(424242), $types)['prop'] === null, 'unknown type ignored');
check($fit['entanglers'] === 0 && $bare['entanglers'] === 0, 'no entanglers on a normal fit');
$types[49099] = array('name' => 'Zero-Point Mass Entangler', 'group_id' => 2008);
$hic = tp_fit_fitted(array(
	array('location_id' => 7, 'location_flag' => 'HiSlot0', 'type_id' => 49099),
	array('location_id' => 7, 'location_flag' => 'HiSlot1', 'type_id' => 49099),
	array('location_id' => 7, 'location_flag' => 'HiSlot2', 'type_id' => 49099),
	array('location_id' => 7, 'location_flag' => 'HiSlot3', 'type_id' => 49099),
	array('location_id' => 7, 'location_flag' => 'Cargo', 'type_id' => 49099),
	array('location_id' => 7, 'location_flag' => 'MedSlot0', 'type_id' => 12066),
), 7);
check(tp_fit_classify($hic, $types)['entanglers'] === 4, 'threading HIC: each fitted entangler counted, cargo ignored');

// Paged assets with a stubbed ESI and stubbed types
$GLOBALS['tp_struct_esi_stub'] = function($path, $token) use ($assets, $ship) {
	if (strpos($path, '/characters/90000001/assets/?page=1') === 0) {
		return array('status' => 200, 'json' => array_slice($assets, 0, 3), 'headers' => array('x-pages' => '2', 'last-modified' => 'Sun, 06 Dec 2026 10:00:00 GMT'), 'error' => null);
	}
	if (strpos($path, '/characters/90000001/assets/?page=2') === 0) {
		return array('status' => 200, 'json' => array_slice($assets, 3), 'headers' => array(), 'error' => null);
	}
	if (strpos($path, '/characters/90000002/') === 0) return array('status' => 403, 'json' => array('error' => 'token not valid for scope'), 'headers' => array(), 'error' => 'token not valid for scope');
	return array('status' => 500, 'json' => null, 'headers' => array(), 'error' => 'HTTP 500');
};
$GLOBALS['tp_fit_types_stub'] = function($ids) use ($types) { return array_intersect_key($types, array_flip($ids)); };

$c = tp_fit_character(90000001, 'token', $ship);
check($c['status'] === 'ok', 'fit read across two asset pages', json_encode($c));
check($c['prop']['mass'] == 50000000 && $c['higgs'] === 'Large Higgs Anchor I', 'fit classified');
check($c['readAt'] === strtotime('2026-12-06 10:00:00 UTC'), 'read time from Last-Modified');
check(tp_fit_character(90000001, 'token', 1030000000999)['status'] === 'not_found', 'a ship with nothing fitted in assets is not found');
check(tp_fit_character(90000002, 'token', $ship)['status'] === 'no_scope', 'a 403 means the scope is missing');
check(tp_fit_character(90000003, 'token', $ship)['status'] === 'error', 'other failures are errors');

echo $failures ? "$failures failed" . PHP_EOL : 'all passed' . PHP_EOL;
exit($failures ? 1 : 0);
