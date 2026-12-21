<?php
function update_database() {	
	global $db_update_diffs, $mysql_update, $mysql;
	
	$version = 0;

	$version_file = dirname( __FILE__ ) . "/cache/db-update-state.php";
	if ( file_exists( $version_file ) ) {
		include $version_file;
	}

	$new_version = count($db_update_diffs);
	if($new_version > $version) {
		// May need an update.
		if(!isset($mysql_update)) {
			die('Tripwire\'s database needs to be updated, but no update connection is configured.');
		}
		
		// Use the version file itself as a lock as well
		$fp = fopen($version_file, 'c+');
		flock($fp, LOCK_EX);
		
		// Reread the file to see if another request did the update while we were waiting on the lock
		$prefix = '<?php $version = ';
		$content = fread($fp, 1e6);
		$rechecked_version = intval(substr($content, strlen($prefix), -1));
		if($rechecked_version >= $new_version) { return false; }
		
		// Run the updates
		// You would expect this to be in a transaction, but in MySQL, create/alter queries break a transaction anyway
		// This is still in order, new diffs MUST go at the end, including when merging
		try {
			error_log('Notice: Database diff update from ' . $version . ' to ' . $new_version . ' starting');
			for($i = $version; $i < $new_version; $i++) {
				$diff = $db_update_diffs[$i];
				
				if($i > 0) { // First time, this table doesn't even exist so the query fails
					$stmt = $mysql_update->prepare('select count(*) from update_history where diff_name=:name');
					$stmt->execute(['name' => $diff['name']]);
					$count = $stmt->fetchColumn();
					if($count > 0) {
						error_log('Warning: Diff ' . $diff['name'] . ' already ran, skipping');
						continue;
					}
				}
				
				$stmt = $mysql_update->prepare($diff['diff']);
				$stmt->execute();	
				$stmt = $mysql_update->prepare('insert into update_history (diff_name, applied_at) values (:diff_name, :applied_at) on duplicate key update diff_name=diff_name');
				$stmt->execute(['diff_name' => $diff['name'], 'applied_at' => date("Y-m-d H:i:s")]);
				error_log('Diff ' . $diff['name'] . ' executed successfully');
				
				// Update the version file
				$run = $i + 1;
				fseek($fp, 0);
				fwrite($fp, "$prefix$run;");
			}
		} catch(Exception $e) {
			error_log($e->getMessage());
			die('Error attempting to apply DB updates. Please ask your Tripwire admin to check database config.');
		}		
	} else { return false; }
}

