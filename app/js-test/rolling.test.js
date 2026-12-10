const assert = require('assert');
const { include } = require('./helpers/helpers');

tripwire = global.tripwire || {};
include('app/js/rolling');
const r = tripwire.rolling;
const kt = 1e6, Gt = 1e9;

describe('Wormhole rolling', () => {
	it('works out jump mass with prop mods and higgs', () => {
		assert.strictEqual(r.jumpMass(100 * kt, false, false), 100 * kt);
		assert.strictEqual(r.jumpMass(100 * kt, true, false), 150 * kt);
		assert.strictEqual(r.jumpMass(100 * kt, true, true), 300 * kt);
		assert.strictEqual(r.jumpMass(1200 * kt, true, false), 1700 * kt);	// capital: 500MN
		assert.strictEqual(r.jumpMass(100 * kt, true, false, 5 * kt), 105 * kt);	// fitted 10MN AB read from ESI
		assert.strictEqual(r.jumpMass(100 * kt, false, true, 5 * kt), 200 * kt);
		assert.deepStrictEqual(r.parseFlags('Megathron|hp'), { prop: true, higgs: true, propMass: null });
		assert.deepStrictEqual(r.parseFlags('p'), { prop: true, higgs: false, propMass: null });
		assert.deepStrictEqual(r.parseFlags('hp50000'), { prop: true, higgs: true, propMass: 50 * kt });
		assert.deepStrictEqual(r.parseFlags('Megathron|p500'), { prop: true, higgs: false, propMass: 0.5 * kt });
		assert.deepStrictEqual(r.parseFlags(''), { prop: false, higgs: false, propMass: null });
	});

	it('sums recorded jumps per wormhole', () => {
		const masses = { 641: { typeName: 'Megathron', mass: 100 * kt } };
		const s = r.summarise([[7, 641, ''], [7, 641, 'p'], [7, 999, ''], [8, 641, 'hp']], masses);
		assert.deepStrictEqual(s[7], { used: 250 * kt, jumps: 3, unknown: 1 });
		assert.strictEqual(s[8].used, 300 * kt);
		assert.strictEqual(r.summarise([[9, 641, 'p5000']], masses)[9].used, 105 * kt);
	});

	it('estimates remaining mass from the records and the stage', () => {
		const fresh = r.estimate(2 * Gt, 0, 'stable');
		assert.strictEqual(Math.round(fresh.min / kt), 1800);
		assert.strictEqual(Math.round(fresh.max / kt), 2200);
		// 1.2Gt logged and destab: total between 1.8 and 2.2Gt
		const d = r.estimate(2 * Gt, 1.2 * Gt, 'destab');
		assert.strictEqual(Math.round(d.min / kt), 600);
		assert.strictEqual(Math.round(d.max / kt), 1000);
		assert.strictEqual(d.conflict, false);
		// 1.2Gt logged but still stable would need a total over 2.4Gt: the records are wrong
		const c = r.estimate(2 * Gt, 1.2 * Gt, 'stable');
		assert.strictEqual(c.conflict, true);
		// critical with nothing logged: stage only
		const k = r.estimate(2 * Gt, 0, 'critical');
		assert.strictEqual(k.conflict, true);
		assert.strictEqual(Math.round(k.max / kt), 220);
	});

	it('says which stage the records imply', () => {
		assert.deepStrictEqual(r.impliedStage(2 * Gt, 0), { sure: 'stable', maybe: 'stable' });
		assert.deepStrictEqual(r.impliedStage(2 * Gt, 1.2 * Gt), { sure: 'destab', maybe: 'destab' });
		assert.deepStrictEqual(r.impliedStage(2 * Gt, 0.95 * Gt), { sure: 'stable', maybe: 'destab' });
	});

	function check(result, min) {
		// every wave: all jumps but the last stay under the smallest remaining, and the last is a jump home
		result.waves.forEach(w => {
			const nonFinal = w.steps.slice(0, -1).reduce((a, s) => a + s.mass, 0);
			if (!w.homecoming) { assert.ok(nonFinal < min, 'wave risks stranding someone'); }
			assert.strictEqual(w.steps[w.steps.length - 1].dir, 'home');
			// every pilot that went out came back
			const out = w.steps.filter(s => s.dir === 'out').map(s => s.id).sort();
			const back = w.steps.filter(s => s.dir === 'home' && !w.homecoming).map(s => s.id).sort();
			assert.deepStrictEqual(out, back);
			min = Math.max(min - w.total, 0);
		});
	}

	it('plans a roll that closes a fresh 2Gt hole with two battleships and never strands anyone', () => {
		const e = r.estimate(2 * Gt, 0, 'stable');
		const ships = [
			{ id: 1, name: 'A', ship: 'Megathron', mass: 100 * kt, higgs: true, side: 'home' },
			{ id: 2, name: 'B', ship: 'Megathron', mass: 100 * kt, higgs: true, side: 'home' },
		];
		const p = r.plan({ min: e.min, max: e.max, jumpLimit: 375 * kt, ships });
		check(p, e.min);
		assert.ok(p.closes, 'plan should close the hole');
		assert.strictEqual(p.stuck, null);
	});

	it('closes a crit hole with one jump home when it is sure', () => {
		const p = r.plan({ min: 10 * kt, max: 40 * kt, jumpLimit: 375 * kt, ships: [
			{ id: 1, name: 'A', ship: 'Heron', mass: 1.2 * kt, higgs: false, side: 'home' },
			{ id: 2, name: 'B', ship: 'Megathron', mass: 100 * kt, higgs: false, side: 'home' },
		] });
		assert.strictEqual(p.closes, 'sure');
		const w = p.waves[0];
		// only the light ship can go out safely; out cold, home hot closes it for sure
		assert.deepStrictEqual(w.steps.map(s => s.name + ' ' + s.dir), ['A out', 'A home']);
		assert.strictEqual(w.steps[0].hot, false);
		assert.strictEqual(w.steps[1].hot, true);
		assert.strictEqual(w.steps[1].risk, 'closes');
	});

	it('brings far side pilots home first and warns when that could cut someone off', () => {
		const p = r.plan({ min: 50 * kt, max: 200 * kt, ships: [
			{ id: 1, name: 'A', ship: 'Megathron', mass: 100 * kt, side: 'far' },
			{ id: 2, name: 'B', ship: 'Heron', mass: 1 * kt, side: 'far' },
		] });
		assert.ok(p.waves[0].homecoming);
		assert.deepStrictEqual(p.waves[0].steps.map(s => s.name), ['B', 'A']);	// lightest first
		assert.strictEqual(p.warnings.length, 0);
		const bad = r.plan({ min: 50 * kt, max: 200 * kt, ships: [
			{ id: 1, name: 'A', ship: 'Megathron', mass: 100 * kt, side: 'far' },
			{ id: 2, name: 'B', ship: 'Megathron', mass: 100 * kt, side: 'far' },
		] });
		assert.strictEqual(bad.warnings.length, 1);
	});

	it('refuses ships over the jump limit and gets stuck when nothing can go out safely', () => {
		const p = r.plan({ min: 5 * kt, max: 300 * kt, jumpLimit: 62 * kt, ships: [
			{ id: 1, name: 'A', ship: 'Megathron', mass: 100 * kt, side: 'home' },
			{ id: 2, name: 'B', ship: 'Onyx', mass: 13 * kt, side: 'home' },
		] });
		assert.strictEqual(p.warnings.length, 1);
		assert.ok(p.stuck);
		assert.strictEqual(p.waves.length, 0);
	});

	it('only plans hot jumps for ships with a prop mod, using its mass', () => {
		const ships = [{ id: 1, name: 'A', ship: 'Megathron', mass: 100 * kt, side: 'home', canHot: false },
			{ id: 2, name: 'B', ship: 'Megathron', mass: 100 * kt, side: 'home', propMass: 5 * kt }];
		const p = r.plan({ min: 1800 * kt, max: 2200 * kt, jumpLimit: 375 * kt, ships });
		const steps = [].concat(...p.waves.map(w => w.steps));
		assert.ok(steps.every(s => s.id !== 1 || !s.hot), 'A has no prop mod');
		assert.ok(steps.filter(s => s.id === 2 && s.hot).every(s => s.mass === 105 * kt));
	});

	it('rolls with the members of your own fleets, once each, own characters from tracking', () => {
		const fleets = [
			{ members: [{ characterID: 1, name: 'Alt', shipTypeID: 11, shipName: 'Old', systemID: 5 }, { characterID: 2, name: 'Buddy', shipTypeID: 22, shipName: 'Onyx', systemID: 6, stationID: 7 }] },
			{ members: [{ characterID: 2, name: 'Buddy', shipTypeID: 22, shipName: 'Onyx', systemID: 6 }] },
		];
		const chars = { 1: { characterName: 'Alt', shipTypeID: 33, shipTypeName: 'Megathron', systemID: 8 }, 9: { characterName: 'Not in fleet', systemID: 8 } };
		assert.deepStrictEqual(r.fleetRollers(fleets, chars), [
			{ id: '1', name: 'Alt', shipTypeID: 33, shipName: 'Megathron', systemID: 8, stationID: null, own: true, gear: null },
			{ id: '2', name: 'Buddy', shipTypeID: 22, shipName: 'Onyx', systemID: 6, stationID: 7, own: false, gear: null },
		]);
		assert.deepStrictEqual(r.fleetRollers([], chars), []);
	});

	it('plans fleet members on other accounts from the fitting status shared on the mask', () => {
		const none = r.sharedGear(null);
		assert.deepStrictEqual([none.higgs, none.canHot, none.shared], [false, true, false]);
		const fit = r.sharedGear({ hot: true, higgs: true, propMass: 100000, online: true, fit: { status: 'ok', prop: { name: '100MN Afterburner II', mass: 50000000 }, higgs: 'Large Higgs Anchor I', readAt: null } });
		assert.deepStrictEqual([fit.higgs, fit.prop, fit.propMass, fit.canHot, fit.shared], [true, true, 50000000, true, true]);
		assert.ok(/100MN Afterburner II \+ Higgs/.test(fit.fit.text), fit.fit.text);
		const noProp = r.sharedGear({ hot: false, higgs: false, propMass: null, fit: { status: 'ok', prop: null, higgs: null } });
		assert.strictEqual(noProp.canHot, false, 'a fit with no prop mod cannot jump hot');
		const flagsOnly = r.sharedGear({ hot: true, higgs: true, propMass: 50000000, fit: null });
		assert.deepStrictEqual([flagsOnly.higgs, flagsOnly.propMass, flagsOnly.canHot], [true, 50000000, true]);
		const rollers = r.fleetRollers([{ members: [{ characterID: 5, name: 'Other', shipTypeID: 641, gear: { higgs: true } }] }], {});
		assert.deepStrictEqual(rollers[0].gear, { higgs: true });
	});

	it('shows each pass through the hole as its own wave: everyone out, then everyone home', () => {
		const p = { waves: [
			{ homecoming: true, outcome: 'open', total: 2, after: { min: 90, max: 190 }, steps: [{ id: 'c', name: 'C', dir: 'home', mass: 2, risk: 'safe' }] },
			{ outcome: 'may-close', total: 40, after: { min: 50, max: 150 }, steps: [
				{ id: 'a', name: 'A', dir: 'out', mass: 10, risk: 'safe' },
				{ id: 'b', name: 'B', dir: 'out', mass: 10, risk: 'safe' },
				{ id: 'a', name: 'A', dir: 'home', mass: 10, risk: 'safe' },
				{ id: 'b', name: 'B', dir: 'home', mass: 10, risk: 'may-close' },
			] },
		] };
		const ps = r.passes(p);
		assert.deepStrictEqual(ps.map(w => [w.n, w.dir, w.steps.map(s => s.name).join(''), w.total, w.outcome]),
			[[1, 'home', 'C', 2, 'open'], [2, 'out', 'AB', 20, 'open'], [3, 'home', 'AB', 20, 'may-close']]);
		assert.ok(ps[0].homecoming);
		assert.deepStrictEqual(ps[1].after, { min: 70, max: 170 }, 'remaining after the out pass');
		assert.deepStrictEqual(ps[2].after, { min: 50, max: 150 });
	});

	it('knows a ship\'s rolling role from its group, and the fleet comp', () => {
		assert.strictEqual(r.shipRole(894, null), 'threader');	// HIC, fit unknown
		assert.strictEqual(r.shipRole(894, 4), 'threader');
		assert.strictEqual(r.shipRole(894, 0), 'other', 'a HIC whose fit has no entanglers just rolls');
		assert.strictEqual(r.shipRole(27), 'battleship');
		assert.strictEqual(r.shipRole(900), 'battleship');	// Marauder
		assert.strictEqual(r.shipRole(28), 'hauler');	// Sigil
		assert.strictEqual(r.shipRole(380), 'hauler');	// Deep Space Transport
		assert.strictEqual(r.shipRole(26), 'other');
		assert.strictEqual(r.shipRole(undefined), 'other');
		const comp = (roles) => r.fleetComp(roles.map(role => ({ role })));
		assert.strictEqual(comp(['battleship', 'battleship', 'other', 'threader']).label, 'Battleship roll');
		assert.strictEqual(comp(['hauler', 'hauler', 'hauler', 'battleship']).label, 'Hauler fleet');
		assert.strictEqual(comp(['hauler', 'battleship']).label, 'Mixed roll');
		assert.strictEqual(comp(['threader']).label, 'Threader only');
		assert.strictEqual(comp(['battleship', 'threader']).threaders, 1);
		assert.strictEqual(r.fleetComp([]), null);
	});

	const hic = { id: 9, name: 'T', ship: 'Onyx', mass: 15.4 * kt, higgs: false, side: 'home', role: 'threader' };
	const bs = (id) => ({ id, name: 'BS' + id, ship: 'Megathron', mass: 100 * kt, higgs: false, side: 'home', role: 'battleship' });

	it('keeps the threader out of the waves until the hole is critical', () => {
		const p = r.plan({ min: 1800 * kt, max: 2200 * kt, totalMin: 1800 * kt, totalMax: 2200 * kt, jumpLimit: 375 * kt, ships: [bs(1), bs(2), bs(3), hic] });
		const steps = [].concat(...p.waves.slice(0, -1).map(w => w.steps));
		assert.ok(steps.every(s => s.id !== 9), 'no threader in the rolling waves');
		assert.strictEqual(p.notes.length, 1);
		assert.ok(/T \(Onyx\) is the threader/.test(p.notes[0]), p.notes[0]);
	});

	it('threads a critical hole: out with entanglers on, home with them off so it closes on the return', () => {
		const p = r.plan({ min: 0, max: 40 * kt, critical: true, totalMin: 1800 * kt, totalMax: 2200 * kt, jumpLimit: 375 * kt, ships: [bs(1), hic] });
		assert.strictEqual(p.closes, 'sure');
		assert.strictEqual(p.waves.length, 1);
		const [out, back] = p.waves[0].steps;
		assert.ok(p.waves[0].threading);
		assert.deepStrictEqual([out.name, out.dir, out.entangled, back.dir, back.entangled, back.hot], ['T', 'out', true, 'home', false, true]);
		assert.strictEqual(Math.round(out.mass / 1000), Math.round(15.4 * kt * 0.2 / 1000), 'a fifth of its mass');
		assert.strictEqual(back.mass, r.jumpMass(15.4 * kt, true, false));
		assert.strictEqual(back.risk, 'closes');
		const ps = r.passes(p);
		assert.deepStrictEqual(ps.map(w => w.dir), ['out', 'home']);
	});

	it('threads again while a critical hole stays open, and is stuck without rollers before crit', () => {
		const p = r.plan({ min: 100 * kt, max: 150 * kt, critical: true, ships: [hic] });
		assert.ok(p.waves.length >= 2 && p.waves.every(w => w.threading));
		assert.ok(p.closes);
		const early = r.plan({ min: 1000 * kt, max: 1500 * kt, totalMin: 1800 * kt, totalMax: 2200 * kt, ships: [hic] });
		assert.strictEqual(early.waves.length, 0);
		assert.ok(/Only the threader/.test(early.stuck), early.stuck);
	});

	it('switches to the threader once the rolling waves leave the hole surely critical', () => {
		// 380-400kt left of a 1800-2200kt hole: one battleship round leaves under 180kt, surely critical
		const p = r.plan({ min: 380 * kt, max: 400 * kt, totalMin: 1800 * kt, totalMax: 2200 * kt, jumpLimit: 375 * kt, ships: [bs(1), hic] });
		assert.ok(p.closes, JSON.stringify(p.stuck));
		assert.deepStrictEqual(p.waves.map(w => !!w.threading), [false, true, true], 'the threader finishes it');
	});
});
