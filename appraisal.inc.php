<?php
// Price check: turn a paste of items (inventory/cargo/contract window copy,
// an EFT fitting, a multibuy list, "Item x 5" lines) into types and
// quantities, then price them from Fuzzwork's market aggregates.
//
// A line can often be read more than one way ("Item Name 5" is five of
// "Item Name" unless an item is really called that), so each line yields
// its readings in order of preference and the first whose every name ESI
// knows wins. All readings of all lines are resolved in one ESI call.

if (!defined('TP_APPRAISAL_MAX_LINES')) define('TP_APPRAISAL_MAX_LINES', 1000);

function tp_appraisal_hubs() {
	return array(
		'jita' => array('name' => 'Jita IV - Moon 4 - Caldari Navy Assembly Plant', 'short' => 'Jita 4-4', 'station' => 60003760),
		'amarr' => array('name' => 'Amarr VIII (Oris) - Emperor Family Academy', 'short' => 'Amarr', 'station' => 60008494),
		'dodixie' => array('name' => 'Dodixie IX - Moon 20 - Federation Navy Assembly Plant', 'short' => 'Dodixie', 'station' => 60011866),
		'rens' => array('name' => 'Rens VI - Moon 8 - Brutor Tribe Treasury', 'short' => 'Rens', 'station' => 60004588),
		'hek' => array('name' => 'Hek VIII - Moon 12 - Boundless Creation Factory', 'short' => 'Hek', 'station' => 60005686),
	);
}

/** "1,234" / "1.234" / "1 234" / "1'234" -> 1234; anything else -> null */
function tp_appraisal_qty($s) {
	$s = trim((string) $s);
	if ($s === '') return null;
	$s = preg_replace("/[\\s,.'\x{00A0}\x{202F}]/u", '', $s);
	if (!preg_match('/^\d{1,12}$/', $s)) return null;
	return (int) $s;
}

/**
 * Readings for one line, most likely first. Each reading is a list of
 * array(name, qty). An empty array means the line carries no items.
 */
function tp_appraisal_readings($line) {
	$line = trim(preg_replace('/[ \x{00A0}]+/u', ' ', (string) $line));
	if ($line === '') return array();

	// EFT: "[Rifter, My fit]" header is the hull; "[Empty High slot]" is nothing.
	if (preg_match('/^\[(.+?)(?:,\s*(.*))?\]$/u', $line, $m)) {
		if (preg_match('/^Empty .* slot$/i', trim($m[1]))) return array();
		return array(array(array(trim($m[1]), 1)));
	}
	$line = preg_replace('/\s*\/OFFLINE$/i', '', $line);

	$readings = array();

	if (strpos($line, "\t") !== false) {
		$cells = array_map('trim', explode("\t", $line));
		// Inventory / contract / cargo copy: name first, quantity the first
		// number after it (blank for a single unstacked item).
		$name = $cells[0];
		$qty = null;
		for ($i = 1; $i < count($cells) && $qty === null; $i++) $qty = tp_appraisal_qty($cells[$i]);
		if ($name !== '' && tp_appraisal_qty($name) === null) $readings[] = array(array($name, $qty === null ? 1 : $qty));
		// Other layouts: "5<TAB>Name", or the name in a later column.
		$lead = tp_appraisal_qty($cells[0]);
		for ($i = 1; $i < count($cells); $i++) {
			if ($cells[$i] !== '' && tp_appraisal_qty($cells[$i]) === null) {
				$readings[] = array(array($cells[$i], $lead === null ? 1 : $lead));
			}
		}
		return $readings;
	}

	// "Name x 5", "Name x5", "Name ×5"
	if (preg_match('/^(.+?)\s+[x×]\s?([\d,.\' ]+)$/iu', $line, $m) && ($q = tp_appraisal_qty($m[2])) !== null) {
		$readings[] = array(array(trim($m[1]), $q));
	}
	// "5 x Name", "5x Name"
	if (preg_match('/^([\d,.\' ]+?)\s?[x×]\s+(.+)$/iu', $line, $m) && ($q = tp_appraisal_qty($m[1])) !== null) {
		$readings[] = array(array(trim($m[2]), $q));
	}
	// The whole line is the name.
	$readings[] = array(array($line, 1));
	// EFT module with a loaded charge: "Module, Charge"
	if (strpos($line, ', ') !== false) {
		$parts = array_map('trim', explode(', ', $line, 2));
		$readings[] = array(array($parts[0], 1), array($parts[1], 1));
	}
	// "5 Name"
	if (preg_match('/^(\d[\d,.\']*)\s+(\D.*)$/u', $line, $m) && ($q = tp_appraisal_qty($m[1])) !== null) {
		$readings[] = array(array(trim($m[2]), $q));
	}
	// "Name 5"
	if (preg_match('/^(.*\D)\s+(\d[\d,.\']*)$/u', $line, $m) && ($q = tp_appraisal_qty($m[2])) !== null) {
		$readings[] = array(array(trim($m[1]), $q));
	}
	return $readings;
}

