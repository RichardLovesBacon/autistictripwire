const assert = require('assert');
const { include } = require('./helpers/helpers');

tripwire = global.tripwire || {};
include('app/js/structures');
const st = tripwire.structures;

describe('Structures panel', () => {
	it('labels and rates structure states', () => {
		assert.strictEqual(st.stateLabel('armor_reinforce'), 'Armor reinforced');
		assert.strictEqual(st.stateLabel('shield_vulnerable'), 'Online');
		assert.strictEqual(st.stateLabel('some_new_state'), 'some new state');
		assert.strictEqual(st.stateLevel('hull_reinforce'), 'timer');
		assert.strictEqual(st.stateLevel('armor_vulnerable'), 'attack');
		assert.strictEqual(st.stateLevel('anchor_vulnerable'), 'warn');
		assert.strictEqual(st.stateLevel('shield_vulnerable'), '');
	});
	it('formats countdowns and EVE time', () => {
		assert.strictEqual(st.countdown(90061), '1d 01:01:01');
		assert.strictEqual(st.countdown(59), '00:00:59');
		assert.strictEqual(st.countdown(-60), '-00:01:00');
		assert.strictEqual(st.duration(40 * 86400 + 3 * 3600 + 59), '40d 3h');
		assert.strictEqual(st.duration(5 * 3600 + 12 * 60), '5h 12m');
		assert.strictEqual(st.duration(-5), '0m');
		assert.strictEqual(st.eveTime(Date.UTC(2026, 11, 3, 19, 5) / 1000), 'Dec 03 19:05');
	});
	it('rates fuel', () => {
		assert.strictEqual(st.fuelLevel(null, 0), '');
		assert.strictEqual(st.fuelLevel(2 * 86400, 0), 'bad');
		assert.strictEqual(st.fuelLevel(5 * 86400, 0), 'warn');
		assert.strictEqual(st.fuelLevel(30 * 86400, 0), 'ok');
	});
	it('merges timers from the structure list and notifications, soonest first', () => {
		const now = 1000000;
		const d = {
			structures: [
				{ structureID: '1', name: 'A', state: 'armor_reinforce', stateTimerEnd: now + 5000, systemID: 3 },
				{ structureID: '2', name: 'B', state: 'shield_vulnerable', stateTimerEnd: null },
				{ structureID: '4', name: 'Old', state: 'hull_reinforce', stateTimerEnd: now - 7200 },
			],
			events: [
				{ id: 1, type: 'StructureLostShields', label: 'Shields down', level: 'timer', structureID: '1', timerEnd: now + 5001, time: now - 500 }, // the list already times it
				{ id: 2, type: 'OrbitalReinforced', label: 'Customs office reinforced', level: 'timer', locationID: 40000001, timerEnd: now + 100, time: now - 900 },
				{ id: 3, type: 'MoonminingExtractionStarted', label: 'Moon extraction started', level: 'info', structureID: '9', timerEnd: now + 9000 },
				{ id: 4, type: 'StructureUnderAttack', label: 'Under attack', level: 'attack', structureID: '1', timerEnd: null, time: now - 10 },
			]
		};
		const t = st.timers(d, now);
		assert.deepStrictEqual(t.map(x => x.label), ['Customs office reinforced', 'Armor reinforced', 'Moon chunk ready']);
		assert.strictEqual(t[2].level, 'info');
		assert.deepStrictEqual(st.alerts(d).map(e => e.id), [4, 1, 2]);
	});
	it('only announces attacks it has not shown before, and none on first load', () => {
		const d = { events: [{ id: 1, level: 'attack' }, { id: 2, level: 'warn' }, { id: 3, level: 'attack' }] };
		assert.deepStrictEqual(st.newAttacks(d, null), []);
		assert.deepStrictEqual(st.newAttacks(d, { 1: true }).map(e => e.id), [3]);
	});
});
