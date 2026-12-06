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
