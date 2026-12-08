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
	echo '<link rel="stylesheet" href="css/tools.css?v=' . $h(function_exists('asset_v') ? asset_v('css/tools.css') : $v) . '">';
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
		echo '<script src="' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '?v=' . htmlspecialchars((string) (function_exists('asset_v') ? asset_v($s) : $v), ENT_QUOTES, 'UTF-8') . '"></script>';
	}
	echo '</body></html>';
}

// The tools' markup, shared by the standalone pages and the panels in
// tripwire.php. intel.js / appraisal.js find their parts by class, so the same
// markup can appear more than once. $panel = true gives the compact panel form.

function tp_intel_markup($panel = false) {
	$rows = $panel ? 3 : 8;
	?>
<div class="tp-tool tp-intel" data-tp-intel>
	<?php if (!$panel): ?><label>Paste anything EVE copies: Local, the overview, D-Scan, a fleet window, chat lines and links, a kill report, or a name from Show Info. Pilots come with their ships, structures with their owners, and a corporation or alliance name opens its intel card. zKillboard and EVE Who links work too.</label><?php endif; ?>
	<textarea class="tp-intel-paste" rows="<?= $rows ?>" spellcheck="false" aria-label="Pilots or structures to look up" placeholder="Paste Local, overview, D-Scan, chat, a kill report, or a pilot, corp or alliance name (Ctrl+V)."></textarea>
	<div class="tp-actions">
		<button class="tp-intel-go" type="button">Look up</button>
		<label class="tp-check"><input type="checkbox" class="tp-intel-auto" checked> Look up on paste</label>
		<label class="tp-check" title="Reads each pilot's recent killmails for tags (cyno, bait?, black ops...) and the corps/alliances they fly with. Slower: two zKillboard calls per pilot."><input type="checkbox" class="tp-intel-deep" checked> Tags &amp; flies with</label>
		<label class="tp-check" title="The system the paste is from. Structure owners and the groups active there are read from its killmails. Leave it empty to use your scout's system or the one you're viewing.">System <input type="text" class="tp-intel-system" size="12" spellcheck="false" aria-label="System the paste is from"></label>
	</div>
	<div class="tp-intel-bar">
		<span class="tp-intel-status tp-status" role="status"></span>
		<button type="button" class="tp-intel-clear hidden" title="Clear all lookups" aria-label="Clear all lookups">&times;</button>
	</div>
	<div class="tp-intel-orgs hidden"></div>
	<div class="tp-intel-orgcard hidden"></div>
	<table class="tp-intel-structs tp-table hidden">
		<thead><tr>
			<th>Structure</th>
			<th>Name</th>
			<th title="From the overview's Corporation and Alliance columns when the paste has them; otherwise from the system's killmails">Owner</th>
			<th title="How the owner is known">Seen</th>
		</tr></thead>
		<tbody></tbody>
	</table>
	<div class="tp-intel-residents hidden"></div>
	<table class="tp-intel-table tp-table hidden">
		<thead><tr>
			<th data-sort="name">Pilot</th>
			<th>Seen in</th>
			<th data-sort="corp">Corp / Alliance</th>
			<th title="Corps and alliances most often on the same kills, from recent killmails. Highlighted: not the pilot's current corp/alliance">Flies with</th>
			<th data-sort="danger" class="num" title="zKillboard danger ratio: share of ISK destroyed vs lost">Danger</th>
			<th data-sort="kills" class="num">Kills</th>
			<th data-sort="losses" class="num">Losses</th>
			<th data-sort="solo" class="num">Solo</th>
			<th data-sort="gang" class="num" title="Share of kills made in a gang">Gang</th>
			<th data-sort="recent" class="num" title="Kills in the past 7 days">7d</th>
			<th>Flies most</th>
		</tr></thead>
		<tbody></tbody>
	</table>
	<p class="tp-foot">Kill data from <a href="https://zkillboard.com" target="_blank" rel="noopener">zKillboard</a>, cached for an hour. Names and affiliations from ESI.</p>
</div>
	<?php
}

function tp_appraisal_markup($panel = false) {
	$rows = $panel ? 3 : 10;
	?>
<div class="tp-tool tp-appraisal" data-tp-appraisal>
	<?php if (!$panel): ?><label>Paste items from your inventory, a container, a contract, a cargo scan, an EFT fitting, or lines like "Tritanium x 1000".</label><?php endif; ?>
	<textarea class="tp-appraisal-paste" rows="<?= $rows ?>" spellcheck="false" aria-label="Items to price" placeholder="Paste items: inventory, contract, cargo scan, EFT fit, or &quot;Tritanium x 1000&quot; (Ctrl+V)"></textarea>
	<div class="tp-actions">
		<button class="tp-appraisal-go" type="button">Price check</button>
		<label class="tp-check">Market <select class="tp-appraisal-hub">
<?php foreach (tp_appraisal_hubs() as $key => $hub): ?>
			<option value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($hub['short'], ENT_QUOTES, 'UTF-8') ?></option>
<?php endforeach; ?>
		</select></label>
		<label class="tp-check"><input type="checkbox" class="tp-appraisal-auto" checked> Price on paste</label>
		<span class="tp-appraisal-status tp-status" role="status"></span>
	</div>
	<div class="tp-appraisal-result hidden">
		<div class="tp-totals">
			<span><b>Sell value</b><span class="tp-appraisal-sell"></span></span>
			<span><b>Buy value</b><span class="tp-appraisal-buy"></span></span>
			<span><b>Split</b><span class="tp-appraisal-split"></span></span>
			<span><b>Items</b><span class="tp-appraisal-count"></span></span>
			<span><button class="tp-appraisal-copy" type="button" title="Copy the buy value, e.g. to set a contract price">Copy buy value</button></span>
		</div>
		<table class="tp-appraisal-table tp-table">
			<thead><tr>
				<th data-sort="name">Item</th>
				<th data-sort="qty" class="num">Qty</th>
				<th data-sort="sell" class="num" title="5th percentile of sell orders at the hub">Sell each</th>
				<th data-sort="buy" class="num" title="5th percentile of buy orders at the hub">Buy each</th>
				<th data-sort="sellTotal" class="num">Sell total</th>
				<th data-sort="buyTotal" class="num">Buy total</th>
			</tr></thead>
			<tbody></tbody>
		</table>
		<div class="tp-appraisal-unmatched-wrap hidden">
			<p>Couldn't read these lines:</p>
			<div class="tp-appraisal-unmatched tp-unmatched"></div>
		</div>
		<p class="tp-foot">Prices from <a href="https://market.fuzzwork.co.uk/" target="_blank" rel="noopener">Fuzzwork market data</a> (5th percentile). Items with no orders at the hub use ESI's average price, marked "avg".</p>
	</div>
</div>
	<?php
}
