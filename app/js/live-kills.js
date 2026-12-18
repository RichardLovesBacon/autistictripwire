// Live kills on the chain map, from the server's zKillboard R2Z2 reader
// (killfeed.worker.php -> killfeed_api.php).
//
// Every 20 seconds (a minute while the tab is hidden) the browser asks for
// the last hour of kills in the systems on the chain map. Each system with
// player kills gets a badge: how many, red when the newest is under 10
// minutes old, amber under 30, grey after. Hover for the list, click for the
// system on zKillboard. A kill that lands in the chain after the page loaded
// pops a notice (and a desktop notification when the tab is in the
// background and the browser allows it).
//
// A system where a new kill (ship, pod or structure) has just landed gets a
// flashing border round its status tag for FLASH_MS: green when the mask's
// own pilots made every new kill there ("ours" from the server), red otherwise.
//
// Nothing is drawn when the server's reader isn't running ("live": false),
// so an empty chain never reads as a quiet one when it's really a dead feed.
// Options: options.chain.killFeed.badges / .alerts (Settings > Chain Map).
tripwire.liveKills = (function() {
	"use strict";
	var WINDOW = 3600, POLL_MS = 20 * 1000, HIDDEN_MS = 60 * 1000, DOWN_MS = 2 * 60 * 1000;
	var HOT = 10 * 60, WARM = 30 * 60, ALERT_AGE = 15 * 60, FLASH_MS = 15 * 1000;
	// A kill alert stays up for an hour (click it to close it); only the newest few stay on screen
	var ALERT_MS = 60 * 60 * 1000, MAX_ALERTS = 5;
	var alerts = [];
	var ZKILL = "https://zkillboard.com";
	var kills = [], live = false, offset = 0, seen = null, timer = null, busy = false;
	var flashUntil = {}, flashTimer = null;	// systemID -> {until: ms when its flash stops, ours}

	// --- Pure helpers (unit tested) ---

	/** Kills grouped by system: systemID -> {count, pods, onGate, newest, level, kills}. NPC kills are left out. */
	function bySystem(list, now) {
		var out = {};
		(list || []).forEach(function(k) {
			if (k.npc) { return; }
			var s = out[k.systemID] || (out[k.systemID] = { count: 0, pods: 0, onGate: 0, newest: 0, level: "cold", kills: [] });
			s.count++;
			if (k.pod) { s.pods++; }
			if (k.onGate) { s.onGate++; }
			if (k.time > s.newest) { s.newest = k.time; }
			s.kills.push(k);
		});
		Object.keys(out).forEach(function(id) {
			var s = out[id], age = now - s.newest;
			s.level = age < HOT ? "hot" : (age < WARM ? "warm" : "cold");
			s.kills.sort(function(a, b) { return b.time - a.time; });
		});
		return out;
	}

	/**
	 * Kills worth a notice: not seen before, not NPC, and recent. The first
	 * load (seen === null) only primes, so opening the page doesn't announce
	 * the last hour.
	 */
	function fresh(list, seenIDs, now) {
		if (!seenIDs) { return []; }
		return (list || []).filter(function(k) { return !seenIDs[k.id] && !k.npc && now - k.time < ALERT_AGE; })
			.sort(function(a, b) { return a.time - b.time; });
	}

	/**
	 * Start (or restart) a FLASH_MS flash for each system with a new kill and
	 * drop finished ones. A flash stays green only while every kill behind it
	 * is ours; one hostile kill turns it red. Returns until.
	 */
	function flashes(newKills, until, nowMs) {
		Object.keys(until).forEach(function(id) { if (until[id].until <= nowMs) { delete until[id]; } });
		(newKills || []).forEach(function(k) {
			var prev = until[k.systemID];
			until[k.systemID] = { until: nowMs + FLASH_MS, ours: !!k.ours && (!prev || prev.ours) };
		});
		return until;
	}

	function isk(v) {
		v = Number(v) || 0;
		if (v >= 1e9) { return (v / 1e9).toFixed(1) + "b"; }
		if (v >= 1e6) { return (v / 1e6).toFixed(1) + "m"; }
		if (v >= 1e3) { return (v / 1e3).toFixed(1) + "k"; }
		return Math.round(v).toString();
	}
	function age(seconds) {
		seconds = Math.max(0, seconds);
		if (seconds < 60) { return "just now"; }
		if (seconds < 3600) { return Math.round(seconds / 60) + "m ago"; }
		return Math.floor(seconds / 3600) + "h " + Math.round((seconds % 3600) / 60) + "m ago";
	}
	function esc(s) { return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) { return "&#" + c.charCodeAt(0) + ";"; }); }

	/** One line of text for a notice about these new kills. nameOf(systemID), hullOf(typeID). */
	function alertText(list, nameOf, hullOf) {
		if (list.length === 1) {
			var k = list[0];
			return "Kill in " + nameOf(k.systemID) + ": " + hullOf(k.shipTypeID) + " (" + isk(k.value) + " ISK)" + (k.onGate ? " on a gate" : "");
		}
		var per = {}, order = [];
		list.forEach(function(k) { if (!per[k.systemID]) { per[k.systemID] = 0; order.push(k.systemID); } per[k.systemID]++; });
		return list.length + " kills in your chain: " + order.map(function(id) { return nameOf(id) + (per[id] > 1 ? " (" + per[id] + ")" : ""); }).join(", ");
	}

	function tooltip(sum, now, nameOf, hullOf) {
		var head = "<b>" + sum.count + (sum.count === 1 ? " kill" : " kills") + " in the last hour</b>"
			+ (sum.pods ? " · " + sum.pods + (sum.pods === 1 ? " pod" : " pods") : "")
			+ (sum.onGate ? " · " + sum.onGate + " on a gate" : "")
			+ "<br><small>live from zKillboard</small>";
		var rows = sum.kills.slice(0, 8).map(function(k) {
			return esc(hullOf(k.shipTypeID)) + " · " + isk(k.value) + " · " + age(now - k.time)
				+ (k.onGate ? " · gate" : "") + (k.attackers ? " · " + k.attackers + (k.attackers === 1 ? " attacker" : " attackers") : "");
		});
		if (sum.kills.length > 8) { rows.push("… and " + (sum.kills.length - 8) + " more"); }
		return head + "<hr>" + rows.join("<br>") + "<br><small>Click to open the system on zKillboard</small>";
	}

	// --- Browser side ---

	function opts() {
		var o = typeof options !== "undefined" && options.chain && options.chain.killFeed;
		return { badges: !o || o.badges !== false, alerts: !o || o.alerts !== false };
	}
	function nowSec() { return Math.round((Date.now() - offset) / 1000); }
	function nameOf(id) {
		var s = typeof systemAnalysis !== "undefined" ? systemAnalysis.analyse(id) : null;
		return (s && s.name) || String(id);
	}
	function hullOf(typeID) {
		var t = typeof appData !== "undefined" && appData.mass && appData.mass[typeID];
		return t && t.typeName ? t.typeName : (typeID === 670 || typeID === 33328 ? "Capsule" : "Ship");
	}

	function chainSystems() {
		var ids = {};
		$("#chainMap [data-nodeid]").each(function() {
			var id = +this.getAttribute("data-nodeid");
			if (id >= 30000000 && id < 33000000) { ids[id] = true; }
		});
		return Object.keys(ids);
	}

	function render() {
		if (!tripwire.nodeStatus) { return; }
		if (!live || !opts().badges) { tripwire.nodeStatus.set("kills", []); return; }
		var now = nowSec(), all = bySystem(kills.filter(function(k) { return now - k.time < WINDOW; }), now);
		var LEVEL = { hot: "danger", warm: "warn", cold: "muted" };
		tripwire.nodeStatus.set("kills", Object.keys(all).map(function(id) {
			var sum = all[id];
			return {
				nodeid: id, level: LEVEL[sum.level] || "muted", label: "\u2620" + sum.count,
				flash: flashUntil[id] && flashUntil[id].until > Date.now() ? (flashUntil[id].ours ? "good" : "danger") : null,
				tooltip: tooltip(sum, now, nameOf, hullOf),
				click: function() { window.open(ZKILL + "/system/" + id + "/", "_blank", "noopener"); }
			};
		}));
	}

	function announce(list) {
		if (!list.length || !opts().alerts) { return; }
		var text = alertText(list, nameOf, hullOf);
		if (typeof Notify !== "undefined") {
			var box = Notify.trigger(esc(text) + "<div class='kill-alert-time'>" + new Date().toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" }) + " \u00B7 click to close</div>", "red", ALERT_MS);
			if (box) {
				alerts.push(box);
				while (alerts.length > MAX_ALERTS) { var old = alerts.shift(); try { old.close(); } catch (e) { /* already closed */ } }
			}
		}
		if (document.hidden && typeof Notification !== "undefined" && Notification.permission === "granted") {
			try { new Notification("Tripwire", { body: text, tag: "tripwire-kill" }); } catch (e) { /* some browsers only allow it from a service worker */ }
		}
	}

	function poll() {
		clearTimeout(timer);
		var ids = chainSystems();
		if (busy || !ids.length) { schedule(); return; }
		busy = true;
		fetch("killfeed_api.php?action=recent&window=" + WINDOW + "&systems=" + ids.join(","), { credentials: "same-origin", headers: { Accept: "application/json" } })
			.then(function(r) { return r.ok ? r.json() : null; })
			.then(function(d) {
				busy = false;
				if (!d) { schedule(); return; }
				if (d.now) { offset = Date.now() - d.now * 1000; }
				live = !!d.live;
				kills = Array.isArray(d.kills) ? d.kills : [];
				if (live) {
					// Only systems on the chain right now; a kill in a system
					// that has just been added to the map is news too.
					var news = fresh(kills, seen, nowSec());
					announce(news);
					if (news.length) {
						flashes(news, flashUntil, Date.now());
						// Redraw when the flash is over, so the border goes.
						clearTimeout(flashTimer);
						flashTimer = setTimeout(function() { flashes([], flashUntil, Date.now()); render(); }, FLASH_MS + 100);
					}
					seen = seen || {};
					kills.forEach(function(k) { seen[k.id] = true; });
				}
				render();
				schedule();
			}, function() { busy = false; schedule(); });
	}

	function schedule() {
		clearTimeout(timer);
		timer = setTimeout(poll, !live ? DOWN_MS : (document.hidden ? HIDDEN_MS : POLL_MS));
	}

	if (typeof document !== "undefined" && typeof $ !== "undefined") {
		// Badges age from red to amber to grey between polls.
		setInterval(render, 60 * 1000);
		document.addEventListener("visibilitychange", function() { if (!document.hidden && live) { poll(); } });
		// Give the chain map a moment to draw its first nodes.
		$(function() { setTimeout(poll, 3000); });
	}

	return { render: render, poll: poll, bySystem: bySystem, fresh: fresh, flashes: flashes, FLASH_MS: FLASH_MS, alertText: alertText, tooltip: tooltip, isk: isk, age: age };
})();
