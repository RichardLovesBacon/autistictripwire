<?php
// Paste-to-intel: turn text copied from EVE (Local member list, an overview,
// a fleet window, a chat line) into pilots and the ships they were seen in.
//
// Overview columns are whatever the player configured, so nothing here relies
// on column order. Every tab-separated cell of every line is a candidate name;
// one ESI /universe/ids call says which cells are characters and which are
// item types, and each line's character is paired with its ship.

if (!defined('TP_INTEL_MAX_PILOTS')) define('TP_INTEL_MAX_PILOTS', 100);

/**
 * Rewrite what EVE copies into lines tp_intel_lines() understands, and pull
 * out IDs that come with the text:
 *   - kill reports ("Victim: ..." / "Name: ... (laid the final blow)" blocks
 *     with Corp, Alliance, Ship / Destroyed): one "pilot <tab> ship <tab>
 *     corp <tab> alliance" line per person; the item lists are dropped;
 *   - chat lines "[ 2026.12.06 20:00:00 ] Name > text": the speaker;
 *   - chat links "<url=showinfo:1377//90000001>Name</url>" (or <a href=...>)
 *     and zKillboard / EVE Who links: the character, corporation or alliance
 *     ID, kept as a ref; the link's text stays as a name.
 * Everything else (Local, overview, D-Scan, fleet, Show Info) passes through.
 * Returns array('text' => string, 'refs' => [array('kind', 'id')],
 *   'kind' => 'killmail' | 'chat' | 'paste', 'killmail' => {system, time} | null).
 * Only a 'paste' says who is in a system now; a kill report is a past fight,
 * possibly elsewhere, and chat names reporters as well as hostiles, so the
 * Intel pane doesn't pin those to the scout's system.
 */
function tp_intel_prepare($text) {
	$refs = array();
	$ref = function($kind, $id) use (&$refs) { $id = (int) $id; if ($id > 0) $refs[$kind . ':' . $id] = array('kind' => $kind, 'id' => $id); };
	$text = (string) $text;

	// showinfo:<typeID>//<itemID>: 1373-1386 characters, 2 corporations, 16159 alliances.
	$text = preg_replace_callback('/showinfo:(\d+)\/\/(\d+)/i', function($m) use ($ref) {
		$t = (int) $m[1];
		if ($t >= 1373 && $t <= 1386) $ref('character', $m[2]);
		elseif ($t === 2) $ref('corporation', $m[2]);
		elseif ($t === 16159) $ref('alliance', $m[2]);
		return '';
	}, $text);
	$text = preg_replace_callback('#https?://(?:www\.)?(?:zkillboard\.com|evewho\.com)/(character|corporation|alliance)/(\d+)/?\S*#i', function($m) use ($ref) {
		$ref(strtolower($m[1]), $m[2]);
		return '';
	}, $text);
	// Link markup goes; its text (the name) stays.
	$text = preg_replace('/<\/?(?:url|a|font|color|b|i|u|br)\b[^>]*>/i', '', $text);

	$lines = preg_split('/\r\n|\r|\n/', $text);
	$isKillmail = (bool) preg_grep('/^\s*(Victim|Name):\s*\S/', $lines) && (bool) preg_grep('/^\s*(Corp|Ship|Destroyed):\s*\S/', $lines);
	$out = array();
	$block = null;
	$inItems = false;
	$chat = false;
	$kmInfo = $isKillmail ? array('system' => null, 'time' => null) : null;
	$flush = function() use (&$block, &$out) {
		if ($block && $block['name'] !== '') {
			$out[] = implode("\t", array_filter(array($block['name'], $block['ship'], $block['corp'], $block['alliance']), 'strlen'));
		}
		$block = null;
	};
	foreach ($lines as $line) {
		$trim = trim($line);
		// Chat: "[ 2026.12.06 20:00:00 ] Name > message"
		if (preg_match('/^\[\s*\d{4}\.\d{2}\.\d{2}\s+\d{2}:\d{2}:\d{2}\s*\]\s*(.+?)\s+>\s?/u', $trim, $m)) {
			$out[] = $m[1];
			$chat = true;
			continue;
		}
		if (!$isKillmail) { $out[] = $line; continue; }
		if ($kmInfo['time'] === null && preg_match('/^(\d{4})\.(\d{2})\.(\d{2})\s+(\d{2}:\d{2})(?::\d{2})?$/', $trim, $d)) {
			$kmInfo['time'] = $d[1] . '-' . $d[2] . '-' . $d[3] . ' ' . $d[4];
			continue;
		}

		if (preg_match('/^(Destroyed|Dropped) items:/i', $trim)) { $flush(); $inItems = true; continue; }
		if (!preg_match('/^(Victim|Name|Corp|Alliance|Faction|Destroyed|Ship|Weapon|System|Security|Damage Taken|Damage Done|Moon|Involved parties):\s*(.*)$/i', $trim, $m)) {
			// Item lines (and the date) are not people.
			if (!$inItems && $trim !== '' && !preg_match('/^\d{4}\.\d{2}\.\d{2}/', $trim)) $out[] = $line;
			continue;
		}
		$key = strtolower($m[1]);
		if ($key === 'system' && $kmInfo['system'] === null) $kmInfo['system'] = mb_substr(trim($m[2]), 0, 50);
		$val = trim(preg_replace('/\s*\((laid the final blow|top damage)\)\s*$/i', '', $m[2]));
		if (in_array(strtolower($val), array('none', 'unknown', ''), true)) $val = '';
		if ($key === 'victim' || $key === 'name') {
			$flush();
			$inItems = false;
			// NPCs come as "Guristas Destroyer / Guristas Pirates".
			$block = array('name' => strpos($val, ' / ') === false ? $val : '', 'ship' => '', 'corp' => '', 'alliance' => '');
		} elseif ($block) {
			if ($key === 'corp') $block['corp'] = $val;
			elseif ($key === 'alliance') $block['alliance'] = $val;
			elseif ($key === 'ship' || $key === 'destroyed') $block['ship'] = $val;
		}
	}
	$flush();
	return array(
		'text' => implode("\n", $out), 'refs' => array_values($refs),
		'kind' => $isKillmail ? 'killmail' : ($chat ? 'chat' : 'paste'), 'killmail' => $kmInfo,
	);
}

/**
 * Split pasted text into lines of candidate names.
 * Returns list of array('raw' => line, 'cells' => [candidate, ...]).
 */
function tp_intel_lines($text) {
	$out = array();
	foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
		$line = trim($line);
		if ($line === '') continue;
		$cells = array();
		foreach (explode("\t", $line) as $cell) {
			foreach (tp_intel_cell_candidates($cell) as $c) $cells[] = $c;
		}
		$cells = array_values(array_unique($cells));
		if (!$cells) continue;
		$row = array('raw' => $line, 'cells' => $cells);
		// D-Scan: "typeID <tab> name <tab> type <tab> distance". No pilots on
		// these lines; the type comes from the ID, not the name.
		if (preg_match('/^(\d{1,10})\t[^\t]*\t[^\t]+\t[^\t]*$/', $line, $m)) $row['typeID'] = (int) $m[1];
		$out[] = $row;
	}
	return $out;
}

/**
 * Names a single cell could be. "Pilot Name [TICK] <ALLY>" also yields
 * "Pilot Name"; "Rifter (Some ship name)" also yields "Rifter".
 */
