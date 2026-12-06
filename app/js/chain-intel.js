// Intel on the chain map.
//
// A tracked character can be flagged as the scout (the magnifier on its card
// under the header portrait). Whatever is pasted into the Intel pane is then
// pinned to the system the scout is in at that moment, and the chain map
// shows a badge on that system: how many pilots, coloured by the worst of
// them (red: dangerous pilots or cyno/bait/black-ops tags; amber: active
// PvP pilots; green: nothing scary, likely targets). Hover for the list,
// click to open it in the Intel pane again.
//
// Kept in this browser (localStorage) for two hours; a new paste in the same
// system replaces the old one.
tripwire.chainIntel = (function() {
	"use strict";
	var KEY = "tripwire.chainIntel";
	var MAX_AGE = 2 * 3600 * 1000, STALE_AGE = 30 * 60 * 1000;

	function load(now) {
		var all = {};
		try { all = JSON.parse(localStorage.getItem(KEY) || "{}") || {}; } catch (e) { all = {}; }
		now = now || Date.now();
		Object.keys(all).forEach(function(id) { if (!all[id] || now - all[id].at > MAX_AGE) { delete all[id]; } });
		return all;
	}
	function save(all) {
		try { localStorage.setItem(KEY, JSON.stringify(all)); } catch (e) { /* storage full or disabled */ }
	}

	// --- Pure helpers (unit tested) ---

	function isBadTag(t) { return t && t.level === "bad"; }

	/** One pilot's verdict: "danger", "caution" or "target". */
	function pilotLevel(p) {
		var s = p.stats, tags = (p.profile && p.profile.tags) || [];
		if (tags.some(isBadTag)) { return "danger"; }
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

	/** Only what the badge and the pane need, so localStorage stays small. */
	function slim(p) {
		return {
			id: p.id, name: p.name, ships: p.ships || [], corporation: p.corporation || null, alliance: p.alliance || null,
			stats: p.stats || null, profile: p.profile || null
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
			var tags = ((p.profile && p.profile.tags) || []).map(function(t) { return t.label; }).join(", ");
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
		var sys = typeof systemAnalysis !== "undefined" ? systemAnalysis.analyse(c.systemID) : null;
		return { systemID: String(c.systemID), systemName: (sys && sys.name) || c.systemName || String(c.systemID), scout: c.characterName || "" };
	}

	// --- Hooks the Intel pane calls (public/js/tools/intel.js) ---

	function start() {
		var ctx = scoutContext();
		if (!ctx) { return { note: "Flag a tracked character as scout to pin intel to the chain map." }; }
		if (ctx.error) { return { note: ctx.error + ", so this isn't pinned to the map." }; }
		return { context: ctx, note: "Pinned to " + ctx.systemName + " (scout " + ctx.scout + ")." };
	}

	function result(ctx, pilots) {
		if (!ctx || !ctx.systemID) { return; }
		var all = load();
		all[ctx.systemID] = { at: ctx.at || Date.now(), systemName: ctx.systemName, scout: ctx.scout, pilots: pilots.map(slim) };
		save(all);
		render();
	}

	// --- Chain map badges ---

	function render() {
		if (typeof document === "undefined" || typeof $ === "undefined") { return; }
		var all = load(), now = Date.now();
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
			var $icons = $(this).find(".nodeIcons > div").last();
			($icons.length ? $icons : $(this)).prepend($b);
			if (typeof Tooltips !== "undefined") { Tooltips.attach($b); }
		});
	}

	if (typeof document !== "undefined" && typeof $ !== "undefined") {
		$(document).on("click", "#chainMap .node-intel", function(e) {
			e.preventDefault();
			e.stopPropagation();
			var entry = load()[this.getAttribute("data-systemid")];
			if (entry && window.tpIntel && window.tpIntel.show) { window.tpIntel.show(entry); }
		});
		// Re-render as badges age, and after other tabs change the store.
		setInterval(render, 60 * 1000);
		window.addEventListener("storage", function(e) { if (e.key === KEY) { render(); } });
		window.tpIntelHooks = { start: start, result: result };
	}

	return {
		render: render, start: start, result: result, scoutID: scoutID,
		pilotLevel: pilotLevel, summarise: summarise, sorted: sorted, tooltip: tooltip, load: load
	};
})();
