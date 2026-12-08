const assert = require('assert');
const { include } = require('./helpers/helpers');

tripwire = global.tripwire || {};
include('app/js/fleet');
const fl = tripwire.fleet;

const snap = {
	fleetID: '1', bossName: 'Boss',
	wings: [
		{ id: 10, name: 'Main', squads: [{ id: 100, name: 'DPS' }, { id: 101, name: 'Logi' }] },
		{ id: 11, name: 'Tackle', squads: [] },
	],
	members: [
		{ characterID: 1, name: 'Boss', role: 'fleet_commander', wingID: null, squadID: null, systemID: 30000142, shipName: 'Vindicator' },
		{ characterID: 2, name: 'Wingy', role: 'wing_commander', wingID: 10, squadID: null, systemID: 30000142 },
		{ characterID: 3, name: 'Squiddy', role: 'squad_commander', wingID: 10, squadID: 101, systemID: 31000005, stationID: 60003760 },
		{ characterID: 4, name: 'Alpha', role: 'squad_member', wingID: 10, squadID: 100, systemID: 31000005, shipName: 'Kronos' },
		{ characterID: 5, name: 'Lost', role: 'squad_member', wingID: 99, squadID: 999, systemID: null },
	],
};

describe('Fleet panel', () => {
	it('leaves offline characters out of the status lines', () => {
		const chars = [{ characterID: 1, status: 'boss' }, { characterID: 2, status: 'not_in_fleet' }, { characterID: 3, status: 'member' }, { characterID: 4, status: 'token' }];
		const esi = { 1: { online: true }, 2: { online: false }, 3: {}, 4: { online: false } };
		const r = fl.onlineChars(chars, esi);
		assert.deepStrictEqual(r.shown.map(c => c.characterID), [1, 3]);
		assert.strictEqual(r.hidden, 2);
		assert.deepStrictEqual(fl.onlineChars(chars, null).shown.length, 4);
		assert.deepStrictEqual(fl.onlineChars(null, esi), { shown: [], hidden: 0 });
	});

	it('places members in their wings and squads', () => {
		const l = fl.layout(snap);
		assert.strictEqual(l.commander.name, 'Boss');
		assert.strictEqual(l.wings.length, 2);
		assert.strictEqual(l.wings[0].commander.name, 'Wingy');
		assert.strictEqual(l.wings[0].squads[1].commander.name, 'Squiddy');
		assert.deepStrictEqual(l.wings[0].squads[0].members.map(m => m.name), ['Alpha']);
		assert.deepStrictEqual(l.loose.map(m => m.name), ['Lost']);
		assert.deepStrictEqual(fl.layout(null), { commander: null, wings: [], loose: [] });
	});

	it('counts fleet members per system for the chain map', () => {
		const s = fl.bySystem([snap]);
		assert.deepStrictEqual(Object.keys(s).sort(), ['30000142', '31000005']);
		assert.deepStrictEqual(s[31000005].map(p => p.name), ['Alpha', 'Squiddy']);
		assert.strictEqual(s[31000005][1].docked, true);
		assert.strictEqual(s[30000142][0].boss, 'Boss');
		assert.deepStrictEqual(fl.bySystem(undefined), {});
	});

	it('counts pilots, wings and squads in a template', () => {
		const t = {
			commander: { name: 'A' },
			wings: [
				{ commander: { name: 'B' }, squads: [{ commander: null, members: [{ name: 'C' }, { name: 'D' }] }, { members: [] }] },
				{ squads: [] },
			],
		};
		assert.deepStrictEqual(fl.stats(t), { pilots: 4, wings: 2, squads: 2 });
		assert.deepStrictEqual(fl.stats(fl.emptyTemplate()), { pilots: 0, wings: 1, squads: 1 });
		assert.deepStrictEqual(Object.keys(fl.pilotNames(t)).sort(), ['a', 'b', 'c', 'd']);
	});

	it('offers tracked characters and fleet members not yet in the template', () => {
		const t = { commander: { name: 'boss' }, wings: [] };
		const chars = { 7: { characterName: 'Scout Alt' }, 1: { characterName: 'Boss' } };
		const p = fl.pool(t, chars, [snap]);
		assert.deepStrictEqual(p.map(x => x.name), ['Alpha', 'Lost', 'Scout Alt', 'Squiddy', 'Wingy']);
		assert.strictEqual(p.find(x => x.name === 'Scout Alt').characterID, 7);
		assert.strictEqual(p.find(x => x.name === 'Alpha').characterID, 4);
	});

	it('labels roles and ages', () => {
		assert.strictEqual(fl.roleLabel('wing_commander'), 'Wing commander');
		assert.strictEqual(fl.roleLabel('squad_member'), 'Member');
		assert.strictEqual(fl.roleLabel('new_role'), 'new role');
		assert.strictEqual(fl.ago(12), '12s ago');
		assert.strictEqual(fl.ago(150), '3m ago');
		assert.strictEqual(fl.ago(7300), '2h ago');
	});
});

