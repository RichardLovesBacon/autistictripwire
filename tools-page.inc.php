<?php
// Shared page frame for the standalone tools (intel.php, appraisal.php).
// Usage: tp_page_open('Intel', 'intel'); ...body...; tp_page_close(['js/tools/intel.js']);

function tp_page_require_login() {
	if (!session_id()) session_start();
	if (!isset($_SESSION['userID'])) {
		header('Location: ./');
		exit();
	}
	session_write_close();
}

function tp_page_open($title, $active) {
	$h = function($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
	$app = defined('APP_NAME') ? APP_NAME : 'Tripwire';
	$v = defined('VERSION') ? VERSION : '';
	$tabs = array('intel' => array('intel.php', 'Pilot intel'), 'appraisal' => array('appraisal.php', 'Price check'));
	echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
	echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
	echo '<title>' . $h($title . ' · ' . $app) . '</title>';
	echo '<link rel="shortcut icon" href="images/favicon.png" />';
	echo '<script>var t = localStorage.getItem("tripwire.theme"); if (t === "dark" || t === "light") document.documentElement.setAttribute("data-theme", t);</script>';
	echo '<link rel="stylesheet" href="css/tools.css?v=' . $h($v) . '">';
	echo '</head><body><header class="tp-bar"><span class="tp-app">' . $h($app) . '</span><nav>';
	foreach ($tabs as $key => $t) {
		echo '<a href="' . $t[0] . '"' . ($key === $active ? ' class="active" aria-current="page"' : '') . '>' . $h($t[1]) . '</a>';
	}
	echo '</nav></header><main class="tp-main">';
}

function tp_page_close(array $scripts) {
	$v = defined('VERSION') ? VERSION : '';
	echo '</main>';
	foreach ($scripts as $s) {
		echo '<script src="' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '?v=' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '"></script>';
	}
	echo '</body></html>';
}
