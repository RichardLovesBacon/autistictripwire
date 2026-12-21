// Route panel: chain-aware routes that steer round gate camps and gankers.
//
// The graph is k-space gates (appData.map.shortest) plus every wormhole on the
// mask (all of them, not only the open chain tab) plus EVE-Scout's Thera and
// Turnur holes. Holes too small for the chosen ship are left out; EOL and
// crit holes cost a little extra.
//
// Each system entered costs a jump plus its danger times the safety weight:
//   - ESI's ship and pod kills in the last hour (route_api.php?action=activity,
//     the whole map in one call);
//   - a zKillboard read of the hottest systems on the route (action=scan),
//     which names gate camps, smartbombers and highsec gankers; the route is
//     then planned again round anything it found, at most twice;
//   - the mask's scout intel (danger / caution badges on the chain map);
//   - the avoid list from Options and Zarzakh, as the old guidance does.
//
// Sell plans one multi-stop route from a pasted cargo hold: blue loot to the
// nearest Sleeper buyer, red loot (Rampancy Data Dumps) to the nearest NPC buyer and
// everything else to the hub that pays most for it (action=cargo). RTB plans
// a way home to the chain tab's system for every tracked pilot. A route can be pushed to
// the characters ticked in its checklist (every tracked one to start with) as
// waypoints, one per k-space system, so the in-game autopilot can't swap in
// its own path.
var routePlanner = (function() {
	"use strict";

	var ZARZAKH = 30100000;

	// Hull mass each ship size is planned with. A hole is usable when its
	// jump mass is at least this.
	var SHIPS = {
		frigate: { label: "Frigate / destroyer", mass: 2e6 },
		cruiser: { label: "Cruiser / BC / hauler", mass: 20e6 },
		battleship: { label: "Battleship / Orca", mass: 300e6 },
		freighter: { label: "Freighter (XL holes)", mass: 1.2e9 },
		gates: { label: "Gates only", mass: Infinity }
	};
	var SAFETY = { fastest: 0, balanced: 1, safest: 3 };
	var EVESCOUT_JUMP = { small: 5e6, medium: 62e6, large: 375e6, xlarge: 2e9, capital: 2e9 };

	// --- Pure helpers (unit tested) ---

	function systemData(id) {
		if (typeof systemAnalysis !== "undefined") { return systemAnalysis.analyse(id); }
		return (typeof appData !== "undefined" && appData.systems[id]) || {};
	}
	function isWormholeSpace(id) { id = +id; return id >= 31000000 && id < 32000000; }
	function nameOf(id) { var s = systemData(id); return (s && s.name) || String(id); }

	/** "high", "low", "null", "wormhole" (Pochven and Zarzakh count as null) */
	function securityBand(id) {
		if (isWormholeSpace(id)) { return "wormhole"; }
		var s = systemData(id);
		var sec = s && s.security !== undefined ? +s.security : -1;
		if (s && (s.factionID == 500026 || s.factionID == 500029)) { return "null"; }
		return sec >= 0.45 ? "high" : (sec > 0 ? "low" : "null");
	}

	var gateCache = { source: null, adj: null };
	/** appData.map.shortest (IDs less 30000000) -> {systemID: [systemID, ...]} */
	function gateGraph(shortest) {
		if (gateCache.source === shortest) { return gateCache.adj; }
		var adj = {};
		Object.keys(shortest || {}).forEach(function(from) {
			var f = 30000000 + +from;
			adj[f] = Object.keys(shortest[from]).map(function(to) { return 30000000 + +to; });
		});
		gateCache = { source: shortest, adj: adj };
		return adj;
	}

	function jumpMassOf(type, from, to) {
		var wh = typeof appData !== "undefined" && type && appData.wormholes[type] && type !== "K162" ? appData.wormholes[type] : null;
		if (wh && wh.jump) { return wh.jump; }
		if (typeof wormholeAnalysis !== "undefined") {
			try {
				var likely = wormholeAnalysis.likelyWormhole(from, to);
				if (likely && likely.jump) { return likely.jump; }
			} catch (e) { /* unknown system types */ }
		}
		return null;
	}

	/**
	 * When a signature expires, in ms: its lifeLeft (UTC "YYYY-MM-DD HH:MM:SS"),
	 * or Infinity when it never does (lifeLength 0) or has no expiry.
	 */
	function expiresAt(sig) {
		if (!sig || !sig.lifeLeft || parseInt(sig.lifeLength, 10) === 0) { return Infinity; }
		var t = Date.parse(String(sig.lifeLeft).replace(" ", "T") + (/[zZ]|[+-]\d\d:?\d\d$/.test(sig.lifeLeft) ? "" : "Z"));
		return isNaN(t) ? Infinity : t;
	}

	/**
	 * Has a mapped hole expired? The database deletes it within about a minute
	 * (the wormholeClean event), but until the map refreshes, or if the event
	 * scheduler is off, it would still look like a way through. The later side
	 * counts: a re-scan of either keeps it.
	 */
	function holeExpired(a, b, nowMs) {
		return Math.max(expiresAt(a), expiresAt(b)) < (nowMs || Date.now());
	}

	/** The mask's wormholes as directed edges, both ways round. Expired holes are left out. */
	function maskEdges(wormholes, signatures, nowMs) {
		var out = [];
		Object.keys(wormholes || {}).forEach(function(key) {
			var wh = wormholes[key];
			var a = signatures[wh.initialID], b = signatures[wh.secondaryID];
			if (!a || !b || holeExpired(a, b, nowMs)) { return; }
			var sa = +a.systemID, sb = +b.systemID;
			if (!sa || !sb || sa === sb || !systemData(sa).name || !systemData(sb).name) { return; }
			var jump = jumpMassOf(wh.type, sa, sb);
			var base = { type: wh.type && wh.type !== "????" ? wh.type : null, jump: jump, life: wh.life, mass: wh.mass, source: "chain", id: wh.id };
			out.push(Object.assign({ from: sa, to: sb, sig: a.signatureID, name: a.name }, base));
			out.push(Object.assign({ from: sb, to: sa, sig: b.signatureID, name: b.name }, base));
		});
		return out;
	}

	/** EVE-Scout's public Thera and Turnur connections as directed edges. Ones past their expires_at (an old cached copy) are left out. */
	function eveScoutEdges(links, nowMs) {
		var out = [];
		(links || []).forEach(function(l) {
			if (!l || !l.out_system_id || !l.in_system_id || (l.signature_type && l.signature_type !== "wormhole")) { return; }
			if (l.expires_at && Date.parse(l.expires_at) < (nowMs || Date.now())) { return; }
			var type = l.wh_type && l.wh_type !== "K162" ? l.wh_type : null;
			var jump = (type && typeof appData !== "undefined" && appData.wormholes[type] && appData.wormholes[type].jump) || EVESCOUT_JUMP[l.max_ship_size] || null;
			var life = l.remaining_hours < 1 ? "<1h" : (l.remaining_hours < 4 ? "critical" : "stable");
			var base = { type: l.wh_type, jump: jump, life: life, mass: "stable", source: "eve-scout", id: "ES-" + l.id };
			out.push(Object.assign({ from: +l.out_system_id, to: +l.in_system_id, sig: l.out_signature }, base));
			out.push(Object.assign({ from: +l.in_system_id, to: +l.out_system_id, sig: l.in_signature }, base));
		});
		return out;
	}

	/** Danger of one system from the data we have: {score, level, reasons}. */
	function danger(id, data) {
		data = data || {};
		var score = 0, reasons = [];
		var scan = data.scan && data.scan[id];
		var act = data.activity && data.activity[id];
		if (act) {
			var kills = (act[0] || 0) + (act[1] || 0);
			var s = Math.min(kills, 10) * 0.6 + (act[1] >= 2 ? 2 : 0);
			// zKillboard is fresher than ESI's hourly roll-up: if it saw nothing, the fight has moved on.
			if (scan && scan.verdict === "quiet") { s /= 2; }
			score += s;
			reasons.push(act[0] + (act[0] === 1 ? " ship" : " ships") + ", " + act[1] + (act[1] === 1 ? " pod" : " pods") + " killed in the last hour (ESI)");
		}
		if (scan && scan.verdict && scan.verdict !== "quiet") {
			score += +scan.score || 0;
			reasons.push(scan.label + (scan.source === "live" ? " (live kill feed)" : " (zKillboard)"));
		}
		// Lowsec and nullsec are riskier than their kill count shows: gate guns
		// don't stop a camp, and there's no CONCORD.
		var band = securityBand(id);
		if (band === "low") { score += 1.5; reasons.push("Lowsec"); }
		else if (band === "null") { score += 3; reasons.push("Nullsec"); }
		var intel = data.intel && data.intel[id];
		if (intel === "danger") { score += 8; reasons.push("Scout intel: dangerous pilots"); }
		else if (intel === "caution") { score += 3; reasons.push("Scout intel: pilots to watch"); }
		score = Math.round(score * 10) / 10;
		return { score: score, level: score >= 6 ? "high" : (score >= 2 ? "medium" : (score > 0 ? "low" : "none")), reasons: reasons };
	}

	/**
	 * Cost of a jump from -> to (over edge, null for a gate), or null when it
	 * can't be made. opts: {ship, safety, security, avoid: {id: true}, danger: fn(id) -> {score}, gateClosed: fn(from, to)}
	 */
	function jumpCost(from, to, edge, opts) {
		var cost = 1;
		var ship = SHIPS[opts.ship] || SHIPS.cruiser;
		if (edge) {
			if (ship.mass === Infinity) { return null; }
			if (edge.jump && edge.jump < ship.mass) { return null; }
			if (!edge.jump && ship.mass > SHIPS.cruiser.mass) { cost += 1; }  // might not fit
			if (edge.life === "critical") { cost += 0.5; }
			else if (edge.life === "<1h") { cost += 1.5; }
			if (edge.mass === "destab") { cost += 0.5; }
			else if (edge.mass === "critical") { cost += 2; }
		} else if (opts.gateClosed && opts.gateClosed(from, to)) {
			return null;
		}
		var band = securityBand(to);
		if (opts.security === "high-only" && (band === "low" || band === "null")) { cost += 100; }
		else if (opts.security === "prefer-high") { cost += band === "low" ? 2 : (band === "null" ? 4 : 0); }
		if (opts.avoid && opts.avoid[to]) { cost += 100; }
		if (to === ZARZAKH) { cost += 100; }
		var w = SAFETY[opts.safety] !== undefined ? SAFETY[opts.safety] : SAFETY.balanced;
		if (w && opts.danger) { cost += w * opts.danger(to).score; }
		return cost;
	}

	/** Neighbours of a system: gates, then holes. */
	function neighbours(graph, id) {
		var out = [];
		(graph.gates[id] || []).forEach(function(to) { out.push({ to: to, edge: null }); });
		(graph.holes[id] || []).forEach(function(e) { out.push({ to: e.to, edge: e }); });
		return out;
	}

	/** {gates, holes} from gate adjacency and directed wormhole edges. */
	function buildGraph(gates, edges) {
		var holes = {};
		(edges || []).forEach(function(e) { (holes[e.from] = holes[e.from] || []).push(e); });
		return { gates: gates || {}, holes: holes };
	}

	/** Cheapest path from start to any of targets: {path: [ids], edges: [edge|null per hop], cost} or null. */
	function cheapest(graph, start, targets, opts) {
		start = +start;
		var goal = {};
		(Array.isArray(targets) ? targets : [targets]).forEach(function(t) { goal[+t] = true; });
		if (goal[start]) { return { path: [start], edges: [], cost: 0 }; }
		var dist = {}, prev = {}, via = {}, done = {};
		var heap = [[0, start]];
		dist[start] = 0;
		function push(item) {
			heap.push(item);
			var i = heap.length - 1;
			while (i > 0) { var p = (i - 1) >> 1; if (heap[p][0] <= heap[i][0]) { break; } var t = heap[p]; heap[p] = heap[i]; heap[i] = t; i = p; }
		}
		function pop() {
			var top = heap[0], last = heap.pop();
			if (heap.length) {
				heap[0] = last;
				var i = 0;
				for (;;) {
					var l = 2 * i + 1, r = l + 1, m = i;
					if (l < heap.length && heap[l][0] < heap[m][0]) { m = l; }
					if (r < heap.length && heap[r][0] < heap[m][0]) { m = r; }
					if (m === i) { break; }
					var t = heap[m]; heap[m] = heap[i]; heap[i] = t; i = m;
				}
			}
			return top;
		}
		while (heap.length) {
			var item = pop(), u = item[1];
			if (done[u]) { continue; }
			done[u] = true;
			if (goal[u]) {
				var path = [u], edges = [];
				while (u !== start) { edges.unshift(via[u]); u = prev[u]; path.unshift(u); }
				return { path: path, edges: edges, cost: Math.round(item[0] * 100) / 100 };
			}
			var ns = neighbours(graph, u);
			for (var i = 0; i < ns.length; i++) {
				var v = ns[i].to;
				if (done[v]) { continue; }
				var c = jumpCost(u, v, ns[i].edge, opts);
				if (c === null) { continue; }
				var d = item[0] + c;
				if (dist[v] === undefined || d < dist[v]) { dist[v] = d; prev[v] = u; via[v] = ns[i].edge; push([d, v]); }
			}
		}
		return null;
	}

	function permutations(list) {
		if (list.length <= 1) { return [list.slice()]; }
		var out = [];
		list.forEach(function(x, i) {
			permutations(list.slice(0, i).concat(list.slice(i + 1))).forEach(function(rest) { out.push([x].concat(rest)); });
		});
		return out;
	}

	/**
	 * A route through every stop, in the cheapest order. Stops are
	 * {label, targets: [systemIDs], last?: true}; a stop marked last stays at the end.
	 * Returns {legs: [{stop, path, edges, cost}], cost} or null.
	 */
	function planStops(graph, start, stops, opts) {
		var fixed = stops.filter(function(s) { return s.last; });
		var free = stops.filter(function(s) { return !s.last; });
		var best = null;
		permutations(free).forEach(function(order) {
			order = order.concat(fixed);
			var at = +start, legs = [], total = 0;
			for (var i = 0; i < order.length; i++) {
				var leg = cheapest(graph, at, order[i].targets, opts);
				if (!leg) { return; }
				legs.push(Object.assign({ stop: order[i] }, leg));
				total += leg.cost;
				at = leg.path[leg.path.length - 1];
			}
			if (!best || total < best.cost) { best = { legs: legs, cost: Math.round(total * 100) / 100 }; }
		});
		return best;
	}

	/**
	 * Which hub to sell market goods at. hubs: [{key, name, buy, systemID}],
	 * costs: {systemID: route cost or null}. The hub paying most wins, unless
	 * one within `tolerance` (default 3%) of it is quicker to reach.
	 */
	function chooseHub(hubs, costs, tolerance) {
		tolerance = tolerance === undefined ? 0.03 : tolerance;
		var ok = (hubs || []).filter(function(h) { return h.buy > 0 && costs[h.systemID] !== null && costs[h.systemID] !== undefined; });
		if (!ok.length) { return null; }
		var top = Math.max.apply(null, ok.map(function(h) { return h.buy; }));
		var close = ok.filter(function(h) { return h.buy >= top * (1 - tolerance); });
		close.sort(function(a, b) { return costs[a.systemID] - costs[b.systemID] || b.buy - a.buy; });
		return close[0];
	}

	/**
	 * Why no hub can take the market goods, when chooseHub found none:
	 * "no-buyers" (no hub has buy orders for them), "no-route" (no hub can be
	 * reached from the start), "unreachable-buyers" (the hubs that buy them
	 * can't be reached), or null when there's nothing wrong.
	 */
	function hubProblem(hubs, costs) {
		hubs = hubs || [];
		if (!hubs.length || chooseHub(hubs, costs)) { return null; }
		var reach = function(h) { return costs[h.systemID] !== null && costs[h.systemID] !== undefined; };
		if (!hubs.some(function(h) { return h.buy > 0; })) { return "no-buyers"; }
		if (!hubs.some(reach)) { return "no-route"; }
		return "unreachable-buyers";
	}

	/**
	 * Whether a start system has any way out to k-space: true from k-space,
	 * else whether the chain (and EVE-Scout) connects it to a gate system for
	 * this ship size. Danger is left out: only reachability matters.
	 */
	function reachesKspace(graph, start, opts) {
		start = +start;
		if (!isWormholeSpace(start)) { return true; }
		var targets = Object.keys(graph.gates).map(Number).filter(function(id) { return !isWormholeSpace(id); });
		return !!cheapest(graph, start, targets, Object.assign({}, opts, { danger: null, avoid: {} }));
	}

	/** The biggest ship size below opts.ship that can reach targets from start, or null. */
	function smallerShipThatWorks(graph, start, targets, opts) {
		var ship = SHIPS[opts.ship] || SHIPS.cruiser;
		var smaller = Object.keys(SHIPS).filter(function(k) { return SHIPS[k].mass < ship.mass; }).sort(function(a, b) { return SHIPS[b].mass - SHIPS[a].mass; });
		for (var i = 0; i < smaller.length; i++) {
			var o = Object.assign({}, opts, { ship: smaller[i], danger: null });
			if (targets ? cheapest(graph, start, targets, o) : reachesKspace(graph, start, o)) { return smaller[i]; }
		}
		return null;
	}

	/** Systems to set as waypoints, in order: every k-space system after the start. The final one may be a station. */
	/**
	 * From `from`, gate jumps to every system within `limit` jumps, and
	 * whether the shortest way there is the only one: {dist: {id: n}, only: {id: bool}}.
	 */
	function gateReach(gates, from, limit) {
		var dist = {}, ways = {}, queue = [from];
		dist[from] = 0; ways[from] = 1;
		for (var q = 0; q < queue.length; q++) {
			var u = queue[q];
			if (dist[u] >= limit) { continue; }
			(gates[u] || []).forEach(function(v) {
				if (dist[v] === undefined) { dist[v] = dist[u] + 1; ways[v] = ways[u]; queue.push(v); }
				else if (dist[v] === dist[u] + 1) { ways[v] = Math.min(2, ways[v] + ways[u]); }
			});
		}
		var only = {};
		Object.keys(ways).forEach(function(id) { only[id] = ways[id] === 1; });
		return { dist: dist, only: only };
	}

	function isHighsec(id) {
		var sec = systemData(id).security;
		return sec !== undefined && !isWormholeSpace(id) && +sec >= 0.45;
	}

	/**
	 * The waypoints that make EVE's autopilot fly this route, and no more.
	 * A stretch needs none when it is the only shortest gate path and stays
	 * in highsec: the autopilot takes it on "shorter" and "safer" alike. So
	 * waypoints go on each stop (its station when known), where a wormhole is
	 * taken, on lowsec/nullsec systems (which "safer" would go round), and
	 * wherever the autopilot could pick another way. Wormhole space is left
	 * out: the autopilot can't fly holes.
	 */
	function waypoints(route) {
		var nodes = [], hole = [], stopAt = {};
		(route.legs || []).forEach(function(leg, li) {
			leg.path.forEach(function(id, i) {
				if (i === 0 && li > 0) { return; }
				if (nodes.length) { hole.push(!!(leg.edges && leg.edges[i - 1])); }
				nodes.push(+id);
			});
			var end = leg.path[leg.path.length - 1];
			stopAt[nodes.length - 1] = (leg.stop && leg.stop.stations && leg.stop.stations[end]) || end;
		});
		var gates = typeof appData !== "undefined" && appData.map ? gateGraph(appData.map.shortest) : null;
		var out = [];
		function add(id) { if (out[out.length - 1] !== id) { out.push(id); } }
		var anchor = 0, reach = null;
		function pin(k) { if (!isWormholeSpace(nodes[k])) { add(stopAt[k] !== undefined ? stopAt[k] : nodes[k]); } anchor = k; reach = null; }
		if (stopAt[0] !== undefined && stopAt[0] !== nodes[0]) { add(stopAt[0]); }	// a station in the system you're in
		for (var j = 1; j < nodes.length; j++) {
			var id = nodes[j];
			if (hole[j - 1] || isWormholeSpace(id) || isWormholeSpace(nodes[j - 1])) {
				// Fly to where the hole is, take it by hand, carry on from the far side.
				if (hole[j - 1] && anchor !== j - 1) { pin(j - 1); }
				anchor = j; reach = null;
			} else {
				var free = !!gates && isHighsec(id);
				if (free) {
					reach = reach || gateReach(gates, nodes[anchor], nodes.length);
					free = reach.dist[id] === j - anchor && reach.only[id];
				}
				if (!free) {
					if (anchor !== j - 1) {
						pin(j - 1);
						reach = gates ? gateReach(gates, nodes[anchor], nodes.length) : null;
						free = !!gates && isHighsec(id) && reach.dist[id] === 1 && reach.only[id];
					}
					if (!free) { pin(j); continue; }
				}
			}
			if (stopAt[j] !== undefined) { pin(j); }
		}
		return out;
	}

	/** Systems on a route worth a zKillboard look, hottest first, at most n. */
	function scanCandidates(route, activity, scanned, n) {
		var seen = {}, list = [];
		(route.legs || []).forEach(function(leg) {
			leg.path.forEach(function(id) {
				if (seen[id] || scanned[id] || !activity[id]) { return; }
				seen[id] = true;
				list.push(id);
			});
		});
		list.sort(function(a, b) { return (activity[b][0] + activity[b][1]) - (activity[a][0] + activity[a][1]); });
		return list.slice(0, n || 12);
	}

	/** Find a system by name: exact (any case), else a unique prefix. */
	var nameIndex = null;
	function findSystem(text) {
		text = String(text || "").trim().toLowerCase();
		if (!text) { return null; }
		if (!nameIndex) {
			nameIndex = {};
			Object.keys(appData.systems).forEach(function(id) { var n = appData.systems[id].name; if (n) { nameIndex[n.toLowerCase()] = +id; } });
		}
		if (nameIndex[text]) { return nameIndex[text]; }
		var hits = Object.keys(nameIndex).filter(function(n) { return n.indexOf(text) === 0; });
		return hits.length === 1 ? nameIndex[hits[0]] : null;
	}

	function isk(v) {
		v = Number(v) || 0;
		if (v >= 1e9) { return (v / 1e9).toFixed(2) + "b"; }
		if (v >= 1e6) { return (v / 1e6).toFixed(1) + "m"; }
		if (v >= 1e3) { return (v / 1e3).toFixed(1) + "k"; }
		return Math.round(v).toString();
	}

	function esc(s) { return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) { return "&#" + c.charCodeAt(0) + ";"; }); }

	// --- Live data ---

	var state = {
		activity: {}, activityAt: 0,
		scan: {}, scanAt: {},
		eveScout: [], eveScoutAt: 0,
		route: null, request: 0,
		rtbPicks: {},	// RTB: characterID -> ticked for Set destination
		// What the last plan had to go on, shown under the route.
		sources: { activity: null, eveScout: null, scanned: 0, scanError: null, live: null }
	};
	var ACTIVITY_MS = 10 * 60 * 1000, SCAN_MS = 5 * 60 * 1000, EVESCOUT_MS = 5 * 60 * 1000, LIVE_MS = 60 * 1000;

	function getJSON(url, body) {
		return fetch(url, body === undefined ? { credentials: "same-origin", headers: { Accept: "application/json" } } : {
			method: "POST", credentials: "same-origin",
			headers: { "Content-Type": "application/json", Accept: "application/json" },
			body: JSON.stringify(body)
		}).then(function(r) { return r.json().then(function(d) { if (!r.ok || d.error) { throw new Error(d.error || ("HTTP " + r.status)); } return d; }); });
	}

	function loadActivity(force) {
		if (!force && Date.now() - state.activityAt < ACTIVITY_MS) { return Promise.resolve(state.activity); }
		return getJSON("route_api.php?action=activity").then(function(d) {
			state.activity = {};
			Object.keys(d.systems || {}).forEach(function(id) { state.activity[+id] = d.systems[id]; });
			state.activityAt = Date.now();
			state.sources.activity = { ok: true, count: Object.keys(state.activity).length };
			return state.activity;
		}, function(e) {
			console.warn("Route: kill activity unavailable", e);
			state.sources.activity = { ok: false, error: e.message };
			return state.activity;
		});
	}

	function loadEveScout(force) {
		if (!force && Date.now() - state.eveScoutAt < EVESCOUT_MS) { return Promise.resolve(state.eveScout); }
		// Our own fetch (with a User-Agent, cached 5 minutes server side), so the
		// holes are there whether or not a chain tab has EVE-Scout turned on.
		return getJSON("route_api.php?action=evescout").then(function(d) {
			state.eveScout = Array.isArray(d.signatures) ? d.signatures : []; state.eveScoutAt = Date.now();
			state.sources.eveScout = { ok: true, stale: !!d.stale };
			return state.eveScout;
		}, function(e) {
			console.warn("Route: EVE-Scout unavailable", e);
			// Fall back on the chain map's copy, if a tab has EVE-Scout on.
			if (typeof eveScout !== "undefined" && eveScout.links && eveScout.links.length) { state.eveScout = eveScout.links; }
			state.sources.eveScout = { ok: state.eveScout.length > 0, error: e.message };
			return state.eveScout;
		});
	}

	function scanSystems(ids) {
		ids = ids.filter(function(id) { return !(state.scanAt[id] && Date.now() - state.scanAt[id] < SCAN_MS); });
		if (!ids.length) { return Promise.resolve(false); }
		return getJSON("route_api.php?action=scan", { systems: ids }).then(function(d) {
			Object.keys(d.systems || {}).forEach(function(id) { state.scan[+id] = d.systems[id]; state.scanAt[+id] = Date.now(); });
			state.sources.scanError = d.errors && d.errors.length ? d.errors[0] : null;
			return Object.keys(d.systems || {}).length > 0;
		}, function(e) { console.warn("Route: zKillboard scan failed", e); state.sources.scanError = e.message; return false; });
	}

	/**
	 * Every system on the route against the live kill feed (killfeed.worker.php):
	 * the last hour of kills read for camps and ganks, minutes old rather than
	 * ESI's hourly roll-up, and no zKillboard request per system.
	 * Resolves {live, changed}: live false when the feed isn't running (then
	 * the zKillboard scan is used), changed when a verdict got worse.
	 */
	function liveScan(ids) {
		ids = ids.filter(function(id) { var s = state.scan[id]; return !(s && s.source === "live" && Date.now() - state.scanAt[id] < LIVE_MS); });
		if (!ids.length) { return Promise.resolve({ live: !!(state.sources.live && state.sources.live.ok), changed: false }); }
		return getJSON("route_api.php?action=live", { systems: ids }).then(function(d) {
			if (!d.live) { state.sources.live = { ok: false }; return { live: false, changed: false }; }
			var changed = false;
			Object.keys(d.systems || {}).forEach(function(id) {
				var v = d.systems[id], before = state.scan[+id];
				if (v.verdict !== "quiet" && (!before || before.verdict !== v.verdict || (+before.score || 0) < (+v.score || 0))) { changed = true; }
				state.scan[+id] = v; state.scanAt[+id] = Date.now();
			});
			state.sources.live = { ok: true, checked: ids.length };
			return { live: true, changed: changed };
		}, function(e) { console.warn("Route: live kill feed unavailable", e); state.sources.live = { ok: false, error: e.message }; return { live: false, changed: false }; });
	}

	function intelLevels() {
		var out = {};
		if (!tripwire.chainIntel) { return out; }
		var entries = tripwire.chainIntel.entries();
		Object.keys(entries).forEach(function(id) {
			var e = entries[id];
			if (e && e.pilots) { out[+id] = tripwire.chainIntel.summarise(e.pilots).level; }
		});
		return out;
	}

	function dangerData() { return { activity: state.activity, scan: state.scan, intel: intelLevels() }; }

	function currentGraph(withoutEveScout) {
		var edges = maskEdges((tripwire.client && tripwire.client.wormholes) || {}, (tripwire.client && tripwire.client.signatures) || {});
		if (!withoutEveScout) { edges = edges.concat(eveScoutEdges(state.eveScout)); }
		return buildGraph(gateGraph(appData.map.shortest), edges);
	}

	function avoidSet() {
		var out = {};
		if (options.chain.routeIgnore && options.chain.routeIgnore.enabled) {
			(options.chain.routeIgnore.systems || []).forEach(function(n) { var id = findSystem(n); if (id) { out[id] = true; } });
		}
		return out;
	}

	function gateClosed(from, to) {
		if (typeof guidance === "undefined" || !guidance.jumpCostModifiers.length) { return false; }
		var f = from - 30000000, t = to - 30000000;
		return guidance.jumpCostModifiers.reduce(function(c, m) { return m(f, t, c); }, 1) < 0;
	}

	// --- Panel ---

	var PREFS_KEY = "tripwire-route-prefs", CARGO_KEY = "tripwire-route-cargo";
	function prefs() {
		try { return JSON.parse(localStorage.getItem(PREFS_KEY)) || {}; } catch (e) { return {}; }
	}
	function savePrefs() {
		var $w = $("#routeWidget");
		try {
			localStorage.setItem(PREFS_KEY, JSON.stringify({
				ship: $w.find(".route-ship").val(), safety: $w.find(".route-safety").val(),
				security: $w.find(".route-sec").val()
			}));
		} catch (e) { /* private mode */ }
	}
	function opts() {
		var $w = $("#routeWidget");
		var d = dangerData();
		var cache = {};
		return {
			ship: $w.find(".route-ship").val() || "cruiser",
			safety: $w.find(".route-safety").val() || "balanced",
			security: $w.find(".route-sec").val() || "any",
			avoid: avoidSet(),
			gateClosed: gateClosed,
			danger: function(id) { return cache[id] || (cache[id] = danger(id, d)); },
			dangerData: d
		};
	}

	function status(text, bad) {
		$("#routeWidget .route-status").text(text || "").toggleClass("route-bad", !!bad);
	}

	/** Where routes start: the From box, else the active character's location, else the viewed system. */
	function defaultStart() {
		var c = tripwire.esi && tripwire.esi.characters && tripwire.esi.characters[options.tracking.active];
		if (c && c.systemID) { return { id: +c.systemID, who: c.characterName }; }
		return typeof viewingSystemID !== "undefined" && viewingSystemID ? { id: +viewingSystemID, who: null } : null;
	}
	function startSystem() {
		var text = $("#routeWidget .route-from").val();
		if (text && text.trim()) {
			var id = findSystem(text);
			if (!id) { status("No system called \"" + text.trim() + "\"", true); }
			return id;
		}
		var d = defaultStart();
		if (!d) { status("Pick a start system", true); }
		return d && d.id;
	}
	function refreshFromPlaceholder() {
		var d = defaultStart();
		$("#routeWidget .route-from").attr("placeholder", d ? nameOf(d.id) + (d.who ? " (" + d.who + ")" : " (viewing)") : "System");
	}

	/**
	 * Sell ends in k-space, so it is turned off while the start
	 * has no way out of wormhole space on the chain map for this ship size.
	 * Returns the reason, or null when there is a way out.
	 */
	function noExitReason() {
		var text = $("#routeWidget .route-from").val();
		var start = text && text.trim() ? findSystem(text) : (defaultStart() || {}).id;
		if (!start || !isWormholeSpace(start)) { return null; }
		var graph = currentGraph(), o = opts();
		if (reachesKspace(graph, start, o)) { return null; }
		var smaller = smallerShipThatWorks(graph, start, null, o);
		return "No way out to k-space from " + nameOf(start) + " with Ship set to " + (SHIPS[o.ship] || SHIPS.cruiser).label + ", so Sell is off. " +
			(smaller ? "A hole on the way is too small: set Ship to " + SHIPS[smaller].label + " if you're flying one." : "Add the exit to the chain map.");
	}
	function refreshExit() {
		var $w = $("#routeWidget");
		var reason = null;
		try { reason = noExitReason(); } catch (e) { console.warn("Route: exit check failed", e); }
		$w.find(".route-sell").prop("disabled", !!reason).attr("title", reason || null);
		$w.find(".route-no-exit").text(reason || "").toggleClass("hidden", !reason);
		return reason;
	}

	function routeJumps(route) { return route.legs.reduce(function(n, l) { return n + l.path.length - 1; }, 0); }
	function routeSystems(route) { var out = []; route.legs.forEach(function(l) { out = out.concat(l.path); }); return out; }
	function samePath(a, b) { return routeSystems(a).join(",") === routeSystems(b).join(","); }
	function securityOnly(d) { return d.reasons.length === 1 && /^(Lowsec|Nullsec)$/.test(d.reasons[0]); }
	function usesEveScout(route) { return route.legs.some(function(l) { return l.edges.some(function(e) { return e && e.source === "eve-scout"; }); }); }

	/**
	 * Lines saying why this route and not another: what the fastest route
	 * would have been and what it runs through, and whether a Thera/Turnur
	 * connection was used or could have helped. Compare routes (in the
	 * same terms as planStops) so the safety setting's effect is visible.
	 */
	function explain(graph, start, stops, o, route) {
		var lines = [], jumps = routeJumps(route);
		// The start is where you already are, so it's never something to avoid.
		var hot = function(r) {
			var seen = {}; seen[+start] = true;
			return routeSystems(r).filter(function(id) { var d = o.danger(id); if (seen[id] || d.score < 2 || securityOnly(d)) { return false; } seen[id] = true; return true; });
		};
		if (SAFETY[o.safety]) {
			var fast = planStops(graph, start, stops, Object.assign({}, o, { safety: "fastest" }));
			if (fast && !samePath(fast, route)) {
				var avoided = hot(fast).filter(function(id) { return routeSystems(route).indexOf(id) < 0; });
				lines.push("The fastest route is " + routeJumps(fast) + "j" + (avoided.length ? " through " + avoided.map(nameOf).join(", ") : "") +
					"; this one is " + jumps + "j to stay clear" + (avoided.length ? " of " + (avoided.length === 1 ? "it" : "them") : "") + ".");
			} else if (fast) {
				var h = hot(route);
				lines.push(h.length ? "No safer way round: every alternative is longer than the danger is worth in " + o.safety + " mode (" + h.map(nameOf).join(", ") + ")." :
					"Same as the fastest route: nothing along the way has had recent kills, so the mode makes no difference here.");
			}
		}
		// Low and null are counted, but a little: say what highsec would cost.
		var unsafe = routeSystems(route).filter(function(id) { var b = securityBand(id); return b === "low" || b === "null"; });
		if (unsafe.length && o.security !== "high-only") {
			var high = planStops(graph, start, stops, Object.assign({}, o, { security: "high-only" }));
			var highUnsafe = high ? routeSystems(high).filter(function(id) { var b = securityBand(id); return b === "low" || b === "null"; }).length : 1;
			lines.push("Passes " + unsafe.length + " lowsec/nullsec " + (unsafe.length === 1 ? "system" : "systems") + " (" + unsafe.slice(0, 4).map(nameOf).join(", ") + (unsafe.length > 4 ? "…" : "") + "). " +
				(high && !highUnsafe ? "Highsec only would be " + routeJumps(high) + "j (+" + (routeJumps(high) - jumps) + "j): set Space to Highsec only for that." : "There's no all-highsec way."));
		}
		var scoutEdges = eveScoutEdges(state.eveScout).length / 2;
		if (usesEveScout(route)) {
			var plain = planStops(currentGraph(true), start, stops, o);
			lines.push("Uses an EVE-Scout Thera/Turnur connection" + (plain ? ": saves " + (routeJumps(plain) - jumps) + "j over gates and your chain (" + routeJumps(plain) + "j without it)." : ": there's no route without it."));
		} else if (scoutEdges) {
			lines.push("Checked " + scoutEdges + " EVE-Scout Thera/Turnur connections: none makes this quicker" + (o.ship === "gates" ? " (Ship is set to Gates only)" : "") + ".");
		}
		return lines;
	}

	/**
	 * Plan with the live data, then let zKillboard look at the hottest systems
	 * on the route and plan again round what it finds (twice at most).
	 */
	function run(title, start, stops, extra) {
		return plan(function(graph, o) {
			var route = planStops(graph, start, stops, o);
			if (!route) { status("No route found. Try a bigger ship size setting, or Any space.", true); render(null); return null; }
			route.title = title; route.extra = extra; route.opts = o; route.start = start;
			route.why = explain(graph, start, stops, o, route);
			state.route = route;
			render(route);
			return [route];
		});
	}

	/**
	 * The planning loop shared by single routes and RTB. build(graph, opts)
	 * plans and renders, and returns the routes it made (null or [] for none);
	 * their systems are checked for camps together.
	 */
	function plan(build) {
		var mine = ++state.request;
		status("Planning…");
		return Promise.all([loadActivity(), loadEveScout()]).then(function() {
			var graph = currentGraph();
			function attempt(round) {
				if (mine !== state.request) { return; }
				var o = opts();
				var routes = build(graph, o);
				if (!routes || !routes.length) { return; }
				var route = { legs: [] };
				routes.forEach(function(r) { route.legs = route.legs.concat(r.legs); });
				if (SAFETY[o.safety] === 0 || round >= 2) { status(round ? "Checked for camps" : ""); return; }
				return liveScan(routeSystems(route)).then(function(live) {
					if (mine !== state.request) { return; }
					if (live.live) {
						if (live.changed) { return attempt(round + 1); }
						status("Checked the live kill feed for camps");
						return;
					}
					return zkillScan(route, round);
				});
			}
			function zkillScan(route, round) {
				var ids = scanCandidates(route, state.activity, {}, 12).filter(function(id) { return !(state.scanAt[id] && Date.now() - state.scanAt[id] < SCAN_MS); });
				if (!ids.length) { status(round ? "Checked zKillboard for camps" : ""); return; }
				status("Checking " + ids.length + (ids.length === 1 ? " system" : " systems") + " on zKillboard for camps…");
				return scanSystems(ids).then(function(changed) {
					state.sources.scanned = Object.keys(state.scanAt).filter(function(id) { return Date.now() - state.scanAt[id] < SCAN_MS; }).length;
					if (!changed) { status("zKillboard check didn't finish; the route uses ESI kills only"); return; }
					return attempt(round + 1);
				});
			}
			return attempt(0);
		}).catch(function(e) { console.error(e); status("Route failed: " + e.message, true); });
	}

	function planTo() {
		var start = startSystem(); if (!start) { return; }
		var text = $("#routeWidget .route-to").val();
		var end = findSystem(text);
		if (!end) { status(text && text.trim() ? "No system called \"" + text.trim() + "\"" : "Type a destination", true); return; }
		run("To " + nameOf(end), start, [{ label: nameOf(end), targets: [end] }]);
	}

	/** Home for RTB: the active chain tab's system(s), the ones the chain map is drawn from. */
	function homeSystems(tab) {
		if (tab === undefined) { tab = options.chain.tabs && options.chain.tabs[options.chain.active]; }
		if (!tab || !tab.systemID || tab.systemID == 0) { return []; }
		return String(tab.systemID).split(",").map(function(x) { return +x; }).filter(function(x) { return x > 0; });
	}

	/** Linked characters whose location is known, tracked ones first. */
	function fleetPilots() {
		return recipients().filter(function(r) { return r.character.systemID; }).map(function(r) { return r.character; });
	}

	/**
	 * Plan each pilot's way home: [{character, start, home, route, hint}].
	 * home: already there. route null and not home: no way found (hint names
	 * a smaller ship setting that would work, if one does).
	 */
	function planFleet(graph, pilots, homes, o) {
		var stops = [{ label: "Home", kind: "home", targets: homes }];
		return pilots.map(function(c) {
			var start = +c.systemID;
			var entry = { character: c, start: start, home: homes.indexOf(start) >= 0, route: null, hint: null };
			if (entry.home) { return entry; }
			entry.route = planStops(graph, start, stops, o);
			if (entry.route) { entry.route.opts = o; entry.route.start = start; }
			else { entry.hint = smallerShipThatWorks(graph, start, homes, o); }
			return entry;
		});
	}

	/** Return to base: a route home from wherever each linked pilot is. Nobody is sent anything until ticked. */
	function rtb() {
		var homes = homeSystems();
		if (!homes.length) { status("RTB goes to this chain tab's home system: edit the tab and give it one", true); return; }
		var pilots = fleetPilots();
		if (!pilots.length) { status("No linked pilots with a known location. Link characters in the tracking bar.", true); return; }
		var title = "RTB to " + homes.map(nameOf).join(" / ");
		plan(function(graph, o) {
			var fleet = planFleet(graph, pilots, homes, o);
			state.route = { fleet: fleet, title: title, homes: homes, opts: o };
			renderFleet(state.route);
			var routes = fleet.filter(function(e) { return e.route; }).map(function(e) { return e.route; });
			if (!routes.length) { status(fleet.every(function(e) { return e.home; }) ? "Everyone's home" : "No way home found. Try a bigger ship size setting, or Any space.", !fleet.every(function(e) { return e.home; })); }
			return routes;
		});
	}

	/** guidance_profiles' {system - 30000000: stationID} as {systemID: stationID}. */
	function lootStations(map) {
		var out = {};
		Object.keys(map || {}).forEach(function(k) { out[+k + 30000000] = map[k]; });
		return out;
	}

	function sell() {
		var $paste = $("#routeWidget .route-cargo-paste");
		var text = $paste.val();
		if (!text || !text.trim()) {
			$("#routeWidget .route-cargo").removeClass("hidden");
			$paste.trigger("focus");
			status("Paste your cargo (Ctrl+A, Ctrl+C in the hold) and the route plans itself");
			return;
		}
		var start = startSystem(); if (!start) { return; }
		try { localStorage.setItem(CARGO_KEY, text); } catch (e) { /* private mode */ }
		if (refreshExit()) { return; }
		var mine = ++state.request;
		status("Valuing cargo…");
		Promise.all([getJSON("route_api.php?action=cargo", { text: text }), loadActivity(), loadEveScout()]).then(function(res) {
			if (mine !== state.request) { return; }
			var cargo = res[0], stops = [], notes = [];
			if (cargo.blue && cargo.blue.value > 0) {
				stops.push({ label: "Blue loot buyer", kind: "blue", targets: guidance_profiles.blueLootSystems.map(function(x) { return x + 30000000; }), stations: lootStations(guidance_profiles.blueLootStations) });
				notes.push("Blue loot " + isk(cargo.blue.value) + " to the nearest Sleeper buyer");
			}
			if (cargo.red && cargo.red.value > 0) {
				stops.push({ label: "Red loot buyer", kind: "red", targets: guidance_profiles.redLootSystems.map(function(x) { return x + 30000000; }), stations: lootStations(guidance_profiles.redLootStations) });
				notes.push("Red loot " + isk(cargo.red.value) + " to the nearest Rampancy Data Dump buyer");
			}
			var hubLine = null, problem = null;
			if (cargo.hubs && cargo.hubs.length) {
				var graph = currentGraph(), o = opts(), costs = {};
				cargo.hubs.forEach(function(h) { var r = cheapest(graph, start, [h.systemID], o); costs[h.systemID] = r ? r.cost : null; });
				hubLine = cargo.hubs.slice().sort(function(a, b) { return b.buy - a.buy; }).map(function(h) {
					return h.name + " " + isk(h.buy) + (costs[h.systemID] === null ? " (no route)" : "");
				}).join(" · ");
				var hub = chooseHub(cargo.hubs, costs);
				if (hub) {
					var stations = {}; stations[hub.systemID] = hub.station;
					stops.push({ label: hub.name, kind: "hub", targets: [hub.systemID], stations: stations, last: true });
					notes.push("Market goods " + isk(hub.buy) + " (buy orders) at " + hub.name);
				} else {
					problem = hubProblemText(hubProblem(cargo.hubs, costs), graph, start, o, cargo.hubs);
					notes.push(problem);
				}
			}
			if (cargo.unmatched && cargo.unmatched.length) { notes.push(cargo.unmatched.length + " line(s) not recognised"); }
			if (!stops.length) {
				var why = problem ||
					(cargo.unmatched && cargo.unmatched.length ? "Couldn't recognise any item in that paste (first line: \"" + String(cargo.unmatched[0]).slice(0, 60) + "\")" : "Nothing in that paste has a buyer");
				status(why + (hubLine ? ". Buy value by hub: " + hubLine : ""), true);
				render(null);
				return;
			}
			$("#routeWidget .route-cargo").addClass("hidden");
			return run("Sell", start, stops, { notes: notes, hubs: hubLine });
		}).catch(function(e) { status("Couldn't value the cargo: " + e.message, true); });
	}

	/** A sentence for hubProblem's answer, with a ship size that would get there when there is one. */
	function hubProblemText(problem, graph, start, o, hubs) {
		if (problem === "no-buyers") { return "No trade hub has buy orders for the market goods"; }
		var from = nameOf(start), ship = SHIPS[o.ship] || SHIPS.cruiser;
		var text = problem === "no-route" ? "No route from " + from + " to any trade hub" : "No route from " + from + " to a hub that buys the market goods";
		text += " with Ship set to " + ship.label;
		var targets = hubs.filter(function(h) { return h.buy > 0; }).map(function(h) { return h.systemID; });
		var smaller = smallerShipThatWorks(graph, start, targets, o);
		if (smaller) { return text + ": a hole on the way is too small. Set Ship to " + SHIPS[smaller].label + " if you're flying one"; }
		return text + (isWormholeSpace(start) ? ": is the way out of " + from + " on the chain map?" : "");
	}

	// Ganking chokes the UedamaScout Twitch stream keeps a camera on (from its
	// mod status commands and Gatecamp Watch clips). A route through one gets
	// a link to the stream, to look before jumping.
	var GATE_CAM = { url: "https://www.twitch.tv/uedamascout", label: "UedamaScout",
		systems: ["Uedama", "Sivala", "Ahbazon", "Ohide", "Odin", "Esescama"] };

	/** Names of the gate-cam systems on the given system IDs, in route order, once each. */
	function gateCams(ids) {
		var out = [];
		(ids || []).forEach(function(id) {
			var n = nameOf(id);
			if (GATE_CAM.systems.indexOf(n) !== -1 && out.indexOf(n) === -1) { out.push(n); }
		});
		return out;
	}

	function hopLine(from, to, edge) {
		var bits = [edge.source === "eve-scout" ? "EVE-Scout " + (nameOf(from) === "Thera" || nameOf(to) === "Thera" ? "Thera" : (nameOf(from) === "Turnur" || nameOf(to) === "Turnur" ? "Turnur" : "")) : "chain"];
		if (edge.type && edge.type !== "K162") { bits.push(edge.type); }
		if (edge.life === "critical") { bits.push("EOL"); } else if (edge.life === "<1h") { bits.push("<1h"); }
		if (edge.mass === "critical") { bits.push("crit"); } else if (edge.mass === "destab") { bits.push("destab"); }
		return "Take <b>" + esc(edge.sig || "???") + "</b>" + (edge.name ? " \"" + esc(edge.name) + "\"" : "") + " in " + esc(nameOf(from)) +
			" to " + esc(nameOf(to)) + " <span class='route-dim'>(" + esc(bits.join(", ")) + ")</span>";
	}

	function render(route) {
		var $out = $("#routeWidget .route-result");
		if (typeof Tooltips !== "undefined") { Tooltips.detach($out.find("[data-tooltip]")); }
		if (!route) { $out.empty(); return; }
		var html = [], jumps = 0;
		var o = route.opts;
		html.push("<div class='route-head'><b>" + esc(route.title) + "</b> from " + esc(nameOf(route.start)));
		route.legs.forEach(function(l) { jumps += l.path.length - 1; });
		html.push(" · " + jumps + (jumps === 1 ? " jump" : " jumps"));
		html.push("</div>");
		var wps = waypoints(route);
		if (wps.length) { html.push(pushMarkup()); }
		if (route.extra && route.extra.notes) { html.push("<div class='route-dim'>" + route.extra.notes.map(esc).join(" · ") + "</div>"); }
		if (route.extra && route.extra.hubs) { html.push("<div class='route-dim'>Buy value by hub: " + esc(route.extra.hubs) + "</div>"); }
		if (route.why && route.why.length) { html.push("<div class='route-why'>" + route.why.map(esc).join("<br/>") + "</div>"); }
		var warn = { seen: {}, list: [] };
		html.push(legsMarkup(route, warn));
		html.push(footMarkup(warn.list, o, warn.cams));
		$out.html(html.join(""));
		if (typeof Tooltips !== "undefined") { Tooltips.attach($out.find("[data-tooltip]")); }
	}

	/** RTB: one section per pilot, each with its own way home and a tick box for Set destination. */
	function renderFleet(f) {
		var $out = $("#routeWidget .route-result");
		if (typeof Tooltips !== "undefined") { Tooltips.detach($out.find("[data-tooltip]")); }
		var html = [], warn = { seen: {}, list: [] };
		var away = f.fleet.filter(function(e) { return !e.home; }).length;
		html.push("<div class='route-head'><b>" + esc(f.title) + "</b> · " + (away ? away + " of " + f.fleet.length + (f.fleet.length === 1 ? " pilot" : " pilots") + " away" : "everyone's home") + "</div>");
		var sendable = {};
		fleetJobs(f, null).forEach(function(j) { sendable[j.c.characterID] = true; });
		if (Object.keys(sendable).length) { html.push(pushMarkup()); }
		f.fleet.forEach(function(e) {
			var c = e.character, id = c.characterID;
			var box = sendable[id] ? "<input type='checkbox' class='route-rtb-check' data-characterid='" + esc(id) + "'" + (state.rtbPicks[id] ? " checked" : "") + "> " : "";
			html.push("<div class='route-pilot'><label>" + box + "<b>" + esc(c.characterName) + "</b></label> in <a href='.?system=" + encodeURIComponent(nameOf(e.start)) + "'>" + esc(nameOf(e.start)) + "</a>");
			if (e.home) { html.push(" <span class='route-dim'>· home</span></div>"); return; }
			if (!e.route) {
				html.push(" <span class='route-bad'>· no way home" + (e.hint ? ": a hole on the way is too small, set Ship to " + esc(SHIPS[e.hint].label) + " if they're flying one" : "") + "</span></div>");
				return;
			}
			var j = routeJumps(e.route);
			html.push(" · " + j + (j === 1 ? " jump" : " jumps") + (waypoints(e.route).length ? "" : " <span class='route-dim'>(holes only, no waypoints)</span>") + "</div>");
			html.push(legsMarkup(e.route, warn));
		});
		html.push(footMarkup(warn.list, f.opts, warn.cams));
		$out.html(html.join(""));
		if (typeof Tooltips !== "undefined") { Tooltips.attach($out.find("[data-tooltip]")); }
	}

	/** The route's legs as system squares, then the wormhole hops to take. Dangerous systems go into warn. */
	function legsMarkup(route, warn) {
		var html = [], holes = [], o = route.opts, warned = warn.seen, warnings = warn.list;
		warn.cams = warn.cams || [];
		route.legs.forEach(function(leg) {
			gateCams(leg.path).forEach(function(n) { if (warn.cams.indexOf(n) === -1) { warn.cams.push(n); } });
		});
		route.legs.forEach(function(leg, li) {
			var end = leg.path[leg.path.length - 1];
			html.push("<div class='route-leg'><span class='route-stop'>" + (route.legs.length > 1 ? (li + 1) + ". " : "") + esc(leg.stop.label) + ": " +
				"<a href='.?system=" + encodeURIComponent(nameOf(end)) + "'>" + esc(nameOf(end)) + "</a> " + (leg.path.length > 1 ? (leg.path.length - 1) + "j" : "(same system)") + "</span><br/><span class='route-path'>");
			leg.path.forEach(function(id, i) {
				if (i === 0 && li > 0) { return; }
				var sys = systemData(id), d = o.danger(id), edge = i > 0 ? leg.edges[i - 1] : null;
				var tip = (sys.name || id) + " (" + (sys.security !== undefined ? (+sys.security).toFixed(2) : "?") + ")" + (edge ? " via " + (edge.sig || "wormhole") : "") +
					(d.reasons.length ? "\n" + d.reasons.join("\n") : "");
				html.push((edge ? "<span class='route-hole' data-tooltip='Wormhole'>~</span>" : "") +
					"<span class='route-sys " + esc(sys.systemTypeClass || "") + " route-danger-" + d.level + "' data-systemid='" + id + "' data-tooltip='" + esc(tip) + "'>" +
					(sys.pathSymbol || "■") + "</span>");
				if ((d.level === "high" || d.level === "medium") && !securityOnly(d) && !(li === 0 && i === 0)) {
					if (!warned[id]) { warned[id] = true; warnings.push("<span class='route-danger-" + d.level + "'>" + esc(nameOf(id)) + "</span>: " + esc(d.reasons.join("; "))); }
				}
				if (edge) { holes.push(hopLine(leg.path[i - 1], id, edge)); }
			});
			html.push("</span></div>");
		});
		if (holes.length) { html.push("<div class='route-holes'>" + holes.join("<br/>") + "</div>"); }
		return html.join("");
	}

	function footMarkup(warnings, o, cams) {
		var html = [];
		if (warnings.length) {
			html.push("<div class='route-warn'><b>Watch out</b>" + (SAFETY[o.safety] === 0 ? " (Fastest mode ignores these)" : " (no way round, or it's quicker through)") + "<br/>" + warnings.join("<br/>") + "</div>");
		}
		if (cams && cams.length) {
			html.push("<div class='route-cam'>Gate cam for " + esc(cams.join(", ")) + ": <a href='" + GATE_CAM.url + "' target='_blank' rel='noopener noreferrer'>" +
				esc(GATE_CAM.label) + " on Twitch ↗</a> <span class='route-dim'>(check before you jump)</span></div>");
		}
		html.push("<div class='route-data route-dim'>" + esc(dataLine()) + "</div>");
		return html.join("");
	}

	// --- Who gets the route ---
	// A checklist of the linked characters. Ticks are remembered per
	// character; one never ticked or unticked starts ticked when it is in the
	// tracked group, so the default is still "every tracked character".

	var PICK_KEY = "tripwire-route-recipients";
	function picks() {
		try { return JSON.parse(localStorage.getItem(PICK_KEY)) || {}; } catch (e) { return {}; }
	}
	function setPick(characterID, on) {
		var p = picks(); p[characterID] = !!on;
		try { localStorage.setItem(PICK_KEY, JSON.stringify(p)); } catch (e) { /* private mode */ }
	}
	/** Linked characters, tracked ones first: [{character, tracked, ticked}] */
	function recipients(saved) {
		var chars = (tripwire.esi && tripwire.esi.characters) || {};
		saved = saved || picks();
		return Object.keys(chars).map(function(id) {
			var tracked = typeof tracking === "undefined" || tracking.isGrouped(id);
			return { character: chars[id], tracked: tracked, ticked: saved[id] !== undefined ? !!saved[id] : tracked };
		}).sort(function(a, b) { return (b.tracked - a.tracked) || String(a.character.characterName).localeCompare(String(b.character.characterName)); });
	}
	function pushTargets() {
		return recipients().filter(function(r) { return r.ticked; }).map(function(r) { return r.character; });
	}
	/**
	 * RTB's waypoint jobs: [{c, wps}] for pilots with a route that has gate
	 * waypoints, limited to the ticked ones when ticked ({characterID: bool}) is given.
	 */
	function fleetJobs(f, ticked) {
		return f.fleet.filter(function(e) { return e.route && (!ticked || ticked[e.character.characterID]); })
			.map(function(e) { return { c: e.character, wps: waypoints(e.route) }; })
			.filter(function(j) { return j.wps.length; });
	}
	/** Quick picks for the tick lists: "online" ticks the characters EVE says are logged in, "all" and "none" do what they say. */
	function pickRule(pick, characterID) {
		if (pick === "all") { return true; }
		if (pick === "online") {
			var c = tripwire.esi && tripwire.esi.characters && tripwire.esi.characters[characterID];
			return !!(c && c.online === true);
		}
		return false;
	}

	function pushMarkup() {
		// RTB: the tick boxes are on each pilot's line; nobody is ticked to start with.
		if (state.route && state.route.fleet) {
			var n = fleetJobs(state.route, state.rtbPicks).length;
			return "<div class='route-push-row'><button type='button' class='route-push'" + (n ? "" : " disabled") + ">Set destination (" + n + ")</button> " +
				"<a href='#' class='route-rtb-online'>online</a> · <a href='#' class='route-rtb-all'>all</a> · <a href='#' class='route-rtb-none'>none</a> " +
				"<span class='route-dim'>Tick the pilots to send home; each gets their own route.</span></div>";
		}
		var list = recipients();
		if (!list.length) { return "<div class='route-push-row route-dim'>Link a character in the tracking bar to send routes to the game.</div>"; }
		var ticked = list.filter(function(r) { return r.ticked; }).length;
		return "<div class='route-push-row'><button type='button' class='route-push'" + (ticked ? "" : " disabled") + ">Set waypoints (" + ticked + ")</button> " +
			"<span class='route-picks'><a href='#' class='route-pick' data-pick='online'>online</a> · <a href='#' class='route-pick' data-pick='all'>all</a> · <a href='#' class='route-pick' data-pick='none'>none</a></span> " +
			list.map(function(r) {
				var c = r.character;
				return "<label class='route-recipient" + (r.tracked ? "" : " route-dim") + "'" + (r.tracked ? "" : " title='Not in the tracked group'") + ">" +
					"<input type='checkbox' class='route-recipient-check' data-characterid='" + esc(c.characterID) + "'" + (r.ticked ? " checked" : "") + "> " +
					esc(c.characterName) + (c.systemID ? " <span class='route-dim'>(" + esc(nameOf(c.systemID)) + ")</span>" : "") + "</label>";
			}).join(" ") + "</div>";
	}
	function refreshPushRow() {
		var $row = $("#routeWidget .route-push-row");
		if ($row.length) { $row.replaceWith(pushMarkup()); }
	}

	/** What the plan knew: kill data, zKillboard checks, EVE-Scout connections. */
	function dataLine() {
		var src = state.sources, bits = [];
		var a = src.activity;
		bits.push(!a ? "ESI kills: not loaded" : (a.ok ? "ESI kills (last hour): " + a.count + " systems with kills" : "ESI kills unavailable (" + a.error + ")"));
		if (src.live && src.live.ok) { bits.push("live kill feed: every system checked"); }
		else { bits.push(src.scanned ? "zKillboard: " + src.scanned + " checked" : "zKillboard: nothing to check"); }
		if (src.scanError) { bits.push("zKillboard error: " + src.scanError); }
		var n = eveScoutEdges(state.eveScout).length / 2;
		var e = src.eveScout;
		bits.push(e && !e.ok ? "EVE-Scout unavailable (" + e.error + ")" : "EVE-Scout: " + n + " Thera/Turnur connections");
		var whs = (tripwire.client && tripwire.client.wormholes) || {}, sigs = (tripwire.client && tripwire.client.signatures) || {};
		var holes = maskEdges(whs, sigs).length / 2;
		var expired = Object.keys(whs).filter(function(k) { var a = sigs[whs[k].initialID], b = sigs[whs[k].secondaryID]; return a && b && holeExpired(a, b); }).length;
		bits.push("chain: " + holes + " holes" + (expired ? " (" + expired + " expired left out)" : ""));
		return bits.join(" · ");
	}

	/** Push the route to the ticked characters as waypoints, in order (one character's calls one after another). */
	function push() {
		var route = state.route; if (!route) { return; }
		var jobs;
		if (route.fleet) {
			jobs = fleetJobs(route, state.rtbPicks);
			if (!jobs.length) { status("Tick at least one pilot to send their way home to", true); return; }
			status("Setting waypoints home for " + jobs.length + (jobs.length === 1 ? " pilot" : " pilots") + "…");
		} else {
			var wps = waypoints(route);
			var chars = pushTargets();
			if (!wps.length) { return; }
			if (!chars.length) { status("Tick at least one character to send the route to", true); return; }
			jobs = chars.map(function(c) { return { c: c, wps: wps }; });
			status("Setting " + wps.length + " waypoints for " + chars.length + (chars.length === 1 ? " character" : " characters") + "…");
		}
		var results = jobs.map(function(job) {
			var c = job.c;
			return job.wps.reduce(function(p, id, i) {
				return p.then(function() {
					return new Promise(function(resolve, reject) { tripwire.esi.setDestination(id, c.characterID, i === 0).done(resolve).fail(function(xhr) { reject(xhr && xhr.status); }); });
				});
			}, Promise.resolve()).then(function() { return { c: c, ok: true }; }, function(code) { return { c: c, ok: false, code: code }; });
		});
		Promise.all(results).then(function(rs) {
			var ok = rs.filter(function(r) { return r.ok; }).map(function(r) { return r.c.characterName; });
			var bad = rs.filter(function(r) { return !r.ok; }).map(function(r) { return r.c.characterName + (r.code ? " (" + r.code + ")" : ""); });
			status(ok.length ? "Waypoints set for " + ok.join(", ") : "");
			if (ok.length && typeof Notify !== "undefined") { Notify.trigger("Route set for " + ok.join(", "), "green", 5000); }
			if (bad.length && typeof Notify !== "undefined") { Notify.trigger("Waypoints failed for " + bad.join(", ") + ". Are they logged in?", "red", 10000); }
		});
	}

	function init() {
		var $w = $("#routeWidget");
		if (!$w.length) { return; }
		var $ship = $w.find(".route-ship");
		Object.keys(SHIPS).forEach(function(k) { $ship.append($("<option></option>").val(k).text(SHIPS[k].label)); });
		var p = prefs();
		$ship.val(p.ship || "cruiser");
		if (p.safety) { $w.find(".route-safety").val(p.safety); }
		if (p.security) { $w.find(".route-sec").val(p.security); }
		try { var saved = localStorage.getItem(CARGO_KEY); if (saved) { $w.find(".route-cargo-paste").val(saved); } } catch (e) { /* private mode */ }
		refreshFromPlaceholder();
		refreshExit();
		loadEveScout().then(refreshExit);
		setInterval(function() { refreshFromPlaceholder(); refreshExit(); if (!$w.find(".route-push-row :focus").length) { refreshPushRow(); } }, 5000);

		$w.on("change", "select", function() {
			savePrefs();
			refreshExit();
			if (state.route) { replan(); }
		});
		$w.on("click", ".route-plan", function(e) { e.preventDefault(); planTo(); });
		$w.on("change", ".route-from", refreshExit);
		$w.on("keydown", ".route-to, .route-from", function(e) { if (e.key === "Enter") { e.preventDefault(); planTo(); } });
		$w.on("click", ".route-rtb", function(e) { e.preventDefault(); rtb(); });
		$w.on("click", ".route-sell", function(e) { e.preventDefault(); sell(); });
		$w.on("click", ".route-cargo-toggle", function(e) { e.preventDefault(); $w.find(".route-cargo").toggleClass("hidden"); });
		$w.on("paste", ".route-cargo-paste", function() { setTimeout(sell, 0); });
		$w.on("click", ".route-push", function(e) { e.preventDefault(); push(); });
		$w.on("change", ".route-recipient-check", function() {
			setPick(this.getAttribute("data-characterid"), this.checked);
			var n = $w.find(".route-recipient-check:checked").length;
			$w.find(".route-push").text("Set waypoints (" + n + ")").prop("disabled", !n);
		});
		// RTB picks live for the session only, so a new RTB never sends anyone by default.
		$w.on("change", ".route-rtb-check", function() {
			state.rtbPicks[this.getAttribute("data-characterid")] = this.checked;
			refreshPushRow();
		});
		$w.on("click", ".route-rtb-online, .route-rtb-all, .route-rtb-none", function(e) {
			e.preventDefault();
			var pick = $(this).hasClass("route-rtb-online") ? "online" : ($(this).hasClass("route-rtb-all") ? "all" : "none");
			$w.find(".route-rtb-check").each(function() {
				var id = this.getAttribute("data-characterid");
				this.checked = pickRule(pick, id);
				state.rtbPicks[id] = this.checked;
			});
			refreshPushRow();
		});
		$w.on("click", ".route-pick", function(e) {
			e.preventDefault();
			var pick = this.getAttribute("data-pick");
			$w.find(".route-recipient-check").each(function() {
				var id = this.getAttribute("data-characterid");
				this.checked = pickRule(pick, id);
				setPick(id, this.checked);
			});
			refreshPushRow();
		});
		$w.on("click", ".route-sys", function() { var id = this.getAttribute("data-systemid"); if (id && tripwire.systemChange) { tripwire.systemChange(id); } });
		$w.on("click", ".route-reload", function(e) {
			e.preventDefault();
			state.scanAt = {}; state.activityAt = 0; state.eveScoutAt = 0;
			if (state.route) { replan(); }
			else { loadActivity(true); }
		});
	}

	/** Plan the last route again with the current settings and data. */
	function replan() {
		var r = state.route; if (!r) { return; }
		if (r.fleet) { rtb(); return; }	// pilots may have moved: read their locations again
		var stops = r.legs.map(function(l) { return l.stop; });
		run(r.title, r.start, stops, r.extra);
	}

	if (typeof $ === "function" && $.fn && typeof document !== "undefined") { $(init); }

	return {
		init: init, replan: replan,
		// exposed for tests
		SHIPS: SHIPS, gateGraph: gateGraph, maskEdges: maskEdges, holeExpired: holeExpired, expiresAt: expiresAt, eveScoutEdges: eveScoutEdges, buildGraph: buildGraph,
		danger: danger, jumpCost: jumpCost, cheapest: cheapest, planStops: planStops, chooseHub: chooseHub, hubProblem: hubProblem, hubProblemText: hubProblemText, reachesKspace: reachesKspace,
		waypoints: waypoints, recipients: recipients, pickRule: pickRule, homeSystems: homeSystems, planFleet: planFleet, fleetJobs: fleetJobs, explain: explain, scanCandidates: scanCandidates, findSystem: findSystem, securityBand: securityBand, gateCams: gateCams
	};
})();
