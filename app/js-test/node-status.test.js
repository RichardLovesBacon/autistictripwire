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

	it('shows up to three items as segments and counts the rest, keeping each item\'s actions', () => {
		const clear = () => 'cleared', open = () => 'zkill';
		const t = ns.tag(ns.rank([
			{ source: 'intel', level: 'warn', label: 'i', tooltip: 'intel', context: clear },
			{ source: 'kills', level: 'danger', label: 'k', tooltip: 'kills', click: open },
			{ source: 'fleet', level: 'info', label: 'f', tooltip: 'fleet' },
			{ source: 'mass', level: 'muted', label: 'm', tooltip: 'mass' },
		]));
		assert.deepStrictEqual(t.shown.map(x => x.label), ['k', 'i', 'f']);
		assert.strictEqual(t.shown[0].click, open);
		assert.strictEqual(t.shown[1].context, clear);
		assert.strictEqual(t.more, 1);
		assert.strictEqual(t.moreTooltip, 'mass');
	});

	it('shows everything when there are three or fewer', () => {
		const t = ns.tag([{ source: 'kills', level: 'warn', label: 'k' }]);
		assert.strictEqual(t.shown.length, 1);
		assert.strictEqual(t.more, 0);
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
