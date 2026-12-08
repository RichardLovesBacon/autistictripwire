// Fleet panel: the live roster of fleets bossed by someone on the mask, the
// fleet on the chain map, and editable fleet templates that build a fleet.
//
// ESI only shows a fleet to its boss, so the server (fleet_api.php,
// fleet.inc.php) reads the fleet with the boss's tracked character and keeps
// a snapshot for the mask; everyone on the mask sees it here and as badges on
// the chain map. Templates are shared with the mask: wings, squads, names and
// who sits in which slot. "Build fleet" creates and names the wings and squads
// in the boss's fleet and invites each pilot into their slot (or moves them
// there if they're already in the fleet). Pilots still accept in game.
tripwire.fleet = (function() {
	"use strict";
	var POLL_MS = 15 * 1000, HIDDEN_MS = 60 * 1000, IDLE_MS = 60 * 1000, TEMPLATES_MS = 60 * 1000;
	var NAME_MAX = 10;
	var data = null;           // last roster response
	var templates = null;      // fleet templates of the mask
	var editing = null;        // {id, t, dirty} while the editor is open
	var applying = false, applyResult = null;
	var busy = false, timer = null, templatesAt = 0, offset = 0;
	var confirmDelete = null;  // template id whose Delete was clicked once

	var ROLES = {
		fleet_commander: "Fleet commander",
		wing_commander: "Wing commander",
		squad_commander: "Squad commander",
		squad_member: "Member"
	};

	// --- Pure helpers (unit tested) ---

	function esc(s) { return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) { return "&#" + c.charCodeAt(0) + ";"; }); }
	function roleLabel(role) { return ROLES[role] || (role ? String(role).replace(/_/g, " ") : ""); }

	/**
	 * A snapshot's members placed in its wings and squads:
	 * {commander, wings: [{id, name, commander, squads: [{id, name, commander, members}]}], loose: []}
	 */
	function layout(snap) {
		var out = { commander: null, wings: [], loose: [] }, wings = {}, squads = {};
		(snap && snap.wings || []).forEach(function(w) {
			var wing = { id: w.id, name: w.name, commander: null, squads: [] };
			wings[w.id] = wing;
			(w.squads || []).forEach(function(s) {
				var squad = { id: s.id, name: s.name, commander: null, members: [] };
				squads[s.id] = squad;
				wing.squads.push(squad);
			});
			out.wings.push(wing);
		});
		(snap && snap.members || []).forEach(function(m) {
			if (m.role === "fleet_commander" && !out.commander) { out.commander = m; return; }
			if (m.role === "wing_commander" && wings[m.wingID] && !wings[m.wingID].commander) { wings[m.wingID].commander = m; return; }
			var sq = squads[m.squadID];
			if (!sq) { out.loose.push(m); return; }
			if (m.role === "squad_commander" && !sq.commander) { sq.commander = m; return; }
			sq.members.push(m);
		});
		return out;
	}

	/** Fleet members per system, over every fleet: systemID -> [{name, shipName, role, boss}]. */
	function bySystem(fleets) {
		var out = {};
		(fleets || []).forEach(function(f) {
			(f.members || []).forEach(function(m) {
				if (!m.systemID) { return; }
				(out[m.systemID] = out[m.systemID] || []).push({ name: m.name, shipName: m.shipName, role: m.role, docked: !!m.stationID, boss: f.bossName });
			});
		});
		Object.keys(out).forEach(function(id) { out[id].sort(function(a, b) { return String(a.name).localeCompare(String(b.name)); }); });
		return out;
	}

	/** Pilots in a template, and its wing and squad counts. */
	function stats(t) {
		var pilots = 0, squads = 0;
		if (t && t.commander) { pilots++; }
		(t && t.wings || []).forEach(function(w) {
			if (w.commander) { pilots++; }
			(w.squads || []).forEach(function(s) {
				squads++;
				if (s.commander) { pilots++; }
				pilots += (s.members || []).length;
			});
		});
		return { pilots: pilots, wings: (t && t.wings || []).length, squads: squads };
	}

	/** Lower-case names of every pilot in a template. */
	function pilotNames(t) {
		var names = {};
		function add(p) { if (p && p.name) { names[String(p.name).toLowerCase()] = true; } }
		if (!t) { return names; }
		add(t.commander);
		(t.wings || []).forEach(function(w) {
			add(w.commander);
			(w.squads || []).forEach(function(s) { add(s.commander); (s.members || []).forEach(add); });
		});
		return names;
	}

	/** Pilots to offer in the editor: tracked characters and the members of your own fleets, without those already placed. */
	function pool(t, characters, fleets) {
		var used = pilotNames(t), seen = {}, out = [];
		function add(name, id) {
			var key = String(name || "").toLowerCase();
			if (!key || used[key] || seen[key]) { return; }
			seen[key] = true;
			out.push({ name: name, characterID: id || null });
		}
		Object.keys(characters || {}).forEach(function(id) { add(characters[id].characterName, +id); });
		(fleets || []).forEach(function(f) { (f.members || []).forEach(function(m) { add(m.name, m.characterID); }); });
		return out.sort(function(a, b) { return String(a.name).localeCompare(String(b.name)); });
	}

	/**
	 * The fleets this user is running: those bossed by one of their own
	 * characters (roster response: characters with status "boss"). Every fleet
	 * on the mask is still shown, but the doctrine tools and the rolling
	 * planner work only with these.
	 */
	function ownFleets(d) {
		var mine = {};
		((d && d.characters) || []).forEach(function(c) { if (c.status === "boss") { mine[c.characterID] = true; } });
		return ((d && d.fleets) || []).filter(function(f) { return mine[f.bossID]; });
	}

	function emptyTemplate() {
		return { name: "New fleet", commander: null, ships: [], wings: [{ name: "Wing 1", commander: null, squads: [{ name: "Squad 1", commander: null, ships: [], members: [] }] }] };
	}

	// Composition and doctrine ---------------------------------------------------

	var ROLE_ORDER = ["dps", "logi", "tackle", "ewar", "links", "scout", "capital", "support", "pod", "unknown"];
	var ROLE_LABELS = { dps: "DPS", logi: "Logi", tackle: "Tackle", ewar: "EWAR", links: "Links", scout: "Scouts", capital: "Capitals", support: "Support", pod: "Pods", unknown: "Other" };

	/** Counts by role and by hull: {roles: [{role, label, count}], hulls: [{name, role, count}]}. */
	function composition(snap) {
		var roles = {}, hulls = {};
		(snap && snap.members || []).forEach(function(m) {
			var role = ROLE_LABELS[m.shipRole] ? m.shipRole : "unknown";
			roles[role] = (roles[role] || 0) + 1;
			var name = m.shipName || "Unknown ship";
			var h = hulls[name] || (hulls[name] = { name: name, role: role, count: 0 });
			h.count++;
		});
		return {
			roles: ROLE_ORDER.filter(function(r) { return roles[r]; }).map(function(r) { return { role: r, label: ROLE_LABELS[r], count: roles[r] }; }),
			hulls: Object.keys(hulls).map(function(k) { return hulls[k]; }).sort(function(a, b) { return (b.count - a.count) || a.name.localeCompare(b.name); })
		};
	}

	/** Every pilot slot of a template: [{name, characterID, role, wing, squad, ships, ownShips}] with wing/squad names; ownShips when the squad has its own list. */
	function slots(t) {
		var out = [];
		if (!t) { return out; }
		var fleetShips = t.ships || [];
		if (t.commander) { out.push({ p: t.commander, role: "fleet_commander", wing: null, squad: null, ships: fleetShips }); }
		(t.wings || []).forEach(function(w) {
			if (w.commander) { out.push({ p: w.commander, role: "wing_commander", wing: w.name, squad: null, ships: fleetShips }); }
			(w.squads || []).forEach(function(s) {
				var own = !!(s.ships && s.ships.length), ships = own ? s.ships : fleetShips;
				if (s.commander) { out.push({ p: s.commander, role: "squad_commander", wing: w.name, squad: s.name, ships: ships, own: own }); }
				(s.members || []).forEach(function(m) { out.push({ p: m, role: "squad_member", wing: w.name, squad: s.name, ships: ships, own: own }); });
			});
		});
		return out.map(function(x) { return { name: x.p.name, characterID: x.p.characterID || null, role: x.role, wing: x.wing, squad: x.squad, ships: x.ships, ownShips: !!x.own }; });
	}

	function where(role, wing, squad) {
		if (role === "fleet_commander") { return "fleet commander"; }
		if (role === "wing_commander") { return "wing commander of " + wing; }
		return wing + " / " + squad + (role === "squad_commander" ? " as squad commander" : "");
	}

	/**
	 * A fleet checked against a template: which pilots fly a ship the doctrine
	 * doesn't list for their squad, sit somewhere else than the template says,
	 * aren't in the template, or are in the template but not in the fleet.
	 * {members: {characterID: [{kind: off|misplaced|extra, text}]}, off, misplaced, extra: [names], missing: [names]}
	 */
	function doctrine(snap, t) {
		var out = { members: {}, off: 0, misplaced: 0, extra: [], missing: [] };
		if (!snap || !t) { return out; }
		var byID = {}, byName = {}, seen = {};
		slots(t).forEach(function(s) {
			if (s.characterID) { byID[s.characterID] = s; }
			if (s.name) { byName[String(s.name).toLowerCase()] = s; }
		});
		var wingName = {}, squadName = {};
		(snap.wings || []).forEach(function(w) {
			wingName[w.id] = w.name;
			(w.squads || []).forEach(function(q) { squadName[q.id] = q.name; });
		});
		(snap.members || []).forEach(function(m) {
			var slot = byID[m.characterID] || byName[String(m.name).toLowerCase()];
			var flags = [];
			if (slot) { seen[slot.characterID || String(slot.name).toLowerCase()] = true; }
			var allowed = slot ? slot.ships : (t.ships || []);
			var lower = allowed.map(function(x) { return String(x).toLowerCase(); });
			if (lower.length && m.shipName && lower.indexOf(String(m.shipName).toLowerCase()) < 0) {
				flags.push({ kind: "off", text: m.shipName + " is off doctrine" + (slot && slot.ownShips ? " for " + slot.squad : "") + ": " + allowed.join(", ") });
				out.off++;
			}
			if (slot) {
				var wing = wingName[m.wingID], squad = squadName[m.squadID];
				var same = slot.role === m.role &&
					(slot.wing === null || String(slot.wing).toLowerCase() === String(wing || "").toLowerCase()) &&
					(slot.squad === null || String(slot.squad).toLowerCase() === String(squad || "").toLowerCase());
				if (!same) {
					flags.push({ kind: "misplaced", text: "Template has them as " + where(slot.role, slot.wing, slot.squad) });
					out.misplaced++;
				}
			} else {
				flags.push({ kind: "extra", text: "Not in the template" });
				out.extra.push(m.name);
			}
			if (flags.length) { out.members[m.characterID] = flags; }
		});
		slots(t).forEach(function(s) {
			var key = s.characterID || String(s.name).toLowerCase();
			if (seen[key] || (s.name && seen[String(s.name).toLowerCase()])) { return; }
			out.missing.push(s.name || String(s.characterID));
		});
		return out;
	}

	function copy(t) { return JSON.parse(JSON.stringify(t)); }

	function ago(seconds) {
		seconds = Math.max(0, Math.round(seconds));
		if (seconds < 60) { return seconds + "s ago"; }
		if (seconds < 3600) { return Math.round(seconds / 60) + "m ago"; }
		return Math.floor(seconds / 3600) + "h ago";
	}

	// --- Browser side ---

	function nowSec() { return Math.round((Date.now() - offset) / 1000); }
	function systemName(id) {
		var s = typeof systemAnalysis !== "undefined" ? systemAnalysis.analyse(id) : null;
		return (s && s.name) || (id ? String(id) : "");
	}
	function trackedCharacters() { return (tripwire.esi && tripwire.esi.characters) || {}; }
	function $box(cls) { return $("#fleetWidget ." + cls); }

	function api(action, body) {
		var init = { credentials: "same-origin", headers: { Accept: "application/json" } };
		if (body !== undefined) {
			init.method = "POST";
			init.headers["Content-Type"] = "application/json";
			init.body = JSON.stringify(body);
		}
		return fetch("fleet_api.php?action=" + action, init).then(function(r) {
			return r.json().catch(function() { return { error: "Fleet request failed (" + r.status + ")" }; });
		});
	}

	function bosses() {
		return ((data && data.characters) || []).filter(function(c) { return c.status === "boss"; });
	}

	// Roster ---------------------------------------------------------------

	/**
	 * Your characters' fleet status lines, without the ones EVE says are
	 * offline (they can't boss or join a fleet). A character whose online
	 * state isn't known yet stays. Returns {shown, hidden}.
	 */
	function onlineChars(chars, esiChars) {
		var shown = [], hidden = 0;
		(chars || []).forEach(function(c) {
			var e = esiChars && esiChars[c.characterID];
			if (e && e.online === false) { hidden++; } else { shown.push(c); }
		});
		return { shown: shown, hidden: hidden };
	}

	function charLine(c) {
		var cls = "tp-muted", text = "Not in a fleet";
		if (c.status === "boss") { cls = "tp-ok"; text = "Fleet boss" + (c.canWrite ? "" : " (read only: no write scope)"); }
		else if (c.status === "member") { cls = "tp-muted"; text = "In a fleet, not the boss: ESI shows the fleet only to its boss"; }
		else if (c.status === "no_scope") { cls = "tp-warn"; text = c.message; }
		else if (c.status === "token" || c.status === "error") { cls = "tp-bad"; text = c.message || "Error"; }
		return "<span class='fleet-char'><b>" + esc(c.characterName) + "</b>: <span class='" + cls + "'>" + esc(text) + "</span></span>";
	}

	// Which template a fleet is checked against: picked here (remembered in
	// this browser), otherwise the one last built into it.
	var STORE = "tripwire.fleetDoctrine";
	function picks() { try { return JSON.parse(localStorage.getItem(STORE) || "{}") || {}; } catch (e) { return {}; } }
	function doctrineFor(f) {
		var p = picks();
		var id = Object.prototype.hasOwnProperty.call(p, f.fleetID) ? +p[f.fleetID] : f.templateID;
		return id ? findTemplate(id) : null;
	}

	/** A member's shared fitting status (prop mod, Higgs) after the ship, when their owner's Tripwire reports it on this mask. */
	function gearMarkup(g) {
		if (!g) { return ""; }
		var f = g.fit && g.fit.status === "ok" ? g.fit : null;
		var bits = [];
		if (f) { bits.push(f.prop ? f.prop.name : "no prop"); if (f.higgs) { bits.push("Higgs"); } }
		else if (g.higgs) { bits.push("Higgs"); }
		if (!bits.length) { return ""; }
		var tip = f ? "Fit read from ESI" + (f.readAt ? " at " + new Date(f.readAt * 1000).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" }) : "") : "From their Tracking card";
		return " <span class='tp-muted fleet-gear' data-tooltip='" + esc(tip + ", shared on this mask") + "'>· " + esc(bits.join(" + ")) + "</span>";
	}

	function memberRow(m, indent, check) {
		var flags = check && check.members[m.characterID] || [];
		var tags = flags.map(function(fl) {
			var cls = fl.kind === "off" ? "tp-tag-bad" : (fl.kind === "misplaced" ? "tp-tag-warn" : "tp-tag-info");
			var word = fl.kind === "off" ? "off doctrine" : (fl.kind === "misplaced" ? "out of place" : "not in template");
			return " <span class='tp-tag " + cls + "' data-tooltip='" + esc(fl.text) + "'>" + word + "</span>";
		}).join("");
		var sys = m.systemID ? "<a href='.?system=" + encodeURIComponent(systemName(m.systemID)) + "' class='fleet-system' data-systemid='" + esc(m.systemID) + "'>" + esc(systemName(m.systemID)) + "</a>" : "";
		var off = flags.some(function(fl) { return fl.kind === "off"; });
		var gear = gearMarkup(m.gear);
		return "<tr><td class='fleet-indent-" + indent + "'>" + esc(m.name) + (m.role !== "squad_member" ? " <span class='tp-muted'>" + esc(roleLabel(m.role)) + "</span>" : "") + tags + "</td>" +
			"<td" + (off ? " class='tp-bad'" : "") + ">" + esc(m.shipName || "") + (m.shipRole && ROLE_LABELS[m.shipRole] && m.shipRole !== "unknown" ? " <span class='tp-muted fleet-role'>" + ROLE_LABELS[m.shipRole] + "</span>" : "") + gear + "</td><td>" + sys + (m.stationID ? " <span class='tp-muted' data-tooltip='Docked'>&#9875;</span>" : "") + "</td></tr>";
	}

	function compMarkup(f, t, check) {
		var c = composition(f), out = [];
		out.push("<div class='fleet-comp'>" + c.roles.map(function(r) { return "<span class='fleet-comp-role fleet-r-" + r.role + "'><b>" + r.count + "</b> " + esc(r.label) + "</span>"; }).join("") +
			(c.hulls.length ? " <details class='fleet-hulls'><summary>hulls</summary>" + c.hulls.map(function(h) { return "<span>" + h.count + "&times; " + esc(h.name) + "</span>"; }).join(", ") + "</details>" : "") + "</div>");
		var opts = "<option value='0'>none</option>" + (Array.isArray(templates) ? templates : []).map(function(x) {
			return "<option value='" + x.id + "'" + (t && t.id === x.id ? " selected" : "") + ">" + esc(x.name) + "</option>";
		}).join("");
		var verdict = "";
		if (t) {
			var parts = [];
			if (check.off) { parts.push("<span class='tp-bad'>" + check.off + " off doctrine</span>"); }
			if (check.misplaced) { parts.push("<span class='tp-warn'>" + check.misplaced + " out of place</span>"); }
			if (check.missing.length) { parts.push("<span class='tp-warn' data-tooltip='" + esc(check.missing.join(", ")) + "'>" + check.missing.length + " not in fleet yet</span>"); }
			if (check.extra.length) { parts.push("<span class='tp-muted' data-tooltip='" + esc(check.extra.join(", ")) + "'>" + check.extra.length + " not in the template</span>"); }
			var hasShips = slots(t).some(function(s) { return s.ships.length; }) || (t.ships || []).length;
			verdict = parts.length ? parts.join(" · ") : "<span class='tp-ok'>Everyone on doctrine and in place</span>";
			if (!hasShips) { verdict += " <span class='tp-muted'>(the template lists no ships; add them in its editor)</span>"; }
		}
		out.push("<div class='tp-actions fleet-doctrine'><label class='tp-check'>Doctrine <select class='fleet-doctrine-pick' data-fleetid='" + esc(f.fleetID) + "'>" + opts + "</select></label> " + verdict + "</div>");
		return out.join("");
	}

	function fleetTable(f, now, own) {
		var l = layout(f), rows = [];
		// Doctrine tools only on a fleet you're running; others are roster only.
		var t = own ? doctrineFor(f) : null, check = t ? doctrine(f, t) : null;
		rows.push("<div class='fleet-head'><b>Fleet of " + esc(f.bossName || "?") + "</b>" + (own ? " <span class='tp-ok'>(yours)</span>" : "") +
			" <span class='tp-muted'>· " + (f.members || []).length + " pilots · read " + ago(now - (f.updatedAt || now)) + "</span>" +
			(own ? " <a href='#' class='fleet-capture' data-fleetid='" + esc(f.fleetID) + "' data-tooltip='Save the wings, squads and who sits where as a new template'>save as template</a>" :
				" <span class='tp-muted' data-tooltip='Doctrine checks, templates and the rolling planner use only the fleet you are boss of'>· view only</span>") + "</div>");
		if (own) { rows.push(compMarkup(f, t, check)); }
		rows.push("<table class='tp-table fleet-roster'><tr><th>Pilot</th><th>Ship</th><th>System</th></tr>");
		if (l.commander) { rows.push(memberRow(l.commander, 0, check)); }
		l.wings.forEach(function(w) {
			rows.push("<tr class='fleet-group'><td colspan='3'>" + esc(w.name) + "</td></tr>");
			if (w.commander) { rows.push(memberRow(w.commander, 1, check)); }
			w.squads.forEach(function(s) {
				var count = s.members.length + (s.commander ? 1 : 0);
				rows.push("<tr class='fleet-subgroup'><td colspan='3'>" + esc(s.name) + " <span class='tp-muted'>(" + count + ")</span></td></tr>");
				if (s.commander) { rows.push(memberRow(s.commander, 2, check)); }
				s.members.forEach(function(m) { rows.push(memberRow(m, 2, check)); });
			});
		});
		l.loose.forEach(function(m) { rows.push(memberRow(m, 0, check)); });
		rows.push("</table>");
		return rows.join("");
	}

	function renderLive() {
		var $b = $box("fleet-live");
		if (!$b.length) { return; }
		if (!data) { $b.html("<p class='tp-status'>Loading fleet…</p>"); return; }
		if (data.error) { $b.html("<p class='tp-status tp-bad'>" + esc(data.error) + "</p>"); return; }
		var out = [], now = nowSec();
		var chars = onlineChars(data.characters, tripwire.esi && tripwire.esi.characters);
		if (chars.shown.length || chars.hidden) {
			out.push("<div class='fleet-chars'>" + chars.shown.map(charLine).join("") +
				(chars.hidden ? "<span class='fleet-char tp-muted'>" + chars.hidden + " offline " + (chars.hidden === 1 ? "character" : "characters") + " hidden</span>" : "") + "</div>");
		}
		if (!data.scopesEnabled) {
			out.push("<p class='tp-foot'>Fleet scopes are off: add esi-fleets.read_fleet.v1 and esi-fleets.write_fleet.v1 to your EVE application, set ENABLE_FLEET_SCOPES, then remove and re-add your characters.</p>");
		}
		var fleets = data.fleets || [];
		var openHulls = $b.find("details.fleet-hulls[open]").length > 0;
		var mine = {};
		ownFleets(data).forEach(function(f) { mine[f.fleetID] = true; });
		// Your own fleet first, then the rest of the mask's.
		fleets = fleets.slice().sort(function(a, b) { return (mine[b.fleetID] ? 1 : 0) - (mine[a.fleetID] ? 1 : 0); });
		if (fleets.length) { fleets.forEach(function(f) { out.push(fleetTable(f, now, !!mine[f.fleetID])); }); }
		else { out.push("<p class='tp-muted'>No fleet shared with this mask. Form a fleet in game with a tracked character as the boss, and it shows up here and on the chain map.</p>"); }
		$b.html(out.join(""));
		if (openHulls) { $b.find("details.fleet-hulls").attr("open", "open"); }
		if (typeof Tooltips !== "undefined") { Tooltips.attach($b.find("[data-tooltip]")); }
	}

	// Chain map --------------------------------------------------------------

	function mapTooltip(list) {
		var rows = list.slice(0, 15).map(function(p) {
			return esc(p.name) + (p.shipName ? " · " + esc(p.shipName) : "") + (p.docked ? " · docked" : "") + (p.role && p.role !== "squad_member" ? " · " + esc(roleLabel(p.role)) : "");
		});
		if (list.length > 15) { rows.push("… and " + (list.length - 15) + " more"); }
		return "<b>" + list.length + (list.length === 1 ? " fleet member" : " fleet members") + " here</b><hr>" + rows.join("<br>");
	}

	function renderMap() {
		if (!tripwire.nodeStatus) { return; }
		var all = bySystem(data && data.fleets);
		tripwire.nodeStatus.set("fleet", Object.keys(all).map(function(id) {
			return { nodeid: id, level: "info", label: "\u2691" + all[id].length, tooltip: mapTooltip(all[id]) };
		}));
	}

	// Templates ----------------------------------------------------------------

	function renderTemplates() {
		var $b = $box("fleet-templates");
		if (!$b.length) { return; }
		var out = ["<h4>Templates <a href='#' class='fleet-new' data-tooltip='A new template with one wing and one squad'>new</a></h4>"];
		if (templates === null) { $b.html(out.join("") + "<p class='tp-status'>Loading templates…</p>"); return; }
		if (templates.error) { $b.html(out.join("") + "<p class='tp-status tp-bad'>" + esc(templates.error) + "</p>"); return; }

		var boss = bosses(), canBuild = boss.some(function(c) { return c.canWrite; });
		if (templates.length) {
			if (boss.length > 1) {
				out.push("<div class='tp-actions'><label class='tp-check'>Build with <select class='fleet-boss'>" + boss.map(function(c) {
					return "<option value='" + esc(c.characterID) + "'>" + esc(c.characterName) + "</option>";
				}).join("") + "</select></label></div>");
			}
			out.push("<table class='tp-table fleet-template-list'>");
			templates.forEach(function(t) {
				var s = stats(t);
				out.push("<tr><td><b>" + esc(t.name) + "</b> <span class='tp-muted'>" + s.pilots + " pilots · " + s.wings + (s.wings === 1 ? " wing" : " wings") + " · " + s.squads + (s.squads === 1 ? " squad" : " squads") +
					(t.updatedByName ? " · edited by " + esc(t.updatedByName) : "") + "</span></td><td class='num'>" +
					"<button type='button' class='fleet-apply' data-id='" + t.id + "'" + (canBuild && !applying ? "" : " disabled") +
					" data-tooltip='" + (canBuild ? "Create and name the wings and squads in your fleet and invite every pilot into their slot" : "Needs a tracked character that is fleet boss, with the fleet write scope") + "'>Build fleet</button> " +
					"<a href='#' class='fleet-edit' data-id='" + t.id + "'>edit</a> · " +
					"<a href='#' class='fleet-copy' data-id='" + t.id + "'>copy</a> · " +
					"<a href='#' class='fleet-delete' data-id='" + t.id + "'>" + (confirmDelete === t.id ? "<span class='tp-bad'>sure?</span>" : "delete") + "</a></td></tr>");
			});
			out.push("</table>");
		} else {
			out.push("<p class='tp-muted'>No templates yet. Make one with <b>new</b>, or save a fleet you've formed with <b>save as template</b>.</p>");
		}
		if (applying) { out.push("<p class='tp-status'>Building the fleet… a few seconds per pilot.</p>"); }
		if (applyResult) { out.push(applyResultMarkup(applyResult)); }
		$b.html(out.join(""));
		if (typeof Tooltips !== "undefined") { Tooltips.attach($b.find("[data-tooltip]")); }
	}

	function applyResultMarkup(r) {
		if (r.error) { return "<p class='tp-bad'>" + esc(r.error) + "</p>"; }
		var steps = r.steps || [], bad = steps.filter(function(s) { return !s.ok; }).length;
		var invites = steps.filter(function(s) { return s.ok && /^Invite/.test(s.what); }).length;
		return "<div class='fleet-result'><p><b>" + esc(r.name) + "</b>: " + (bad ? "<span class='tp-warn'>" + bad + " of " + steps.length + " steps failed</span>" : "<span class='tp-ok'>done</span>") +
			(invites ? ". " + invites + (invites === 1 ? " invitation" : " invitations") + " sent; pilots accept in game." : "") +
			" <a href='#' class='fleet-result-close'>hide</a></p><ul>" +
			steps.map(function(s) {
				return "<li class='" + (s.ok ? "tp-ok" : "tp-bad") + "'>" + (s.ok ? "&#10003; " : "&#10007; ") + esc(s.what) + (s.name ? ": " + esc(s.name) : "") + (s.error ? " <span class='tp-muted'>(" + esc(s.error) + ")</span>" : "") + "</li>";
			}).join("") + "</ul></div>";
	}

	// Editor -------------------------------------------------------------------

	function chip(p, removable) {
		return "<li class='fleet-chip' data-name='" + esc(p.name) + "' data-id='" + esc(p.characterID || "") + "'>" + esc(p.name || p.characterID) +
			(removable ? " <a href='#' class='fleet-chip-x' data-tooltip='Take out of the template'>&times;</a>" : "") + "</li>";
	}
	function shipList(ships, scope) {
		return "<ul class='fleet-ships' data-scope='" + scope + "'>" + (ships || []).map(function(n) {
			return "<li class='fleet-ship' data-name='" + esc(n) + "'>" + esc(n) + " <a href='#' class='fleet-ship-x'>&times;</a></li>";
		}).join("") + "<li class='fleet-ship-new'><input type='text' class='fleet-ship-add' list='fleet-hull-names' placeholder='" + "Add a hull" + "' aria-label='Add a doctrine ship'></li></ul>";
	}
	var hullOptions = null;
	function hullDatalist() {
		if (hullOptions === null) {
			var names = {};
			var mass = typeof appData !== "undefined" && appData.mass || {};
			Object.keys(mass).forEach(function(id) { if (mass[id] && mass[id].typeName) { names[mass[id].typeName] = true; } });
			hullOptions = Object.keys(names).sort().map(function(n) { return "<option value='" + esc(n) + "'>"; }).join("");
		}
		return "<datalist id='fleet-hull-names'>" + hullOptions + "</datalist>";
	}

	function slot(p, role) {
		return "<ul class='fleet-slot fleet-one' data-role='" + role + "'>" + (p ? chip(p, true) : "") + "</ul>";
	}

	function renderEditor() {
		var $b = $box("fleet-editor-box");
		if (!$b.length) { return; }
		if (!editing) { $b.empty(); return; }
		var t = editing.t, out = [];
		out.push("<div class='fleet-editor'><h4>" + (editing.id ? "Edit template" : "New template") + "</h4>");
		out.push("<div class='tp-actions'><input type='text' class='fleet-t-name' maxlength='60' value='" + esc(t.name) + "' aria-label='Template name'>" +
			"<button type='button' class='fleet-save'>Save</button><button type='button' class='fleet-cancel'>Cancel</button>" +
			"<span class='fleet-editor-status tp-status'>" + esc(editing.status || "") + "</span></div>");
		out.push("<p class='tp-foot'>Drag pilots between slots, or type a name in a squad's box and press Enter. Wing and squad names are at most " + NAME_MAX + " characters (EVE's limit).</p>");
		out.push("<div class='fleet-unit'><span class='fleet-label'>Fleet commander</span>" + slot(t.commander, "fc") + "</div>");
		out.push("<div class='fleet-unit fleet-doctrine-ships'><span class='fleet-label' data-tooltip='Hulls allowed in this fleet. A squad with its own list uses that instead. Leave empty for no ship check.'>Doctrine ships</span>" + shipList(t.ships, "fleet") + "</div>");
		t.wings.forEach(function(w, wi) {
			out.push("<div class='fleet-wing' data-wing='" + wi + "'><div class='fleet-unit'>" +
				"<input type='text' class='fleet-w-name' maxlength='" + NAME_MAX + "' value='" + esc(w.name) + "' aria-label='Wing name'>" +
				"<span class='fleet-label'>Wing commander</span>" + slot(w.commander, "wc") +
				" <a href='#' class='fleet-remove-wing' data-tooltip='Remove this wing'>&times;</a></div>");
			w.squads.forEach(function(s, si) {
				out.push("<div class='fleet-squad' data-squad='" + si + "'><div class='fleet-unit'>" +
					"<input type='text' class='fleet-s-name' maxlength='" + NAME_MAX + "' value='" + esc(s.name) + "' aria-label='Squad name'>" +
					"<span class='fleet-label'>Squad commander</span>" + slot(s.commander, "sc") +
					" <a href='#' class='fleet-remove-squad' data-tooltip='Remove this squad'>&times;</a></div>" +
					"<ul class='fleet-slot fleet-members' data-role='m'>" + s.members.map(function(m) { return chip(m, true); }).join("") + "</ul>" +
					"<div class='fleet-unit'><span class='fleet-label'>Squad ships</span>" + shipList(s.ships, "squad") + "</div>" +
					"<input type='text' class='fleet-add' list='fleet-pilot-names' placeholder='Add pilot' aria-label='Add a pilot to this squad'></div>");
			});
			out.push("<a href='#' class='fleet-add-squad'>+ squad</a></div>");
		});
		out.push("<a href='#' class='fleet-add-wing'>+ wing</a>");
		var offer = pool(t, trackedCharacters(), ownFleets(data));
		out.push("<div class='fleet-pool'><span class='fleet-label'>Pilots to drag in</span><ul class='fleet-slot fleet-pool-list' data-role='pool'>" + offer.map(function(p) { return chip(p, false); }).join("") + "</ul></div>");
		out.push("<datalist id='fleet-pilot-names'>" + offer.map(function(p) { return "<option value='" + esc(p.name) + "'>"; }).join("") + "</datalist>");
		out.push(hullDatalist());
		out.push("</div>");
		$b.html(out.join(""));
		if (typeof Tooltips !== "undefined") { Tooltips.attach($b.find("[data-tooltip]")); }
		if ($.fn.sortable) {
			$b.find(".fleet-slot").sortable({
				connectWith: "#fleetWidget .fleet-editor .fleet-slot",
				items: "> .fleet-chip",
				tolerance: "pointer",
				placeholder: "fleet-chip fleet-chip-placeholder",
				receive: function(e, ui) {
					// A commander slot holds one pilot: the one who was there swaps to where the new one came from.
					var $slot = $(this);
					if (!$slot.hasClass("fleet-one")) { return; }
					$slot.children(".fleet-chip").not(ui.item).each(function() {
						if (ui.sender && ui.sender.length && ui.sender.attr("data-role") !== "pool") { $(this).appendTo(ui.sender); }
						else { $(this).remove(); }
					});
				},
				stop: function() { setTimeout(function() { readBack(true); renderEditor(); }, 0); }
			});
		}
	}

	function readPilot($chip) {
		if (!$chip || !$chip.length) { return null; }
		var id = +$chip.attr("data-id");
		return { name: $chip.attr("data-name") || "", characterID: id > 0 ? id : null };
	}

	/** The editor's DOM as a template. */
	function readEditor($root) {
		var ships = function($ul) { return $ul.find(".fleet-ship").map(function() { return this.getAttribute("data-name"); }).get(); };
		var t = { name: $.trim($root.find(".fleet-t-name").val() || ""), commander: readPilot($root.find(".fleet-slot[data-role='fc'] .fleet-chip").first()),
			ships: ships($root.find(".fleet-ships[data-scope='fleet']")), wings: [] };
		$root.find(".fleet-wing").each(function() {
			var $w = $(this);
			var wing = { name: $.trim($w.find("> .fleet-unit .fleet-w-name").val() || ""), commander: readPilot($w.find("> .fleet-unit .fleet-slot[data-role='wc'] .fleet-chip").first()), squads: [] };
			$w.find(".fleet-squad").each(function() {
				var $s = $(this);
				var squad = { name: $.trim($s.find(".fleet-s-name").val() || ""), commander: readPilot($s.find(".fleet-slot[data-role='sc'] .fleet-chip").first()),
					ships: ships($s.find(".fleet-ships[data-scope='squad']")), members: [] };
				$s.find(".fleet-slot[data-role='m'] .fleet-chip").each(function() { squad.members.push(readPilot($(this))); });
				wing.squads.push(squad);
			});
			t.wings.push(wing);
		});
		return t;
	}

	function readBack(dirty) {
		var $root = $box("fleet-editor");
		if (!editing || !$root.length) { return; }
		editing.t = readEditor($root);
		if (dirty) { editing.dirty = true; editing.status = ""; }
	}

	function openEditor(id, t) {
		editing = { id: id, t: copy(t), dirty: false, status: "" };
		renderEditor();
		var $e = $box("fleet-editor");
		if ($e.length && $e[0].scrollIntoView) { $e[0].scrollIntoView({ block: "nearest" }); }
	}

	function findTemplate(id) {
		return (Array.isArray(templates) ? templates : []).filter(function(t) { return t.id === id; })[0] || null;
	}

	function save() {
		readBack(false);
		editing.status = "Saving…";
		renderEditor();
		var ed = editing;
		api("save", { id: ed.id || 0, template: ed.t }).then(function(r) {
			if (editing !== ed) { return; }
			if (r.error) { ed.status = r.error; renderEditor(); return; }
			ed.id = r.id;
			ed.t = copy(r.template);
			ed.dirty = false;
			ed.status = "Saved" + (r.warnings && r.warnings.length ? ". " + r.warnings.join("; ") : "");
			renderEditor();
			loadTemplates();
		}, function() { ed.status = "Couldn't save"; renderEditor(); });
	}

	// Loading -------------------------------------------------------------------

	function loadTemplates() {
		templatesAt = Date.now();
		return api("templates").then(function(r) {
			templates = r.error ? { error: r.error } : (r.templates || []);
			if (confirmDelete && !findTemplate(confirmDelete)) { confirmDelete = null; }
			renderTemplates();
			renderLive(); // the doctrine check reads the templates
		}, function() { renderTemplates(); });
	}

	function poll() {
		clearTimeout(timer);
		if (busy || typeof fetch === "undefined") { schedule(); return; }
		busy = true;
		api("roster").then(function(r) {
			busy = false;
			if (r && r.now) { offset = Date.now() - r.now * 1000; }
			data = r;
			renderLive();
			renderMap();
			// The rolling planner's pilots come from your fleet.
			if (tripwire.rolling && tripwire.rolling.refreshDialog) { tripwire.rolling.refreshDialog(); }
			if (Date.now() - templatesAt > TEMPLATES_MS) { loadTemplates(); } else { renderTemplates(); }
			schedule();
		}, function() { busy = false; schedule(); });
	}

	function active() {
		return data && ((data.fleets && data.fleets.length) || (data.characters || []).some(function(c) { return c.canRead; }));
	}

	function schedule() {
		clearTimeout(timer);
		timer = setTimeout(poll, document.hidden ? HIDDEN_MS : (active() ? POLL_MS : IDLE_MS));
	}

	if (typeof document !== "undefined" && typeof $ === "function" && $.fn) {
		var on = function(ev, sel, fn) { $(document).on(ev, "#fleetWidget " + sel, fn); };

		on("click", ".fleet-reload", function(e) { e.preventDefault(); poll(); loadTemplates(); });
		on("click", ".fleet-system", function(e) {
			var id = this.getAttribute("data-systemid");
			if (id && tripwire.systemChange && !e.ctrlKey && !e.metaKey) { e.preventDefault(); tripwire.systemChange(id); }
		});
		on("click", ".fleet-capture", function(e) {
			e.preventDefault();
			api("capture", { fleetID: this.getAttribute("data-fleetid") }).then(function(r) {
				if (r.error) { if (typeof Notify !== "undefined") { Notify.trigger(esc(r.error), "red", 8000); } return; }
				loadTemplates();
				openEditor(r.id, r.template);
			});
		});
		on("click", ".fleet-new", function(e) { e.preventDefault(); openEditor(0, emptyTemplate()); });
		on("click", ".fleet-edit", function(e) {
			e.preventDefault();
			var t = findTemplate(+this.getAttribute("data-id"));
			if (t) { openEditor(t.id, t); }
		});
		on("click", ".fleet-copy", function(e) {
			e.preventDefault();
			var t = findTemplate(+this.getAttribute("data-id"));
			if (!t) { return; }
			var c = copy(t);
			c.name = (t.name + " (copy)").slice(0, 60);
			openEditor(0, c);
		});
		on("click", ".fleet-delete", function(e) {
			e.preventDefault();
			var id = +this.getAttribute("data-id");
			if (confirmDelete !== id) {
				confirmDelete = id;
				renderTemplates();
				setTimeout(function() { if (confirmDelete === id) { confirmDelete = null; renderTemplates(); } }, 4000);
				return;
			}
			confirmDelete = null;
			api("delete", { id: id }).then(function() {
				if (editing && editing.id === id) { editing = null; renderEditor(); }
				loadTemplates();
			});
		});
		on("click", ".fleet-apply", function(e) {
			e.preventDefault();
			var t = findTemplate(+this.getAttribute("data-id"));
			var boss = bosses().filter(function(c) { return c.canWrite; });
			var picked = +$box("fleet-boss").val() || (boss[0] && boss[0].characterID);
			if (!t || !picked || applying) { return; }
			applying = true;
			applyResult = null;
			renderTemplates();
			api("apply", { id: t.id, characterID: picked }).then(function(r) {
				applying = false;
				applyResult = { name: t.name, steps: r.steps, error: r.error };
				renderTemplates();
				poll();
			}, function() {
				applying = false;
				applyResult = { name: t.name, error: "The request failed; check the fleet in game" };
				renderTemplates();
			});
		});
		on("click", ".fleet-result-close", function(e) { e.preventDefault(); applyResult = null; renderTemplates(); });

		// Editor
		on("click", ".fleet-cancel", function(e) { e.preventDefault(); editing = null; renderEditor(); });
		on("click", ".fleet-save", function(e) { e.preventDefault(); save(); });
		on("click", ".fleet-add-wing", function(e) {
			e.preventDefault();
			readBack(true);
			var n = editing.t.wings.length + 1;
			editing.t.wings.push({ name: "Wing " + n, commander: null, squads: [{ name: "Squad 1", commander: null, ships: [], members: [] }] });
			renderEditor();
		});
		on("click", ".fleet-add-squad", function(e) {
			e.preventDefault();
			readBack(true);
			var w = editing.t.wings[+$(this).closest(".fleet-wing").attr("data-wing")];
			if (w) { w.squads.push({ name: "Squad " + (w.squads.length + 1), commander: null, ships: [], members: [] }); }
			renderEditor();
		});
		on("click", ".fleet-remove-wing", function(e) {
			e.preventDefault();
			readBack(true);
			editing.t.wings.splice(+$(this).closest(".fleet-wing").attr("data-wing"), 1);
			renderEditor();
		});
		on("click", ".fleet-remove-squad", function(e) {
			e.preventDefault();
			readBack(true);
			var w = editing.t.wings[+$(this).closest(".fleet-wing").attr("data-wing")];
			if (w) { w.squads.splice(+$(this).closest(".fleet-squad").attr("data-squad"), 1); }
			renderEditor();
		});
		on("click", ".fleet-chip-x", function(e) {
			e.preventDefault();
			$(this).closest(".fleet-chip").remove();
			readBack(true);
			renderEditor();
		});
		on("keydown", ".fleet-add", function(e) {
			if (e.key !== "Enter") { return; }
			e.preventDefault();
			var name = $.trim(this.value);
			if (!name) { return; }
			if (pilotNames(readEditor($box("fleet-editor")))[name.toLowerCase()]) {
				editing.status = name + " is already in the template";
				renderEditor();
				return;
			}
			var known = pool({}, trackedCharacters(), ownFleets(data)).filter(function(p) { return p.name.toLowerCase() === name.toLowerCase(); })[0];
			$(this).siblings(".fleet-members").append(chip(known || { name: name }, true));
			var wi = $(this).closest(".fleet-wing").attr("data-wing"), si = $(this).closest(".fleet-squad").attr("data-squad");
			readBack(true);
			renderEditor();
			$box("fleet-wing").filter("[data-wing='" + wi + "']").find(".fleet-squad[data-squad='" + si + "'] .fleet-add").trigger("focus");
		});
		on("input", ".fleet-t-name, .fleet-w-name, .fleet-s-name", function() { if (editing) { editing.dirty = true; } });
		on("click", ".fleet-ship-x", function(e) {
			e.preventDefault();
			$(this).closest(".fleet-ship").remove();
			readBack(true);
			renderEditor();
		});
		on("keydown", ".fleet-ship-add", function(e) {
			if (e.key !== "Enter") { return; }
			e.preventDefault();
			var name = $.trim(this.value);
			if (!name) { return; }
			var $ul = $(this).closest(".fleet-ships");
			var dup = $ul.find(".fleet-ship").filter(function() { return this.getAttribute("data-name").toLowerCase() === name.toLowerCase(); }).length;
			if (!dup) { $("<li class='fleet-ship'></li>").attr("data-name", name).insertBefore($(this).closest(".fleet-ship-new")); }
			// Find this list again after the editor redraws.
			var wi = $(this).closest(".fleet-wing").attr("data-wing"), si = $(this).closest(".fleet-squad").attr("data-squad"), scope = $ul.attr("data-scope");
			readBack(true);
			renderEditor();
			var $again = scope === "fleet" ? $box("fleet-ships").filter("[data-scope='fleet']")
				: $box("fleet-wing").filter("[data-wing='" + wi + "']").find(".fleet-squad[data-squad='" + si + "'] .fleet-ships");
			$again.find(".fleet-ship-add").trigger("focus");
		});
		on("change", ".fleet-doctrine-pick", function() {
			var p = picks();
			p[this.getAttribute("data-fleetid")] = this.value;
			try { localStorage.setItem(STORE, JSON.stringify(p)); } catch (e) { /* private mode */ }
			renderLive();
		});

		document.addEventListener("visibilitychange", function() { if (!document.hidden) { poll(); } });
		$(function() { setTimeout(function() { poll(); loadTemplates(); }, 2500); });
	}

	return {
		poll: poll, renderMap: renderMap, layout: layout, bySystem: bySystem, stats: stats, pilotNames: pilotNames,
		pool: pool, emptyTemplate: emptyTemplate, roleLabel: roleLabel, ago: ago, readEditor: readEditor,
		composition: composition, doctrine: doctrine, slots: slots, ownFleets: ownFleets, onlineChars: onlineChars,
		/** The fleets this user is boss of, from the last roster read ([] before the first). */
		mine: function() { return ownFleets(data); },
		/** Whether the roster has been read at all, and fleet scopes are on. */
		state: function() { return { loaded: !!data && !data.error, scopes: !!(data && data.scopesEnabled) }; }
	};
})();