/** Every name any reading of any line could need, for one ESI lookup. */
function tp_appraisal_names(array $readingsByLine) {
	$names = array();
	foreach ($readingsByLine as $readings) foreach ($readings as $reading) foreach ($reading as $item) $names[] = $item[0];
	return array_values(array_unique($names));
}

/**
 * Pick each line's reading against a lower-name => array(id, name) map and
 * sum quantities per type. Returns array('items' => [typeID => array(id, name, qty)], 'unmatched' => [line, ...]).
 */
function tp_appraisal_match(array $lines, array $readingsByLine, array $types) {
	$items = array();
	$unmatched = array();
	foreach ($readingsByLine as $i => $readings) {
		if (!$readings) continue;
		$chosen = null;
		foreach ($readings as $reading) {
			$ok = true;
			foreach ($reading as $item) {
				if (!isset($types[mb_strtolower($item[0])])) { $ok = false; break; }
			}
			if ($ok) { $chosen = $reading; break; }
		}
		if ($chosen === null) { $unmatched[] = $lines[$i]; continue; }
		foreach ($chosen as $item) {
			$t = $types[mb_strtolower($item[0])];
			if (!isset($items[$t['id']])) $items[$t['id']] = array('id' => $t['id'], 'name' => $t['name'], 'qty' => 0);
			$items[$t['id']]['qty'] += max(1, (int) $item[1]);
		}
	}
	return array('items' => $items, 'unmatched' => $unmatched);
}

/** Text -> array('lines' => [...], 'readings' => [...]) */
function tp_appraisal_parse($text) {
	$lines = array();
	foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $l) {
		if (trim($l) !== '') $lines[] = trim($l);
	}
	$lines = array_slice($lines, 0, TP_APPRAISAL_MAX_LINES);
	return array('lines' => $lines, 'readings' => array_map('tp_appraisal_readings', $lines));
}

/**
 * Price items from a Fuzzwork aggregates answer (typeID => buy/sell blocks)
 * with ESI average prices as the fallback for types nobody trades at the hub.
 * Uses the 5th percentile price on each side, which ignores the odd
 * mispriced or bait order that min sell / max buy would latch onto.
 */
function tp_appraisal_price(array $items, array $aggregates, array $esiAverages) {
	$rows = array();
	$totals = array('sell' => 0.0, 'buy' => 0.0, 'split' => 0.0, 'qty' => 0);
	foreach ($items as $id => $it) {
		$a = isset($aggregates[$id]) ? $aggregates[$id] : (isset($aggregates[(string) $id]) ? $aggregates[(string) $id] : null);
		$sell = $a && isset($a['sell']['percentile']) ? (float) $a['sell']['percentile'] : 0.0;
		$buy = $a && isset($a['buy']['percentile']) ? (float) $a['buy']['percentile'] : 0.0;
		$source = 'hub';
		if ($sell <= 0 && $buy <= 0) {
			if (isset($esiAverages[$id]) && $esiAverages[$id] > 0) {
				$sell = $buy = (float) $esiAverages[$id];
				$source = 'average';
			} else {
				$source = 'none';
			}
		}
		$q = (int) $it['qty'];
		$row = array(
			'id' => (int) $id, 'name' => $it['name'], 'qty' => $q,
			'sell' => $sell, 'buy' => $buy,
			'sellTotal' => $sell * $q, 'buyTotal' => $buy * $q,
			'splitTotal' => ($sell + $buy) / 2 * $q,
			'sellOrders' => $a && isset($a['sell']['orderCount']) ? (int) $a['sell']['orderCount'] : 0,
			'buyOrders' => $a && isset($a['buy']['orderCount']) ? (int) $a['buy']['orderCount'] : 0,
			'source' => $source,
		);
		$totals['sell'] += $row['sellTotal'];
		$totals['buy'] += $row['buyTotal'];
		$totals['split'] += $row['splitTotal'];
		$totals['qty'] += $q;
		$rows[] = $row;
	}
	usort($rows, function($x, $y) { return $y['sellTotal'] <=> $x['sellTotal']; });
	return array('items' => $rows, 'totals' => $totals);
}
