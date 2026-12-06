<?php
// Long-running reader for zKillboard's R2Z2 killmail stream (killfeed.inc.php).
// Stores every new kill in live_kills, keeps KILLFEED_KEEP_HOURS of them
// (default 24), and records its position in killfeed_state so a restart
// carries on where it stopped (R2Z2 keeps files for at least 24 hours).
//
// Run it as its own process, not from cron:
//   php killfeed.worker.php            the Docker stacks run it as the `killfeed` service
//   php killfeed.worker.php --once     read until caught up, then exit (for a quick check)
//
// Polite by construction: one request at a time, ~100 ms apart while there
// is a backlog, 6 s apart once caught up, and backing off on errors.

ini_set('display_errors', 'On');
date_default_timezone_set('UTC');

require('config.php');
require('db.php');
require_once('thirdparty.inc.php');
require_once('killfeed.inc.php');

$once = in_array('--once', $argv, true);
$keepHours = max(1, (int) (getenv('KILLFEED_KEEP_HOURS') ?: 24));

function kf_log($msg) { echo gmdate('Y-m-d H:i:s') . ' killfeed: ' . $msg . PHP_EOL; }

function kf_get($url) {
	$curl = curl_init($url);
	curl_setopt_array($curl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_USERAGENT => tp_user_agent(),
		CURLOPT_ENCODING => '',
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_TIMEOUT => 20,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS => 3,
		CURLOPT_HTTPHEADER => array('Accept: application/json'),
	));
	$raw = curl_exec($curl);
	$status = $raw === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
	return array($status, $raw === false ? null : json_decode($raw, true));
}

$stop = false;
if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
	pcntl_signal(SIGTERM, function() use (&$stop) { $stop = true; });
	pcntl_signal(SIGINT, function() use (&$stop) { $stop = true; });
}

// Wait for db-update.php to have created the tables.
while (!$stop) {
	try {
		$mysql->query('SELECT 1 FROM live_kills LIMIT 1');
		$mysql->query('SELECT 1 FROM killfeed_state LIMIT 1');
		break;
	} catch (PDOException $e) {
		kf_log('tables not created yet: open Tripwire in a browser once so db-update.php can add them; retrying in 30 s');
		if ($once) exit(0);
		sleep(30);
	}
}

$state = tp_killfeed_state($mysql);
$seq = $state['sequence'];
kf_log($seq === null ? 'starting at the current tip' : 'resuming at sequence ' . $seq);

$errors = 0;
$stored = 0;
$lastReport = time();
$lastPrune = 0;
$lastSave = 0;

while (!$stop) {
	$step = tp_killfeed_step($seq, 'kf_get', $errors);
	$seq = $step['seq'];
	$gotKill = false;

	if ($step['event'] === 'error') {
		$errors++;
		kf_log('R2Z2 request failed (HTTP ' . $step['status'] . '), waiting ' . round($step['sleep'] / 1000) . ' s');
	} else {
		$errors = 0;
	}
	if ($step['event'] === 'skip-ahead') kf_log('too far behind, jumping to sequence ' . $seq);

	if ($step['kill'] !== null) {
		$row = tp_killfeed_row($step['kill']);
		if ($row !== null) {
			try {
				tp_killfeed_store($mysql, $row);
				$stored++;
				$gotKill = true;
			} catch (PDOException $e) {
				kf_log('could not store kill ' . $row['killID'] . ': ' . $e->getMessage());
			}
		}
	}

	// Position and heartbeat: after every kill, and at least every 30 s while idle.
	if ($seq !== null && ($gotKill || time() - $lastSave >= 30) && $step['event'] !== 'error') {
		try { tp_killfeed_save_state($mysql, $seq, $gotKill); $lastSave = time(); } catch (PDOException $e) { kf_log('could not save state: ' . $e->getMessage()); }
	}

	if (time() - $lastPrune >= 600) {
		try { $n = tp_killfeed_prune($mysql, $keepHours); if ($n) kf_log('pruned ' . $n . ' kills older than ' . $keepHours . ' h'); } catch (PDOException $e) { kf_log('prune failed: ' . $e->getMessage()); }
		$lastPrune = time();
	}
	if (time() - $lastReport >= 600) {
		kf_log('stored ' . $stored . ' kills in the last 10 minutes, at sequence ' . $seq);
		$stored = 0;
		$lastReport = time();
	}

	if ($once && $step['event'] === 'caught-up') { kf_log('caught up at sequence ' . $seq); break; }
	if ($step['sleep'] > 0) {
		// Sleep in short slices so a stop signal is answered quickly.
		$until = microtime(true) + $step['sleep'] / 1000;
		while (!$stop && microtime(true) < $until) usleep((int) min(250000, max(0, ($until - microtime(true)) * 1e6)));
	}
}
kf_log('stopped at sequence ' . $seq);