function tp_intel_cell_candidates($cell) {
	$cell = trim(preg_replace('/\s+/u', ' ', (string) $cell));
	// Distances, numbers, ISK, percentages are never names.
	if ($cell === '' || preg_match('/^[-+]?[\d.,\s]+\s*(m|km|au|isk|%|m\/s)?$/iu', $cell)) return array();
	$out = array($cell);
	$stripped = trim(preg_replace('/\s*(\[[^\]]*\]|<[^>]*>|\([^)]*\))\s*/u', ' ', $cell));
	$stripped = trim(preg_replace('/\s+/u', ' ', $stripped));
	if ($stripped !== '' && $stripped !== $cell) $out[] = $stripped;
	return array_values(array_filter($out, function($c) {
		$len = mb_strlen($c);
		return $len >= 3 && $len <= 100;
	}));
}

/**
 * Pair characters with ships using a resolved-names map shaped like
 * tp_esi_ids() returns. Returns list of
 * array('id', 'name', 'ships' => [array('id', 'name')], 'lines' => n).
 * Lines naming a type in $skipTypes (typeID => true; structures) are not
 * pilot lines, even when the structure's name happens to be a character's.
 */
function tp_intel_pilots(array $lines, array $resolved, $max = TP_INTEL_MAX_PILOTS, array $skipTypes = array()) {
	$chars = isset($resolved['characters']) ? $resolved['characters'] : array();
	$types = isset($resolved['inventory_types']) ? $resolved['inventory_types'] : array();
	$pilots = array();
	foreach ($lines as $line) {
		if (isset($line['typeID'])) continue; // D-Scan lists objects, never pilots
		if ($skipTypes) {
			// A Local line is one cell: a pilot who shares a structure's name stays a pilot.
			$single = strpos($line['raw'], "\t") === false;
			foreach ($line['cells'] as $cell) {
				$k = mb_strtolower($cell);
				if (isset($types[$k]) && isset($skipTypes[$types[$k]['id']]) && !($single && isset($chars[$k]))) continue 2;
			}
		}
		$charHits = array();
		$typeHits = array();
		$both = array();
		foreach ($line['cells'] as $cell) {
			$k = mb_strtolower($cell);
			$isChar = isset($chars[$k]);
			$isType = isset($types[$k]);
			if ($isChar && $isType) $both[] = $k;
			elseif ($isChar) $charHits[] = $k;
			elseif ($isType) $typeHits[] = $k;
		}
		// A cell that is both a pilot and an item name: a pilot when it stands
		// alone or nothing else on the line is one, otherwise the ship.
		foreach ($both as $k) {
			if (!$charHits) $charHits[] = $k; else $typeHits[] = $k;
		}
		if (!$charHits) continue;
		// "Name [TICK]" and "Name" both resolve to the same pilot; keep one.
		$lineChars = array();
		foreach ($charHits as $k) $lineChars[$chars[$k]['id']] = $chars[$k];
		// Only pair a ship when the line names exactly one pilot.
		$ship = count($lineChars) === 1 && $typeHits ? $types[$typeHits[0]] : null;
		foreach ($lineChars as $c) {
			if (!isset($pilots[$c['id']])) {
				if (count($pilots) >= $max) continue;
				$pilots[$c['id']] = array('id' => $c['id'], 'name' => $c['name'], 'ships' => array(), 'lines' => 0);
			}
			$pilots[$c['id']]['lines']++;
			if ($ship) $pilots[$c['id']]['ships'][$ship['id']] = array('id' => $ship['id'], 'name' => $ship['name']);
		}
	}
	foreach ($pilots as &$p) $p['ships'] = array_values($p['ships']);
	unset($p);
	return array_values($pilots);
}

/**
 * The parts of a zKillboard /api/stats/characterID/ answer the intel table
 * shows. A pilot zKillboard has never seen comes back as an empty record.
 */
function tp_intel_summarise_stats($stats) {
	$s = is_array($stats) ? $stats : array();
	$num = function($k) use ($s) { return isset($s[$k]) && is_numeric($s[$k]) ? $s[$k] + 0 : 0; };
	$topShips = array();
	if (isset($s['topLists']) && is_array($s['topLists'])) {
		foreach ($s['topLists'] as $list) {
			if (!isset($list['type']) || $list['type'] !== 'shipType' || empty($list['values'])) continue;
			foreach (array_slice($list['values'], 0, 5) as $v) {
				if (!isset($v['shipTypeID'])) continue;
				$topShips[] = array('id' => (int) $v['shipTypeID'], 'name' => isset($v['shipName']) ? $v['shipName'] : '', 'kills' => isset($v['kills']) ? (int) $v['kills'] : 0);
			}
			break;
		}
	}
	$recent = 0;
	if (isset($s['activepvp']['kills']['count'])) $recent = (int) $s['activepvp']['kills']['count'];
	$lastMonth = null;
	if (isset($s['months']) && is_array($s['months']) && $s['months']) {
		$keys = array_keys($s['months']);
		rsort($keys);
		$m = $s['months'][$keys[0]];
		if (isset($m['year'], $m['month'])) $lastMonth = sprintf('%04d-%02d', $m['year'], $m['month']);
	}
	return array(
		'known' => $num('shipsDestroyed') + $num('shipsLost') > 0,
		'kills' => (int) $num('shipsDestroyed'),
		'losses' => (int) $num('shipsLost'),
		'iskDestroyed' => (float) $num('iskDestroyed'),
		'iskLost' => (float) $num('iskLost'),
		'solo' => (int) $num('soloKills'),
		'danger' => (int) $num('dangerRatio'),
		'gang' => (int) $num('gangRatio'),
		'recentKills' => $recent,
		'lastActiveMonth' => $lastMonth,
		'topShips' => $topShips,
		'secStatus' => isset($s['info']['secStatus']) ? round((float) $s['info']['secStatus'], 1) : null,
	);
}

// ---------------------------------------------------------------------------
// Deep profile: what a pilot flies, fits and who they fly with, read from
// their recent killmails. zKillboard doesn't publish labels such as "cyno"
// or "bait" for characters, so these are derived here, the way intel tools
// (PySpy and the like) do it.

if (!defined('TP_INTEL_DEEP_KILLS')) define('TP_INTEL_DEEP_KILLS', 30);
if (!defined('TP_INTEL_DEEP_LOSSES')) define('TP_INTEL_DEEP_LOSSES', 20);

/** Module name patterns found on a pilot's losses => tag. Order matters: first match wins per item. */
function tp_intel_item_rules() {
	return array(
		array('/Covert Cynosural Field Generator/i', 'covert-cyno'),
		array('/Industrial Cynosural Field Generator/i', 'ind-cyno'),
		array('/Cynosural Field Generator/i', 'cyno'),
		array('/Command Burst/i', 'booster'),
		array('/Warp Disruption Field Generator|Interdiction Sphere Launcher/i', 'bubbler'),
		array('/Smartbomb/i', 'smartbomb'),
		array('/Cloaking Device/i', 'cloaky'),
	);
}

/** Ship group name => tag, for hulls a pilot was in on kills or losses. */
function tp_intel_group_rules() {
	return array(
		'Black Ops' => 'blops', 'Heavy Interdiction Cruiser' => 'hic', 'Interdictor' => 'dictor',
		'Logistics' => 'logi', 'Logistics Frigate' => 'logi', 'Force Auxiliary' => 'fax',
		'Carrier' => 'capital', 'Dreadnought' => 'capital', 'Lancer Dreadnought' => 'capital',
		'Supercarrier' => 'super', 'Titan' => 'super',
		'Stealth Bomber' => 'bomber', 'Force Recon Ship' => 'recon', 'Combat Recon Ship' => 'recon',
		'Command Ship' => 'command', 'Command Destroyer' => 'command', 'Marauder' => 'marauder',
		'Covert Ops' => 'covops',
	);
}

