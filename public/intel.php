<?php
// Pilot intel: paste pilots (and their ships) copied from Local, an overview
// or a fleet window, and see each pilot's zKillboard record.
require_once('../config.php');
require_once('../tools-page.inc.php');
tp_page_require_login();
tp_page_open('Pilot intel', 'intel');
?>
<section class="tp-input">
	<label for="intel-paste">Paste from Local, the overview, a fleet window or chat. One pilot per line; a ship on the same line is picked up too.</label>
	<textarea id="intel-paste" rows="8" spellcheck="false" placeholder="Select rows in the overview or Local, Ctrl+C, then Ctrl+V here"></textarea>
	<div class="tp-actions">
		<button id="intel-go" type="button">Look up</button>
		<label class="tp-check"><input type="checkbox" id="intel-auto" checked> Look up as soon as I paste</label>
		<span id="intel-status" class="tp-status" role="status"></span>
	</div>
</section>
<section>
	<table id="intel-table" class="tp-table hidden">
		<thead><tr>
			<th data-sort="name">Pilot</th>
			<th>Seen in</th>
			<th data-sort="corp">Corp / Alliance</th>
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
</section>
<?php tp_page_close(array('js/tools/tools-common.js', 'js/tools/intel.js'));