describe('Fleet composition and doctrine', () => {
	const fleet = {
		fleetID: '9', templateID: 1,
		wings: [{ id: 10, name: 'Main', squads: [{ id: 100, name: 'DPS' }, { id: 101, name: 'Logi' }] }],
		members: [
			{ characterID: 1, name: 'Boss', role: 'fleet_commander', shipName: 'Damnation', shipRole: 'links' },
			{ characterID: 2, name: 'Alpha', role: 'squad_member', wingID: 10, squadID: 100, shipName: 'Kronos', shipRole: 'dps' },
			{ characterID: 3, name: 'Bravo', role: 'squad_member', wingID: 10, squadID: 100, shipName: 'Kronos', shipRole: 'dps' },
			{ characterID: 4, name: 'Healer', role: 'squad_member', wingID: 10, squadID: 100, shipName: 'Guardian', shipRole: 'logi' },
			{ characterID: 5, name: 'Rando', role: 'squad_member', wingID: 10, squadID: 101, shipName: 'Capsule', shipRole: 'pod' },
			{ characterID: 6, name: 'Mystery', role: 'squad_member', wingID: 10, squadID: 101, shipRole: 'unknown' },
		],
	};
	const t = {
		id: 1, name: 'Armor', ships: ['Damnation', 'Kronos'], commander: { name: 'Boss', characterID: 1 },
		wings: [{ name: 'Main', commander: null, squads: [
			{ name: 'DPS', ships: [], members: [{ name: 'alpha' }, { name: 'Bravo', characterID: 3 }] },
			{ name: 'Logi', ships: ['Guardian'], members: [{ name: 'Healer' }, { name: 'Late Guy' }] },
		] }],
	};

	it('counts roles and hulls', () => {
		const c = fl.composition(fleet);
		assert.deepStrictEqual(c.roles.map(r => r.label + ' ' + r.count), ['DPS 2', 'Logi 1', 'Links 1', 'Pods 1', 'Other 1']);
		assert.deepStrictEqual(c.hulls[0], { name: 'Kronos', role: 'dps', count: 2 });
		assert.ok(c.hulls.some(h => h.name === 'Unknown ship'));
		assert.deepStrictEqual(fl.composition(null), { roles: [], hulls: [] });
	});

	it('lists template slots with the ships each may fly', () => {
		const s = fl.slots(t);
		assert.strictEqual(s.length, 5);
		assert.deepStrictEqual(s[0].ships, ['Damnation', 'Kronos']);
		assert.deepStrictEqual(s.find(x => x.name === 'Healer').ships, ['Guardian']);
		assert.strictEqual(s.find(x => x.name === 'Healer').ownShips, true);
		assert.strictEqual(s.find(x => x.name === 'alpha').ownShips, false);
	});

	it('flags off-doctrine ships, pilots out of place, extras and missing pilots', () => {
		const d = fl.doctrine(fleet, t);
		assert.strictEqual(d.members[1], undefined, 'boss on doctrine and in place');
		assert.strictEqual(d.members[2], undefined, 'name match is case-insensitive');
		assert.deepStrictEqual(d.members[4].map(f => f.kind), ['misplaced'], 'logi pilot sitting in DPS: ship checked against their template squad, so only out of place');
		assert.strictEqual(d.members[4][0].text, 'Template has them as Main / Logi');
		assert.deepStrictEqual(d.members[5].map(f => f.kind), ['off', 'extra'], 'a pod is off doctrine; Rando is not in the template');
		assert.deepStrictEqual(d.members[6].map(f => f.kind), ['extra'], 'no ship: no ship check');
		assert.strictEqual(d.members[5][0].text, 'Capsule is off doctrine: Damnation, Kronos');
		assert.strictEqual(d.off, 1);
		assert.strictEqual(d.misplaced, 1);
		assert.deepStrictEqual(d.extra, ['Rando', 'Mystery']);
		assert.deepStrictEqual(d.missing, ['Late Guy']);
	});

	it('names the squad when its own list applies', () => {
		const f2 = { wings: fleet.wings, members: [{ characterID: 4, name: 'Healer', role: 'squad_member', wingID: 10, squadID: 101, shipName: 'Kronos' }] };
		const d = fl.doctrine(f2, t);
		assert.strictEqual(d.members[4][0].text, 'Kronos is off doctrine for Logi: Guardian');
		assert.deepStrictEqual(fl.doctrine(f2, null), { members: {}, off: 0, misplaced: 0, extra: [], missing: [] });
	});

	it('does not check ships when the template lists none', () => {
		const bare = JSON.parse(JSON.stringify(t));
		bare.ships = [];
		bare.wings[0].squads[1].ships = [];
		assert.strictEqual(fl.doctrine(fleet, bare).off, 0);
	});

	it('finds only the fleets this user is boss of', () => {
		const d = {
			characters: [{ characterID: 1, status: 'boss' }, { characterID: 2, status: 'member' }, { characterID: 3, status: 'not_in_fleet' }],
			fleets: [{ fleetID: 'a', bossID: 1, members: [] }, { fleetID: 'b', bossID: 99, members: [] }, { fleetID: 'c', bossID: 2, members: [] }],
		};
		assert.deepStrictEqual(fl.ownFleets(d).map((f) => f.fleetID), ['a']);
		assert.deepStrictEqual(fl.ownFleets({ fleets: d.fleets }), []);
		assert.deepStrictEqual(fl.ownFleets(null), []);
	});

	it('offers only your own fleet\'s members in the template editor', () => {
		const own = [{ fleetID: 'a', bossID: 1, members: [{ characterID: 10, name: 'Mine' }] }];
		assert.deepStrictEqual(fl.pool({}, { 1: { characterName: 'Boss' } }, own).map((p) => p.name), ['Boss', 'Mine']);
	});
});