function tp_intel_tag_meta() {
	return array(
		'cyno' => array('Cyno', 'bad', 'Lost ships with a cynosural field generator fitted'),
		'covert-cyno' => array('Covert cyno', 'bad', 'Lost ships with a covert cyno fitted: black ops bridge'),
		'ind-cyno' => array('Ind cyno', 'warn', 'Lost ships with an industrial cyno fitted'),
		'bait' => array('Bait?', 'bad', 'Died in fights where they were also on kills within minutes, in the same system: looks like bait. A guess from killmails.'),
		'booster' => array('Booster', 'warn', 'Fits command bursts'),
		'bubbler' => array('Bubbles', 'warn', 'Fits warp disruption bubbles'),
		'smartbomb' => array('Smartbombs', 'warn', 'Fits or kills with smartbombs'),
		'cloaky' => array('Cloaky', 'warn', 'Fits a cloak'),
		'blops' => array('Black Ops', 'bad', 'Flies Black Ops battleships'),
		'hic' => array('HIC', 'warn', 'Flies Heavy Interdiction Cruisers'),
		'dictor' => array('Dictor', 'warn', 'Flies Interdictors'),
		'logi' => array('Logi', 'info', 'Flies logistics'),
		'fax' => array('FAX', 'warn', 'Flies Force Auxiliaries'),
		'capital' => array('Capitals', 'bad', 'Flies carriers or dreadnoughts'),
		'super' => array('Supers', 'bad', 'Flies supercarriers or titans'),
		'bomber' => array('Bomber', 'warn', 'Flies stealth bombers'),
		'recon' => array('Recon', 'warn', 'Flies recon ships'),
		'command' => array('Command', 'info', 'Flies command ships or command destroyers'),
		'escalates' => array('Escalates', 'bad', 'Their kills often bring capitals or a far bigger gang than the pilots online on your mask: expect overwhelming retaliation. A guess from killmails, NPSI fleets left out.'),
		'outnumbers' => array('Outnumbers you', 'warn', 'Their kills usually bring a bigger gang than the pilots online on your mask, or a capital now and then, though not overwhelming: expect to be outnumbered. A guess from killmails, NPSI fleets left out.'),
		'fair-fight' => array('Fair fight', 'ok', 'Their kills are usually by gangs no bigger than the pilots online on your mask, without capitals: a fight your mask could take. A guess from killmails, NPSI fleets left out.'),
		'marauder' => array('Marauder', 'warn', 'Flies marauders'),
		'covops' => array('Scout', 'info', 'Flies covert ops frigates'),
		'awox' => array('Awoxer', 'bad', 'zKillboard marked kills of their own corp/alliance mates (awox)'),
		'ganker' => array('Ganker', 'warn', 'On highsec ganks (zKillboard "ganked" label)'),
	);
}

/**
 * Whether a kill was made by an NPSI-style mixed fleet (public roams such as
 * Spectre Fleet or Bombers Bar): pilots from many unrelated groups, none of
 * them leading. Those say nothing about who a pilot or group flies with, so
 * "Flies with" leaves them out. NPSI pilots keep their own corps, so the
 * mix of groups is the only sign on the mail.
 * A kill counts when it has at least $minPilots player attackers from at
 * least $minGroups groups (alliance, or corp without one; each NPC corp pilot
 * is a group of their own) and the largest group is under $maxLead of them.
 * Seven pilots is enough: small NPSI gangs (one pilot each from half a dozen
 * groups) are as common as big ones on a corp's kills.
 */
function tp_intel_mixed_fleet(array $km, $minPilots = 7, $minGroups = 6, $maxLead = 0.4) {
	$attackers = isset($km['attackers']) && is_array($km['attackers']) ? $km['attackers'] : array();
	$groups = array();
	$pilots = 0;
	foreach ($attackers as $a) {
		if (empty($a['character_id'])) continue;	// NPCs and structures
		$pilots++;
		if (!empty($a['alliance_id'])) $k = 'a' . (int) $a['alliance_id'];
		else if (!empty($a['corporation_id']) && !tp_intel_npc_corp($a['corporation_id'])) $k = 'c' . (int) $a['corporation_id'];
		else $k = 'p' . (int) $a['character_id'];	// NPC corp: unaffiliated
		$groups[$k] = (isset($groups[$k]) ? $groups[$k] : 0) + 1;
	}
	if ($pilots < $minPilots || count($groups) < $minGroups) return false;
	return max($groups) / $pilots < $maxLead;
}

/**
 * Build a profile from ESI killmails.
 *   $kills:  killmails the pilot was an attacker on
 *   $losses: killmails the pilot was the victim of
 *   $zkb:    killmail_id => zkb block from zKillboard (labels, awox)
 *   $names:  typeID => item name (modules, weapons)
 *   $groups: typeID => group name (ships)
 */
