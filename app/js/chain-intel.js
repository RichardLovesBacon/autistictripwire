// Intel on the chain map, shared across the mask.
//
// A tracked character can be flagged as the scout (the magnifier on its card
// under the header portrait). Whatever is pasted into the Intel pane is then
// pinned to the system the scout is in at that moment, and the chain map
// shows a badge on that system: how many pilots, coloured by the worst of
// them (red: dangerous pilots or cyno/bait/black-ops tags; amber: active
// PvP pilots; green: nothing scary, likely targets). Hover for the list,
// click to open it in the Intel pane again. Anyone on the mask sees it.
//
// Shared with the whole mask: a paste is saved on the server
// (intel_api.php?action=pin, table system_intel) and every refresh carries an
// index of pinned systems and their times (refresh.php "systemIntel"); an
// entry is fetched only when its time changes. Kept for two hours, faded
// after 30 minutes; a new paste in the same system replaces the old one.
tripwire.chainIntel = (function() {
	"use strict";
	var MAX_AGE = 2 * 3600 * 1000, STALE_AGE = 30 * 60 * 1000;
	var cache = {};      // systemID -> {at, time, systemName, scout, pilots}
	var fetching = {};   // systemID -> server time being fetched
	var localPins = {};  // systemID -> when this browser pinned it (kept until the server index shows it)

	function entries(now) {
		now = now || Date.now();
		Object.keys(cache).forEach(function(id) { if (now - cache[id].at > MAX_AGE) { delete cache[id]; } });
		return cache;
	}

	function systemName(id) {
		var sys = typeof systemAnalysis !== "undefined" ? systemAnalysis.analyse(id) : null;
		return (sys && sys.name) || String(id);
	}

	/** Index from refresh.php: {now, systems: [{systemID, time}]} (server clock, seconds). */
	function sync(index) {
		if (!index || !index.systems) { return; }
		var offset = Date.now() - index.now * 1000, seen = {}, changed = false;
		index.systems.forEach(function(row) {
			var id = String(row.systemID);
			seen[id] = true;
			delete localPins[id];
			var have = cache[id];
			if ((have && have.time === row.time) || fetching[id] === row.time) { return; }
			fetching[id] = row.time;
			fetch("intel_api.php?action=system&systemID=" + encodeURIComponent(id), { credentials: "same-origin", headers: { Accept: "application/json" } })
				.then(function(r) { return r.ok ? r.json() : null; })
				.then(function(d) {
					if (fetching[id] !== row.time) { return; }
					delete fetching[id];
					if (!d || !d.pilots) { return; }
					cache[id] = { at: d.time * 1000 + offset, time: d.time, systemName: systemName(id), scout: d.scout || d.by || "", pilots: d.pilots };
					render();
				}, function() { delete fetching[id]; });
		});
		Object.keys(fetching).forEach(function(id) { if (!seen[id]) { delete fetching[id]; } });
		Object.keys(cache).forEach(function(id) {
			// Gone from the index (expired, or replaced by an empty paste), unless this browser only just pinned it.
			if (!seen[id] && !(localPins[id] && Date.now() - localPins[id] < 60000)) { delete cache[id]; changed = true; }
		});
		if (changed) { render(); }
	}

	// --- Pure helpers (unit tested) ---

	function isBadTag(t) { return t && t.level === "bad"; }

	/** One pilot's verdict: "danger", "caution" or "target". */
	function pilotLevel(p) {
		var s = p.stats, tags = (p.profile && p.profile.tags) || [];
		if (tags.some(isBadTag) || (p.war && p.war.live)) { return "danger"; }
		if (!s || !s.known) { return "target"; }
		if (s.danger >= 75 && s.recentKills > 0) { return "danger"; }
		if (s.danger >= 40 || s.recentKills > 0) { return "caution"; }
		return "target";
	}

	var ORDER = { danger: 0, caution: 1, target: 2 };

	/** A system's summary from its pilots: overall level and counts per level. */
	function summarise(pilots) {
		var counts = { danger: 0, caution: 0, target: 0 };
		pilots.forEach(function(p) { counts[pilotLevel(p)]++; });
		var level = counts.danger ? "danger" : (counts.caution ? "caution" : "target");
		return { level: level, counts: counts, total: pilots.length };
	}

	/** Pilots sorted worst first, then by danger ratio. */
	function sorted(pilots) {
		return pilots.slice().sort(function(a, b) {
			var d = ORDER[pilotLevel(a)] - ORDER[pilotLevel(b)];
			if (d) { return d; }
			return ((b.stats && b.stats.danger) || 0) - ((a.stats && a.stats.danger) || 0);
		});
	}

	/** Only what the badge and the pane need, so the shared copy stays small. */
	function slim(p) {
		return {
			id: p.id, name: p.name, ships: p.ships || [], corporation: p.corporation || null, alliance: p.alliance || null,
			stats: p.stats || null, profile: p.profile || null, war: p.war || null, history: p.history || null
		};
	}

	function age(ms) {
		var m = Math.round(ms / 60000);
		return m < 1 ? "just now" : (m < 60 ? m + "m ago" : Math.floor(m / 60) + "h " + (m % 60) + "m ago");
	}

	function esc(s) { return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) { return "&#" + c.charCodeAt(0) + ";"; }); }

	function tooltip(entry, now) {
		var sum = summarise(entry.pilots);
		var head = "<b>" + sum.total + " pilot" + (sum.total === 1 ? "" : "s") + "</b> · " + esc(age((now || Date.now()) - entry.at))
			+ (entry.scout ? " · via " + esc(entry.scout) : "")
			+ "<br>" + (sum.counts.danger ? "<span class='intel-danger'>" + sum.counts.danger + " dangerous</span> " : "")
			+ (sum.counts.caution ? "<span class='intel-caution'>" + sum.counts.caution + " active</span> " : "")
			+ (sum.counts.target ? "<span class='intel-target'>" + sum.counts.target + " likely targets</span>" : "");
		var rows = sorted(entry.pilots).slice(0, 15).map(function(p) {
			var s = p.stats || {}, lvl = pilotLevel(p);
			var ship = p.ships && p.ships.length ? " (" + esc(p.ships[0].name) + ")" : "";
			var tags = (p.war && p.war.live ? ["War target"] : []).concat(((p.profile && p.profile.tags) || []).map(function(t) { return t.label; })).join(", ");
			return "<span class='intel-" + lvl + "'>●</span> " + esc(p.name) + ship
				+ (s.known ? " · " + s.danger + "% danger" + (s.recentKills ? " · " + s.recentKills + " kills 7d" : "") : " · no record")
				+ (tags ? " · <i>" + esc(tags) + "</i>" : "");
		});
		if (entry.pilots.length > 15) { rows.push("… and " + (entry.pilots.length - 15) + " more"); }
		return head + "<hr>" + rows.join("<br>") + "<br><small>Click to open in the Intel pane</small>";
	}

	// --- Scout ---

	function scoutID() {
		var opts = (typeof options !== "undefined" && options.tracking && options.tracking.characterOptions) || {};
		var chars = (tripwire.esi && tripwire.esi.characters) || {};
		for (var id in opts) {
			if (opts[id] && opts[id].scout && chars[id]) { return id; }
		}
		return null;
	}

	function scoutContext() {
		var id = scoutID();
		if (!id) { return null; }
		var c = tripwire.esi.characters[id];
		if (!c.systemID) { return { error: (c.characterName || "The scout") + "'s location isn't known yet" }; }
		return { systemID: String(c.systemID), systemName: systemName(c.systemID) || c.systemName, scout: c.characterName || "" };
	}

	// --- Hooks the Intel pane calls (public/js/tools/intel.js) ---

	function start() {
		var ctx = scoutContext();
		if (!ctx) { return { note: "Flag a tracked character as scout to pin intel to the chain map." }; }
		if (ctx.error) { return { note: ctx.error + ", so this isn't pinned to the map." }; }
		return { context: ctx, note: "Pinned to " + ctx.systemName + " for the mask (scout " + ctx.scout + ")." };
	}

	function result(ctx, pilots) {
		if (!ctx || !ctx.systemID) { return; }
		var slimmed = pilots.map(slim);
		// Show it here at once; the server copy reaches everyone else on the next refresh.
		cache[ctx.systemID] = { at: ctx.at || Date.now(), time: null, systemName: ctx.systemName, scout: ctx.scout, pilots: slimmed };
		localPins[ctx.systemID] = Date.now();
		render();
		if (typeof fetch === "undefined") { return; }
		fetch("intel_api.php?action=pin", {
			method: "POST", credentials: "same-origin",
			headers: { "Content-Type": "application/json", Accept: "application/json" },
			body: JSON.stringify({ systemID: Number(ctx.systemID), scout: ctx.scout, pilots: slimmed })
		}).then(function(r) {
			if (!r.ok && typeof Notify !== "undefined") { Notify.trigger("Couldn't share intel for " + ctx.systemName + " with the mask (" + r.status + ")", "red", 6000); }
		}, function() {});
	}

	// --- Clearing (for the whole mask) ---

	function send(body) {
		if (typeof fetch === "undefined") { return Promise.resolve(false); }
		return fetch("intel_api.php?action=clear", {
			method: "POST", credentials: "same-origin",
			headers: { "Content-Type": "application/json", Accept: "application/json" },
			body: JSON.stringify(body)
		}).then(function(r) { return r.ok; }, function() { return false; });
	}
	function notify(text, ok) {
		if (typeof Notify !== "undefined") { Notify.trigger(text, ok ? "green" : "red", ok ? 3000 : 6000); }
	}

	/** Clear one system's intel for everyone on the mask. */
	function clear(systemID) {
		var id = String(systemID), name = cache[id] ? cache[id].systemName : systemName(id);
		delete cache[id];
		delete localPins[id];
		delete fetching[id];
		render();
		return send({ systemID: Number(id) }).then(function(ok) { notify(ok ? "Cleared intel in " + name : "Couldn't clear intel in " + name, ok); return ok; });
	}

	/** Clear every system's intel for everyone on the mask. */
	function clearAll() {
		cache = {}; localPins = {}; fetching = {};
		render();
		return send({ all: true }).then(function(ok) { notify(ok ? "Cleared all intel on this mask" : "Couldn't clear intel", ok); return ok; });
	}

	// --- Chain map badges ---

	function render() {
		if (typeof document === "undefined" || typeof $ === "undefined") { return; }
		var all = entries(), now = Date.now();
		$("#chainMap .node-intel").each(function() { if (typeof Tooltips !== "undefined") { Tooltips.detach($(this)); } }).remove();
		$("#chainMap [data-nodeid]").each(function() {
			var id = this.getAttribute("data-nodeid"), entry = all[id];
			if (!entry || !entry.pilots || !entry.pilots.length) { return; }
			var sum = summarise(entry.pilots);
			var $b = $("<span class='node-intel'></span>")
				.addClass("intel-" + sum.level)
				.toggleClass("stale", now - entry.at > STALE_AGE)
				.attr("data-systemid", id)
				.attr("data-tooltip", tooltip(entry, now))
				.text(sum.total);
			$b.attr("data-tooltip", $b.attr("data-tooltip").replace("<small>Click to open in the Intel pane</small>", "<small>Click to open in the Intel pane, right-click to clear</small>"));
			var $icons = $(this).find(".nodeIcons > div").last();
			($icons.length ? $icons : $(this)).prepend($b);
			if (typeof Tooltips !== "undefined") { Tooltips.attach($b); }
		});
	}

	if (typeof document !== "undefined" && typeof $ !== "undefined") {
		$(document).on("click", "#chainMap .node-intel", function(e) {
			e.preventDefault();
			e.stopPropagation();
			var entry = entries()[this.getAttribute("data-systemid")];
			if (entry && window.tpIntel && window.tpIntel.show) { window.tpIntel.show(entry); }
		});
		// Right-click a badge to clear it (for the whole mask).
		$(document).on("contextmenu", "#chainMap .node-intel", function(e) {
			e.preventDefault();
			e.stopPropagation();
			if (typeof Tooltips !== "undefined" && Tooltips.close) { Tooltips.close(); }
			clear(this.getAttribute("data-systemid"));
		});
		// Re-render as badges age.
		setInterval(render, 60 * 1000);
		window.tpIntelHooks = { start: start, result: result };
	}

	return {
		render: render, start: start, result: result, sync: sync, scoutID: scoutID, entries: entries, clear: clear, clearAll: clearAll,
		pilotLevel: pilotLevel, summarise: summarise, sorted: sorted, tooltip: tooltip
	};
})();
