// Structures panel: corporation structures, reinforcement timers and
// structure alerts, shared with the whole mask.
//
// The server side (structures.inc.php, structures.cron.php) reads, with the
// tokens of tracked characters, each corp's structure list (state, timers,
// fuel, services) and the characters' structure notifications (under attack,
// lost shields/armor, customs offices, towers, moon extractions). Every
// refresh carries a fingerprint (refresh.php "structures"); the panel
// fetches structures_api.php?action=list only when it changes.
tripwire.structures = (function() {
	"use strict";
	var data = null;          // last list from the server
	var version = null;       // fingerprint we have
	var fetching = false;
	var offset = 0;           // browser clock - server clock, ms
	var seenEvents = null;    // event ids already shown (null until the first load, so old alerts don't pop up)
	var ticker = null;

	// --- Pure helpers (unit tested) ---

	var STATES = {
		shield_vulnerable: "Online",
		armor_reinforce: "Armor reinforced",
		armor_vulnerable: "Armor vulnerable",
		hull_reinforce: "Hull reinforced",
		hull_vulnerable: "Hull vulnerable",
		anchoring: "Anchoring",
		anchor_vulnerable: "Anchoring (vulnerable)",
		deploy_vulnerable: "Deploying (vulnerable)",
		onlining_vulnerable: "Onlining (vulnerable)",
		fitting_invulnerable: "Fitting",
		online_deprecated: "Online",
		unanchored: "Unanchored",
		unknown: "Unknown"
	};

	function stateLabel(state) {
		return STATES[state] || (state ? String(state).replace(/_/g, " ") : "");
	}

	/** "timer" while reinforced, "attack" while armor/hull is open, "warn" while anchoring or onlining (vulnerable), "" otherwise. */
	function stateLevel(state) {
		if (/_reinforce$/.test(state || "")) { return "timer"; }
		if (/^(armor|hull)_vulnerable$/.test(state || "")) { return "attack"; }
		if (/vulnerable$/.test(state || "") && state !== "shield_vulnerable") { return "warn"; }
		return "";
	}

	/** "2d 04:05:06", "04:05:06", or "-00:01:00" once passed. */
	function countdown(seconds) {
		var neg = seconds < 0, s = Math.abs(Math.floor(seconds));
		var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60), sec = s % 60;
		var pad = function(n) { return (n < 10 ? "0" : "") + n; };
		return (neg ? "-" : "") + (d ? d + "d " : "") + pad(h) + ":" + pad(m) + ":" + pad(sec);
	}

	/** Coarse time left: "40d 3h", "5h 12m", "12m". */
	function duration(seconds) {
		var s = Math.max(0, Math.floor(seconds)), d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
		return d ? d + "d " + h + "h" : (h ? h + "h " + m + "m" : m + "m");
	}

	/** Fuel left as a level: "bad" under 3 days, "warn" under 7, "ok" otherwise, "" when unknown (low power or no fuel data). */
	function fuelLevel(fuelExpires, now) {
		if (!fuelExpires) { return ""; }
		var left = fuelExpires - now;
		return left < 3 * 86400 ? "bad" : (left < 7 * 86400 ? "warn" : "ok");
	}

	/** EVE time, "Dec 03 19:00". */
	function eveTime(unix) {
		var d = new Date(unix * 1000);
		var mon = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][d.getUTCMonth()];
		var pad = function(n) { return (n < 10 ? "0" : "") + n; };
		return mon + " " + pad(d.getUTCDate()) + " " + pad(d.getUTCHours()) + ":" + pad(d.getUTCMinutes());
	}

	/**
	 * Every upcoming timer, soonest first: reinforced structures from the
	 * structure list, and timers from notifications (customs offices, sov,
	 * moon chunks, and lost shields/armor before the list catches up). A
	 * notification timer for a structure the list already times is dropped.
	 * Timers that passed up to an hour ago stay, so a fight in progress shows.
	 */
	function timers(d, now) {
		var out = [], timed = {};
		(d.structures || []).forEach(function(s) {
			if (s.stateTimerEnd && s.stateTimerEnd > now - 3600) {
				timed[s.structureID] = true;
				out.push({ end: s.stateTimerEnd, label: stateLabel(s.state), level: stateLevel(s.state) || "timer",
					name: s.name, systemID: s.systemID, typeID: s.typeID, corporationID: s.corporationID, structureID: s.structureID });
			}
		});
		(d.events || []).forEach(function(e) {
			if (!e.timerEnd || e.timerEnd <= now - 3600) { return; }
			if (e.structureID && timed[e.structureID] && /^Structure/.test(e.type)) { return; }
			var moon = /^Moonmining/.test(e.type);
			out.push({ end: e.timerEnd, label: moon ? "Moon chunk ready" : e.label, level: moon ? "info" : (e.level === "info" ? "info" : "timer"),
				name: null, systemID: e.systemID, typeID: e.typeID, corporationID: e.corporationID, structureID: e.structureID,
				locationID: e.locationID, eventID: e.id, details: e.details || {} });
		});
		return out.sort(function(a, b) { return a.end - b.end; });
	}

	/** Alerts worth listing, newest first: everything except what is only a moon timer. */
	function alerts(d) {
		return (d.events || []).filter(function(e) { return !/^Moonmining/.test(e.type); })
			.sort(function(a, b) { return b.time - a.time; });
	}

	/** New attack-level events since the last load (none on the first load). */
	function newAttacks(d, seen) {
		if (!seen) { return []; }
		return (d.events || []).filter(function(e) { return e.level === "attack" && !seen[e.id]; });
	}

	// --- Rendering ---

	function esc(s) { return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) { return "&#" + c.charCodeAt(0) + ";"; }); }

	function nowServer() { return Math.floor((Date.now() - offset) / 1000); }

	function systemName(id) {
		if (!id) { return ""; }
		var sys = typeof systemAnalysis !== "undefined" ? systemAnalysis.analyse(id) : null;
		return (sys && sys.name) || String(id);
	}

	function systemLink(id) {
		if (!id) { return ""; }
		var n = systemName(id);
		return "<a href='.?system=" + encodeURIComponent(n) + "' class='structures-system' data-systemid='" + esc(id) + "'>" + esc(n) + "</a>";
	}

	function name(id) { return (data && data.names && id && data.names[id]) || ""; }

	function structureName(structureID) {
		if (!structureID || !data) { return ""; }
		for (var i = 0; i < data.structures.length; i++) {
			if (data.structures[i].structureID === structureID) { return data.structures[i].name; }
		}
		return "";
	}

	function subject(t) {
		var n = t.name || structureName(t.structureID) || (t.details && t.details.structureName) || name(t.locationID) || name(t.typeID) || "";
		var type = name(t.typeID);
		return esc(n) + (type && type !== n ? " <span class='tp-muted'>" + esc(type) + "</span>" : "");
	}

	function levelClass(level) {
		return level === "attack" ? "tp-bad" : (level === "timer" ? "structures-timer" : (level === "warn" ? "tp-warn" : "tp-muted"));
	}

	function attackerText(e) {
		var a = (e.details && e.details.attacker) || null;
		if (!a) { return ""; }
		var who = name(a.characterID) || "";
		var corp = a.corporation || name(a.corporationID) || "";
		var ally = a.alliance || name(a.allianceID) || "";
		return [who, corp, ally].filter(Boolean).map(esc).join(" / ");
	}

	function hp(e) {
		var d = e.details || {};
		if (d.shield === undefined && d.armor === undefined && d.hull === undefined) { return ""; }
		return "S " + (d.shield !== undefined ? Math.round(d.shield) : "?") + "% · A " + (d.armor !== undefined ? Math.round(d.armor) : "?") + "% · H " + (d.hull !== undefined ? Math.round(d.hull) : "?") + "%";
	}

	function render() {
		var $c = $("#structuresWidget .structures-body");
		if (!$c.length) { return; }
		if (!data) { $c.html("<p class='tp-status'>Loading structures…</p>"); return; }
		if (data.error) { $c.html("<p class='tp-status'>" + esc(data.error) + "</p>"); return; }
		var now = nowServer(), html = [];

		var ts = timers(data, now);
		html.push("<h4>Timers <span class='tp-muted'>(" + ts.length + ")</span></h4>");
		if (ts.length) {
			html.push("<table class='tp-table'><tr><th>Ends in</th><th>EVE time</th><th>What</th><th>Structure</th><th>System</th><th>Owner</th></tr>");
			ts.forEach(function(t) {
				html.push("<tr class='" + (t.end < now ? "structures-past" : "") + "'>"
					+ "<td class='num'><span class='structures-countdown " + levelClass(t.level) + "' data-end='" + t.end + "'>" + countdown(t.end - now) + "</span></td>"
					+ "<td class='num'>" + eveTime(t.end) + "</td>"
					+ "<td class='" + levelClass(t.level) + "'>" + esc(t.label) + "</td>"
					+ "<td>" + subject(t) + "</td><td>" + systemLink(t.systemID) + "</td><td>" + esc(name(t.corporationID)) + "</td></tr>");
			});
			html.push("</table>");
		} else {
			html.push("<p class='tp-muted'>No reinforcement timers running.</p>");
		}

		var al = alerts(data);
		html.push("<h4>Alerts <span class='tp-muted'>(" + al.length + ", last 2 days)</span>"
			+ (al.length ? " <a class='structures-dismiss-all' href='#' data-tooltip='Clear every alert for the whole mask'>clear all</a>" : "") + "</h4>");
		if (al.length) {
			html.push("<table class='tp-table'><tr><th>When</th><th>What</th><th>Structure</th><th>System</th><th>Details</th><th></th></tr>");
			al.forEach(function(e) {
				var detail = [hp(e), attackerText(e) ? "by " + attackerText(e) : "", e.timerEnd ? "timer " + eveTime(e.timerEnd) : ""].filter(Boolean).join(" · ");
				html.push("<tr><td class='num'>" + eveTime(e.time) + "</td>"
					+ "<td class='" + levelClass(e.level) + "'>" + esc(e.label) + "</td>"
					+ "<td>" + subject({ structureID: e.structureID, typeID: e.typeID, locationID: e.locationID, details: e.details }) + "</td>"
					+ "<td>" + systemLink(e.systemID) + "</td><td>" + detail + "</td>"
					+ "<td><a href='#' class='structures-dismiss' data-id='" + e.id + "' data-tooltip='Clear for the whole mask'>&times;</a></td></tr>");
			});
			html.push("</table>");
		} else {
			html.push("<p class='tp-muted'>No structure alerts.</p>");
		}

		var ss = (data.structures || []).slice().sort(function(a, b) {
			return (stateLevel(b.state) ? 1 : 0) - (stateLevel(a.state) ? 1 : 0) || (a.fuelExpires || Infinity) - (b.fuelExpires || Infinity);
		});
		html.push("<h4>Structures <span class='tp-muted'>(" + ss.length + ")</span></h4>");
		if (ss.length) {
			html.push("<table class='tp-table'><tr><th>Name</th><th>System</th><th>State</th><th>Fuel</th><th>RF hour</th><th>Services</th><th>Owner</th></tr>");
			ss.forEach(function(s) {
				var fl = fuelLevel(s.fuelExpires, now);
				var fuel = s.fuelExpires ? "<span class='tp-" + fl + "' data-tooltip='Runs out " + eveTime(s.fuelExpires) + " EVE'>" + duration(s.fuelExpires - now) + "</span>" : "<span class='tp-warn'>Low power</span>";
				var rf = s.reinforceHour !== null ? s.reinforceHour + ":00" : "";
				if (s.nextReinforceHour !== null && s.nextReinforceApply) { rf += " <span class='tp-muted' data-tooltip='Changes " + eveTime(s.nextReinforceApply) + "'>→ " + s.nextReinforceHour + ":00</span>"; }
				var services = (s.services || []).map(function(v) { return "<span class='" + (v.state === "online" ? "tp-ok" : "tp-muted") + "'>" + esc(v.name) + "</span>"; }).join(", ");
				var lvl = stateLevel(s.state);
				var state = "<span class='" + (lvl ? levelClass(lvl) : "") + "'>" + esc(stateLabel(s.state)) + "</span>"
					+ (s.unanchorsAt ? " <span class='tp-warn'>unanchors " + eveTime(s.unanchorsAt) + "</span>" : "");
				html.push("<tr><td>" + esc(s.name) + " <span class='tp-muted'>" + esc(name(s.typeID)) + "</span></td><td>" + systemLink(s.systemID) + "</td>"
					+ "<td>" + state + "</td><td class='num'>" + fuel + "</td><td class='num'>" + rf + "</td><td>" + services + "</td><td>" + esc(name(s.corporationID)) + "</td></tr>");
			});
			html.push("</table>");
		}

		html.push(sourcesHtml(now));
		$c.html(html.join(""));
	}

	function sourcesHtml(now) {
		var srcs = data.sources || [];
		var parts = srcs.map(function(s) {
			var note = s.message || s.structuresMsg || s.notificationsMsg || "";
			var ok = s.status === "ok" && !s.structuresMsg && !s.notificationsMsg;
			var when = s.notificationsAt ? " · checked " + Math.max(0, Math.round((now - s.notificationsAt) / 60)) + "m ago" : "";
			return "<span class='" + (ok ? "tp-ok" : (s.status ? "tp-warn" : "tp-muted")) + "'>" + esc(s.characterName || s.characterID) + "</span>"
				+ (s.corporationName ? " <span class='tp-muted'>(" + esc(s.corporationName) + ")</span>" : "")
				+ (note ? ": " + esc(note) : (s.status ? when : ": waiting for the first sync"));
		});
		var help = data.scopesEnabled ? "" : " Structure scopes are off: set ENABLE_STRUCTURE_SCOPES in config, then re-add characters.";
		return "<p class='tp-foot'>Read with: " + (parts.length ? parts.join("; ") : "no characters on this mask yet") + "." + esc(help)
			+ " Structure lists update hourly, notifications about every 10 minutes per character.</p>";
	}

	function tick() {
		var now = nowServer();
		$("#structuresWidget .structures-countdown").each(function() {
			var end = +this.getAttribute("data-end");
			this.textContent = countdown(end - now);
		});
	}

	// --- Server ---

	function load() {
		if (fetching || typeof fetch === "undefined") { return; }
		fetching = true;
		fetch("structures_api.php?action=list", { credentials: "same-origin", headers: { Accept: "application/json" } })
			.then(function(r) { return r.json().catch(function() { return { error: "Couldn't load structures (" + r.status + ")" }; }); })
			.then(function(d) {
				fetching = false;
				if (d && d.now) { offset = Date.now() - d.now * 1000; }
				if (d && !d.error) { version = d.version; }
				var fresh = newAttacks(d || {}, seenEvents);
				data = d;
				seenEvents = seenEvents || {};
				(d.events || []).forEach(function(e) { seenEvents[e.id] = true; });
				fresh.forEach(function(e) {
					if (typeof Notify === "undefined") { return; }
					var what = structureName(e.structureID) || (e.details && e.details.structureName) || name(e.locationID) || name(e.typeID) || "A structure";
					Notify.trigger(esc(e.label) + ": " + esc(what) + (e.systemID ? " in " + esc(systemName(e.systemID)) : ""), "red", false);
				});
				render();
			}, function() { fetching = false; });
	}

	/** Fingerprint from refresh.php: {version, now}. */
	function sync(index) {
		if (!index) { return; }
		if (index.now) { offset = Date.now() - index.now * 1000; }
		if (index.version !== version) { load(); }
		if (!ticker) { ticker = setInterval(tick, 1000); }
	}

	function dismiss(body) {
		return fetch("structures_api.php?action=dismiss", {
			method: "POST", credentials: "same-origin",
			headers: { "Content-Type": "application/json", Accept: "application/json" },
			body: JSON.stringify(body)
		}).then(function() { version = null; load(); });
	}

	if (typeof $ === "function" && $.fn) {
		$(document).on("click", "#structuresWidget .structures-dismiss", function(e) {
			e.preventDefault();
			dismiss({ id: +this.getAttribute("data-id") });
		});
		$(document).on("click", "#structuresWidget .structures-dismiss-all", function(e) {
			e.preventDefault();
			dismiss({ all: true });
		});
		$(document).on("click", "#structuresWidget .structures-system", function(e) {
			var id = this.getAttribute("data-systemid");
			if (id && tripwire.systemChange && !e.ctrlKey && !e.metaKey) { e.preventDefault(); tripwire.systemChange(id); }
		});
		$(document).on("click", "#structuresWidget .structures-reload", function(e) {
			e.preventDefault();
			version = null;
			load();
		});
	}

	return {
		sync: sync, render: render, load: load,
		// exposed for tests
		stateLabel: stateLabel, stateLevel: stateLevel, countdown: countdown, duration: duration, fuelLevel: fuelLevel, eveTime: eveTime,
		timers: timers, alerts: alerts, newAttacks: newAttacks
	};
})();