function tp_intel_profile($characterID, array $kills, array $losses, array $zkb, array $names, array $groups, $maskActive = null) {
	$characterID = (int) $characterID;
	$counts = array();
	$hit = function($tag, $kmID) use (&$counts) { $counts[$tag][$kmID] = true; };

	// Modules on losses.
	foreach ($losses as $id => $km) {
		$items = isset($km['victim']['items']) && is_array($km['victim']['items']) ? $km['victim']['items'] : array();
		foreach ($items as $it) {
			$n = isset($it['item_type_id'], $names[$it['item_type_id']]) ? $names[$it['item_type_id']] : '';
			if ($n === '') continue;
			foreach (tp_intel_item_rules() as $rule) {
				if (preg_match($rule[0], $n)) { $hit($rule[1], $id); break; }
			}
		}
		if (isset($km['victim']['ship_type_id'], $groups[$km['victim']['ship_type_id']])) {
			$g = $groups[$km['victim']['ship_type_id']];
			$rules = tp_intel_group_rules();
			if (isset($rules[$g])) $hit($rules[$g], $id);
		}
	}

	// Hulls and weapons on kills, and who else was on them.
	$attackerTotal = 0;
	$corpShare = array();
	$allianceShare = array();
	$mine = array(); // the pilot's own attacker entry per kill
	$mixed = 0;      // kills by NPSI-style mixed fleets, left out of flyWith
	$gangs = array();   // player attackers on each of the group's own kills
	$capKills = 0;      // of those, kills with a capital, super or FAX on the mail
	$capGroups = array('Carrier' => 1, 'Dreadnought' => 1, 'Lancer Dreadnought' => 1, 'Force Auxiliary' => 1, 'Supercarrier' => 1, 'Titan' => 1);
	foreach ($kills as $id => $km) {
		$attackers = isset($km['attackers']) && is_array($km['attackers']) ? $km['attackers'] : array();
		$attackerTotal += count($attackers);
		$corps = array();
		$alliances = array();
		$isMixed = tp_intel_mixed_fleet($km);
		if ($isMixed) $mixed++;
		else {
			$pilots = 0;
			$caps = false;
			foreach ($attackers as $a) {
				if (empty($a['character_id'])) continue;
				$pilots++;
				if (isset($a['ship_type_id'], $groups[$a['ship_type_id']], $capGroups[$groups[$a['ship_type_id']]])) $caps = true;
			}
			if ($pilots > 0) { $gangs[] = $pilots; if ($caps) $capKills++; }
		}
		foreach ($attackers as $a) {
			$cid = isset($a['character_id']) ? (int) $a['character_id'] : 0;
			if ($cid === $characterID) { $mine[$id] = $a; continue; }
			if ($cid <= 0 || $isMixed) continue; // NPCs and structures; NPSI fleets say nothing about company
			if (!empty($a['corporation_id'])) $corps[(int) $a['corporation_id']] = true;
			if (!empty($a['alliance_id'])) $alliances[(int) $a['alliance_id']] = true;
		}
		foreach ($corps as $c => $_) $corpShare[$c] = (isset($corpShare[$c]) ? $corpShare[$c] : 0) + 1;
		foreach ($alliances as $a => $_) $allianceShare[$a] = (isset($allianceShare[$a]) ? $allianceShare[$a] : 0) + 1;

		if (isset($mine[$id])) {
			$a = $mine[$id];
			if (isset($a['ship_type_id'], $groups[$a['ship_type_id']])) {
				$rules = tp_intel_group_rules();
				$g = $groups[$a['ship_type_id']];
				if (isset($rules[$g])) $hit($rules[$g], $id);
			}
			if (isset($a['weapon_type_id'], $names[$a['weapon_type_id']]) && preg_match('/Smartbomb/i', $names[$a['weapon_type_id']])) $hit('smartbomb', $id);
		}
		$z = isset($zkb[$id]) ? $zkb[$id] : array();
		$labels = isset($z['labels']) && is_array($z['labels']) ? $z['labels'] : array();
		if (!empty($z['awox']) || in_array('awox', $labels, true)) $hit('awox', $id);
		if (in_array('ganked', $labels, true)) $hit('ganker', $id);
	}

	// Bait: a loss with a crowd on it, in a system where the pilot was also
	// on a kill from 20 minutes before to 10 minutes after.
	foreach ($losses as $id => $km) {
		$n = isset($km['attackers']) ? count($km['attackers']) : 0;
		if ($n < 5 || !isset($km['killmail_time'], $km['solar_system_id'])) continue;
		$t = strtotime($km['killmail_time']);
		foreach ($kills as $k) {
			if (!isset($k['killmail_time'], $k['solar_system_id']) || $k['solar_system_id'] !== $km['solar_system_id']) continue;
			$dt = strtotime($k['killmail_time']) - $t;
			if ($dt >= -1200 && $dt <= 600) { $hit('bait', $id); break; }
		}
	}

	// How hard they hit back: the top end of their usual gang (75th
	// percentile, so one big brawl doesn't decide it) and how often capitals
	// land on their kills, against the pilots online on the mask.
	$force = tp_intel_force($gangs, $capKills, $maskActive);

	// Rare, telling signals count from one mail; the rest need two.
	$strong = array('cyno', 'covert-cyno', 'ind-cyno', 'blops', 'super', 'awox');
	$meta = tp_intel_tag_meta();
	$tags = array();
	foreach ($meta as $key => $m) {
		$n = isset($counts[$key]) ? count($counts[$key]) : 0;
		if ($n === 0 || ($n < 2 && !in_array($key, $strong, true))) continue;
		$tags[] = array('key' => $key, 'label' => $m[0], 'level' => $m[1], 'title' => $m[2], 'count' => $n);
	}
	if ($force['verdict'] !== null) {
		$m = $meta[$force['verdict']];
		$tags[] = array('key' => $force['verdict'], 'label' => $m[0], 'level' => $m[1], 'title' => $m[2], 'count' => $force['support']);
	}

	$counted = count($kills) - $mixed;
	$top = function(array $share) use ($counted) {
		arsort($share);
		$out = array();
		foreach (array_slice($share, 0, 5, true) as $id => $n) {
			$out[] = array('id' => (int) $id, 'kills' => $n, 'share' => $counted ? round($n / $counted, 2) : 0);
		}
		return $out;
	};
	return array(
		'tags' => $tags,
		'force' => $force,
		'flyWith' => array('corporations' => $top($corpShare), 'alliances' => $top($allianceShare)),
		'npsiSkipped' => $mixed,
		'avgFleet' => count($kills) ? round($attackerTotal / count($kills), 1) : null,
		'sample' => array('kills' => count($kills), 'losses' => count($losses)),
	);
}

/**
 * Whether a pilot's group is likely to hit back harder than the mask can
 * take ('escalates'), or with a gang the mask could fight ('fair-fight').
 *   $gangs:      player attackers on each of their own (non-NPSI) kills
 *   $capKills:   how many of those had a capital, super or FAX on the mail
 *   $maskActive: pilots online on the mask now (null: unknown)
 * Needs 5 kills to say anything. Escalates: capitals on at least 2 kills and
 * 15% of them, or a usual gang (75th percentile) of 15+ pilots and at least
 * twice the mask's. Fair fight: no capitals and a usual gang no bigger than
 * the mask's online pilots (plus 2, or a quarter, whichever is more).
 * Outnumbers: anything in between, when the mask's size is known.
 * Returns {typical, kills, capKills, maskActive, verdict, support}.
 */
function tp_intel_force(array $gangs, $capKills, $maskActive = null) {
	$n = count($gangs);
	$out = array('typical' => null, 'kills' => $n, 'capKills' => (int) $capKills, 'maskActive' => $maskActive === null ? null : (int) $maskActive, 'verdict' => null, 'support' => 0);
	if ($n === 0) return $out;
	sort($gangs);
	$typical = $gangs[(int) floor(0.75 * ($n - 1))];
	$out['typical'] = $typical;
	if ($n < 5) return $out;
	$active = $maskActive === null ? null : max(1, (int) $maskActive);
	$big = $active === null ? 15 : max(15, 2 * $active);
	if ($capKills >= 2 && $capKills >= 0.15 * $n) {
		$out['verdict'] = 'escalates';
		$out['support'] = $capKills;
	} else if ($typical >= $big) {
		$out['verdict'] = 'escalates';
		$out['support'] = count(array_filter($gangs, function($g) use ($big) { return $g >= $big; }));
	} else if ($active !== null && $capKills === 0 && $typical <= max($active + 2, (int) ceil($active * 1.25))) {
		$out['verdict'] = 'fair-fight';
		$out['support'] = $n;
	} else if ($active !== null) {
		$out['verdict'] = 'outnumbers';
		$out['support'] = $n;
	}
	return $out;
}

/** Newest $n entries of a zKillboard list answer, as killmail_id => zkb. */
function tp_intel_newest($list, $n) {
	$out = array();
	if (!is_array($list)) return $out;
	foreach ($list as $row) {
		if (isset($row['killmail_id'], $row['zkb']['hash'])) $out[(int) $row['killmail_id']] = $row['zkb'];
	}
	krsort($out); // killmail IDs rise with time
	return array_slice($out, 0, $n, true);
}

// ---------------------------------------------------------------------------
// Shared intel map: what a scout's paste stores for the mask. The browser
// sends it, other pilots on the mask see it, so every field is rebuilt here
// with fixed types and lengths, and tag labels come from tp_intel_tag_meta()
// rather than from the client.

if (!defined('TP_INTEL_PIN_MAX_AGE')) define('TP_INTEL_PIN_MAX_AGE', 7200);

