const assert = require('assert');
const { include } = require('./helpers/helpers');

tripwire = global.tripwire || {};
include('app/js/chain-shortcuts');
const c = tripwire.chainShortcuts;

describe('Chain map class hotkeys', () => {
	it('maps keys to classes and security', () => {
		assert.strictEqual(c.typeForKey('1'), 'Class-1');
		assert.strictEqual(c.typeForKey('6'), 'Class-6');
		assert.strictEqual(c.typeForKey('q'), 'High-Sec');
		assert.strictEqual(c.typeForKey('W'), 'Low-Sec');
		assert.strictEqual(c.typeForKey('e'), 'Null-Sec');
		assert.strictEqual(c.typeForKey('7'), null);
		assert.strictEqual(c.typeForKey('x'), null);
		assert.strictEqual(c.typeForKey(undefined), null);
	});

	it('sets the far side of an unknown hole to the class index', () => {
		const generic = ['Null-Sec', 'Low-Sec', 'High-Sec', 'Class-1', 'Class-2', 'Class-3', 'Class-4', 'Class-5', 'Class-6'];
		const systems = { 31000005: { name: 'J100005' } };
		const client = {
			wormholes: {
				9: {
					id: 9,
					initialID: 1,
					secondaryID: 2,
					type: 'K162',
					parent: 'secondary',
					life: 'stable',
					mass: 'stable'
				}
			},
			signatures: {
				1: {
					id: 1,
					signatureID: 'abc123',
					systemID: 31000005,
					type: 'wormhole',
					name: '',
					lifeLength: 86400
				},
				2: {
					id: 2,
					signatureID: '???',
					systemID: null,
					type: 'wormhole',
					name: '',
					lifeLength: 86400
				}
			}
		};
		const lib = {
			signatureRecord: (s) => ({ id: s.id, signatureID: s.signatureID, systemID: s.systemID, type: s.type, name: s.name, lifeLength: s.lifeLength }),
			wormholeRecord: (w) => ({ id: w.id, type: w.type, parent: w.parent, life: w.life, mass: w.mass }),
			wormholeUpdatePayload: (wh, a, b) => ({ signatures: { update: [{ wormhole: wh, signatures: [a, b] }] } }),
			undoEntryFor: (id) => ({ undoFor: id }),
		};
		const r = c.leadsToChange(9, 1, 'Class-5', client, systems, generic, lib);
		assert.strictEqual(r.payload.signatures.update[0].signatures[1].systemID, 7);
		assert.strictEqual(r.payload.signatures.update[0].signatures[0].systemID, 31000005);
		assert.strictEqual(r.payload.signatures.update[0].wormhole.id, 9);
		assert.deepStrictEqual(r.undo, [{ undoFor: 1 }]);
		assert.strictEqual(client.signatures[2].systemID, null);
	});

	it('works from either side and refuses known systems', () => {
		const generic = ['Null-Sec', 'Low-Sec', 'High-Sec', 'Class-1', 'Class-2', 'Class-3', 'Class-4', 'Class-5', 'Class-6'];
		const systems = { 31000005: { name: 'J100005' } };
		const client = {
			wormholes: {
				9: {
					id: 9,
					initialID: 1,
					secondaryID: 2,
					type: 'K162',
					parent: 'secondary',
					life: 'stable',
					mass: 'stable'
				}
			},
			signatures: {
				1: {
					id: 1,
					signatureID: 'abc123',
					systemID: 31000005,
					type: 'wormhole',
					name: '',
					lifeLength: 86400
				},
				2: {
					id: 2,
					signatureID: '???',
					systemID: null,
					type: 'wormhole',
					name: '',
					lifeLength: 86400
				}
			}
		};
		assert.strictEqual(c.leadsToChange(9, 2, 'High-Sec', client, systems, generic, {}), null);
		assert.strictEqual(c.leadsToChange(99, 1, 'Class-1', client, systems, generic, {}), null);
		assert.strictEqual(c.leadsToChange(9, 1, 'Class-13', client, systems, generic, {}), null);
		assert.strictEqual(c.knownSystem(31000005, systems), true);
		assert.strictEqual(c.knownSystem(7, systems), false);
		assert.strictEqual(c.knownSystem(null, systems), false);
	});
});
