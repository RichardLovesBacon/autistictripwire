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
		assert.strictEqual(ci.pilotLevel(Object.assign(pilot('w', known(5, 0)), { war: { id: 1, live: true } })), 'danger');   // war target
		assert.strictEqual(ci.pilotLevel(Object.assign(pilot('v', known(5, 0)), { war: { id: 1, live: false } })), 'target');  // war not started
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

describe('Chain map intel sharing', () => {
	const calls = [];
	const T = Math.floor(Date.now() / 1000);
	before(() => {
		global.fetch = (url, opts) => {
			calls.push({ url, opts });
			if (url.indexOf('action=system') !== -1) {
				const id = /systemID=(\d+)/.exec(url)[1];
				return Promise.resolve({ ok: true, json: () => Promise.resolve({ systemID: +id, scout: 'Scout', time: T, now: T, pilots: [pilot('p', known(90, 2))] }) });
			}
			return Promise.resolve({ ok: true, json: () => Promise.resolve({ result: true }) });
		};
	});
	after(() => { delete global.fetch; });

	it('posts a pin and shows it locally at once', () => {
		calls.length = 0;
		ci.result({ systemID: '31000005', systemName: 'J123456', scout: 'Me', at: Date.now() }, [pilot('a', known(10, 0))]);
		assert.strictEqual(calls.length, 1);
		assert.ok(/action=pin/.test(calls[0].url));
		const body = JSON.parse(calls[0].opts.body);
		assert.strictEqual(body.systemID, 31000005);
		assert.strictEqual(body.pilots[0].name, 'a');
		assert.ok(ci.entries()['31000005']);
	});
	it('fetches entries the index says changed, and keeps a fresh local pin', async () => {
		calls.length = 0;
		ci.sync({ now: Math.floor(Date.now() / 1000), systems: [{ systemID: 30000142, time: T }] });
		assert.strictEqual(calls.length, 1);
		assert.ok(/systemID=30000142/.test(calls[0].url));
		await new Promise(r => setTimeout(r, 10));
		assert.strictEqual(ci.entries()['30000142'].pilots.length, 1);
		assert.ok(ci.entries()['31000005'], 'just-pinned system survives an index that does not list it yet');
		// Same time again: no refetch
		calls.length = 0;
		ci.sync({ now: Math.floor(Date.now() / 1000), systems: [{ systemID: 30000142, time: T }, { systemID: 31000005, time: T + 1 }] });
		assert.ok(calls.every(c => !/30000142/.test(c.url)));
	});
	it('clears one system and everything, for the mask', async () => {
		calls.length = 0;
		ci.result({ systemID: '31000006', systemName: 'J1', scout: 'Me', at: Date.now() }, [pilot('a', known(10, 0))]);
		ci.result({ systemID: '31000007', systemName: 'J2', scout: 'Me', at: Date.now() }, [pilot('b', known(10, 0))]);
		calls.length = 0;
		assert.strictEqual(await ci.clear('31000006'), true);
		assert.ok(/action=clear/.test(calls[0].url));
		assert.deepStrictEqual(JSON.parse(calls[0].opts.body), { systemID: 31000006 });
		assert.ok(!ci.entries()['31000006'] && ci.entries()['31000007']);
		calls.length = 0;
		assert.strictEqual(await ci.clearAll(), true);
		assert.deepStrictEqual(JSON.parse(calls[0].opts.body), { all: true });
		assert.deepStrictEqual(Object.keys(ci.entries()), []);
	});
	it('drops systems the index no longer lists', async () => {
		await new Promise(r => setTimeout(r, 10));
		ci.sync({ now: Math.floor(Date.now() / 1000), systems: [] });
		assert.deepStrictEqual(Object.keys(ci.entries()), []);
	});
});
