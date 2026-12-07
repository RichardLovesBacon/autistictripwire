const assert = require('assert');
const { include } = require('./helpers/helpers');

if (typeof tripwire === 'undefined') { tripwire = {}; }
include('app/js/node-status');
const ns = tripwire.nodeStatus;

describe('Chain map status chip', () => {
	beforeEach(() => ns._reset());

	it('puts the most urgent item first, and kills before intel on a tie', () => {
		const r = ns.rank([
			{ source: 'fleet', level: 'info', label: 'f' },
			{ source: 'intel', level: 'danger', label: 'i' },
			{ source: 'kills', level: 'danger', label: 'k' },
			{ source: 'mass', level: 'muted', label: 'm' },
		]);
		assert.deepStrictEqual(r.map(x => x.label), ['k', 'i', 'f', 'm']);
	});

	it('shows the lead item, counts the rest, joins the tooltips and keeps the right-click action', () => {
		const clear = () => 'cleared', open = () => 'zkill';
		const c = ns.chip(ns.rank([
			{ source: 'intel', level: 'warn', label: '◉12', tooltip: 'intel', context: clear },
			{ source: 'kills', level: 'danger', label: '☠3', tooltip: 'kills', click: open },
			{ source: 'fleet', level: 'info', label: '⚑5', tooltip: 'fleet' },
		]));
		assert.strictEqual(c.level, 'danger');
		assert.strictEqual(c.label, '☠3');
		assert.strictEqual(c.more, 2);
		assert.strictEqual(c.tooltip, 'kills<hr>intel<hr>fleet');
		assert.strictEqual(c.click, open);
		assert.strictEqual(c.context, clear);
	});

	it('groups every source by node, keeping wormhole (sigid) items apart from system items', () => {
		ns.set('kills', [{ nodeid: '31000005', level: 'warn', label: 'k' }]);
		ns.set('intel', [{ nodeid: '31000005', level: 'good', label: 'i' }, { nodeid: '30000142', level: 'muted', label: 'j' }]);
		ns.set('mass', [{ sigid: '77', level: 'danger', label: 'm' }]);
		const all = ns.byNode();
		assert.deepStrictEqual(Object.keys(all).sort(), ['n:30000142', 'n:31000005', 's:77']);
		assert.deepStrictEqual(all['n:31000005'].map(x => x.source), ['kills', 'intel']);
	});

	it('replaces a source when it reports again', () => {
		ns.set('fleet', [{ nodeid: '1', level: 'info', label: 'a' }]);
		ns.set('fleet', []);
		assert.deepStrictEqual(ns.byNode(), {});
	});
});
