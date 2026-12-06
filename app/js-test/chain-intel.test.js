const assert = require('assert');
const { include } = require('./helpers/helpers');

tripwire = {};
include('app/js/chain-intel');
const ci = tripwire.chainIntel;

const pilot = (name, stats, tags) => ({ id: name.length, name, ships: [], stats, profile: tags ? { tags } : null });
const known = (danger, recentKills) => ({ known: true, danger, recentKills, kills: 10, losses: 2 });

describe('Chain map intel', () => {
	it('rates pilots', () => {
		assert.strictEqual(ci.pilotLevel(pilot('a', known(90, 3))), 'danger');
		assert.strictEqual(ci.pilotLevel(pilot('b', known(90, 0))), 'caution');   // dangerous but quiet this week
		assert.strictEqual(ci.pilotLevel(pilot('c', known(20, 2))), 'caution');   // active
		assert.strictEqual(ci.pilotLevel(pilot('d', known(10, 0))), 'target');
		assert.strictEqual(ci.pilotLevel(pilot('e', { known: false })), 'target');
		assert.strictEqual(ci.pilotLevel(pilot('f', null)), 'target');
		assert.strictEqual(ci.pilotLevel(pilot('g', known(5, 0), [{ key: 'cyno', level: 'bad', label: 'Cyno' }])), 'danger');
		assert.strictEqual(ci.pilotLevel(pilot('h', known(5, 0), [{ key: 'logi', level: 'info', label: 'Logi' }])), 'target');
	});
	it('summarises a system by its worst pilot', () => {
		const s = ci.summarise([pilot('a', known(10, 0)), pilot('b', known(50, 0)), pilot('c', { known: false })]);
		assert.deepStrictEqual(s, { level: 'caution', counts: { danger: 0, caution: 1, target: 2 }, total: 3 });
		assert.strictEqual(ci.summarise([pilot('x', known(80, 1))]).level, 'danger');
		assert.strictEqual(ci.summarise([]).level, 'target');
	});
	it('sorts worst first', () => {
		const out = ci.sorted([pilot('t', known(10, 0)), pilot('d', known(95, 4)), pilot('c', known(45, 0)), pilot('c2', known(60, 0))]);
		assert.deepStrictEqual(out.map(p => p.name), ['d', 'c2', 'c', 't']);
	});
	it('escapes names in the tooltip', () => {
		const html = ci.tooltip({ at: 0, scout: 'Scout <b>', pilots: [pilot('<script>', known(80, 2), [{ key: 'bait', level: 'bad', label: 'Bait?' }])] }, 5 * 60000);
		assert.ok(html.indexOf('<script>') === -1);
		assert.ok(html.indexOf('Scout &#60;b&#62;') !== -1);
		assert.ok(html.indexOf('5m ago') !== -1 && html.indexOf('Bait?') !== -1 && html.indexOf('1 dangerous') !== -1);
	});
	it('finds no scout without tracked characters', () => {
		assert.strictEqual(ci.scoutID(), null);
		assert.ok(/Flag a tracked character/.test(ci.start().note));
	});
});