function tp_intel_clean_pin($pilots) {
	$str = function($v, $max = 100) { return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : ''; };
	$int = function($v) { return is_numeric($v) ? (int) $v : 0; };
	$num = function($v) { return is_numeric($v) ? (float) $v : 0.0; };
	$ref = function($v) use ($str, $int) {
		return is_array($v) && $int(isset($v['id']) ? $v['id'] : 0) > 0 ? array('id' => $int($v['id']), 'name' => $str(isset($v['name']) ? $v['name'] : '')) : null;
	};
	$meta = tp_intel_tag_meta();
	$out = array();
	foreach (is_array($pilots) ? array_slice($pilots, 0, TP_INTEL_MAX_PILOTS) : array() as $p) {
		if (!is_array($p) || $int(isset($p['id']) ? $p['id'] : 0) <= 0) continue;
		$ships = array();
		foreach (isset($p['ships']) && is_array($p['ships']) ? array_slice($p['ships'], 0, 5) : array() as $s) {
			if ($r = $ref($s)) $ships[] = $r;
		}
		$stats = null;
		if (isset($p['stats']) && is_array($p['stats'])) {
			$s = $p['stats'];
			$top = array();
			foreach (isset($s['topShips']) && is_array($s['topShips']) ? array_slice($s['topShips'], 0, 5) : array() as $t) {
				if (is_array($t) && ($r = $ref($t))) $top[] = $r + array('kills' => $int(isset($t['kills']) ? $t['kills'] : 0));
			}
			$stats = array(
				'known' => !empty($s['known']),
				'kills' => $int(isset($s['kills']) ? $s['kills'] : 0), 'losses' => $int(isset($s['losses']) ? $s['losses'] : 0),
				'iskDestroyed' => $num(isset($s['iskDestroyed']) ? $s['iskDestroyed'] : 0), 'iskLost' => $num(isset($s['iskLost']) ? $s['iskLost'] : 0),
				'solo' => $int(isset($s['solo']) ? $s['solo'] : 0), 'danger' => max(0, min(100, $int(isset($s['danger']) ? $s['danger'] : 0))),
				'gang' => max(0, min(100, $int(isset($s['gang']) ? $s['gang'] : 0))), 'recentKills' => $int(isset($s['recentKills']) ? $s['recentKills'] : 0),
				'lastActiveMonth' => isset($s['lastActiveMonth']) && is_string($s['lastActiveMonth']) && preg_match('/^\d{4}-\d{2}$/', $s['lastActiveMonth']) ? $s['lastActiveMonth'] : null,
				'topShips' => $top,
				'secStatus' => isset($s['secStatus']) && is_numeric($s['secStatus']) ? round((float) $s['secStatus'], 1) : null,
			);
		}
		$profile = null;
		if (isset($p['profile']) && is_array($p['profile'])) {
			$pr = $p['profile'];
			$tags = array();
			foreach (isset($pr['tags']) && is_array($pr['tags']) ? $pr['tags'] : array() as $t) {
				$k = is_array($t) && isset($t['key']) && is_string($t['key']) ? $t['key'] : '';
				if (!isset($meta[$k])) continue;
				$tags[] = array('key' => $k, 'label' => $meta[$k][0], 'level' => $meta[$k][1], 'title' => $meta[$k][2], 'count' => max(1, $int(isset($t['count']) ? $t['count'] : 1)));
			}
			$fly = array('corporations' => array(), 'alliances' => array());
			foreach (array_keys($fly) as $kind) {
				foreach (isset($pr['flyWith'][$kind]) && is_array($pr['flyWith'][$kind]) ? array_slice($pr['flyWith'][$kind], 0, 5) : array() as $o) {
					if (is_array($o) && ($r = $ref($o))) $fly[$kind][] = $r + array('kills' => $int(isset($o['kills']) ? $o['kills'] : 0), 'share' => (float) max(0, min(1, round($num(isset($o['share']) ? $o['share'] : 0), 2))));
				}
			}
			$f = isset($pr['force']) && is_array($pr['force']) ? $pr['force'] : null;
			$force = $f && isset($f['kills']) && is_numeric($f['kills']) && $f['kills'] > 0 ? array(
				'typical' => max(0, $int(isset($f['typical']) ? $f['typical'] : 0)), 'kills' => $int($f['kills']), 'capKills' => max(0, $int(isset($f['capKills']) ? $f['capKills'] : 0)),
				'maskActive' => isset($f['maskActive']) && is_numeric($f['maskActive']) ? max(0, $int($f['maskActive'])) : null,
			) : null;
			$profile = array(
				'tags' => $tags, 'flyWith' => $fly, 'force' => $force,
				'avgFleet' => isset($pr['avgFleet']) && is_numeric($pr['avgFleet']) ? round((float) $pr['avgFleet'], 1) : null,
				'sample' => array('kills' => $int(isset($pr['sample']['kills']) ? $pr['sample']['kills'] : 0), 'losses' => $int(isset($pr['sample']['losses']) ? $pr['sample']['losses'] : 0)),
			);
		}
		$war = null;
		if (isset($p['war']) && is_array($p['war']) && $int(isset($p['war']['id']) ? $p['war']['id'] : 0) > 0) {
			$war = array('id' => $int($p['war']['id']), 'live' => !empty($p['war']['live']));
		}
		$history = null;
		if (isset($p['history']) && is_array($p['history'])) {
			$h = $p['history'];
			$opt = function($k) use ($h, $int) { return isset($h[$k]) && is_numeric($h[$k]) ? $int($h[$k]) : null; };
			$prev = array();
			foreach (isset($h['previous']) && is_array($h['previous']) ? array_slice($h['previous'], 0, 3) : array() as $c) if ($r = $ref($c)) $prev[] = $r;
			$history = array(
				'born' => isset($h['born']) && is_string($h['born']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $h['born']) ? $h['born'] : null,
				'ageDays' => $opt('ageDays'), 'corpDays' => $opt('corpDays'), 'corps' => (int) $opt('corps'), 'previous' => $prev,
			);
		}
		$out[] = array(
			'id' => $int($p['id']), 'name' => $str(isset($p['name']) ? $p['name'] : '', 37),
			'ships' => $ships, 'corporation' => $ref(isset($p['corporation']) ? $p['corporation'] : null), 'alliance' => $ref(isset($p['alliance']) ? $p['alliance'] : null),
			'stats' => $stats, 'profile' => $profile, 'war' => $war, 'history' => $history,
		);
	}
	return $out;
}

// ---------------------------------------------------------------------------
// Structures from D-Scan and overview pastes, and who owns them.
//
// D-Scan lines are "typeID <tab> name <tab> type <tab> distance"; overview
// lines are whatever columns the player set up, so as with pilots nothing
// relies on column order. A line is a structure when one of its cells is the
// exact name of a structure type. Its owner is read from an overview
// Corporation or Alliance column when the paste has one; otherwise it is
// worked out from the system's killmails (tp_intel_system_evidence()).

/** NPC corporations have IDs from 1,000,000 to 1,999,999; factions and other NPC owners sit below that. */
function tp_intel_npc_corp($id) {
	$id = (int) $id;
	return $id > 0 && $id < 2000000;
}

/**
 * Is this type (an entry of tp_esi_type_info()) a structure worth listing
 * from a paste? Upwell structures, sovereignty structures, customs offices
 * and skyhooks, and POS control towers (not every POS module).
 */
function tp_intel_is_structure($info) {
	if (!is_array($info)) return false;
	$cat = isset($info['categoryID']) ? (int) $info['categoryID'] : 0;
	$grp = isset($info['groupID']) ? (int) $info['groupID'] : 0;
	return in_array($cat, array(65, 46, 40), true) || $grp === 365;
}

/**
 * Which kind of player-owned thing a type belongs to, so killmail evidence
 * can be matched to a pasted structure: on killmails a citadel often shows
 * up as its weapon module or its fighters, and a POS as its guns.
 * Returns 'upwell', 'pos', 'orbital', 'sov' or null.
 */
function tp_intel_structure_family($info) {
	if (!is_array($info)) return null;
	$cat = isset($info['categoryID']) ? (int) $info['categoryID'] : 0;
	$name = isset($info['name']) ? (string) $info['name'] : '';
	if ($cat === 65 || $cat === 66 || strpos($name, 'Standup ') === 0) return 'upwell';
	if ($cat === 23) return 'pos';
	if ($cat === 46) return 'orbital';
	if ($cat === 40) return 'sov';
	return null;
}

