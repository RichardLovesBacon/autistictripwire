// Price check page: send the paste to appraisal_api.php and show the result.
(function() {
	"use strict";
	var T = window.tpTools, el = T.el;
	var paste = document.getElementById("appraisal-paste");
	var go = document.getElementById("appraisal-go");
	var hub = document.getElementById("appraisal-hub");
	var auto = document.getElementById("appraisal-auto");
	var status = document.getElementById("appraisal-status");
	var result = document.getElementById("appraisal-result");
	var tbody = document.querySelector("#appraisal-table tbody");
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

	document.querySelectorAll("#appraisal-table th[data-sort]").forEach(function(th) {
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
			document.getElementById("appraisal-sell").textContent = T.iskFull(totals.sell);
			document.getElementById("appraisal-buy").textContent = T.iskFull(totals.buy);
			document.getElementById("appraisal-split").textContent = T.iskFull(totals.split);
			document.getElementById("appraisal-count").textContent = items.length + " types, " + totals.qty.toLocaleString() + " units";
			var wrap = document.getElementById("appraisal-unmatched-wrap");
			document.getElementById("appraisal-unmatched").textContent = data.unmatched.join("\n");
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

	document.getElementById("appraisal-copy").addEventListener("click", function() {
		if (!totals) { return; }
		navigator.clipboard.writeText(Math.round(totals.buy).toString()).then(function() { status.textContent = "Buy value copied."; });
	});
	hub.addEventListener("change", function() {
		localStorage.setItem("tripwire.appraisal.hub", hub.value);
		if (paste.value.trim()) { priceCheck(); }
	});
	go.addEventListener("click", priceCheck);
	T.onPaste(paste, auto, priceCheck);
})();