// NB new diffs MUST be added to the END of this list only, including when resolving merge conflicts
// multiple diffs can be added in the same commit/update in any order, but they must all be after the last existing one, and you may not delete diffs from this list
$db_update_diffs = [
		['name' => 'init', 'diff' => 'CREATE TABLE if not exists `update_history` (
			`diff_name` varchar(255) PRIMARY KEY,
			`applied_at` TIMESTAMP NOT NULL
		)'],
		['name' => 'wormhole life', 'diff' => 'alter table wormholes modify column `life` varchar(32)'],
		['name' => 'flare reason', 'diff' => 'alter table flares 
			add column lifeLength int not null default 86400,
			add column reason varchar(255) null'],
		['name' => 'flares - fix clean event', 'diff' => 'alter event flaresClean DO DELETE FROM flares WHERE lifeLength is not null and DATE_ADD(time, INTERVAL lifeLength second) < NOW()'],
		['name' => 'flares - remove default lifetime', 'diff' => 'alter table flares modify column lifeLength int null'], // this is two diffs to set the default 1 day on existing records
		['name' => 'signature scan group', 'diff' => "alter table signatures add column scan_group enum('anomaly', 'signature') after type"],
		['name' => 'tracking online', 'diff' => 'alter table tracking add column online int not null default 0 after characterName'],
		['name' => 'tracking - allow structure ids', 'diff' => 'alter table tracking modify column stationID bigint null'],
		// Intel pasted by a mask's scouts, pinned to the scout's system (intel_api.php action=pin).
		// Rows older than two hours are ignored and cleared on the next pin.
		['name' => 'system intel', 'diff' => 'CREATE TABLE if not exists `system_intel` (
			`maskID` decimal(12,1) NOT NULL,
			`systemID` int NOT NULL,
			`scoutName` varchar(100) NULL,
			`createdByID` int NULL,
			`createdByName` varchar(100) NULL,
			`data` mediumtext NOT NULL,
			`time` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`maskID`, `systemID`),
			KEY `time` (`time`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		// Corporation structures shared with a mask (structures.inc.php, structures.cron.php).
		// A source is an ESI character and the mask its user is on; a mask sees the
		// structures and events of every corporation its sources belong to.
		['name' => 'structure sources', 'diff' => 'CREATE TABLE if not exists `structure_sources` (
			`characterID` int NOT NULL,
			`userID` int NOT NULL,
			`characterName` varchar(100) NULL,
			`maskID` decimal(12,1) NOT NULL,
			`corporationID` int NULL,
			`corporationName` varchar(100) NULL,
			`status` varchar(16) NULL,
			`message` varchar(255) NULL,
			`structuresMsg` varchar(255) NULL,
			`notificationsMsg` varchar(255) NULL,
			`structuresAt` int NOT NULL DEFAULT 0,
			`notificationsAt` int NOT NULL DEFAULT 0,
			`lastNotificationID` bigint NOT NULL DEFAULT 0,
			PRIMARY KEY (`characterID`),
			KEY `maskID` (`maskID`),
			KEY `corporationID` (`corporationID`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		['name' => 'structures', 'diff' => 'CREATE TABLE if not exists `structures` (
			`structureID` bigint NOT NULL,
			`corporationID` int NOT NULL,
			`name` varchar(200) NULL,
			`typeID` int NULL,
			`systemID` int NULL,
			`state` varchar(40) NULL,
			`stateTimerStart` int NULL,
			`stateTimerEnd` int NULL,
			`fuelExpires` int NULL,
			`unanchorsAt` int NULL,
			`reinforceHour` tinyint NULL,
			`nextReinforceHour` tinyint NULL,
			`nextReinforceApply` int NULL,
			`services` text NULL,
			`fetchedAt` int NOT NULL DEFAULT 0,
			PRIMARY KEY (`structureID`),
			KEY `corporationID` (`corporationID`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		['name' => 'structure events', 'diff' => 'CREATE TABLE if not exists `structure_events` (
			`id` int NOT NULL AUTO_INCREMENT,
			`corporationID` int NOT NULL,
			`dedupe` char(40) NOT NULL,
			`notificationType` varchar(64) NOT NULL,
			`structureID` bigint NULL,
			`systemID` int NULL,
			`typeID` int NULL,
			`locationID` int NULL,
			`eventTime` int NOT NULL,
			`timerEnd` int NULL,
			`data` text NULL,
			`dismissed` tinyint NOT NULL DEFAULT 0,
			`created` int NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			UNIQUE KEY `corp_dedupe` (`corporationID`, `dedupe`),
			KEY `eventTime` (`eventTime`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		// Live kills from zKillboard's R2Z2 stream (killfeed.inc.php, killfeed.worker.php).
		// Every kill in New Eden for the last KILLFEED_KEEP_HOURS (default 24); the
		// worker prunes older rows. data = trimmed ESI killmail + zkb block, JSON.
		['name' => 'live kills', 'diff' => 'CREATE TABLE if not exists `live_kills` (
			`killID` bigint NOT NULL,
			`systemID` int NOT NULL,
			`killTime` int NOT NULL,
			`shipTypeID` int NOT NULL DEFAULT 0,
			`value` double NOT NULL DEFAULT 0,
			`npc` tinyint NOT NULL DEFAULT 0,
			`pod` tinyint NOT NULL DEFAULT 0,
			`onGate` tinyint NOT NULL DEFAULT 0,
			`attackers` smallint NOT NULL DEFAULT 0,
			`data` mediumtext NOT NULL,
			PRIMARY KEY (`killID`),
			KEY `system_time` (`systemID`, `killTime`),
			KEY `killTime` (`killTime`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		// Where the R2Z2 reader is in the stream, and when it last polled (its heartbeat).
		['name' => 'killfeed state', 'diff' => 'CREATE TABLE if not exists `killfeed_state` (
			`id` tinyint NOT NULL,
			`sequence` bigint NOT NULL,
			`polledAt` int NOT NULL DEFAULT 0,
			`lastKillAt` int NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		// Fleets bossed by a character on the mask (fleet.inc.php, fleet_api.php):
		// the latest roster read from ESI, shown to everyone on the mask while fresh.
		// templateID: the template last built into it, which the doctrine check uses by default.
		['name' => 'fleet snapshots', 'diff' => 'CREATE TABLE if not exists `fleet_snapshots` (
			`fleetID` bigint NOT NULL,
			`maskID` decimal(12,1) NOT NULL,
			`bossID` int NOT NULL,
			`userID` int NOT NULL,
			`templateID` int NULL,
			`data` mediumtext NOT NULL,
			`updatedAt` int NOT NULL DEFAULT 0,
			PRIMARY KEY (`fleetID`),
			KEY `maskID` (`maskID`),
			KEY `bossID` (`bossID`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		// Fleet templates: wings, squads and who goes in which slot, shared with a mask.
		['name' => 'fleet templates', 'diff' => 'CREATE TABLE if not exists `fleet_templates` (
			`id` int NOT NULL AUTO_INCREMENT,
			`maskID` decimal(12,1) NOT NULL,
			`name` varchar(60) NOT NULL,
			`data` mediumtext NOT NULL,
			`updatedByName` varchar(100) NULL,
			`updatedAt` int NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `maskID` (`maskID`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		// Fits read from ESI assets (fit.inc.php), shared with the mask the owner has
		// open so the rolling planner can use them for fleet members on other accounts.
		['name' => 'character fits', 'diff' => 'CREATE TABLE if not exists `character_fits` (
			`maskID` decimal(12,1) NOT NULL,
			`characterID` int NOT NULL,
			`shipID` bigint NOT NULL,
			`status` varchar(16) NOT NULL,
			`propName` varchar(100) NULL,
			`propMass` bigint NULL,
			`higgs` varchar(100) NULL,
			`readAt` int NULL,
			`updatedAt` int NOT NULL DEFAULT 0,
			PRIMARY KEY (`maskID`, `characterID`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
		// How many Zero-Point Mass Entanglers a fit has: a HIC with them is the rolling planner's threader.
		['name' => 'character fits entanglers', 'diff' => 'ALTER TABLE `character_fits` ADD COLUMN `entanglers` tinyint NULL AFTER `higgs`'],
		// Holes marked critical or <1h whose countdown a later edit had put back to their full life
		// (or that never had one): give them the time the mark says, before the next diff deletes on it.
		['name' => 'wormhole expiry - cap marked holes', 'diff' => "UPDATE signatures s
			INNER JOIN wormholes w ON (s.id = w.initialID OR s.id = w.secondaryID)
			SET s.lifeLeft = NOW() + INTERVAL IF(w.life = '<1h', 1, 4) HOUR
			WHERE s.type = 'wormhole' AND w.life IN ('critical', '<1h')
			AND (s.lifeLength = 0 OR s.lifeLeft > NOW() + INTERVAL IF(w.life = '<1h', 1, 4) HOUR)"],
		// Wormholes go when their life runs out, not 10% of it later. Same event as in tripwire_update.sql.
		['name' => 'wormhole expiry - clean event', 'diff' => "ALTER EVENT wormholeClean DO
		BEGIN
		    UPDATE signatures s
		    INNER JOIN wormholes w
		       ON (s.id = w.initialID OR s.id = w.secondaryID)
		      AND w.life = 'stable'
		       SET s.modifiedByID = 0,
		           s.modifiedByName = 'Tripwire',
		           s.modifiedTime = NOW()
		     WHERE s.type = 'wormhole'
		       AND s.lifeLength <> 0
		       AND s.lifeLeft < NOW() + INTERVAL 4 HOUR;

		    UPDATE wormholes w
		    INNER JOIN signatures s
		       ON (s.id = w.initialID OR s.id = w.secondaryID)
		      AND s.type = 'wormhole'
		      AND w.life = 'stable'
		      AND s.lifeLength <> 0
		      AND s.lifeLeft < NOW() + INTERVAL 4 HOUR
		       SET w.life = 'critical';

		    DELETE s FROM signatures s
		      LEFT JOIN wormholes w
		        ON (s.id = w.initialID OR s.id = w.secondaryID)
		     WHERE s.type = 'wormhole'
		       AND s.lifeLeft < NOW()
		       AND (s.lifeLength <> 0 OR w.life IN ('critical', '<1h'));

		    DELETE FROM wormholes
		     WHERE NOT EXISTS (
		               SELECT 1 FROM signatures s WHERE s.id = wormholes.secondaryID
		           )
		        OR NOT EXISTS (
		               SELECT 1 FROM signatures s WHERE s.id = wormholes.initialID
		           );
		END"],
];

// Don't retry in the same session, to avoid reading the file every time
if(!($_SESSION['applied_db_updates'] ?? false)) {
	update_database();
	//$_SESSION['applied_db_updates'] = true;
}
?>