/**
 * Structures in a paste.
 *   $lines:    tp_intel_lines()
 *   $resolved: tp_esi_ids() answer (inventory_types, corporations, alliances)
 *   $typeInfo: typeID => tp_esi_type_info() entry
 * Returns list of array('type' => {id, name, group}, 'name', 'corporation',
 * 'alliance', 'tickers' => {corporation, alliance}, 'count'), one per
 * structure type and name.
 */
function tp_intel_structures(array $lines, array $resolved, array $typeInfo) {
	$types = isset($resolved['inventory_types']) ? $resolved['inventory_types'] : array();
	$corps = isset($resolved['corporations']) ? $resolved['corporations'] : array();
	$alliances = isset($resolved['alliances']) ? $resolved['alliances'] : array();
	$out = array();
	foreach ($lines as $line) {
		// The type cell is a whole cell naming a structure type.
		$raw = array_map(function($c) { return trim(preg_replace('/\s+/u', ' ', $c)); }, explode("\t", $line['raw']));
		$type = null;
		$typeCell = null;
		if (isset($line['typeID'], $typeInfo[$line['typeID']]) && tp_intel_is_structure($typeInfo[$line['typeID']])) {
			$type = array('id' => $line['typeID'], 'name' => $typeInfo[$line['typeID']]['name']);
			$typeCell = 2;
		}
		if ($type === null) foreach ($raw as $i => $c) {
			$k = mb_strtolower($c);
			if (isset($types[$k], $typeInfo[$types[$k]['id']]) && tp_intel_is_structure($typeInfo[$types[$k]['id']])) {
				$type = $types[$k];
				$typeCell = $i;
				break;
			}
		}
		if ($type === null) continue;
		$info = $typeInfo[$type['id']];
		$name = '';
		$corp = null;
		$alliance = null;
		$tickers = array('corporation' => null, 'alliance' => null);
		foreach ($raw as $i => $c) {
			if ($i === $typeCell || $c === '' || $c === '-') continue;
			$k = mb_strtolower($c);
			if (isset($corps[$k]) && !$corp) { $corp = $corps[$k]; continue; }
			if (isset($alliances[$k]) && !$alliance) { $alliance = $alliances[$k]; continue; }
			if (preg_match('/^\[([^\]]{1,10})\]$/u', $c, $m)) { $tickers['corporation'] = $m[1]; continue; }
			if (preg_match('/^<([^>]{1,10})>$/u', $c, $m)) { $tickers['alliance'] = $m[1]; continue; }
			// Distances, typeIDs and other numbers; the type or group again (Type and Group columns).
			if (preg_match('/^[-+]?[\d.,\s]+\s*(m|km|au|isk|%|m\/s)?$/iu', $c)) continue;
			if ($k === mb_strtolower($type['name']) || ($info['group'] !== '' && $k === mb_strtolower($info['group']))) continue;
			if ($name === '') $name = mb_substr($c, 0, 100);
		}
		$key = $type['id'] . '|' . mb_strtolower($name);
		if (!isset($out[$key])) {
			$out[$key] = array(
				'type' => array('id' => (int) $type['id'], 'name' => $type['name'], 'group' => $info['group'], 'family' => tp_intel_structure_family($info)),
				'name' => $name, 'corporation' => $corp, 'alliance' => $alliance, 'tickers' => $tickers, 'count' => 0,
			);
		}
		$out[$key]['count']++;
		// A later line may carry the owner columns an earlier one lacked.
		if (!$out[$key]['corporation'] && $corp) $out[$key]['corporation'] = $corp;
		if (!$out[$key]['alliance'] && $alliance) $out[$key]['alliance'] = $alliance;
	}
	return array_values($out);
}

/**
 * Read a system's killmails (newest first, full ESI shape) for:
 *   sightings: structures and other player-owned things with no pilot
 *              (citadels, POS guns, deployables) that shot at someone
 *              ('shot') or died ('lost'), per type and owning corp;
 *   residents: the alliances (or corps, when they have none) on kills and
 *              losses there, most active first, with the number of days
 *              they were seen (days) and, per structure-owning corp, how
 *              many of their kills that corp's structure shot on too
 *              (withStructure: corpID => kills).
 * Returns array('sightings' => [...], 'residents' => [...], 'sample' => {mails, from, to}).
 */
function tp_intel_system_evidence(array $mails, $maxResidents = 10) {
	$sightings = array();
	$residents = array();
	$from = null;
	$to = null;
	$see = function($typeID, $corpID, $allianceID, $how, $t, $kmID) use (&$sightings) {
		$key = $typeID . ':' . $corpID;
		if (!isset($sightings[$key])) {
			$sightings[$key] = array('typeID' => $typeID, 'corporationID' => $corpID, 'allianceID' => $allianceID ?: null, 'shot' => 0, 'lost' => 0, 'last' => $t, 'first' => $t, 'killmailID' => $kmID);
		}
		$s = &$sightings[$key];
		$s[$how]++;
		if ($t > $s['last']) { $s['last'] = $t; $s['killmailID'] = $kmID; $s['allianceID'] = $allianceID ?: null; }
		if ($t < $s['first']) $s['first'] = $t;
	};
	$org = function($p) {
		if (!empty($p['alliance_id'])) return array('alliance', (int) $p['alliance_id']);
		if (!empty($p['corporation_id']) && !tp_intel_npc_corp($p['corporation_id'])) return array('corporation', (int) $p['corporation_id']);
		return null;
	};
	$count = function($o, $field, $t) use (&$residents) {
		$key = $o[0] . ':' . $o[1];
		if (!isset($residents[$key])) $residents[$key] = array('kind' => $o[0], 'id' => $o[1], 'kills' => 0, 'losses' => 0, 'last' => $t, 'dayset' => array(), 'withStructure' => array());
		$residents[$key][$field]++;
		if ($t > $residents[$key]['last']) $residents[$key]['last'] = $t;
		if ($t) $residents[$key]['dayset'][gmdate('Y-m-d', $t)] = true;
	};
	foreach ($mails as $kmID => $km) {
		if (!isset($km['victim'], $km['attackers']) || !is_array($km['attackers'])) continue;
		$t = isset($km['killmail_time']) ? (int) strtotime($km['killmail_time']) : 0;
		if ($t) { $from = $from === null ? $t : min($from, $t); $to = $to === null ? $t : max($to, $t); }
		$kmID = isset($km['killmail_id']) ? (int) $km['killmail_id'] : (int) $kmID;

		$v = $km['victim'];
		$vCorp = isset($v['corporation_id']) ? (int) $v['corporation_id'] : 0;
		if (empty($v['character_id'])) {
			if ($vCorp && !tp_intel_npc_corp($vCorp) && !empty($v['ship_type_id'])) $see((int) $v['ship_type_id'], $vCorp, isset($v['alliance_id']) ? (int) $v['alliance_id'] : 0, 'lost', $t, $kmID);
		} elseif ($o = $org($v)) {
			$count($o, 'losses', $t);
		}

		$seenShooter = array();
		$seenOrg = array();
		// Player-owned things with no pilot on the attackers (a citadel, POS guns): their owners
		$structCorps = array();
		foreach ($km['attackers'] as $a) {
			$aCorp = isset($a['corporation_id']) ? (int) $a['corporation_id'] : 0;
			if (empty($a['character_id']) && $aCorp && !tp_intel_npc_corp($aCorp) && !empty($a['ship_type_id'])) $structCorps[$aCorp] = true;
		}
		foreach ($km['attackers'] as $a) {
			$aCorp = isset($a['corporation_id']) ? (int) $a['corporation_id'] : 0;
			if (empty($a['character_id'])) {
				if (!$aCorp || tp_intel_npc_corp($aCorp) || empty($a['ship_type_id'])) continue;
				$key = (int) $a['ship_type_id'] . ':' . $aCorp;
				if (isset($seenShooter[$key])) continue;
				$seenShooter[$key] = true;
				$see((int) $a['ship_type_id'], $aCorp, isset($a['alliance_id']) ? (int) $a['alliance_id'] : 0, 'shot', $t, $kmID);
			} elseif ($o = $org($a)) {
				$key = $o[0] . ':' . $o[1];
				if (isset($seenOrg[$key])) continue;
				$seenOrg[$key] = true;
				$count($o, 'kills', $t);
				foreach ($structCorps as $sc => $_) {
					$ws = &$residents[$key]['withStructure'];
					$ws[$sc] = (isset($ws[$sc]) ? $ws[$sc] : 0) + 1;
					unset($ws);
				}
			}
		}
	}
	$sightings = array_values($sightings);
	usort($sightings, function($a, $b) { return $b['last'] - $a['last']; });
	foreach ($residents as &$r) { $r['days'] = count($r['dayset']); unset($r['dayset']); }
	unset($r);
	$residents = array_values($residents);
	usort($residents, function($a, $b) {
		$d = ($b['kills'] + $b['losses']) - ($a['kills'] + $a['losses']);
		return $d ?: $b['last'] - $a['last'];
	});
	return array(
		'sightings' => $sightings,
		'residents' => array_slice($residents, 0, $maxResidents),
		'sample' => array('mails' => count($mails), 'from' => $from, 'to' => $to),
	);
}

