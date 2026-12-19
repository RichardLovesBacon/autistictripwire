const assert = require('assert');
const { include } = require('./helpers/helpers');
include('public/js/combine');
include('app/js/systemAnalysis');
include('app/js/guidance_profiles');
include('app/js/route-planner');

const rp = routePlanner;
const id = (name) => { const r = rp.findSystem(name); if (!r) { throw new Error('no system ' + name); } return r; };
const names = (path) => path.map((s) => appData.systems[s].name);
const gates = () => rp.gateGraph(appData.map.shortest);
const quiet = () => ({ score: 0, reasons: [], level: 'none' });
const base = (o) => Object.assign({ ship: 'cruiser', safety: 'balanced', security: 'any', danger: quiet }, o || {});

// A hole from Jita straight to a J-space system, and on from there to Amarr.
const J = 31000100;  // a C-class wormhole system
function holes(extra) {
	return [
		Object.assign({ from: id('Jita'), to: J, sig: 'ABC-123', type: 'B274', jump: 375e6, life: 'stable', mass: 'stable', source: 'chain' }, extra),
		Object.assign({ from: J, to: id('Amarr'), sig: 'DEF-456', type: 'K162', jump: 375e6, life: 'stable', mass: 'stable', source: 'chain' }, extra),
	];
}

