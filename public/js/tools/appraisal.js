// Price check: send the paste to appraisal_api.php and show the result.
// Mounts on every element with data-tp-appraisal: the Price check panel in
// Tripwire's main view and the standalone appraisal.php page share this code.
window.tpAppraisal = (function() {
	"use strict";
	var T = window.tpTools, el = T.el;

	function mount(root) {
		if (root.tpMounted) { return; }
		root.tpMounted = true;
		var q = function(c) { return root.querySelector(".tp-appraisal-" + c); };
		var paste = q("paste");
		var go = q("go");
		var hub = q("hub");
		var auto = q("auto");
		var status = q("status");
		var result = q("result");
		var tbody = q("table").querySelector("tbody");
		var run = 0, items = [], totals = null, sortKey = "sellTotal", sortDir = -1;

		var saved = localStorage.getItem("tripwire.appraisal.hub");
		if (saved && hub.querySelector('option[value="' + saved + '"]')) { hub.value = saved; }

		function money(v, src) {
			var td = el("td", { className: "num", title: T.iskFull(v) }, [T.isk(v)]);
			if (src === "average") { td.appendChild(el("span", { className: "tp-muted", text: " avg", title: "No orders at this hub: ESI average price" })); }
			if (src === "none") { td.textContent = "-"; td.className = "num tp-muted"; td.title = "No price found"; }
			return td;
		}

		function render() {
			tbody.textContent = "";
			items.slice().sort(function(a, b) {
				var x = a[sortKey], y = b[sortKey];
				if (typeof x === "string") { x = x.toLowerCase(); y = y.toLowerCase(); }
				return (x < y ? -1 : x > y ? 1 : 0) * sortDir;
			}).forEach(function(it) {
				tbody.appendChild(el("tr", {}, [
					el("td", { className: "tp-item" }, [
						el("img", { src: "https://images.evetech.net/types/" + it.id + "/icon?size=32", alt: "", loading: "lazy", width: 32, height: 32 }),
						el("a", { href: "https://everef.net/types/" + it.id, target: "_blank", rel: "noopener noreferrer", text: it.name })
					]),
					el("td", { className: "num", text: it.qty.toLocaleString() }),
					money(it.sell, it.source), money(it.buy, it.source),
					money(it.sellTotal, it.source), money(it.buyTotal, it.source)
				]));
			});
		}

		q("table").querySelectorAll("th[data-sort]").forEach(function(th) {
			th.addEventListener("click", function() {
				var k = th.getAttribute("data-sort");
				sortDir = sortKey === k ? -sortDir : (k === "name" ? 1 : -1);
				sortKey = k;
				render();
			});
		});

		function priceCheck() {
			var text = paste.value.trim();
			if (!text) { return; }
			var mine = ++run;
			status.textContent = "Pricing…";
			go.disabled = true;
			T.json("appraisal_api.php", { text: text, hub: hub.value }).then(function(data) {
				if (mine !== run) { return; }
				items = data.items; totals = data.totals;
				q("sell").textContent = T.iskFull(totals.sell);
				q("buy").textContent = T.iskFull(totals.buy);
				q("split").textContent = T.iskFull(totals.split);
				q("count").textContent = items.length + " types, " + totals.qty.toLocaleString() + " units";
				var wrap = q("unmatched-wrap");
				q("unmatched").textContent = data.unmatched.join("\n");
				wrap.classList.toggle("hidden", !data.unmatched.length);
				result.classList.remove("hidden");
				render();
				status.textContent = data.marketDataMissing
					? "Fuzzwork did not answer, so prices may be missing. Try again in a minute."
					: "Prices at " + data.hub.name + ".";
			}).catch(function(err) {
				if (mine === run) { status.textContent = err.message; }
			}).then(function() { go.disabled = false; });
		}

		q("copy").addEventListener("click", function() {
			if (!totals) { return; }
			navigator.clipboard.writeText(Math.round(totals.buy).toString()).then(function() { status.textContent = "Buy value copied."; });
		});
		hub.addEventListener("change", function() {
			localStorage.setItem("tripwire.appraisal.hub", hub.value);
			if (paste.value.trim()) { priceCheck(); }
		});
		go.addEventListener("click", priceCheck);
		T.onPaste(paste, auto, priceCheck);
	}

	function mountAll() { document.querySelectorAll("[data-tp-appraisal]").forEach(mount); }
	if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", mountAll); } else { mountAll(); }
	return { mount: mount };
})();