// Known nomad and roaming hunter groups (alliance or corp IDs): seen killing in
// a hole, but not the people living there. WiNGSPAN Delivery Network and its
// corp by default; set TP_INTEL_NOMADS in config.php to a comma-separated list.
if (!defined('TP_INTEL_NOMADS')) define('TP_INTEL_NOMADS', '99006319,98330748');

/** The TP_INTEL_NOMADS IDs as a set. */
function tp_intel_nomads() {
	$out = array();
	foreach (explode(',', (string) TP_INTEL_NOMADS) as $id) if ((int) trim($id) > 0) $out[(int) trim($id)] = true;
	return $out;
}

/**
 * Where a group's recent kills were (zKillboard kills, full ESI shape):
 * array('share' => fraction in $systemID, 'systems' => distinct systems, 'kills' => n).
 */
function tp_intel_roaming(array $kills, $systemID) {
	$systems = array();
	$here = 0;
	foreach ($kills as $km) {
		if (empty($km['solar_system_id'])) continue;
		$systems[(int) $km['solar_system_id']] = true;
		if ((int) $km['solar_system_id'] === (int) $systemID) $here++;
	}
	$n = array_sum(array_map(function($km) { return empty($km['solar_system_id']) ? 0 : 1; }, $kills));
	return array('share' => $n ? $here / $n : 0, 'systems' => count($systems), 'kills' => $n);
}

/**
 * Who most likely runs a structure whose owner corp may be a holding corp
 * (a corp of a handful of alts, up to 10, set up only to own structures).
 *   $owner:     array('id', 'alliance' => id|null, 'members' => n|null,
 *               'ceoCorps' => [corp IDs the CEO was in], 'ceoAlliances' => [their alliance IDs])
 *   $residents: tp_intel_system_evidence() residents, each optionally with
 *               'roam' => tp_intel_roaming() of their recent kills
 *   $nomads:    tp_intel_nomads()
 * Returns array('holding' => bool, 'why' => [..], 'candidates' => [{kind, id,
 * score, confidence: high|medium|low, nomad, reasons: [..]}], best first).
 * Signals, strongest first: the owner corp sits in the group's alliance; the
 * holding corp's CEO came from the group; the group's pilots fight on the
 * same killmails as the structure; they kill here often, on many days, and
 * most of their kills are here. Known nomads and wide roamers count for less.
 */
function tp_intel_operator(array $owner, array $residents, array $nomads = array()) {
	$oid = (int) $owner['id'];
	$oAlliance = !empty($owner['alliance']) ? (int) $owner['alliance'] : 0;
	$members = isset($owner['members']) ? $owner['members'] : null;
	$ceoCorps = array_flip(array_map('intval', isset($owner['ceoCorps']) ? $owner['ceoCorps'] : array()));
	$ceoAlliances = array_flip(array_map('intval', isset($owner['ceoAlliances']) ? $owner['ceoAlliances'] : array()));

	// Is the owner itself the one active here?
	$ownActivity = 0;
	foreach ($residents as $r) {
		if (($r['kind'] === 'corporation' && (int) $r['id'] === $oid) || ($oAlliance && $r['kind'] === 'alliance' && (int) $r['id'] === $oAlliance)) $ownActivity += $r['kills'] + $r['losses'];
	}
	$why = array();
	if ($members !== null && $members <= 10) $why[] = $members . ($members === 1 ? ' member' : ' members');
	if (!$ownActivity) $why[] = 'none of its pilots on kills or losses here';
	$holding = $members !== null && $members <= 10 && !$ownActivity;

	$out = array();
	foreach ($residents as $r) {
		$id = (int) $r['id'];
		$isOwner = ($r['kind'] === 'corporation' && $id === $oid) || ($oAlliance && $r['kind'] === 'alliance' && $id === $oAlliance);
		$score = 0;
		$reasons = array();
		if ($isOwner) { $score += 100; $reasons[] = $r['kind'] === 'alliance' ? 'the owner corp is in this alliance' : 'the owner corp itself'; }
		if (($r['kind'] === 'corporation' && isset($ceoCorps[$id])) || ($r['kind'] === 'alliance' && isset($ceoAlliances[$id]))) {
			$score += 45; $reasons[] = "the owner corp's CEO was in it";
		}
		$with = isset($r['withStructure'][$oid]) ? (int) $r['withStructure'][$oid] : 0;
		if ($with) { $score += min(45, 15 * $with); $reasons[] = 'fought alongside the structure on ' . $with . ($with === 1 ? ' kill' : ' kills'); }
		$days = isset($r['days']) ? (int) $r['days'] : 0;
		if ($r['kills']) { $score += min(20, $r['kills']); $reasons[] = $r['kills'] . ($r['kills'] === 1 ? ' kill' : ' kills') . ' here on ' . $days . ($days === 1 ? ' day' : ' days'); }
		$score += 3 * min(10, $days);
		$roam = isset($r['roam']) ? $r['roam'] : null;
		if ($roam && $roam['kills'] >= 10) {
			$pct = (int) round(100 * $roam['share']);
			if ($roam['share'] >= 0.3) { $score += 15; $reasons[] = $pct . '% of their recent kills are here'; }
			elseif ($roam['share'] < 0.1 && $roam['systems'] >= 15) { $score *= 0.5; $reasons[] = 'roams: ' . $pct . '% of their recent kills here, across ' . $roam['systems'] . ' systems'; }
		}
		$nomad = isset($nomads[$id]);
		if ($nomad && !$isOwner) { $score *= 0.3; $reasons[] = 'a known nomad / hunting group'; }
		if ($score <= 0) continue;
		$out[] = array('kind' => $r['kind'], 'id' => $id, 'name' => isset($r['name']) ? $r['name'] : '', 'score' => (int) round($score),
			'confidence' => $score >= 80 ? 'high' : ($score >= 40 ? 'medium' : 'low'), 'nomad' => $nomad, 'reasons' => $reasons);
	}
	usort($out, function($a, $b) { return $b['score'] - $a['score']; });
	return array('holding' => $holding, 'why' => $why, 'candidates' => array_slice($out, 0, 3));
}

