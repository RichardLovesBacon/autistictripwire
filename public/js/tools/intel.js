// Pilot intel: resolve a paste to pilots, then fill in each pilot's
// zKillboard record one at a time (the server caches and spaces requests).
// Mounts on every element with data-tp-intel: the Intel panel in Tripwire's
// main view and the standalone intel.php page share this code.
window.tpIntel = (function() {
	"use strict";
	var T = window.tpTools, el = T.el;

	function mount(root) {
		if (root.tpMounted) { return; }
		root.tpMounted = true;
		var q = function(c) { return root.querySelector(".tp-intel-" + c); };
		var paste = q("paste");
		var go = q("go");
		var auto = q("auto");
		var status = q("status");
		var table = q("table");
		var tbody = table.querySelector("tbody");
		var run = 0, rows = [], sortKey = null, sortDir = -1;

		function img(kind, id, size, alt) {
			return el("img", { src: "https://images.evetech.net/" + kind + "/" + id + "/" + (kind === "types" ? "icon" : (kind === "characters" ? "portrait" : "logo")) + "?size=" + size, alt: alt || "", loading: "lazy", width: 32, height: 32 });
		}
		function zk(kind, id, text) {
			return el("a", { href: "https://zkillboard.com/" + kind + "/" + id + "/", target: "_blank", rel: "noopener noreferrer", text: text });
		}
		function dangerClass(d) { return d >= 75 ? "tp-bad" : (d >= 40 ? "tp-warn" : "tp-ok"); }

		function pilotRow(p) {
			var ships = el("td", { className: "tp-ships" }, p.ships.map(function(s) {
				return el("span", { className: "tp-ship", title: s.name }, [img("types", s.id, 32, s.name), s.name]);
			}));
			var org = el("td", {}, [
				p.corporation ? zk("corporation", p.corporation.id, p.corporation.name || "?") : null,
				p.alliance ? el("br") : null,
				p.alliance ? zk("alliance", p.alliance.id, p.alliance.name || "?") : null
			]);
			var tr = el("tr", { "data-id": p.id }, [
				el("td", { className: "tp-pilot" }, [img("characters", p.id, 64, ""), zk("character", p.id, p.name)]),
				ships, org,
				el("td", { className: "num tp-stat", "data-k": "danger", text: "…" }),
				el("td", { className: "num tp-stat", "data-k": "kills" }),
				el("td", { className: "num tp-stat", "data-k": "losses" }),
				el("td", { className: "num tp-stat", "data-k": "solo" }),
				el("td", { className: "num tp-stat", "data-k": "gang" }),
				el("td", { className: "num tp-stat", "data-k": "recent" }),
				el("td", { className: "tp-ships tp-top" })
			]);
			return tr;
		}

		function fillStats(row, s) {
			row.stats = s;
			var tr = row.tr, cell = function(k) { return tr.querySelector('[data-k="' + k + '"]'); };
			if (!s.known) {
				cell("danger").textContent = "no record";
				cell("danger").className = "num tp-stat tp-muted";
				return;
			}
			cell("danger").textContent = s.danger + "%";
			cell("danger").className = "num tp-stat " + dangerClass(s.danger);
			cell("kills").textContent = s.kills.toLocaleString();
			cell("kills").title = T.isk(s.iskDestroyed) + " destroyed";
			cell("losses").textContent = s.losses.toLocaleString();
			cell("losses").title = T.isk(s.iskLost) + " lost";
			cell("solo").textContent = s.solo.toLocaleString();
			cell("gang").textContent = s.gang + "%";
			cell("recent").textContent = s.recentKills || "";
			if (s.recentKills) { cell("recent").className = "num tp-stat tp-warn"; }
			var top = tr.querySelector(".tp-top");
			s.topShips.slice(0, 3).forEach(function(sh) {
				top.appendChild(el("span", { className: "tp-ship", title: sh.name + ": " + sh.kills + " kills (recent)" }, [img("types", sh.id, 32, sh.name), sh.name + " ×" + sh.kills]));
			});
			if (!s.topShips.length && s.lastActiveMonth) { top.appendChild(el("span", { className: "tp-muted", text: "last kill " + s.lastActiveMonth })); }
		}

		function sortValue(row, k) {
			var s = row.stats;
			if (k === "name") { return row.p.name.toLowerCase(); }
			if (k === "corp") { return ((row.p.alliance && row.p.alliance.name) || "") + "|" + ((row.p.corporation && row.p.corporation.name) || ""); }
			if (!s || !s.known) { return -1; }
			return { danger: s.danger, kills: s.kills, losses: s.losses, solo: s.solo, gang: s.gang, recent: s.recentKills }[k];
		}
		function resort() {
			if (!sortKey) { return; }
			rows.slice().sort(function(a, b) {
				var x = sortValue(a, sortKey), y = sortValue(b, sortKey);
				return (x < y ? -1 : x > y ? 1 : 0) * sortDir;
			}).forEach(function(r) { tbody.appendChild(r.tr); });
		}
		table.querySelectorAll("th[data-sort]").forEach(function(th) {
			th.addEventListener("click", function() {
				var k = th.getAttribute("data-sort");
				sortDir = sortKey === k ? -sortDir : (k === "name" || k === "corp" ? 1 : -1);
				sortKey = k;
				resort();
			});
		});

		function lookUp() {
			var text = paste.value.trim();
			if (!text) { return; }
			var mine = ++run;
			status.textContent = "Resolving names…";
			go.disabled = true;
			T.json("intel_api.php?action=resolve", { text: text }).then(function(data) {
				if (mine !== run) { return; }
				tbody.textContent = "";
				rows = data.pilots.map(function(p) { var r = { p: p, tr: pilotRow(p), stats: null }; tbody.appendChild(r.tr); return r; });
				table.classList.toggle("hidden", !rows.length);
				if (!rows.length) { status.textContent = "No pilot names found in that paste."; return; }
				var note = data.pilots.length >= data.max ? " (first " + data.max + " only)" : "";
				var done = 0;
				status.textContent = rows.length + " pilots" + note + ". Loading zKillboard…";
				// One at a time: the server spaces zKillboard calls anyway, and
				// cached pilots come back instantly.
				return rows.reduce(function(chain, r) {
					return chain.then(function() {
						if (mine !== run) { return; }
						return T.json("intel_api.php?action=stats&id=" + r.p.id).then(function(d) {
							fillStats(r, d.stats);
						}, function(err) {
							var c = r.tr.querySelector('[data-k="danger"]');
							c.textContent = "error";
							c.title = err.message;
							c.className = "num tp-stat tp-muted";
						}).then(function() {
							done++;
							if (mine === run) { status.textContent = rows.length + " pilots" + note + ". zKillboard " + done + "/" + rows.length; }
						});
					});
				}, Promise.resolve()).then(function() {
					if (mine === run) { status.textContent = rows.length + " pilots" + note + "."; resort(); }
				});
			}).catch(function(err) {
				if (mine === run) { status.textContent = err.message; }
			}).then(function() { go.disabled = false; });
		}

		go.addEventListener("click", lookUp);
		T.onPaste(paste, auto, lookUp);
	}

	function mountAll() { document.querySelectorAll("[data-tp-intel]").forEach(mount); }
	if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", mountAll); } else { mountAll(); }
	return { mount: mount };
})();
