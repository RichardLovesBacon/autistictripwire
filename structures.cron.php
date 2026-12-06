<?php
// Corporation structures and structure notifications for every tracked
// character that has the structure scopes (see structures.inc.php).
// Run every few minutes; ESI's own caches (an hour for the structure list,
// ten minutes for notifications) decide how often each character is asked.
//   php structures.cron.php

ini_set('display_errors', 'On');

require('config.php');
require('db.php');
require('esi.class.php');
require('structures.inc.php');

date_default_timezone_set('UTC');

try {
	tp_struct_sync_all($mysql);
} catch (PDOException $e) {
	if (strpos($e->getMessage(), "doesn't exist") !== false) {
		tp_struct_log('structure tables not created yet: open Tripwire in a browser once so db-update.php can add them');
		exit(0);
	}
	throw $e;
}