/**
 * Who a corp or alliance flies with and who it shoots, from its recent kills.
 *   $kills:   killmails the group was on (full ESI shape)
 *   $exclude: array('corporation' => [ids], 'alliance' => [ids]): the group
 *             itself (and a corp's own alliance), never counted as company.
 * Other pilots on the same kills are counted once per kill, by alliance, or
 * by corp when they have no alliance. Returns array('flyWith' => [{kind, id,
 * kills, share}], 'targets' => [{kind, id, kills}], 'avgFleet', 'sample').
 */
function tp_intel_org_associates(array $kills, array $exclude, $top = 8, $minWith = 2) {
	$exCorp = array_flip(array_map('intval', isset($exclude['corporation']) ? $exclude['corporation'] : array()));
	$exAlliance = array_flip(array_map('intval', isset($exclude['alliance']) ? $exclude['alliance'] : array()));
	$isUs = function($p) use ($exCorp, $exAlliance) {
		return (!empty($p['corporation_id']) && isset($exCorp[(int) $p['corporation_id']]))
			|| (!empty($p['alliance_id']) && isset($exAlliance[(int) $p['alliance_id']]));
	};
	$key = function($p) {
		if (!empty($p['alliance_id'])) return 'alliance:' . (int) $p['alliance_id'];
		if (!empty($p['corporation_id']) && !tp_intel_npc_corp($p['corporation_id'])) return 'corporation:' . (int) $p['corporation_id'];
		return null;
	};
	$with = array();
	$targets = array();
	$attackers = 0;
	$n = 0;
	$mixed = 0;	// NPSI-style mixed fleets: their victims still count as targets, their pilots not as company
	foreach ($kills as $km) {
		if (!isset($km['attackers'], $km['victim']) || !is_array($km['attackers'])) continue;
		$n++;
		$attackers += count($km['attackers']);
		$seen = array();
		if (tp_intel_mixed_fleet($km)) { $mixed++; }
		else foreach ($km['attackers'] as $a) {
			if (empty($a['character_id']) || $isUs($a)) continue;
			$k = $key($a);
			if ($k !== null) $seen[$k] = true;
		}
		foreach ($seen as $k => $_) $with[$k] = (isset($with[$k]) ? $with[$k] : 0) + 1;
		if (!$isUs($km['victim']) && ($k = $key($km['victim'])) !== null) $targets[$k] = (isset($targets[$k]) ? $targets[$k] : 0) + 1;
	}
	$counted = $n - $mixed;
	$list = function(array $counts, $withShare) use ($counted, $top) {
		arsort($counts);
		$out = array();
		foreach (array_slice($counts, 0, $top, true) as $k => $c) {
			list($kind, $id) = explode(':', $k);
			$row = array('kind' => $kind, 'id' => (int) $id, 'kills' => $c);
			if ($withShare) $row['share'] = $counted ? round($c / $counted, 2) : 0;
			$out[] = $row;
		}
		return $out;
	};
	// One shared kill is a chance meeting (a third party on the mail), not company.
	$with = array_filter($with, function($c) use ($minWith) { return $c >= $minWith; });
	return array(
		'flyWith' => $list($with, true),
		'targets' => $list($targets, false),
		'avgFleet' => $n ? round($attackers / $n, 1) : null,
		'sample' => $n,
		'npsiSkipped' => $mixed,
	);
}

/**
 * The parts of a zKillboard /api/stats/corporationID|allianceID/ answer the
 * org card shows: the pilot summary's numbers plus active pilots and the
 * week's top pilots and systems.
 */
function tp_intel_summarise_org_stats($stats) {
	$s = is_array($stats) ? $stats : array();
	$out = tp_intel_summarise_stats($s);
	unset($out['secStatus']);
	$out['activePilots'] = isset($s['activepvp']['characters']['count']) ? (int) $s['activepvp']['characters']['count'] : 0;
	$out['activeSystems'] = isset($s['activepvp']['systems']['count']) ? (int) $s['activepvp']['systems']['count'] : 0;
	$out['avgGang'] = isset($s['avgGangSize']) && is_numeric($s['avgGangSize']) ? round((float) $s['avgGangSize'], 1) : null;
	$out['topPilots'] = array();
	$out['topSystems'] = array();
	foreach (isset($s['topLists']) && is_array($s['topLists']) ? $s['topLists'] : array() as $list) {
		if (!isset($list['type']) || empty($list['values']) || !is_array($list['values'])) continue;
		foreach (array_slice($list['values'], 0, 5) as $v) {
			if ($list['type'] === 'character' && isset($v['characterID'])) {
				$out['topPilots'][] = array('id' => (int) $v['characterID'], 'name' => isset($v['characterName']) ? (string) $v['characterName'] : '', 'kills' => isset($v['kills']) ? (int) $v['kills'] : 0);
			} elseif ($list['type'] === 'solarSystem' && isset($v['solarSystemID'])) {
				$out['topSystems'][] = array(
					'id' => (int) $v['solarSystemID'], 'name' => isset($v['solarSystemName']) ? (string) $v['solarSystemName'] : '',
					'kills' => isset($v['kills']) ? (int) $v['kills'] : 0,
					'security' => isset($v['solarSystemSecurity']) && is_numeric($v['solarSystemSecurity']) ? round((float) $v['solarSystemSecurity'], 1) : null,
					'region' => isset($v['regionName']) ? (string) $v['regionName'] : '',
				);
			}
		}
	}
	return $out;
}

/**
 * Corporations and alliances named in a paste on their own: a name copied
 * from a Character Information window ("Pandemic Horde Inc." or
 * "Goonswarm Federation [CONDI]"), or a list of them. Lines that are pilots,
 * D-Scan or structures are left out, so an overview's Corporation column
 * doesn't list every pilot's corp again; a lone name that is both a pilot
 * and a corp or alliance is both.
 * Returns list of array('kind' => 'corporation'|'alliance', 'id', 'name').
 */
function tp_intel_orgs(array $lines, array $resolved, array $skipTypes = array(), $max = 20) {
	$chars = isset($resolved['characters']) ? $resolved['characters'] : array();
	$types = isset($resolved['inventory_types']) ? $resolved['inventory_types'] : array();
	$kinds = array('corporation' => 'corporations', 'alliance' => 'alliances');
	$out = array();
	foreach ($lines as $line) {
		if (isset($line['typeID'])) continue;
		$single = strpos($line['raw'], "\t") === false;
		$skip = false;
		foreach ($line['cells'] as $cell) {
			$k = mb_strtolower($cell);
			if (isset($types[$k]) && isset($skipTypes[$types[$k]['id']])) { $skip = true; break; }
			if (isset($chars[$k]) && !$single) { $skip = true; break; }
		}
		if ($skip) continue;
		foreach ($line['cells'] as $cell) {
			$k = mb_strtolower($cell);
			if (isset($chars[$k]) && $single && !isset($resolved['corporations'][$k]) && !isset($resolved['alliances'][$k])) continue 2;
			foreach ($kinds as $kind => $cat) {
				if (!isset($resolved[$cat][$k])) continue;
				$o = $resolved[$cat][$k];
				$key = $kind . ':' . $o['id'];
				if (!isset($out[$key]) && count($out) < $max) $out[$key] = array('kind' => $kind, 'id' => (int) $o['id'], 'name' => $o['name']);
			}
		}
	}
	return array_values($out);
}
