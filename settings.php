<?php
// Version
define('VERSION', '2.0');

/**
 * Cache-busting query value for a file under public/ (e.g. "js/app.min.js").
 * nginx serves static files as immutable for 30 days, so the query has to
 * change whenever the file does: VERSION alone never changed, and browsers
 * kept running the old bundle after an update. The file's modified time does.
 */
if (!function_exists('asset_v')) {
	function asset_v($path) {
		$file = __DIR__ . '/public/' . ltrim($path, '/');
		$t = @filemtime($file);
		return VERSION . ($t ? '.' . $t : '');
	}
}
