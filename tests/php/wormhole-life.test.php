<?php
// When a marked wormhole expires (wormhole-life.inc.php).
// Run: php tests/php/wormhole-life.test.php   (exit 1 on any failure)
date_default_timezone_set('UTC');
require dirname(dirname(__DIR__)) . '/wormhole-life.inc.php';
$failures = 0;
function check($got, $want, $label) {
	global $failures;
	echo ($got === $want ? 'ok   ' : 'FAIL ') . $label . ($got === $want ? '' : " -- got $got, want $want") . PHP_EOL;
	if ($got !== $want) $failures++;
}
$now = strtotime('2026-12-20 12:00:00');
$full = '2026-12-21 10:00:00';

check(tp_wormhole_life_left('stable', 'stable', $full, $full, $now), $full, 'stable runs its full life');
check(tp_wormhole_life_left('critical', 'stable', $full, $full, $now), '2026-12-20 16:00:00', 'marked under 4h: 4 hours');
check(tp_wormhole_life_left('<1h', 'critical', '2026-12-20 15:00:00', $full, $now), '2026-12-20 13:00:00', 'marked under 1h: 1 hour');
check(tp_wormhole_life_left('critical', 'critical', '2026-12-20 14:30:00', $full, $now), '2026-12-20 14:30:00', 'an edit keeps the countdown');
check(tp_wormhole_life_left('<1h', '<1h', '2026-12-20 12:20:00', $full, $now), '2026-12-20 12:20:00', 'an edit keeps the 1h countdown');
check(tp_wormhole_life_left('critical', 'critical', $full, $full, $now), '2026-12-20 16:00:00', 'a countdown that was reset is capped again');
check(tp_wormhole_life_left('stable', 'critical', '2026-12-20 14:30:00', $full, $now), $full, 'back to stable: full life again');
check(tp_wormhole_life_left('critical', null, null, $full, $now), '2026-12-20 16:00:00', 'added as under 4h');
check(tp_wormhole_life_left('<1h', null, null, $full, $now), '2026-12-20 13:00:00', 'added as under 1h');

echo $failures ? "$failures failed" . PHP_EOL : 'all passed' . PHP_EOL;
exit($failures ? 1 : 0);
