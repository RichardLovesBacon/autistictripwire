const assert = require('assert');
const { include } = require('./helpers/helpers');

if (typeof tripwire === 'undefined') { tripwire = {}; }
include('app/js/live-kills');
const lk = tripwire.liveKills;

const now = 1765000000;
const kill = (id, systemID, minutesAgo, extra) => Object.assign({ id, systemID, time: now - minutesAgo * 60, shipTypeID: 587, value: 15e6, npc: false, pod: false, onGate: false, attackers: 2 }, extra || {});
const names = { 31000005: 'J100005', 30000142: 'Jita' };
const nameOf = id => names[id] || String(id);
const hullOf = t => (t === 670 ? 'Capsule' : 'Rifter');

describe('Live kills on the chain map', () => {
	it('flashes a system for 15 seconds after a new kill, green when ours, and drops it after', () => {
		const until = {};
		lk.flashes([kill(1, 30000142, 0), kill(2, 30000142, 0, { pod: true }), kill(3, 31000005, 0, { ours: true })], until, 1000);
		assert.deepStrictEqual(until, { 30000142: { until: 1000 + lk.FLASH_MS, ours: false }, 31000005: { until: 1000 + lk.FLASH_MS, ours: true } });
		lk.flashes([kill(4, 31000005, 0, { ours: true })], until, 9000);
		assert.deepStrictEqual(until[31000005], { until: 9000 + lk.FLASH_MS, ours: true }, 'another kill of ours restarts it, still green');
		lk.flashes([kill(5, 31000005, 0)], until, 9500);
		assert.strictEqual(until[31000005].ours, false, 'a hostile kill turns it red');
		lk.flashes([], until, 1000 + lk.FLASH_MS);
		assert.deepStrictEqual(Object.keys(until), ['31000005'], 'the finished one is dropped');
		lk.flashes([kill(6, 30000142, 0, { ours: true })], until, 30000);
		assert.strictEqual(until[30000142].ours, true, 'a fresh flash after the last one ended starts green');
		assert.strictEqual(lk.FLASH_MS, 15000);
	});

	it('groups player kills by system and rates how fresh they are', () => {
		const s = lk.bySystem([
			kill(1, 31000005, 4), kill(2, 31000005, 6, { pod: true, shipTypeID: 670, onGate: true }),
			kill(3, 30000142, 20), kill(4, 30000001, 50), kill(5, 30000001, 1, { npc: true })
		], now);
		assert.deepStrictEqual(Object.keys(s).sort(), ['30000001', '30000142', '31000005']);
		assert.strictEqual(s[31000005].count, 2);
		assert.strictEqual(s[31000005].pods, 1);
		assert.strictEqual(s[31000005].onGate, 1);
		assert.strictEqual(s[31000005].level, 'hot');
		assert.strictEqual(s[30000142].level, 'warm');
		assert.strictEqual(s[30000001].level, 'cold');   // the NPC kill doesn't count
		assert.strictEqual(s[30000001].count, 1);
		assert.deepStrictEqual(s[31000005].kills.map(k => k.id), [1, 2]);   // newest first
	});

	it('only announces kills it has not seen, and nothing on the first load', () => {
		const list = [kill(1, 31000005, 2), kill(2, 31000005, 1), kill(3, 31000005, 30), kill(4, 31000005, 1, { npc: true })];
		assert.deepStrictEqual(lk.fresh(list, null, now), []);
		assert.deepStrictEqual(lk.fresh(list, { 1: true }, now).map(k => k.id), [2]);   // 3 is too old, 4 is NPC
		assert.deepStrictEqual(lk.fresh(list, {}, now).map(k => k.id), [1, 2]);        // oldest first
	});

	it('words a notice for one kill or several', () => {
		assert.strictEqual(lk.alertText([kill(1, 31000005, 1, { value: 250e6, onGate: true })], nameOf, hullOf), 'Kill in J100005: Rifter (250.0m ISK) on a gate');
		assert.strictEqual(lk.alertText([kill(1, 31000005, 2), kill(2, 30000142, 1), kill(3, 31000005, 1)], nameOf, hullOf), '3 kills in your chain: J100005 (2), Jita');
	});

	it('lists kills in the badge tooltip, escaped', () => {
		const sum = lk.bySystem([kill(1, 31000005, 3, { pod: true, shipTypeID: 670, attackers: 1 })], now)[31000005];
		const html = lk.tooltip(sum, now, nameOf, () => '<b>x</b>');
		assert.ok(html.indexOf('1 kill in the last hour') >= 0);
		assert.ok(html.indexOf('1 pod') >= 0);
		assert.ok(html.indexOf('3m ago') >= 0);
		assert.ok(html.indexOf('1 attacker') >= 0);
		assert.ok(html.indexOf('<b>x</b>') < 0 && html.indexOf('&#60;b&#62;x') >= 0);
	});

	it('formats ISK and ages', () => {
		assert.strictEqual(lk.isk(1.25e9), '1.3b');
		assert.strictEqual(lk.isk(950), '950');
		assert.strictEqual(lk.age(30), 'just now');
		assert.strictEqual(lk.age(600), '10m ago');
		assert.strictEqual(lk.age(5400), '1h 30m ago');
	});
});
