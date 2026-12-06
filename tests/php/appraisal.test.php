<?php
// Price check parsing and pricing.
// Run: php tests/php/appraisal.test.php   (exit 1 on any failure)
$root = dirname(dirname(__DIR__));
require $root . '/appraisal.inc.php';
$failures = 0;
function check($ok, $label, $detail = '') {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' -- ' . $detail) . PHP_EOL;
	if (!$ok) $failures++;
}
function r($id, $name) { return array('id' => $id, 'name' => $name); }
$types = array(
	'tritanium' => r(34, 'Tritanium'),
	'pyerite' => r(35, 'Pyerite'),
	'rifter' => r(587, 'Rifter'),
	'200mm autocannon ii' => r(2889, '200mm AutoCannon II'),
	'republic fleet emp s' => r(21894, 'Republic Fleet EMP S'),
	'1mn afterburner ii' => r(12056, '1MN Afterburner II'),
	'warrior ii' => r(2486, 'Warrior II'),
	'nanite repair paste' => r(28668, 'Nanite Repair Paste'),
	'compressed veldspar' => r(62516, 'Compressed Veldspar'),
);
function appraise($text, $types) {
	$p = tp_appraisal_parse($text);
	return tp_appraisal_match($p['lines'], $p['readings'], $types);
}

check(tp_appraisal_qty('1,234') === 1234 && tp_appraisal_qty('1.234.567') === 1234567 && tp_appraisal_qty("1\u{00A0}234") === 1234, 'quantities with separators');
check(tp_appraisal_qty('') === null && tp_appraisal_qty('12 km') === null && tp_appraisal_qty('Rifter') === null, 'non-quantities');

// Inventory copy (name, qty, group, ..., blank qty for a single item)
$m = appraise("Tritanium\t1,000\tMineral\t\t\t10 m3\t4,000.00 ISK\nRifter\t\tFrigate\t\t\t27,289 m3\nPyerite\t500\tMineral", $types);
check($m['items'][34]['qty'] === 1000 && $m['items'][587]['qty'] === 1 && $m['items'][35]['qty'] === 500, 'inventory copy', json_encode($m));

// Multibuy / chat style
$m = appraise("Tritanium x 100\n5x Pyerite\nNanite Repair Paste x50\n2 x Warrior II\n10 Tritanium\nCompressed Veldspar 1000", $types);
check($m['items'][34]['qty'] === 110, 'x-suffix and leading count add up', json_encode($m['items'][34] ?? null));
check($m['items'][35]['qty'] === 5 && $m['items'][28668]['qty'] === 50 && $m['items'][2486]['qty'] === 2, 'x forms');
check($m['items'][62516]['qty'] === 1000, 'trailing count');

// Names with digits are not split into a quantity
$m = appraise("200mm AutoCannon II\n1MN Afterburner II", $types);
check(isset($m['items'][2889]) && $m['items'][2889]['qty'] === 1 && isset($m['items'][12056]), 'digit-led names stay whole', json_encode($m));

// EFT fitting
$eft = "[Rifter, Roam fit]\n1MN Afterburner II\n200mm AutoCannon II, Republic Fleet EMP S\n200mm AutoCannon II, Republic Fleet EMP S\n[Empty Low slot]\n\nWarrior II x3\nRepublic Fleet EMP S x400\n1MN Afterburner II /OFFLINE";
$m = appraise($eft, $types);
check($m['items'][587]['qty'] === 1, 'eft hull');
check($m['items'][2889]['qty'] === 2 && $m['items'][21894]['qty'] === 402, 'eft module + charge', json_encode($m['items']));
check($m['items'][12056]['qty'] === 2 && $m['items'][2486]['qty'] === 3, 'eft offline + drones');
check($m['unmatched'] === array(), 'eft fully read', json_encode($m['unmatched']));

// Unknown lines are reported, not dropped silently
$m = appraise("Tritanium x 5\nNot A Real Item", $types);
check($m['unmatched'] === array('Not A Real Item'), 'unmatched reported');

// Pricing
$items = array(34 => array('id' => 34, 'name' => 'Tritanium', 'qty' => 1000), 587 => array('id' => 587, 'name' => 'Rifter', 'qty' => 2), 999 => array('id' => 999, 'name' => 'Thing', 'qty' => 1), 998 => array('id' => 998, 'name' => 'Nothing', 'qty' => 1));
$agg = array(
	'34' => array('sell' => array('percentile' => '4.10', 'orderCount' => '90'), 'buy' => array('percentile' => '3.90', 'orderCount' => '50')),
	'587' => array('sell' => array('percentile' => '400000'), 'buy' => array('percentile' => '300000')),
	'999' => array('sell' => array('percentile' => '0'), 'buy' => array('percentile' => '0')),
);
$p = tp_appraisal_price($items, $agg, array(999 => 1234.5));
$byId = array(); foreach ($p['items'] as $row) $byId[$row['id']] = $row;
check(abs($byId[34]['sellTotal'] - 4100) < 0.001 && abs($byId[34]['buyTotal'] - 3900) < 0.001, 'hub prices x qty');
check($byId[999]['source'] === 'average' && $byId[999]['sell'] === 1234.5, 'ESI average fallback');
check($byId[998]['source'] === 'none' && $byId[998]['sellTotal'] === 0.0, 'no price at all');
check(abs($p['totals']['sell'] - (4100 + 800000 + 1234.5)) < 0.001 && $p['totals']['qty'] === 1004, 'totals', json_encode($p['totals']));
check($p['items'][0]['id'] === 587, 'sorted by sell total');

echo $failures ? "$failures failure(s)" . PHP_EOL : 'all passed' . PHP_EOL;
exit($failures ? 1 : 0);
