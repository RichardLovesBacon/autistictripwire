const assert = require('assert');
const { include } = require('./helpers/helpers');

if (typeof systemAnalysis === 'undefined') { systemAnalysis = { addMutator: () => {} }; }
if (typeof tripwire === 'undefined') { tripwire = {}; }
include('app/js/system-mutators/sovereignty');

const now = Math.round(Date.now() / 1000);
const overlay = {
	sov: { 30004759: [1354830081, 98000001, null], 30004760: [null, 98000009, null], 30003135: [null, null, 500010] },
	names: { 1354830081: 'Goonswarm <Federation>', 98000009: 'Some Corp', 99000001: 'Defender Alliance' },
	campaigns: [{ systemID: 30004759, type: 'ihub_defense', label: 'Sov hub', start: now + 5400, defenderID: 99000001, defenderScore: 0.6, attackersScore: 0.4 }],
	incursions: [{ constellationID: 1, factionID: 500019, state: 'established', influence: 0.45, boss: true, staging: 30000001, systems: [30000001, 30000002] }],
	now: now
};
const system = id => ({ systemID: id, systemTypeModifiers: [] });

describe('Sovereignty and incursions overlay', () => {
	before(() => sovereignty.load(overlay));

	it('names who holds a system', () => {
		assert.deepStrictEqual(sovereignty.holder(30004759), { id: 1354830081, kind: 'alliance', name: 'Goonswarm <Federation>' });
		assert.deepStrictEqual(sovereignty.holder(30004760), { id: 98000009, kind: 'corporation', name: 'Some Corp' });
		assert.strictEqual(sovereignty.holder(30000142), null);
	});

	it('puts sov holders on the System panel, escaped, and leaves NPC factions to faction warfare', () => {
		const s = system(30004759); sovereignty.mutate(s, 30004759);
		const html = sovereignty.infoMarkup(s);
		assert.ok(html.indexOf('Goonswarm &#60;Federation&#62;') >= 0, html);
		assert.ok(html.indexOf('dotlan.net/alliance/Goonswarm_%3CFederation%3E') >= 0, html);
		const npc = system(30003135); sovereignty.mutate(npc, 30003135);
		assert.strictEqual(sovereignty.infoMarkup(npc), null);
	});

	it('marks sov fights with what, when and the score', () => {
		const s = system(30004759); sovereignty.mutate(s, 30004759);
		assert.strictEqual(s.systemTypeModifiers.length, 1);
		assert.ok(s.systemTypeModifiers[0].indexOf('sov-campaign') >= 0);
		const tip = sovereignty.campaignTip(overlay.campaigns, now);
		assert.ok(tip.indexOf('Sov hub') >= 0 && tip.indexOf('Defender Alliance') >= 0 && tip.indexOf('in 1h 30m') >= 0 && tip.indexOf('60%') >= 0, tip);
	});

	it('marks incursion systems, the staging system differently', () => {
		const staging = system(30000001); sovereignty.mutate(staging, 30000001);
		const other = system(30000002); sovereignty.mutate(other, 30000002);
		assert.ok(staging.systemTypeModifiers[0].indexOf('★') >= 0);
		assert.ok(other.systemTypeModifiers[0].indexOf('☣') >= 0);
		assert.ok(sovereignty.incursionTip(overlay.incursions[0], 30000001).indexOf('staging') >= 0);
		assert.ok(sovereignty.incursionTip(overlay.incursions[0], 30000002).indexOf('45%') >= 0);
	});
});
