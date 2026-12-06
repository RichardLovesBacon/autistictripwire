<?php
// Price check: paste items (inventory, cargo scan, contract, EFT fit) and
// see what they are worth at a trade hub.
require_once('../config.php');
require_once('../tools-page.inc.php');
require_once('../appraisal.inc.php');
tp_page_require_login();
tp_page_open('Price check', 'appraisal');
?>
<section class="tp-input">
	<label for="appraisal-paste">Paste items from your inventory, a container, a contract, a cargo scan, an EFT fitting, or lines like "Tritanium x 1000".</label>
	<textarea id="appraisal-paste" rows="10" spellcheck="false" placeholder="Select items in the inventory, Ctrl+C, then Ctrl+V here"></textarea>
	<div class="tp-actions">
		<button id="appraisal-go" type="button">Price check</button>
		<label class="tp-check">Market <select id="appraisal-hub">
<?php foreach (tp_appraisal_hubs() as $key => $hub): ?>
			<option value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($hub['short'], ENT_QUOTES, 'UTF-8') ?></option>
<?php endforeach; ?>
		</select></label>
		<label class="tp-check"><input type="checkbox" id="appraisal-auto" checked> Price as soon as I paste</label>
		<span id="appraisal-status" class="tp-status" role="status"></span>
	</div>
</section>
<section id="appraisal-result" class="hidden">
	<div class="tp-totals">
		<span><b>Sell value</b><span id="appraisal-sell"></span></span>
		<span><b>Buy value</b><span id="appraisal-buy"></span></span>
		<span><b>Split</b><span id="appraisal-split"></span></span>
		<span><b>Items</b><span id="appraisal-count"></span></span>
		<span><button id="appraisal-copy" type="button" title="Copy the buy value, e.g. to set a contract price">Copy buy value</button></span>
	</div>
	<table id="appraisal-table" class="tp-table">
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
	<div id="appraisal-unmatched-wrap" class="hidden">
		<p>Couldn't read these lines:</p>
		<div id="appraisal-unmatched" class="tp-unmatched"></div>
	</div>
	<p class="tp-foot">Prices from <a href="https://market.fuzzwork.co.uk/" target="_blank" rel="noopener">Fuzzwork market data</a> (5th percentile, refreshed about every 30 minutes, cached here 15). Items with no orders at the hub fall back to ESI's average price, marked "avg".</p>
</section>
<?php tp_page_close(array('js/tools/tools-common.js', 'js/tools/appraisal.js'));
