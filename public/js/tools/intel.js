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
		var deep = q("deep");
		if (deep) {
			deep.checked = localStorage.getItem("tripwire.intel.deep") !== "0";
			deep.addEventListener("change", function() { localStorage.setItem("tripwire.intel.deep", deep.checked ? "1" : "0"); });
		}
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

		// NPC corps (IDs 1,000,000 to 1,999,999): EVE Who doesn't track their members.
		function npcCorp(id) { return id >= 1000000 && id < 2000000; }
		function pilotRow(p) {
			var ships = el("td", { className: "tp-ships" }, p.ships.map(function(s) {
				return el("span", { className: "tp-ship", title: s.name }, [img("types", s.id, 32, s.name), s.name]);
			}));
			var org = el("td", {}, [
				p.corporation ? zk("corporation", p.corporation.id, p.corporation.name || "?") : null,
				p.corporation && !npcCorp(p.corporation.id) ? el("button", { type: "button", className: "tp-orgbtn", "data-corp": p.corporation.id, "data-alliance": p.alliance ? p.alliance.id : "",
					title: "Who's in this corp, and who joined or left it in the last 30 days (EVE Who)", text: "members" }) : null,
				p.alliance ? el("br") : null,
				p.alliance ? zk("alliance", p.alliance.id, p.alliance.name || "?") : null
			]);
			var tr = el("tr", { "data-id": p.id }, [
				el("td", { className: "tp-pilot" }, [img("characters", p.id, 64, ""), zk("character", p.id, p.name), el("div", { className: "tp-tags" }), warBadges(p)]),
				ships, org,
				el("td", { className: "tp-flywith" }),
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

		// War target (wars.cron.php): the pilot's corp or alliance is at war with yours.
		function warBadges(p) {
			var box = el("div", { className: "tp-badges" });
			if (p.war) {
				box.appendChild(el("span", { className: "tp-tag tp-tag-" + (p.war.live ? "bad" : "warn"),
					title: "Their corp or alliance is at war with yours (war " + p.war.id + ")" + (p.war.live ? "" : ": the war hasn't started yet"),
					text: p.war.live ? "War target" : "War soon" }));
			}
			return box;
		}

		// Age and corp history (ESI): new characters and pilots new to their corp are often alts.
		function fillHistory(row, h) {
			row.history = h;
			if (!h) { return; }
			var box = row.tr.querySelector(".tp-badges"), bits = [];
			if (h.ageDays !== null && h.ageDays < 90) { box.appendChild(el("span", { className: "tp-tag tp-tag-warn", title: "Created " + h.born, text: "New char " + h.ageDays + "d" })); }
			if (h.corpDays !== null && h.corpDays < 14) { box.appendChild(el("span", { className: "tp-tag tp-tag-warn", title: "Joined their current corp " + h.corpDays + " days ago", text: "New in corp " + h.corpDays + "d" })); }
			if (h.ageDays !== null) { bits.push(h.ageDays >= 365 ? Math.floor(h.ageDays / 365) + "y old" : h.ageDays + "d old"); }
			if (h.corpDays !== null) { bits.push("in corp " + (h.corpDays >= 365 ? Math.floor(h.corpDays / 365) + "y" : h.corpDays + "d")); }
			if (h.corps) { bits.push(h.corps + (h.corps === 1 ? " corp" : " corps")); }
			if (bits.length) {
				box.appendChild(el("div", { className: "tp-muted tp-history", text: bits.join(" · "),
					title: h.previous && h.previous.length ? "Before: " + h.previous.map(function(c) { return c.name || c.id; }).join(", ") : "" }));
			}
		}

		// Corp members, recent joins and departures from EVE Who, in a row under the pilot.
		// One answer per corp, kept for the page; the server spaces and caches EVE Who calls.
		var orgCache = {};
		function when(t) {
			var d = Math.max(0, Date.now() / 1000 - t);
			return d < 3600 ? Math.max(1, Math.round(d / 60)) + "m ago" : (d < 86400 ? Math.round(d / 3600) + "h ago" : Math.round(d / 86400) + "d ago");
		}
		function orgDetail(d) {
			var c = d.corporation, box = el("div", { className: "tp-org-detail" });
			if (c.tracked === false) {
				box.appendChild(el("div", { className: "tp-muted" }, [c.note + " ", el("a", { href: c.link, target: "_blank", rel: "noopener noreferrer", text: "EVE Who" })]));
				return box;
			}
			var head = [];
			if (c.members !== null) { head.push(c.members.toLocaleString() + " members"); }
			if (d.alliance && d.alliance.members !== null) { head.push("alliance " + d.alliance.members.toLocaleString()); }
			head.push(c.joined.count + (c.joined.more ? "+" : "") + " joined, " + c.departed.count + (c.departed.more ? "+" : "") + " left in 30 days");
			box.appendChild(el("div", {}, [el("b", { text: head.join(" · ") }), " ", el("a", { href: c.link, target: "_blank", rel: "noopener noreferrer", text: "full list on EVE Who" })]));
			function list(label, people, withCorp) {
				if (!people.length) { return; }
				box.appendChild(el("div", {}, [label + ": "].concat(people.map(function(x, i) {
					var bits = [i ? ", " : "", zk("character", x.id, x.name || String(x.id)), " " + when(x.time)];
					if (withCorp && x.nowCorp) { bits.push(" → ", zk("corporation", x.nowCorp.id, x.nowCorp.name || String(x.nowCorp.id))); }
					return el("span", {}, bits);
				}))));
			}
			list("Joined", c.joined.recent, false);
			list("Left", c.departed.recent, true);
			if (c.errors && c.errors.length) { box.appendChild(el("div", { className: "tp-muted", text: "EVE Who: " + c.errors.join("; ") })); }
			return box;
		}
		table.addEventListener("click", function(e) {
			var btn = e.target.closest && e.target.closest(".tp-orgbtn");
			if (!btn) { return; }
			e.preventDefault();
			var tr = btn.closest("tr"), next = tr.nextElementSibling;
			if (next && next.classList.contains("tp-org-row")) { next.remove(); return; }
			var cell = el("td", { colspan: tr.children.length, text: "Asking EVE Who…" });
			var detail = el("tr", { className: "tp-org-row" }, [cell]);
			tr.parentNode.insertBefore(detail, tr.nextSibling);
			var corp = btn.getAttribute("data-corp"), alliance = btn.getAttribute("data-alliance");
			var key = corp + ":" + alliance;
			orgCache[key] = orgCache[key] || T.json("intel_api.php?action=org&corp=" + corp + (alliance ? "&alliance=" + alliance : ""));
			orgCache[key].then(function(d) { cell.textContent = ""; cell.appendChild(orgDetail(d)); },
				function(err) { delete orgCache[key]; cell.textContent = "EVE Who didn't answer: " + err.message; });
		});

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

		// Tags (cyno, bait?, blops...) and the corps/alliances most often on
		// the same kills, from the pilot's recent killmails.
		function fillProfile(row, prof) {
			row.profile = prof;
			var tr = row.tr, p = row.p;
			var tags = tr.querySelector(".tp-tags");
			tags.textContent = "";
			prof.tags.forEach(function(t) {
				tags.appendChild(el("span", { className: "tp-tag tp-tag-" + t.level, title: t.title + " (" + t.count + " of the last " + (prof.sample.kills + prof.sample.losses) + " mails)", text: t.label }));
			});
			var cell = tr.querySelector(".tp-flywith");
			cell.textContent = "";
			if (!prof.sample.kills) { cell.appendChild(el("span", { className: "tp-muted", text: "no recent kills" })); return; }
			var ownCorp = p.corporation && p.corporation.id, ownAlliance = p.alliance && p.alliance.id;
			// Alliances first; corps only where they add something (no alliance, or not the pilot's own).
			var list = prof.flyWith.alliances.map(function(a) { return { kind: "alliance", o: a, own: a.id === ownAlliance }; })
				.concat(prof.flyWith.corporations.filter(function(c) { return c.id !== ownCorp; }).map(function(c) { return { kind: "corporation", o: c, own: false }; }))
				.filter(function(x) { return x.o.share >= 0.2 || x.own; })
				.slice(0, 3);
			if (!list.length) { cell.appendChild(el("span", { className: "tp-muted", text: "mixed / solo" })); }
			list.forEach(function(x) {
				var other = !x.own && !(x.kind === "corporation" && x.o.id === ownCorp);
				cell.appendChild(el("div", { className: "tp-org" + (other ? " tp-other" : ""), title: x.o.kills + " of " + prof.sample.kills + " recent kills" + (other ? ": not the pilot's current " + (x.kind === "alliance" ? "alliance" : "corp") + ", possible alt or friends" : "") }, [
					img(x.kind === "alliance" ? "alliances" : "corporations", x.o.id, 32, ""),
					zk(x.kind, x.o.id, x.o.name || "?"),
					el("span", { className: "tp-muted", text: " " + Math.round(x.o.share * 100) + "%" })
				]));
			});
			if (prof.avgFleet) { cell.title = "Average " + prof.avgFleet + " attackers on their kills"; }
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
			tbody.querySelectorAll(".tp-org-row").forEach(function(r) { r.remove(); });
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

		// Hand results to the chain map (chain-intel.js) when the page has one.
		function publish(ctx) {
			var hooks = window.tpIntelHooks;
			if (!ctx || !hooks || !hooks.result) { return; }
			hooks.result(ctx, rows.map(function(r) {
				return { id: r.p.id, name: r.p.name, ships: r.p.ships, corporation: r.p.corporation, alliance: r.p.alliance, stats: r.stats, profile: r.profile || null, war: r.p.war || null, history: r.history || null };
			}));
		}

		// Rows from pilots with known stats/profile, no requests.
		function showRows(pilots) {
			run++;
			tbody.textContent = "";
			rows = pilots.map(function(p) {
				var r = { p: p, tr: pilotRow(p), stats: null };
				tbody.appendChild(r.tr);
				if (p.stats) { fillStats(r, p.stats); }
				if (p.profile) { fillProfile(r, p.profile); }
				if (p.history) { fillHistory(r, p.history); }
				return r;
			});
			table.classList.toggle("hidden", !rows.length);
			resort();
		}

		function lookUp() {
			var text = paste.value.trim();
			if (!text) { return; }
			var mine = ++run;
			var pin = window.tpIntelHooks && window.tpIntelHooks.start ? window.tpIntelHooks.start() : null;
			var ctx = pin && pin.context ? Object.assign({ at: Date.now() }, pin.context) : null;
			var pinNote = pin && pin.note ? " " + pin.note : "";
			status.textContent = "Resolving names…";
			go.disabled = true;
			T.json("intel_api.php?action=resolve", { text: text }).then(function(data) {
				if (mine !== run) { return; }
				tbody.textContent = "";
				rows = data.pilots.map(function(p) { var r = { p: p, tr: pilotRow(p), stats: null }; tbody.appendChild(r.tr); return r; });
				table.classList.toggle("hidden", !rows.length);
				if (!rows.length) { status.textContent = "No pilot names found in that paste."; return; }
				publish(ctx);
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
							fillHistory(r, d.history);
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
					if (mine !== run) { return; }
					resort();
					publish(ctx);
					if (deep && !deep.checked) { status.textContent = rows.length + " pilots" + note + "." + pinNote; return; }
					// Second pass, slower: tags and who they fly with.
					var deepDone = 0;
					return rows.filter(function(r) { return r.stats && r.stats.known; }).reduce(function(chain, r, i, list) {
						return chain.then(function() {
							if (mine !== run) { return; }
							status.textContent = rows.length + " pilots" + note + ". Reading killmails " + (deepDone + 1) + "/" + list.length;
							return T.json("intel_api.php?action=deep&id=" + r.p.id).then(function(d) { fillProfile(r, d.profile); }, function(err) {
								var c = r.tr.querySelector(".tp-flywith");
								c.textContent = "";
								c.appendChild(el("span", { className: "tp-muted", title: err.message, text: "error" }));
							}).then(function() { deepDone++; });
						});
					}, Promise.resolve()).then(function() {
						if (mine !== run) { return; }
						publish(ctx);
						status.textContent = rows.length + " pilots" + note + "." + pinNote;
					});
				});
			}).catch(function(err) {
				if (mine === run) { status.textContent = err.message; }
			}).then(function() { go.disabled = false; });
		}

		go.addEventListener("click", lookUp);
		T.onPaste(paste, auto, lookUp);

		instances.push({
			root: root,
			// Show intel saved earlier (from a chain map badge).
			show: function(entry) {
				showRows(entry.pilots || []);
				var mins = Math.max(0, Math.round((Date.now() - entry.at) / 60000));
				status.textContent = (entry.pilots || []).length + " pilots in " + (entry.systemName || "?") + ", pasted " + (mins < 1 ? "just now" : mins + "m ago") + (entry.scout ? " by " + entry.scout : "") + ".";
				root.scrollIntoView && root.scrollIntoView({ block: "nearest" });
			}
		});
	}

	var instances = [];
	function show(entry) {
		var target = instances.filter(function(i) { return document.body.contains(i.root); })[0];
		if (target) { target.show(entry); }
	}

	function mountAll() { document.querySelectorAll("[data-tp-intel]").forEach(mount); }
	if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", mountAll); } else { mountAll(); }
	return { mount: mount, show: show };
})();
