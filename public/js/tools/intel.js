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
		var systemIn = q("system");
		var structs = q("structs");
		var residentsBox = q("residents");
		var orgCard = q("orgcard");
		var orgsBox = q("orgs");
		var clearBtn = q("clear");
		var run = 0, rows = [], sortKey = null, sortDir = -1;

		// The × shows while there is anything to clear.
		var resultBoxes = [table, structs, residentsBox, orgCard, orgsBox].filter(Boolean);
		function syncClear() {
			if (!clearBtn) { return; }
			clearBtn.classList.toggle("hidden", !resultBoxes.some(function(b) { return !b.classList.contains("hidden"); }));
		}
		if (clearBtn && window.MutationObserver) {
			var watch = new MutationObserver(syncClear);
			resultBoxes.forEach(function(b) { watch.observe(b, { attributes: true, attributeFilter: ["class"] }); });
		}
		/** Clear every lookup (pilots, structures, corps, the org card) and stop any still running. Chain map pins stay. */
		function clearAll() {
			run++;
			rows = [];
			tbody.textContent = "";
			table.classList.add("hidden");
			showStructures([]);
			showOrgs([]);
			orgCard.textContent = "";
			orgCard.classList.add("hidden");
			orgCard.removeAttribute("data-key");
			residentsBox.textContent = "";
			residentsBox.classList.add("hidden");
			status.textContent = "";
			paste.value = "";
			go.disabled = false;
			syncClear();
			paste.focus();
		}

		function img(kind, id, size, alt) {
			return el("img", { src: "https://images.evetech.net/" + kind + "/" + id + "/" + (kind === "types" ? "icon" : (kind === "characters" ? "portrait" : "logo")) + "?size=" + size, alt: alt || "", loading: "lazy", width: 32, height: 32 });
		}
		function zk(kind, id, text) {
			return el("a", { href: "https://zkillboard.com/" + kind + "/" + id + "/", target: "_blank", rel: "noopener noreferrer", text: text });
		}
		function dangerClass(d) { return d >= 75 ? "tp-bad" : (d >= 40 ? "tp-warn" : "tp-ok"); }

		// NPC corps (IDs 1,000,000 to 1,999,999): EVE Who doesn't track their members.
		function npcCorp(id) { return id >= 1000000 && id < 2000000; }
		// A corp or alliance link with a button that opens its org card.
		function intelBtn(kind, id) {
			return el("button", { type: "button", className: "tp-orgintel", "data-kind": kind, "data-id": id,
				title: "Who they are, how they fight, who they fly with and who they shoot", text: "intel" });
		}
		function orgLink(kind, o, withLogo) {
			if (!o) { return null; }
			return el("span", { className: "tp-org" }, [
				withLogo ? img(kind === "alliance" ? "alliances" : "corporations", o.id, 32, "") : null,
				zk(kind, o.id, o.name || "?"),
				kind === "corporation" && npcCorp(o.id) ? null : intelBtn(kind, o.id)
			]);
		}
		function pilotRow(p) {
			var ships = el("td", { className: "tp-ships" }, p.ships.map(function(s) {
				return el("span", { className: "tp-ship", title: s.name }, [img("types", s.id, 32, s.name), s.name]);
			}));
			var org = el("td", {}, [
				orgLink("corporation", p.corporation),
				p.corporation && !npcCorp(p.corporation.id) ? el("button", { type: "button", className: "tp-orgbtn", "data-corp": p.corporation.id, "data-alliance": p.alliance ? p.alliance.id : "",
					title: "Who's in this corp, and who joined or left it in the last 30 days (EVE Who)", text: "members" }) : null,
				p.alliance ? el("br") : null,
				orgLink("alliance", p.alliance)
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
		/** The numbers behind a tag, for its tooltip. */
		function tagCount(t, prof) {
			var f = prof.force;
			if ((t.key === "escalates" || t.key === "outnumbers" || t.key === "fair-fight") && f && f.kills) {
				return "usually up to " + f.typical + " pilots on their kills, capitals on " + f.capKills + " of " + f.kills +
					(f.maskActive !== null && f.maskActive !== undefined ? "; " + f.maskActive + " online on your mask" : "");
			}
			return t.count + " of the last " + (prof.sample.kills + prof.sample.losses) + " mails";
		}

		function fillProfile(row, prof) {
			row.profile = prof;
			var tr = row.tr, p = row.p;
			var tags = tr.querySelector(".tp-tags");
			tags.textContent = "";
			prof.tags.forEach(function(t) {
				tags.appendChild(el("span", { className: "tp-tag tp-tag-" + t.level, title: t.title + " (" + tagCount(t, prof) + ")", text: t.label }));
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
			// Kills by NPSI-style mixed fleets (many unrelated groups, none leading) are left out on the server.
			var npsi = prof.npsiSkipped || 0, counted = prof.sample.kills - npsi;
			if (!list.length) { cell.appendChild(el("span", { className: "tp-muted", text: counted ? "mixed / solo" : "only NPSI fleets" })); }
			list.forEach(function(x) {
				var other = !x.own && !(x.kind === "corporation" && x.o.id === ownCorp);
				cell.appendChild(el("div", { className: "tp-org" + (other ? " tp-other" : ""), title: x.o.kills + " of " + counted + " recent kills" + (npsi ? " (not counting NPSI fleets)" : "") + (other ? ": not the pilot's current " + (x.kind === "alliance" ? "alliance" : "corp") + ", possible alt or friends" : "") }, [
					img(x.kind === "alliance" ? "alliances" : "corporations", x.o.id, 32, ""),
					zk(x.kind, x.o.id, x.o.name || "?"),
					el("span", { className: "tp-muted", text: " " + Math.round(x.o.share * 100) + "%" }),
					intelBtn(x.kind, x.o.id)
				]));
			});
			if (npsi) {
				cell.appendChild(el("div", { className: "tp-muted tp-npsi", title: "Kills with pilots from many unrelated corps and alliances and no group leading (public NPSI roams such as Spectre Fleet or Bombers Bar). They say nothing about who this pilot flies with, so they aren't counted.",
					text: npsi + " NPSI " + (npsi === 1 ? "kill" : "kills") + " left out" }));
			}
			if (prof.avgFleet) { cell.title = "Average " + prof.avgFleet + " attackers on their kills"; }
		}

		// --- Structures (D-Scan / overview) and who owns them ---

		// The system a paste is from: typed in the System box, else the
		// scout's location (chain map), else the system being viewed.
		function autoSystem() {
			var hooks = window.tpIntelHooks, pin = hooks && hooks.start ? hooks.start() : null;
			if (pin && pin.context && pin.context.systemID) { return { id: pin.context.systemID, name: pin.context.systemName }; }
			if (typeof window.viewingSystemID !== "undefined" && window.viewingSystemID) { return { id: window.viewingSystemID, name: window.viewingSystem || "" }; }
			return null;
		}
		function refreshSystemHint() {
			if (!systemIn) { return; }
			var a = autoSystem();
			systemIn.placeholder = a && a.name ? a.name : "";
		}
		refreshSystemHint();
		if (systemIn) { systemIn.addEventListener("focus", refreshSystemHint); }

		function ago(t) { return t ? when(t) : ""; }
		function typeCell(t) {
			return el("td", { className: "tp-ships" }, [el("span", { className: "tp-ship", title: t.group || "" }, [img("types", t.id, 32, t.name), t.name])]);
		}
		function ownerCell(td, corp, alliance) {
			td.textContent = "";
			if (corp) { td.appendChild(orgLink("corporation", corp, true)); }
			if (corp && alliance) { td.appendChild(el("br")); }
			if (alliance) { td.appendChild(orgLink("alliance", alliance, true)); }
		}
		function evidenceText(o, pastedTypeID) {
			var bits = [];
			if (pastedTypeID && o.type.id !== pastedTypeID) { bits.push("their " + (o.type.name || "structure")); }
			if (o.shot) { bits.push("shot at ships " + o.shot + "×"); }
			if (o.lost) { bits.push(o.lost === 1 ? "one destroyed" : o.lost + " destroyed"); }
			return bits.join(", ") + ", last " + ago(o.last);
		}
		function mailLink(o, text) {
			return el("a", { href: "https://zkillboard.com/kill/" + o.killmailID + "/", target: "_blank", rel: "noopener noreferrer", text: text });
		}

		var structRows = [];
		function showStructures(list) {
			var body = structs.querySelector("tbody");
			body.textContent = "";
			structRows = list.map(function(s) {
				var owner = el("td"), seen = el("td", { className: "tp-muted" });
				if (s.corporation || s.alliance) {
					ownerCell(owner, s.corporation, s.alliance);
					seen.textContent = "in the paste";
				} else if (s.tickers && (s.tickers.corporation || s.tickers.alliance)) {
					owner.appendChild(el("span", { text: (s.tickers.corporation ? "[" + s.tickers.corporation + "] " : "") + (s.tickers.alliance ? "<" + s.tickers.alliance + ">" : "") }));
					seen.textContent = "ticker in the paste";
				} else {
					owner.appendChild(el("span", { className: "tp-muted", text: "…" }));
				}
				var tr = el("tr", {}, [typeCell(s.type), el("td", { text: s.name + (s.count > 1 ? " ×" + s.count : "") }), owner, seen]);
				body.appendChild(tr);
				return { s: s, owner: owner, seen: seen, known: !!(s.corporation || s.alliance) };
			});
			structs.classList.toggle("hidden", !list.length);
		}

		// Owners from the system's killmails, matched to pasted structures by
		// type, else by family: a citadel often shows up on killmails as its
		// weapon or fighters, a POS as its guns. Newest evidence first.
		/**
		 * Under an owner: who likely runs it when the owner looks like a holding
		 * corp, or when another group is tied to it (operators from intel_api.php).
		 */
		function operatorNote(td, corp, d) {
			var op = corp && d.operators ? d.operators[String(corp.id)] : null;
			if (!op || !op.candidates.length) { return; }
			var top = op.candidates[0];
			var isOwner = (top.kind === "corporation" && top.id === corp.id) || (op.alliance && top.kind === "alliance" && top.id === op.alliance.id);
			if (isOwner && !op.holding) { return; }
			var box = el("div", { className: "tp-operator" });
			if (op.holding) {
				box.appendChild(el("div", { className: "tp-warn", text: "Likely a holding corp", title: op.why.join(", ") }));
			}
			var line = el("div", {}, [el("span", { className: "tp-muted", text: "Likely run by " })]);
			op.candidates.filter(function(c) { return c.confidence !== "low" || c === top; }).forEach(function(c, i) {
				if (i) { line.appendChild(el("span", { className: "tp-muted", text: " or " })); }
				line.appendChild(el("span", { className: "tp-operator-cand", title: c.reasons.join("; ") }, [
					orgLink(c.kind, c, true),
					el("span", { className: "tp-operator-" + c.confidence, text: " " + c.confidence + (c.nomad ? ", nomads" : "") })
				]));
			});
			box.appendChild(line);
			td.appendChild(box);
		}

		function fillOwners(d) {
			structRows.forEach(function(r) {
				var exact = d.owners.filter(function(o) { return o.type.id === r.s.type.id; });
				var fam = r.s.type.family ? d.owners.filter(function(o) { return o.type.id !== r.s.type.id && o.type.family === r.s.type.family; }) : [];
				var cands = exact.concat(fam).sort(function(a, b) { return b.last - a.last; });
				if (r.known) {
					var same = cands.filter(function(o) { return r.s.corporation && o.corporation && o.corporation.id === r.s.corporation.id; })[0];
					if (same) { r.seen.textContent = "in the paste; " + evidenceText(same, r.s.type.id); }
					operatorNote(r.owner, r.s.corporation, d);
					return;
				}
				if (!cands.length) {
					r.owner.textContent = "";
					r.owner.appendChild(el("span", { className: "tp-muted", text: "unknown" }));
					r.seen.textContent = "not on the last " + d.sample.mails + " killmails here";
					return;
				}
				var best = cands[0];
				ownerCell(r.owner, best.corporation, best.alliance);
				operatorNote(r.owner, best.corporation, d);
				r.seen.textContent = "";
				r.seen.appendChild(mailLink(best, evidenceText(best, r.s.type.id)));
				// The newest sighting is its death: what's on scan now may be a newer one, or someone else's.
				if (best.lost && !best.shot) { r.seen.appendChild(el("span", { className: "tp-warn", text: " (may be a replacement)" })); }
				if (cands.length > 1) {
					r.seen.appendChild(el("div", { text: "Also seen: " + cands.slice(1, 4).map(function(o) {
						return ((o.alliance && o.alliance.name) || (o.corporation && o.corporation.name) || "?") + " " + ago(o.last);
					}).join(", ") }));
				}
			});
		}

		function showResidents(d) {
			residentsBox.textContent = "";
			var span = d.sample.from ? " since " + new Date(d.sample.from * 1000).toISOString().slice(0, 10) : "";
			residentsBox.appendChild(el("div", { className: "tp-muted" }, [
				"From the last " + d.sample.mails + " killmails in " + ((d.system && d.system.name) || "this system") + span + " (",
				el("a", { href: "https://zkillboard.com/system/" + d.system.id + "/", target: "_blank", rel: "noopener noreferrer", text: "zKillboard" }), ")"
			]));
			if (d.residents.length) {
				residentsBox.appendChild(el("div", {}, [el("b", { text: "Active here: " })].concat(d.residents.map(function(x) {
					return el("span", { className: "tp-resident", title: x.kills + " kills, " + x.losses + " losses, last " + ago(x.last) }, [
						orgLink(x.kind, x, true), el("span", { className: "tp-muted", text: " " + x.kills + "/" + x.losses + " " + ago(x.last) })
					]);
				}))));
			} else {
				residentsBox.appendChild(el("div", { className: "tp-muted", text: "No player kills or losses here on zKillboard." }));
			}
			// Owners not already shown against a pasted structure.
			var pastedTypes = {}, pastedFamilies = {};
			structRows.forEach(function(r) { pastedTypes[r.s.type.id] = true; if (r.s.type.family) { pastedFamilies[r.s.type.family] = true; } });
			var others = d.owners.filter(function(o) { return !pastedTypes[o.type.id] && !(o.type.family && pastedFamilies[o.type.family]); }).slice(0, 8);
			if (others.length) {
				residentsBox.appendChild(el("div", {}, [el("b", { text: "Also on killmails here: " })].concat(others.map(function(o) {
					return el("span", { className: "tp-resident" }, [o.type.name || "?", " ", orgLink(o.alliance ? "alliance" : "corporation", o.alliance || o.corporation, false), " ", mailLink(o, evidenceText(o))]);
				}))));
			}
			residentsBox.classList.remove("hidden");
		}

		function lookUpStructures(data, mine) {
			residentsBox.classList.add("hidden");
			if (!data.structures.length) { return Promise.resolve(); }
			if (!data.system) {
				residentsBox.textContent = data.systemAsked ? "Couldn't find a system called " + data.systemAsked + "." : "Type the system in the System box to find owners from its killmails.";
				residentsBox.classList.remove("hidden");
				structRows.forEach(function(r) { if (!r.known) { r.owner.textContent = "?"; } });
				return Promise.resolve();
			}
			var pastedOwners = structRows.filter(function(r) { return r.s.corporation; }).map(function(r) { return r.s.corporation.id; });
			return T.json("intel_api.php?action=structures&system=" + data.system.id + (pastedOwners.length ? "&owners=" + pastedOwners.join(",") : "")).then(function(d) {
				if (mine !== run) { return; }
				fillOwners(d);
				showResidents(d);
			}, function(err) {
				if (mine !== run) { return; }
				structRows.forEach(function(r) { if (!r.known) { r.owner.textContent = "?"; } });
				residentsBox.textContent = "Couldn't read killmails for " + data.system.name + ": " + err.message;
				residentsBox.classList.remove("hidden");
			});
		}

		// Corporations and alliances named in the paste (copied from Show Info).
		function showOrgs(list) {
			orgsBox.textContent = "";
			orgsBox.classList.toggle("hidden", !list.length);
			if (!list.length) { return; }
			orgsBox.appendChild(el("b", { text: (list.length === 1 ? "Named in the paste: " : "Named in the paste (" + list.length + "): ") }));
			list.forEach(function(o) { orgsBox.appendChild(el("span", { className: "tp-resident" }, [orgLink(o.kind, o, true)])); });
		}

		// --- Org card: one corp or alliance ---

		var orgInfoCache = {};
		function orgCardBody(d) {
			var o = d.org, s = d.stats, a = d.associates, kind = o.kind;
			var card = el("div", { className: "tp-card" });
			var head = [img(kind === "alliance" ? "alliances" : "corporations", o.id, 64, ""),
				el("b", { text: o.name + (o.ticker ? " [" + o.ticker + "]" : "") }), " ", zk(kind, o.id, "zKillboard"),
				" ", el("a", { href: "https://evewho.com/" + (kind === "alliance" ? "alliance" : "corporation") + "/" + o.id, target: "_blank", rel: "noopener noreferrer", text: "EVE Who" })];
			if (d.war) { head.push(" ", el("span", { className: "tp-tag tp-tag-" + (d.war.live ? "bad" : "warn"), text: d.war.live ? "War target" : "War soon", title: "At war with your corp or alliance (war " + d.war.id + ")" })); }
			card.appendChild(el("div", { className: "tp-card-head" }, head.concat([
				el("button", { type: "button", className: "tp-card-close", title: "Close", text: "×" })
			])));

			var facts = [];
			if (kind === "corporation") {
				if (o.alliance) { facts.push(el("span", {}, ["in ", orgLink("alliance", o.alliance, false)])); }
				if (o.members !== null) { facts.push(o.members.toLocaleString() + " members"); }
				if (o.ceo) { facts.push(el("span", {}, ["CEO ", zk("character", o.ceo.id, o.ceo.name || "?")])); }
				if (o.warEligible === false) { facts.push("not war eligible"); }
			} else {
				facts.push(o.corpCount + (o.corpCount === 1 ? " corp" : " corps"));
				if (o.executor) { facts.push(el("span", {}, ["executor ", orgLink("corporation", o.executor, false)])); }
			}
			if (o.founded) { facts.push("founded " + o.founded); }
			card.appendChild(el("div", {}, joinBits(facts)));

			if (o.npc) { card.appendChild(el("div", { className: "tp-muted", text: "NPC corporation: no killboard or member intel." })); return card; }
			if (s && s.known) {
				card.appendChild(el("div", {}, joinBits([
					el("span", { className: dangerClass(s.danger), text: s.danger + "% danger" }),
					s.gang + "% gang" + (s.avgGang ? " (avg " + s.avgGang + ")" : ""),
					s.kills.toLocaleString() + " kills / " + s.losses.toLocaleString() + " losses",
					el("span", { className: s.recentKills ? "tp-warn" : "tp-muted", text: s.recentKills + " kills by " + s.activePilots + " pilots in 7 days" })
				])));
				listRow(card, "Top pilots this week", s.topPilots, function(p) { return el("span", {}, [zk("character", p.id, p.name || "?"), " ×" + p.kills]); });
				listRow(card, "Hunts in", s.topSystems, function(x) {
					return el("span", { title: x.region }, [el("a", { href: "https://zkillboard.com/system/" + x.id + "/", target: "_blank", rel: "noopener noreferrer", text: x.name || "?" }),
						(x.security !== null ? " " + x.security.toFixed(1) : "") + " ×" + x.kills]);
				});
				listRow(card, "Flies", s.topShips, function(x) { return el("span", { className: "tp-ship", title: x.name }, [img("types", x.id, 32, x.name), x.name + " ×" + x.kills]); });
			} else if (s) {
				card.appendChild(el("div", { className: "tp-muted", text: "No kills or losses on zKillboard." }));
			}
			if (a && a.sample) {
				listRow(card, "Flies with (" + a.sample + " recent kills" + (a.npsiSkipped ? ", " + a.npsiSkipped + " NPSI fleet " + (a.npsiSkipped === 1 ? "kill" : "kills") + " left out" : "") + (a.avgFleet ? ", avg " + a.avgFleet + " on a kill" : "") + ")", a.flyWith, function(x) {
					return el("span", { title: x.kills + " of " + a.sample + " recent kills" }, [orgLink(x.kind, x, true), " " + Math.round(x.share * 100) + "%"]);
				}, "solo or only their own");
				listRow(card, "Shoots", a.targets, function(x) { return el("span", {}, [orgLink(x.kind, x, false), " ×" + x.kills]); });
			}
			if (kind === "corporation" && o.history && o.history.length) {
				listRow(card, "Earlier alliances", o.history, function(x) { return el("span", {}, [orgLink("alliance", x, false), x.since ? " (" + x.since + ")" : ""]); });
			}
			if (kind === "alliance" && o.corporations && o.corporations.length) {
				listRow(card, "Member corps" + (o.corpCount > o.corporations.length ? " (first " + o.corporations.length + ")" : ""), o.corporations, function(x) { return orgLink("corporation", x, false); });
			}
			if (d.zkError) { card.appendChild(el("div", { className: "tp-muted", text: "zKillboard: " + d.zkError })); }
			if (kind === "corporation") {
				var who = el("div", { className: "tp-org-detail" });
				card.appendChild(el("div", {}, [el("button", { type: "button", className: "tp-orgbtn tp-card-evewho", "data-corp": o.id, "data-alliance": o.alliance ? o.alliance.id : "",
					text: "members, joins and departures (EVE Who)" })]));
				card.appendChild(who);
			}
			return card;
		}
		function joinBits(bits) {
			var out = [];
			bits.forEach(function(b, i) { if (i) { out.push(" · "); } out.push(b); });
			return out;
		}
		function listRow(card, label, items, render, empty) {
			if (!items || !items.length) {
				if (empty) { card.appendChild(el("div", {}, [el("b", { text: label + ": " }), el("span", { className: "tp-muted", text: empty })])); }
				return;
			}
			var bits = [el("b", { text: label + ": " })];
			items.forEach(function(x, i) { if (i) { bits.push(", "); } bits.push(render(x)); });
			card.appendChild(el("div", {}, bits));
		}
		function openOrg(kind, id) {
			var key = kind + ":" + id;
			orgCard.textContent = "";
			orgCard.appendChild(el("div", { className: "tp-card tp-muted", text: "Looking up " + kind + "…" }));
			orgCard.classList.remove("hidden");
			orgCard.scrollIntoView && orgCard.scrollIntoView({ block: "nearest" });
			orgInfoCache[key] = orgInfoCache[key] || T.json("intel_api.php?action=orginfo&kind=" + kind + "&id=" + id);
			orgInfoCache[key].then(function(d) {
				if (orgCard.getAttribute("data-key") !== key) { return; }
				orgCard.textContent = "";
				orgCard.appendChild(orgCardBody(d));
			}, function(err) {
				delete orgInfoCache[key];
				if (orgCard.getAttribute("data-key") !== key) { return; }
				orgCard.textContent = "";
				orgCard.appendChild(el("div", { className: "tp-card tp-muted", text: "Couldn't look that up: " + err.message }));
			});
			orgCard.setAttribute("data-key", key);
		}
		root.addEventListener("click", function(e) {
			var t = e.target;
			var btn = t.closest && t.closest(".tp-orgintel");
			if (btn) { e.preventDefault(); openOrg(btn.getAttribute("data-kind"), btn.getAttribute("data-id")); return; }
			if (t.closest && t.closest(".tp-intel-clear")) { e.preventDefault(); clearAll(); return; }
			if (t.closest && t.closest(".tp-card-close")) { orgCard.classList.add("hidden"); orgCard.removeAttribute("data-key"); return; }
			var who = t.closest && t.closest(".tp-card-evewho");
			if (who) {
				var box = who.parentNode.nextElementSibling, corp = who.getAttribute("data-corp"), alliance = who.getAttribute("data-alliance");
				if (box.childNodes.length) { box.textContent = ""; return; }
				box.textContent = "Asking EVE Who…";
				var key = corp + ":" + alliance;
				orgCache[key] = orgCache[key] || T.json("intel_api.php?action=org&corp=" + corp + (alliance ? "&alliance=" + alliance : ""));
				orgCache[key].then(function(d) { box.textContent = ""; box.appendChild(orgDetail(d)); },
					function(err) { delete orgCache[key]; box.textContent = "EVE Who didn't answer: " + err.message; });
			}
		});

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
			showStructures([]);
			showOrgs([]);
			residentsBox.classList.add("hidden");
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
			var typed = systemIn ? systemIn.value.trim() : "", auto = typed ? null : autoSystem();
			T.json("intel_api.php?action=resolve", { text: text, system: typed || (auto ? String(auto.id) : "") }).then(function(data) {
				if (mine !== run) { return; }
				// Only a paste of who's around (Local, overview, fleet...) is pinned to the
				// scout's system. A kill report is a past fight, maybe elsewhere; chat names
				// reporters as well as hostiles. Those show here but stay off the map.
				if (data.source === "killmail") {
					ctx = null;
					var km = data.killmail || {};
					pinNote = " Kill report" + (km.system ? " from " + km.system : "") + (km.time ? " at " + km.time + " EVE" : "") + ": corps and alliances are their current ones, not pinned to the map.";
				} else if (data.source === "chat") {
					ctx = null;
					pinNote = " From chat: not pinned to the map.";
				}
				tbody.textContent = "";
				rows = data.pilots.map(function(p) { var r = { p: p, tr: pilotRow(p), stats: null }; tbody.appendChild(r.tr); return r; });
				table.classList.toggle("hidden", !rows.length);
				showStructures(data.structures || []);
				var orgs = data.orgs || [];
				showOrgs(orgs);
				// One corp or alliance on its own: open its card straight away.
				if (orgs.length === 1 && !rows.length && !data.structures.length) { openOrg(orgs[0].kind, orgs[0].id); }
				var owners = lookUpStructures(data, mine);
				if (!rows.length) {
					if (!data.structures.length) {
						status.textContent = orgs.length ? orgs.length + (orgs.length === 1 ? " corporation or alliance." : " corporations and alliances.") : "No pilots, structures, corporations or alliances found in that paste.";
						return;
					}
					var n = data.structures.length + (data.structures.length === 1 ? " structure" : " structures");
					status.textContent = n + (data.system ? ". Reading killmails in " + data.system.name + "…" : ".");
					return owners.then(function() { if (mine === run) { status.textContent = n + (data.system ? " in " + data.system.name : "") + "."; } });
				}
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
