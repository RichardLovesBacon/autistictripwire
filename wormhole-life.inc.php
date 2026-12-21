<?php
/**
 * When a wormhole's signatures run out (lifeLeft), given its life mark.
 *
 * Stable: when its full life ends. Marking a hole critical (under 4 hours) or
 * <1h starts that countdown, and later edits (mass, name, type) don't restart
 * it. The wormholeClean event deletes the hole once lifeLeft has passed.
 *
 * $life:     the hole's life mark after this change
 * $wasLife:  its mark before, or null for a hole that is new
 * $lifeLeft: its lifeLeft before, or null for a hole that is new
 * $fullLife: when its full life ends
 * All dates are 'Y-m-d H:i:s' in the server's time zone; $now is a Unix time.
 */
function tp_wormhole_life_left($life, $wasLife, $lifeLeft, $fullLife, $now) {
	$windows = array('critical' => 4 * 3600, '<1h' => 3600);
	$life = strtolower((string) $life);
	if (!isset($windows[$life])) {
		return $fullLife;
	}

	$ends = $now + $windows[$life];
	$had = $lifeLeft ? strtotime($lifeLeft) : false;
	if ($life === $wasLife && $had !== false) {
		$ends = min($ends, $had);
	}
	return date('Y-m-d H:i:s', $ends);
}