describe('Route planner', () => {
	it('finds systems by name, exact or a unique prefix', () => {
		assert.strictEqual(rp.findSystem('jita'), 30000142);
		assert.strictEqual(rp.findSystem(' Amarr '), 30002187);
		assert.strictEqual(rp.findSystem('Ueda'), 30002768);
		assert.strictEqual(rp.findSystem('A'), null);
		assert.strictEqual(rp.findSystem('Nowhere-at-all'), null);
	});

	it('bands security, with Pochven and Zarzakh as null', () => {
		assert.strictEqual(rp.securityBand(id('Jita')), 'high');
		assert.strictEqual(rp.securityBand(id('Turnur')), 'low');
		assert.strictEqual(rp.securityBand(id('Niarja')), 'null');
		assert.strictEqual(rp.securityBand(id('Zarzakh')), 'null');
		assert.strictEqual(rp.securityBand(31000005), 'wormhole');
	});

	it('routes by gate alone', () => {
		const r = rp.cheapest(rp.buildGraph(gates(), []), id('Jita'), [id('Perimeter')], base());
		assert.deepStrictEqual(names(r.path), ['Jita', 'Perimeter']);
		assert.deepStrictEqual(r.edges, [null]);
	});

	it('uses chain wormholes as shortcuts', () => {
		const r = rp.cheapest(rp.buildGraph(gates(), holes()), id('Jita'), [id('Amarr')], base());
		assert.deepStrictEqual(r.path, [id('Jita'), J, id('Amarr')]);
		assert.strictEqual(r.edges[0].sig, 'ABC-123');
	});

	it('leaves out holes the ship is too big for, and all holes for gates only', () => {
		const g = rp.buildGraph(gates(), holes({ jump: 62e6 }));
		assert.strictEqual(rp.cheapest(g, id('Jita'), [id('Amarr')], base({ ship: 'battleship' })).path.length > 3, true);
		assert.deepStrictEqual(rp.cheapest(g, id('Jita'), [id('Amarr')], base({ ship: 'cruiser' })).path.length, 3);
		assert.strictEqual(rp.cheapest(rp.buildGraph(gates(), holes()), id('Jita'), [id('Amarr')], base({ ship: 'gates' })).path.length > 3, true);
	});

	it('charges extra for EOL and crit holes', () => {
		const ok = rp.jumpCost(id('Jita'), J, holes()[0], base());
		const eol = rp.jumpCost(id('Jita'), J, holes({ life: 'critical' })[0], base());
		const crit = rp.jumpCost(id('Jita'), J, holes({ mass: 'critical' })[0], base());
		assert.ok(eol > ok && crit > eol);
	});

	it('steers round a dangerous system when there is another way', () => {
		const g = rp.buildGraph(gates(), []);
		const plain = rp.cheapest(g, id('Jita'), [id('Urlen')], base());
		assert.deepStrictEqual(names(plain.path), ['Jita', 'Perimeter', 'Urlen']);
		const data = { scan: { [id('Perimeter')]: { verdict: 'gatecamp', score: 8, label: 'Gate camp' } } };
		const safe = rp.cheapest(g, id('Jita'), [id('Urlen')], base({ safety: 'safest', danger: (s) => rp.danger(s, data) }));
		assert.ok(safe.path.indexOf(id('Perimeter')) < 0, 'went round Perimeter: ' + names(safe.path).join(' '));
		const fast = rp.cheapest(g, id('Jita'), [id('Urlen')], base({ safety: 'fastest', danger: (s) => rp.danger(s, data) }));
		assert.deepStrictEqual(names(fast.path), ['Jita', 'Perimeter', 'Urlen']);
	});

	it('scores danger from ESI kills, zKillboard and scout intel', () => {
		const s = id('Uedama');
		assert.strictEqual(rp.danger(s, {}).level, 'none');
		const esi = rp.danger(s, { activity: { [s]: [2, 0] } });
		assert.strictEqual(esi.score, 1.2);
		assert.strictEqual(esi.level, 'low');
		const camp = rp.danger(s, { activity: { [s]: [4, 2] }, scan: { [s]: { verdict: 'gatecamp', score: 8, label: 'Gate camp: 4 kills' } } });
		assert.strictEqual(camp.level, 'high');
		assert.strictEqual(camp.reasons.length, 2);
		// zKillboard saw nothing recent: the ESI hour counts half
		assert.strictEqual(rp.danger(s, { activity: { [s]: [2, 0] }, scan: { [s]: { verdict: 'quiet', score: 0 } } }).score, 0.6);
		assert.strictEqual(rp.danger(s, { intel: { [s]: 'danger' } }).score, 8);
		// low and null count for something on their own
		assert.strictEqual(rp.danger(id('Turnur'), {}).score, 1.5);
		assert.strictEqual(rp.danger(id('Niarja'), {}).level, 'medium');
	});

	it('keeps to highsec when asked', () => {
		const g = rp.buildGraph(gates(), []);
		const r = rp.cheapest(g, id('Jita'), [id('Amarr')], base({ security: 'high-only' }));
		assert.ok(r.path.every((s) => rp.securityBand(s) === 'high'), names(r.path).join(' '));
	});

	it('plans multi-stop routes in the cheapest order, with the hub last', () => {
		const g = rp.buildGraph(gates(), []);
		const stops = [
			{ label: 'Hub', targets: [id('Jita')], last: true },
			{ label: 'Far', targets: [id('Amarr')] },
			{ label: 'Near', targets: [id('Perimeter')] },
		];
		const r = rp.planStops(g, id('Urlen'), stops, base());
		assert.deepStrictEqual(r.legs.map((l) => l.stop.label), ['Near', 'Far', 'Hub']);
		assert.strictEqual(r.legs[0].path[0], id('Urlen'));
		assert.strictEqual(r.legs[1].path[0], id('Perimeter'));
	});

	it('routes blue and red loot to the nearest buyer', () => {
		const g = rp.buildGraph(gates(), []);
		const blue = rp.cheapest(g, id('Jita'), guidance_profiles.blueLootSystems.map((x) => x + 30000000), base());
		assert.ok(guidance_profiles.blueLootSystems.indexOf(blue.path[blue.path.length - 1] - 30000000) >= 0);
	});

	it('picks the hub that pays most, unless a near-equal one is closer', () => {
		const hubs = [
			{ key: 'jita', name: 'Jita 4-4', buy: 100e6, systemID: 1 },
			{ key: 'amarr', name: 'Amarr', buy: 98.5e6, systemID: 2 },
			{ key: 'rens', name: 'Rens', buy: 60e6, systemID: 3 },
		];
		assert.strictEqual(rp.chooseHub(hubs, { 1: 20, 2: 5, 3: 1 }).key, 'amarr');
		assert.strictEqual(rp.chooseHub(hubs, { 1: 20, 2: 5, 3: 1 }, 0.01).key, 'jita');
		assert.strictEqual(rp.chooseHub(hubs, { 1: null, 2: null, 3: 4 }).key, 'rens');
		assert.strictEqual(rp.chooseHub(hubs, {}), null);
	});

	it('says why no hub can take the market goods', () => {
		const hubs = [{ key: 'jita', buy: 100, systemID: 1 }, { key: 'amarr', buy: 0, systemID: 2 }];
		assert.strictEqual(rp.hubProblem(hubs, { 1: 5, 2: 3 }), null);
		assert.strictEqual(rp.hubProblem(hubs, { 1: null, 2: null }), 'no-route');
		assert.strictEqual(rp.hubProblem(hubs, { 1: null, 2: 3 }), 'unreachable-buyers');
		assert.strictEqual(rp.hubProblem(hubs.map((h) => Object.assign({}, h, { buy: 0 })), { 1: 5, 2: 3 }), 'no-buyers');
		assert.strictEqual(rp.hubProblem([], {}), null);
	});

	it('knows when a wormhole start has no way out to k-space', () => {
		assert.strictEqual(rp.reachesKspace(rp.buildGraph(gates(), []), id('Jita'), base()), true);
		assert.strictEqual(rp.reachesKspace(rp.buildGraph(gates(), holes()), J, base()), true);
		assert.strictEqual(rp.reachesKspace(rp.buildGraph(gates(), []), J, base()), false);
		assert.strictEqual(rp.reachesKspace(rp.buildGraph(gates(), holes({ jump: 5e6 })), J, base()), false);
		assert.strictEqual(rp.reachesKspace(rp.buildGraph(gates(), holes({ jump: 5e6 })), J, base({ ship: 'frigate' })), true);
	});

	it('suggests a smaller ship when a hole on the way to the hub is too small', () => {
		const graph = rp.buildGraph(gates(), holes({ jump: 5e6 }));
		const hubs = [{ key: 'jita', buy: 100, systemID: id('Jita') }];
		const text = rp.hubProblemText('no-route', graph, J, base(), hubs);
		assert.ok(/Set Ship to Frigate/.test(text), text);
		assert.strictEqual(rp.hubProblemText('no-buyers', graph, J, base(), hubs), 'No trade hub has buy orders for the market goods');
		const cut = rp.hubProblemText('no-route', rp.buildGraph(gates(), []), J, base(), hubs);
		assert.ok(/on the chain map/.test(cut), cut);
	});

	it('turns a route into k-space waypoints, ending at the station', () => {
		const route = { legs: [
			{ stop: { label: 'a' }, path: [id('Urlen'), J, id('Perimeter')] },
			{ stop: { label: 'Hub', stations: { 30000142: 60003760 } }, path: [id('Perimeter'), id('Jita')] },
		] };
		assert.deepStrictEqual(rp.waypoints(route), [id('Perimeter'), 60003760]);
	});

	// Every gap between waypoints must be the one shortest gate path, all highsec,
	// or EVE's autopilot could fly another way.
	const uniquePath = (from, to) => {
		const g = gates(), dist = { [from]: 0 }, ways = { [from]: 1 }, prev = { [from]: null }, q = [from];
		for (let i = 0; i < q.length; i++) for (const v of g[q[i]] || []) {
			if (dist[v] === undefined) { dist[v] = dist[q[i]] + 1; ways[v] = ways[q[i]]; prev[v] = q[i]; q.push(v); }
			else if (dist[v] === dist[q[i]] + 1) { ways[v] += ways[q[i]]; }
		}
		if (ways[to] !== 1) { return null; }
		const path = []; for (let u = to; u !== null; u = prev[u]) { path.unshift(u); }
		return path;
	};
	const sec = (s) => +appData.systems[s].security;

	it('sets only the waypoints the autopilot needs on a highsec route', () => {
		const r = rp.cheapest(rp.buildGraph(gates(), []), id('Jita'), [id('Dodixie')], base());
		const route = { legs: [Object.assign({ stop: { label: 'Dodixie' } }, r)] };
		const wps = rp.waypoints(route);
		assert.ok(wps.length < r.path.length - 1, wps.length + ' waypoints for ' + (r.path.length - 1) + ' jumps');
		assert.strictEqual(wps[wps.length - 1], id('Dodixie'));
		let at = 0;
		wps.forEach((w) => {
			const k = r.path.indexOf(w, at + 1);
			assert.ok(k > at, 'waypoint on the route');
			const seg = r.path.slice(at, k + 1);
			const free = seg.slice(1).every((s) => sec(s) >= 0.45);
			if (k - at > 1) { assert.ok(free, 'a skipped stretch stays in highsec'); assert.deepStrictEqual(uniquePath(seg[0], w), seg); }
			at = k;
		});
	});

	it('makes every lowsec system on the route a waypoint', () => {
		const r = rp.cheapest(rp.buildGraph(gates(), []), id('Jita'), [id('Tama')], base({ safety: 'fastest' }));
		const wps = rp.waypoints({ legs: [Object.assign({ stop: { label: 'Tama' } }, r)] });
		r.path.slice(1).filter((s) => sec(s) < 0.45).forEach((s) => assert.ok(wps.includes(s), appData.systems[s].name + ' is a waypoint'));
	});

	it('uses the stop station partway along the route, and the hole entrance', () => {
		const route = { legs: [
			{ stop: { label: 'Red loot', stations: { [id('Perimeter')]: 60009999 } }, path: [id('Jita'), id('Perimeter')], edges: [null] },
			{ stop: { label: 'Out' }, path: [id('Perimeter'), J, id('Amarr')], edges: [{ sig: 'ABC' }, { sig: 'DEF' }] },
		] };
		assert.deepStrictEqual(rp.waypoints(route), [60009999, id('Amarr')]);
		const same = { legs: [{ stop: { label: 'Hub', stations: { 30000142: 60003760 } }, path: [id('Jita')], edges: [] }] };
		assert.deepStrictEqual(rp.waypoints(same), [60003760]);
	});

	it('quick picks: online, all, none', () => {
		const saved = tripwire.esi;
		tripwire.esi = { characters: { 1: { online: true }, 2: { online: false }, 3: {} } };
		assert.deepStrictEqual([1, 2, 3].map((c) => rp.pickRule('online', c)), [true, false, false]);
		assert.deepStrictEqual([1, 2, 3].map((c) => rp.pickRule('all', c)), [true, true, true]);
		assert.deepStrictEqual([1, 2, 3].map((c) => rp.pickRule('none', c)), [false, false, false]);
		tripwire.esi = saved;
	});

	it('reads mask wormholes and EVE-Scout links as two-way edges', () => {
		const sigs = { 1: { systemID: '30000142', signatureID: 'abc', name: 'home' }, 2: { systemID: String(J), signatureID: 'xyz' } };
		const e = rp.maskEdges({ 9: { id: 9, initialID: 1, secondaryID: 2, type: 'B274', life: 'stable', mass: 'destab' } }, sigs);
		assert.strictEqual(e.length, 2);
		assert.deepStrictEqual([e[0].from, e[0].to, e[0].sig, e[0].mass], [30000142, J, 'abc', 'destab']);
		assert.deepStrictEqual([e[1].from, e[1].to, e[1].sig], [J, 30000142, 'xyz']);
		const es = rp.eveScoutEdges([{ id: '81', out_system_id: 30002086, in_system_id: 30005320, out_signature: 'LQO-745', in_signature: 'XCJ-915', wh_type: 'N944', max_ship_size: 'capital', remaining_hours: 2, signature_type: 'wormhole' }]);
		assert.strictEqual(es.length, 2);
		assert.deepStrictEqual([es[0].from, es[0].to, es[0].sig, es[0].life], [30002086, 30005320, 'LQO-745', 'critical']);
		assert.ok(es[0].jump >= 375e6);
	});

	it('leaves expired holes and stale EVE-Scout links out of routes', () => {
		const now = Date.parse('2026-12-19T12:00:00Z');
		const hole = { 9: { id: 9, initialID: 1, secondaryID: 2, type: 'B274', life: 'stable', mass: 'stable' } };
		const sig = (id, sys, lifeLeft, lifeLength) => ({ id, systemID: String(sys), signatureID: 'S' + id, lifeLeft, lifeLength });
		// both sides past their life: gone
		assert.strictEqual(rp.maskEdges(hole, { 1: sig(1, 30000142, '2026-12-19 11:00:00', 86400), 2: sig(2, J, '2026-12-19 11:30:00', 86400) }, now).length, 0);
		// one side re-scanned later: still there
		assert.strictEqual(rp.maskEdges(hole, { 1: sig(1, 30000142, '2026-12-19 11:00:00', 86400), 2: sig(2, J, '2026-12-19 13:00:00', 86400) }, now).length, 2);
		// a side that never expires (life length 0) keeps it
		assert.strictEqual(rp.maskEdges(hole, { 1: sig(1, 30000142, '2026-12-19 11:00:00', 86400), 2: sig(2, J, '2026-12-19 11:00:00', '0') }, now).length, 2);
		// lifeLeft is UTC: 11:59:59 UTC has passed at 12:00 UTC whatever the local time zone
		assert.strictEqual(rp.holeExpired(sig(1, 1, '2026-12-19 11:59:59', 60), sig(2, 2, '2026-12-19 11:59:59', 60), now), true);
		assert.strictEqual(rp.holeExpired(sig(1, 1, '2026-12-19 12:00:01', 60), sig(2, 2, '2026-12-19 12:00:01', 60), now), false);
		assert.strictEqual(rp.expiresAt({}), Infinity);
		const link = { id: '81', out_system_id: 30002086, in_system_id: 30005320, wh_type: 'N944', max_ship_size: 'capital', remaining_hours: 2, signature_type: 'wormhole' };
		assert.strictEqual(rp.eveScoutEdges([Object.assign({ expires_at: '2026-12-19T11:00:00.000Z' }, link)], now).length, 0);
		assert.strictEqual(rp.eveScoutEdges([Object.assign({ expires_at: '2026-12-19T15:00:00.000Z' }, link)], now).length, 2);
	});

	it('says why: the fastest route it avoided, and whether Thera helped', () => {
		const saved = global.tripwire;
		global.tripwire = { client: { wormholes: {}, signatures: {} } };
		const g = rp.buildGraph(gates(), []);
		const data = { scan: { [id('Perimeter')]: { verdict: 'gatecamp', score: 8, label: 'Gate camp' } } };
		const o = base({ safety: 'safest', danger: (s) => rp.danger(s, data) });
		const stops = [{ label: 'x', targets: [id('Urlen')] }];
		const r = rp.planStops(g, id('Jita'), stops, o);
		const why = rp.explain(g, id('Jita'), stops, o, r);
		assert.ok(/fastest route is 2j through Perimeter/.test(why[0]), why[0]);
		const calm = rp.planStops(g, id('Jita'), [{ label: 'x', targets: [id('Perimeter')] }], base({ safety: 'safest' }));
		assert.ok(/Same as the fastest route/.test(rp.explain(g, id('Jita'), [{ label: 'x', targets: [id('Perimeter')] }], base({ safety: 'safest' }), calm)[0]));
		global.tripwire = saved;
	});

	it('lists the hottest unscanned systems on a route', () => {
		const route = { legs: [{ path: [1, 2, 3, 4] }] };
		assert.deepStrictEqual(rp.scanCandidates(route, { 2: [1, 0], 3: [5, 2], 4: [2, 0] }, { 4: true }, 12), [3, 2]);
	});

	it('lists who gets the route: tracked characters ticked unless unticked', () => {
		const saved = global.tripwire;
		global.tripwire = { esi: { characters: { 11: { characterID: 11, characterName: 'Zed' }, 22: { characterID: 22, characterName: 'Amy' }, 33: { characterID: 33, characterName: 'Bob' } } } };
		global.tracking = { isGrouped: (c) => c != 33 };
		const list = rp.recipients({ 22: false });
		assert.deepStrictEqual(list.map((r) => [r.character.characterName, r.tracked, r.ticked]), [['Amy', true, false], ['Zed', true, true], ['Bob', false, false]]);
		assert.deepStrictEqual(rp.recipients({ 33: true }).filter((r) => r.ticked).map((r) => r.character.characterID), [22, 11, 33]);
		delete global.tracking;
		global.tripwire = saved;
	});

	it('reads RTB home from the chain tab: one system, several, or none', () => {
		assert.deepStrictEqual(rp.homeSystems({ systemID: String(J), name: 'Home' }), [J]);
		assert.deepStrictEqual(rp.homeSystems({ systemID: '30000142,' + J, name: 'Two' }), [30000142, J]);
		assert.deepStrictEqual(rp.homeSystems({ systemID: 0, name: 'All' }), []);
		assert.deepStrictEqual(rp.homeSystems(null), []);
	});

	it('plans RTB per pilot: through the chain hole, already home, or no way for the ship', () => {
		const pilots = [
			{ characterID: 1, characterName: 'Out', systemID: String(id('Perimeter')) },
			{ characterID: 2, characterName: 'In', systemID: String(J) },
		];
		const fleet = rp.planFleet(rp.buildGraph(gates(), holes()), pilots, [J], base());
		assert.strictEqual(fleet[1].home, true);
		assert.strictEqual(fleet[1].route, null);
		const out = fleet[0].route.legs[0];
		assert.deepStrictEqual(names(out.path), ['Perimeter', 'Jita', names([J])[0]]);
		assert.strictEqual(out.edges[1].sig, 'ABC-123');
		// Waypoints stop at the k-space side of the hole; the hop is shown, not set.
		assert.deepStrictEqual(rp.fleetJobs({ fleet: fleet }, null).map((j) => [j.c.characterID, j.wps]), [[1, [id('Jita')]]]);
		assert.deepStrictEqual(rp.fleetJobs({ fleet: fleet }, { 1: false }), []);
		assert.deepStrictEqual(rp.fleetJobs({ fleet: fleet }, {}), [], 'nobody is sent anything until ticked');
		assert.deepStrictEqual(rp.fleetJobs({ fleet: fleet }, { 1: true, 2: true }).map((j) => j.c.characterID), [1]);

		const small = rp.planFleet(rp.buildGraph(gates(), holes({ jump: 5e6 })), pilots.slice(0, 1), [J], base());
		assert.strictEqual(small[0].route, null);
		assert.strictEqual(small[0].hint, 'frigate');
	});

	it('names the gate-cam systems on a route, once each, in order', () => {
		assert.deepStrictEqual(rp.gateCams([id('Jita'), id('Sivala'), id('Uedama'), id('Sivala'), id('Amarr')]), ['Sivala', 'Uedama']);
		assert.deepStrictEqual(rp.gateCams([id('Jita'), id('Perimeter')]), []);
		assert.deepStrictEqual(rp.gateCams(null), []);
	});
});
