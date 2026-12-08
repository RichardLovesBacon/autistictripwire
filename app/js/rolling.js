// Wormhole rolling: how much mass is left on a connection, badges on the chain
// map, and a plan for the pilots in the fleet you're boss of to close a hole
// without leaving anyone on the wrong side.
//
// Jumps are logged by the server whenever a tracked character moves between
// the two systems of a mapped wormhole (the jumpHistory trigger), with the
// character's ship and its prop / higgs flags. ESI shows the ship but not its
// modules, so "jumping hot" and "Higgs fitted" are set by hand per character
// on the Tracking cards. Mass is in kg throughout (1kt = 1e6 kg).
tripwire.rolling = (function() {
	"use strict";
	var POLL_MS = 20 * 1000;
	var PROP_SUBCAP = 50e6, PROP_CAP = 500e6, CAPITAL = 500e6;
	var VARIANCE = 0.1;            // total mass is the nominal mass ±10%
	var MAX_SHIPS_PER_WAVE = 7;    // brute force limit
	var summary = {};              // wormholeID -> {used, jumps, unknown}
	var timer = null;

	// --- Pure helpers (unit tested) ---

	function esc(s) { return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) { return "&#" + c.charCodeAt(0) + ";"; }); }

	/**
	 * Mass of one jump: a prop mod adds its mass (propMass, from the fit read
	 * from ESI, else 50kt for a 100MN or 500kt for a capital's), a Higgs
	 * Anchor doubles the lot
	 */
	function jumpMass(shipMass, prop, higgs, propMass) {
		var add = propMass > 0 ? propMass : (shipMass > CAPITAL ? PROP_CAP : PROP_SUBCAP);
		var m = shipMass + (prop ? add : 0);
		return higgs ? m * 2 : m;
	}

	/** The flags part of a logged ship type ("Megathron|hp50000" or just "hp"): p is followed by the prop mod's mass in tonnes when known */
	function parseFlags(text) {
		text = String(text || "");
		var f = text.indexOf("|") >= 0 ? text.split("|", 2)[1] : text;
		var pm = /p(\d+)/.exec(f);
		return { prop: f.indexOf("p") >= 0, higgs: f.indexOf("h") >= 0, propMass: pm ? parseInt(pm[1], 10) * 1000 : null };
	}

	/** Sum recorded jumps per wormhole. rows: [wormholeID, shipTypeID, flags]; masses: appData.mass */
	function summarise(rows, masses) {
		var out = {};
		(rows || []).forEach(function(r) {
			var id = r[0], s = out[id] || (out[id] = { used: 0, jumps: 0, unknown: 0 });
			var ship = masses && masses[r[1]];
			s.jumps++;
			if (!ship) { s.unknown++; return; }
			var f = parseFlags(r[2]);
			s.used += jumpMass(parseFloat(ship.mass), f.prop, f.higgs, f.propMass);
		});
		return out;
	}

	/**
	 * Remaining mass from the nominal mass, the recorded mass and the stage
	 * set on the hole. Show Info stages: stable = more than 50% left,
	 * destab = 10-50% left, critical = under 10% left.
	 * Returns {min, max} remaining, the total range, and conflict when the
	 * records can't match the stage (some jumps weren't logged): the range then
	 * comes from the stage alone.
	 */
	function estimate(capacity, used, stage) {
		used = used || 0;
		var lo = capacity * (1 - VARIANCE), hi = capacity * (1 + VARIANCE);
		var tLo = lo, tHi = hi;
		if (stage === "stable") { tLo = Math.max(tLo, 2 * used); }
		else if (stage === "destab") { tLo = Math.max(tLo, used / 0.9); tHi = Math.min(tHi, 2 * used); }
		else if (stage === "critical") { tHi = Math.min(tHi, used / 0.9); }

		if (tLo <= tHi && tHi - used > 0) {
			return { min: Math.max(tLo - used, 0), max: tHi - used, totalMin: tLo, totalMax: tHi, conflict: false };
		}
		// Records and stage disagree: trust the stage on the nominal mass
		var r = stage === "critical" ? { min: 0, max: 0.1 * hi } :
			stage === "destab" ? { min: 0.1 * lo, max: 0.5 * hi } :
			stage === "stable" ? { min: 0.5 * lo, max: hi } :
			{ min: 0, max: 0.1 * hi };	// no stage, but more logged than the hole can take
		return { min: r.min, max: r.max, totalMin: lo, totalMax: hi, conflict: true };
	}

	var STAGES = ["stable", "destab", "critical"];

	/** The stage the records say the hole must have reached (sure) and might have reached (maybe) */
	function impliedStage(capacity, used) {
		var lo = capacity * (1 - VARIANCE), hi = capacity * (1 + VARIANCE);
		var stageAt = function(total) { var left = (total - used) / total; return left < 0.1 ? "critical" : left <= 0.5 ? "destab" : "stable"; };
		return { sure: stageAt(hi), maybe: stageAt(lo) };
	}

	function stageRank(s) { return Math.max(0, STAGES.indexOf(s)); }

	/**
	 * Plan jumps to close a hole with every pilot ending on the home side.
	 * opts: {min, max} remaining, jumpLimit, allowHot, ships: [{id, name, ship,
	 * mass, higgs, side: "home"|"far"}].
	 * Safety rule: within a wave every jump but the last must be sure not to
	 * close the hole (running total below the smallest remaining), and the last
	 * one is always a pilot going home. A hole that closes as you jump lets
	 * that ship through, so the only pilot who can be cut off is one still out.
	 */
	function plan(opts) {
		var rmin = opts.min, rmax = opts.max, limit = opts.jumpLimit || Infinity;
		var allowHot = opts.allowHot !== false;
		var res = { waves: [], closes: false, stuck: null, warnings: [] };
		var fits = function(m) { return m <= limit; };
		var modes = function(s) {
			var out = [];
			var c = jumpMass(s.mass, false, s.higgs), h = jumpMass(s.mass, true, s.higgs, s.propMass);
			if (fits(c)) { out.push({ hot: false, mass: c }); }
			if (allowHot && s.canHot !== false && fits(h)) { out.push({ hot: true, mass: h }); }
			return out;
		};
		var ships = (opts.ships || []).filter(function(s) { return s.mass > 0; });
		ships.forEach(function(s) { if (!modes(s).length) { res.warnings.push(s.name + "'s " + s.ship + " is too heavy for this hole."); } });
		ships = ships.filter(function(s) { return modes(s).length; });

		var step = function(s, dir, m, before) {
			var after = before + m.mass;
			return { id: s.id, name: s.name, ship: s.ship, dir: dir, hot: m.hot, mass: m.mass,
				risk: after >= rmax ? "closes" : after >= rmin ? "may-close" : "safe" };
		};
		var finishWave = function(steps) {
			var total = steps.reduce(function(a, s) { return a + s.mass; }, 0);
			var wave = { steps: steps, total: total, outcome: total >= rmax ? "closes" : total >= rmin ? "may-close" : "open" };
			res.waves.push(wave);
			rmin = Math.max(rmin - total, 0); rmax = rmax - total;
			wave.after = { min: rmin, max: rmax };
			return wave;
		};

		// Wave 0: pilots on the far side come home first, lightest first
		var far = ships.filter(function(s) { return s.side === "far"; }).sort(function(a, b) { return modes(a)[0].mass - modes(b)[0].mass; });
		if (far.length) {
			var steps = [], sum = 0;
			far.forEach(function(s, i) {
				var m = modes(s)[0], st = step(s, "home", m, sum);
				sum += m.mass;
				if (st.risk !== "safe" && i < far.length - 1) {
					res.warnings.push("The hole could close as " + s.name + " jumps home, cutting off " +
						far.slice(i + 1).map(function(x) { return x.name; }).join(", ") + ". Bring the heaviest pilot home last.");
				}
				steps.push(st);
			});
			var w0 = finishWave(steps);
			w0.homecoming = true;
			if (w0.outcome !== "open") { res.closes = w0.outcome === "closes" ? "sure" : "maybe"; return res; }
		}

		var home = ships.filter(function(s) { return s.side === "home" || s.side === "far"; })
			.sort(function(a, b) { return jumpMass(b.mass, false, b.higgs) - jumpMass(a.mass, false, a.higgs); })
			.slice(0, MAX_SHIPS_PER_WAVE);
		if (!home.length) { res.stuck = "No pilots at the hole to roll it."; return res; }

		for (var wi = 0; wi < 12; wi++) {
			var best = bestWave(home, modes, rmin, rmax);
			if (!best) {
				res.stuck = "Every possible jump out could close the hole and leave a pilot outside. Check the hole's stage in game, set it on the signature, or bring a lighter ship.";
				return res;
			}
			var steps = [], sum = 0;
			best.others.forEach(function(o) { steps.push(step(o.s, "out", o.out, sum)); sum += o.out.mass; });
			steps.push(step(best.f, "out", best.fOut, sum)); sum += best.fOut.mass;
			best.others.forEach(function(o) { steps.push(step(o.s, "home", o.back, sum)); sum += o.back.mass; });
			steps.push(step(best.f, "home", best.fBack, sum));
			var w = finishWave(steps);
			if (w.outcome !== "open") { res.closes = w.outcome === "closes" ? "sure" : "maybe"; return res; }
		}
		res.stuck = "More than 12 waves needed: bring heavier ships.";
		return res;
	}

	/** The best single wave: one pilot jumps home last, everything before it is sure not to close the hole */
	function bestWave(ships, modes, rmin, rmax) {
		var best = null;
		var better = function(c) {
			if (!best) { return true; }
			var cClose = c.total >= rmax, bClose = best.total >= rmax;
			if (cClose !== bClose) { return cClose; }
			if (cClose) { return c.jumps < best.jumps || (c.jumps === best.jumps && c.total > best.total); }
			return c.total > best.total || (c.total === best.total && c.jumps < best.jumps);
		};
		ships.forEach(function(f, fi) {
			var fModes = modes(f), fBack = fModes[fModes.length - 1];	// heaviest jump home
			var others = ships.filter(function(_, i) { return i !== fi; });
			fModes.forEach(function(fOut) {
				if (fOut.mass >= rmin) { return; }
				// every other pilot: stay, or out and back in any mix of cold / hot
				var search = function(i, chosen, sum) {
					if (sum + fOut.mass >= rmin) { return; }
					if (i === others.length) {
						var c = { f: f, fOut: fOut, fBack: fBack, others: chosen.slice(), total: sum + fOut.mass + fBack.mass, jumps: 2 + chosen.length * 2 };
						if (better(c)) { best = c; }
						return;
					}
					search(i + 1, chosen, sum);
					var om = modes(others[i]);
					om.forEach(function(out) {
						om.forEach(function(back) {
							chosen.push({ s: others[i], out: out, back: back });
							search(i + 1, chosen, sum + out.mass + back.mass);
							chosen.pop();
						});
					});
				};
				search(0, [], 0);
			});
		});
		return best;
	}

	function kt(kg) { return Math.round(kg / 1e6).toLocaleString() + "kt"; }
	function range(r) { return r.min === r.max ? kt(r.min) : kt(r.min) + "–" + kt(Math.max(r.max, 0)); }

	// --- Wormhole data ---

	/** A mapped wormhole's two systems and its type (inferred from the systems if not set) */
	function connection(wormholeID) {
		var wh = tripwire.client && tripwire.client.wormholes && tripwire.client.wormholes[wormholeID];
		if (!wh) { return null; }
		var a = tripwire.client.signatures[wh.initialID], b = tripwire.client.signatures[wh.secondaryID];
		if (!a || !b) { return null; }
		var known = wh.type && tripwire.wormholes[wh.type] && tripwire.wormholes[wh.type].mass ? tripwire.wormholes[wh.type] : null;
		var type = known || Object.assign({}, wormholeAnalysis.likelyWormhole(a.systemID, b.systemID));
		return { wormhole: wh, a: a.systemID, b: b.systemID, type: type, inferred: !known };
	}

	function fetchSummary() {
		clearTimeout(timer);
		if (document.hidden) { timer = setTimeout(fetchSummary, POLL_MS); return; }
		$.ajax({ url: "mass.php", type: "POST", data: { mode: "summary" }, dataType: "JSON" })
			.done(function(data) {
				var next = summarise(data && data.jumps, appData.mass);
				if (JSON.stringify(next) !== JSON.stringify(summary)) { summary = next; renderMap(); }
			})
			.always(function() { timer = setTimeout(fetchSummary, POLL_MS); });
	}

	// --- Fitted prop mod and Higgs, from ESI assets (fit_api.php, fit.inc.php) ---

	var FIT_POLL_MS = 5 * 60 * 1000;
	var fits = {};          // characterID -> {status, shipID, prop: {name, mass}, higgs, readAt, message}
	var fitScope = null;    // false once the server says the assets scope is off
	var fitTimer = null, fitSoon = null;

	/** The fit read for a character's current ship, or null */
	function fitFor(characterID) {
		var f = fits[characterID], ch = tripwire.esi && tripwire.esi.characters && tripwire.esi.characters[characterID];
		return f && f.status === "ok" && ch && String(ch.shipID) === String(f.shipID) ? f : null;
	}

	/** The fit status line for a character: {text, tip}, or null */
	function fitNote(characterID) {
		var f = fits[characterID], ok = fitFor(characterID);
		if (ok) {
			var time = ok.readAt ? new Date(ok.readAt * 1000).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" }) : "?";
			return { text: (ok.prop ? ok.prop.name : "No prop mod") + (ok.higgs ? " + Higgs" : "") + " (" + time + ")",
				tip: "Fit read from ESI assets at " + time + ". ESI can be up to an hour behind a refit." };
		}
		if (!f) { return null; }
		if (f.status === "no_scope") { return { text: "Re-add for fit detection", tip: f.message }; }
		if (f.status === "not_found") { return { text: "Fit not in ESI yet", tip: f.message }; }
		if (f.status === "error") { return { text: "Fit not read", tip: f.message }; }
		return null;
	}

	function fetchFits() {
		clearTimeout(fitTimer); clearTimeout(fitSoon);
		if (fitScope === false) { return; }
		var ships = {}, chars = tripwire.esi && tripwire.esi.characters || {};
		Object.keys(chars).forEach(function(id) { if (chars[id].shipID) { ships[id] = String(chars[id].shipID); } });
		if (!Object.keys(ships).length) { fitTimer = setTimeout(fetchFits, FIT_POLL_MS); return; }
		$.ajax({ url: "fit_api.php", type: "POST", data: JSON.stringify({ ships: ships }), contentType: "application/json", dataType: "JSON" })
			.done(function(d) {
				if (!d) { return; }
				fitScope = !!d.scopeEnabled;
				if (!fitScope) { return; }
				fits = d.characters || {};
				Object.keys(chars).forEach(function(id) { tracking.applyFit(id, fitFor(id), fitNote(id)); });
				refreshDialog();
			})
			.always(function() { if (fitScope !== false) { fitTimer = setTimeout(fetchFits, FIT_POLL_MS); } });
	}

	/** A character changed ship: read fits again shortly */
	function shipChanged() {
		if (fitScope === false) { return; }
		clearTimeout(fitSoon);
		fitSoon = setTimeout(fetchFits, 5000);
	}

	// --- Chain map badges ---

	function renderMap() {
		if (!tripwire.nodeStatus) { return; }
		var LEVEL = { critical: "danger", destab: "warn", stable: "muted" };
		var items = [];
		Object.keys(summary).forEach(function(id) {
			var s = summary[id], c = connection(id);
			if (!c || !c.type.mass || !s.used) { return; }
			var e = estimate(c.type.mass, s.used, c.wormhole.mass);
			var implied = impliedStage(c.type.mass, s.used);
			var pct = Math.round(100 * s.used / c.type.mass);
			var cls = stageRank(implied.sure) > stageRank(c.wormhole.mass) ? implied.sure : c.wormhole.mass;
			var tip = "Recorded " + kt(s.used) + " of ~" + kt(c.type.mass) + (c.inferred ? " (inferred type)" : "") +
				" in " + s.jumps + " jump" + (s.jumps === 1 ? "" : "s") + "<br>Remaining about " + range(e) +
				(stageRank(implied.sure) > stageRank(c.wormhole.mass) ? "<br><b>Should be " + implied.sure + " by now</b>: check Show Info" : "") +
				"<br>Right click the system: Mass for the rolling plan";
			// Only once it matters: past half, or the hole is (or should be) destab/critical.
			// Lower figures stay in the Mass dialog rather than crowding the map.
			if (pct < 50 && cls === "stable") { return; }
			items.push({ sigid: id, level: LEVEL[cls] || "muted", label: "\u21C5" + pct + "%", tooltip: tip });
		});
		tripwire.nodeStatus.set("mass", items);
	}

	// --- Mass dialog: estimate and rolling plan ---

	var dialogState = { wormholeID: null, home: null, allowHot: true, excluded: {} };

	/**
	 * Who can roll: the members of the fleets this user is boss of (fleet
	 * members are logged in), once each. A member who is one of the user's own
	 * linked characters uses its live location and ship from tracking, so its
	 * Higgs / jumping-hot flags and fit apply; anyone else comes from the
	 * fleet roster, with the fitting status their owner shares on the mask
	 * (gear) when they have Tripwire open there.
	 * [{id, name, shipTypeID, shipName, systemID, stationID, own, gear}]
	 */
	function fleetRollers(fleets, chars) {
		var seen = {}, out = [];
		chars = chars || {};
		(fleets || []).forEach(function(f) {
			(f.members || []).forEach(function(m) {
				var id = String(m.characterID);
				if (!id || seen[id]) { return; }
				seen[id] = true;
				var ch = chars[id];
				out.push(ch ? { id: id, name: ch.characterName || m.name, shipTypeID: ch.shipTypeID || m.shipTypeID, shipName: ch.shipTypeName || m.shipName,
					systemID: ch.systemID || m.systemID, stationID: ch.stationID || null, own: true, gear: null } :
					{ id: id, name: m.name, shipTypeID: m.shipTypeID, shipName: m.shipName, systemID: m.systemID, stationID: m.stationID || null, own: false, gear: m.gear || null });
			});
		});
		return out.sort(function(a, b) { return String(a.name).localeCompare(String(b.name)); });
	}

	function rollers() {
		var mine = tripwire.fleet && tripwire.fleet.mine ? tripwire.fleet.mine() : [];
		return fleetRollers(mine, tripwire.esi && tripwire.esi.characters || {});
	}

	/**
	 * How a fleet member on another account is planned, from the fitting status
	 * shared on the mask: their Tracking card's Higgs flag, the prop mod's mass
	 * and whether they have one (from their fit read). Without any, no Higgs
	 * and a prop mod are assumed. {higgs, prop, propMass, canHot, fit: {text, tip}|null, shared}
	 */
	function sharedGear(g) {
		if (!g) { return { higgs: false, prop: false, propMass: null, canHot: true, fit: null, shared: false }; }
		var f = g.fit && g.fit.status === "ok" ? g.fit : null;
		var time = f && f.readAt ? new Date(f.readAt * 1000).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" }) : null;
		var parts = [];
		if (f) { parts.push((f.prop ? f.prop.name : "No prop mod") + (f.higgs ? " + Higgs" : "") + (time ? " (" + time + ")" : "")); }
		else { parts.push((g.higgs ? "Higgs" : "No Higgs") + (g.hot ? ", jumping hot" : "")); }
		return { higgs: !!g.higgs, prop: !!g.hot, propMass: f && f.prop ? f.prop.mass : g.propMass, canHot: f ? !!f.prop : true,
			fit: { text: parts.join(""), tip: f ? "Fit read from their ESI assets" + (time ? " at " + time : "") + ", shared on this mask by their Tripwire" :
				"From their Tracking card, shared on this mask by their Tripwire (no fit read for this ship)" }, shared: true };
	}

	function pilots(c) {
		return rollers().map(function(r) {
			var ship = appData.mass[r.shipTypeID];
			var side = r.systemID == dialogState.home ? "home" : (r.systemID == c.a || r.systemID == c.b) ? "far" : "away";
			var base = { id: r.id, name: r.name, own: r.own, ship: ship ? ship.typeName : (r.shipName || "?"),
				mass: ship ? parseFloat(ship.mass) : 0, side: side, docked: !!r.stationID, included: !dialogState.excluded[r.id] };
			if (r.own) {
				var mo = tracking.massOptions(r.id), fit = fitFor(r.id);
				return Object.assign(base, { higgs: mo.higgs, prop: mo.prop, propMass: fit && fit.prop ? fit.prop.mass : null,
					canHot: fit ? !!fit.prop : true, fit: fitNote(r.id), shared: false });
			}
			var g = sharedGear(r.gear);
			return Object.assign(base, { higgs: g.higgs, prop: g.prop, propMass: g.propMass, canHot: g.canHot, fit: g.fit, shared: g.shared });
		});
	}

	/** Why the pilot list is empty: no fleet of yours to roll with. */
	function noRollersText() {
		var st = tripwire.fleet && tripwire.fleet.state ? tripwire.fleet.state() : { loaded: false, scopes: false };
		if (!st.loaded) { return "Reading your fleet…"; }
		if (!st.scopes) { return "Rolling uses the pilots in the fleet you're boss of, and fleet scopes are off (see the Fleet panel)."; }
		return "Rolling uses the pilots in the fleet you're boss of. Form a fleet in game with a tracked character as boss, and its members show here.";
	}

	function refreshDialog() {
		if (typeof document === "undefined" || !dialogState.wormholeID || !$("#dialog-mass").is(":visible")) { return; }
		renderPlanner(dialogState.used, dialogState.wormholeID);
	}

	/** Called by the mass dialog once it has the jump list */
	function renderPlanner(used, wormholeID) {
		var c = connection(wormholeID);
		var box = document.getElementById("rolling-planner");
		if (!box) { return; }
		if (!c || !c.type.mass) { box.innerHTML = "<p class='tp-status'>Set the hole type on the signature to plan a roll.</p>"; return; }
		if (dialogState.wormholeID !== wormholeID) {
			dialogState = { wormholeID: wormholeID, home: null, allowHot: dialogState.allowHot, excluded: {} };
		}
		dialogState.used = used;
		if (!dialogState.home) {
			// home: the side with more of your fleet on it, else the first side
			var na = 0, nb = 0;
			rollers().forEach(function(r) { if (r.systemID == c.a) { na++; } else if (r.systemID == c.b) { nb++; } });
			dialogState.home = nb > na ? c.b : c.a;
		}
		var far = dialogState.home == c.a ? c.b : c.a;
		var sysName = function(id) { return tripwire.systems[id] ? tripwire.systems[id].name : id; };

		var e = estimate(c.type.mass, used, c.wormhole.mass);
		var implied = impliedStage(c.type.mass, used);
		var html = "<p><b>Remaining: about " + range(e) + "</b> (hole marked <span class='" + esc(c.wormhole.mass) + "'>" + esc(c.wormhole.mass) + "</span>" +
			(c.type.jump ? ", ships up to " + kt(c.type.jump) : "") + ")</p>";
		if (stageRank(implied.sure) > stageRank(c.wormhole.mass)) {
			html += "<p class='rolling-warn'>The recorded mass says this hole is " + implied.sure + " by now. Check Show Info in game and set the stage: <a href='#' class='rolling-set-stage' data-stage='" + implied.sure + "'>set " + implied.sure + "</a></p>";
		} else if (e.conflict) {
			html += "<p class='rolling-warn'>The recorded jumps don't fit the hole's stage, so some jumps weren't logged. This estimate uses the stage only.</p>";
		} else if (stageRank(implied.maybe) > stageRank(c.wormhole.mass)) {
			html += "<p class='tp-status'>It may have gone " + implied.maybe + ". Setting the stage from Show Info narrows the estimate.</p>";
		}

		html += "<h4>Rolling plan</h4><p>Home side: <select id='rolling-home'>" +
			[c.a, c.b].map(function(id) { return "<option value='" + id + "'" + (id == dialogState.home ? " selected" : "") + ">" + esc(sysName(id)) + "</option>"; }).join("") +
			"</select> <label><input type='checkbox' id='rolling-hot'" + (dialogState.allowHot ? " checked" : "") + "> Allow hot jumps</label></p>";

		var ps = pilots(c);
		html += "<table id='rolling-pilots'><thead><tr><th></th><th>Pilot</th><th>Ship</th><th>Cold / hot</th><th>Where</th></tr></thead><tbody>";
		if (!ps.length) { html += "<tr><td colspan='5'>" + esc(noRollersText()) + "</td></tr>"; }
		ps.forEach(function(p) {
			var where = p.side === "home" ? "Home side" : p.side === "far" ? "Far side (" + esc(sysName(far)) + ")" : "Not at the hole";
			html += "<tr class='rolling-" + p.side + "'><td><input type='checkbox' class='rolling-include' data-id='" + esc(p.id) + "'" +
				(p.included && p.side !== "away" ? " checked" : "") + (p.side === "away" ? " disabled" : "") + "></td><td>" + esc(p.name) +
				(p.own ? "" : p.shared ? " <span class='tp-muted' data-tooltip='On another account: fitting status shared on this mask by their Tripwire'>shared</span>" :
					" <span class='tp-muted' data-tooltip='On another account without Tripwire open on this mask: Higgs and fit are unknown, so the plan assumes no Higgs and a prop mod'>fleet</span>") + "</td><td>" + esc(p.ship) +
				(p.higgs ? " <i data-icon='anchor' class='active' data-tooltip='Higgs Anchor'></i>" : "") +
				(p.fit ? "<br><span class='rolling-fit' data-tooltip='" + esc(p.fit.tip) + "'>" + esc(p.fit.text) + "</span>" : "") + "</td><td>" +
				(p.mass ? kt(jumpMass(p.mass, false, p.higgs)) + " / " + (p.canHot ? kt(jumpMass(p.mass, true, p.higgs, p.propMass)) : "no prop") : "?") +
				"</td><td>" + where + (p.docked ? " (docked)" : "") + "</td></tr>";
		});
		html += "</tbody></table>";

		var result = plan({ min: e.min, max: e.max, jumpLimit: c.type.jump, allowHot: dialogState.allowHot,
			ships: ps.filter(function(p) { return p.included && p.side !== "away"; }) });
		html += renderPlan(result, sysName(far), sysName(dialogState.home));
		box.innerHTML = html;
		if (typeof Tooltips !== "undefined") { Tooltips.attach($(box).find("[data-tooltip]")); }
	}

	function renderPlan(r, farName, homeName) {
		var html = "";
		r.warnings.forEach(function(w) { html += "<p class='rolling-warn'>" + esc(w) + "</p>"; });
		if (!r.waves.length && r.stuck) { return html + "<p class='rolling-warn'>" + esc(r.stuck) + "</p>"; }
		html += "<ol class='rolling-plan'>";
		r.waves.forEach(function(w, wi) {
			html += "<li><b>" + (w.homecoming ? "Bring everyone home" : "Wave " + (r.waves[0].homecoming ? wi : wi + 1)) + "</b> (" + kt(w.total) + ")<ul>";
			w.steps.forEach(function(s) {
				var risk = s.risk === "closes" ? " <b class='critical'>closes the hole</b>" : s.risk === "may-close" ? " <b class='destab'>may close the hole</b>" : "";
				html += "<li>" + esc(s.name) + " (" + esc(s.ship) + ") jumps " + (s.dir === "out" ? "out to " + esc(farName) : "home to " + esc(homeName)) +
					" <span class='" + (s.hot ? "rolling-hot'>hot" : "rolling-cold'>cold") + "</span>, " + kt(s.mass) + risk + "</li>";
			});
			html += "</ul>";
			if (w.outcome === "open") { html += "<span class='tp-status'>Leaves about " + range(w.after) + ".</span>"; }
			else if (w.outcome === "may-close") { html += "<span class='tp-status'>If the hole is still open after this, set its stage from Show Info and this plan updates.</span>"; }
			html += "</li>";
		});
		html += "</ol>";
		if (r.stuck) { html += "<p class='rolling-warn'>" + esc(r.stuck) + "</p>"; }
		if (r.waves.length > 1) { html += "<p class='tp-status'>Polarization: a pilot can jump out again 5 minutes after their last jump out.</p>"; }
		return html;
	}

	if (typeof document !== "undefined" && typeof $ === "function" && $.fn) {
		$(document).on("change", "#rolling-home", function() { dialogState.home = this.value; refreshDialog(); });
		$(document).on("change", "#rolling-hot", function() { dialogState.allowHot = this.checked; refreshDialog(); });
		$(document).on("change", ".rolling-include", function() { dialogState.excluded[this.dataset.id] = !this.checked; refreshDialog(); });
		$(document).on("click", ".rolling-set-stage", function(e) {
			e.preventDefault();
			var c = connection(dialogState.wormholeID);
			if (!c) { return; }
			var stage = this.dataset.stage;
			var built = tripwire.signaturePayload.changeWormhole(c.wormhole.id, { mass: stage });
			if (!built) { return; }
			var systemID = viewingSystemID;
			tripwire.refresh("refresh", built.payload, function(data) {
				if (data.resultSet && data.resultSet[0].result == true) {
					tripwire.signaturePayload.recordUndo(systemID, "update", built.undo);
				}
				c.wormhole.mass = stage; refreshDialog(); renderMap();
			});
		});
		$(function() { setTimeout(fetchSummary, 3000); setTimeout(fetchFits, 6000); });
	}

	return {
		jumpMass: jumpMass, parseFlags: parseFlags, summarise: summarise, estimate: estimate,
		impliedStage: impliedStage, plan: plan, fleetRollers: fleetRollers, sharedGear: sharedGear,
		renderMap: renderMap, renderPlanner: renderPlanner, refreshDialog: refreshDialog,
		refresh: fetchSummary, fitFor: fitFor, fitNote: fitNote, fetchFits: fetchFits, shipChanged: shipChanged
	};
})();
