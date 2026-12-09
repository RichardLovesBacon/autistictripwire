#!/usr/bin/env node
// Regenerates the loot buyer system lists, and the buyer station in each
// system, in app/js/guidance_profiles.js.
//
// CCP seeds standing NPC buy orders (365 day duration, fixed price) for wormhole and
// Abyssal loot. Player orders can last at most 90 days, so duration >= 365 picks out the
// NPC buyers. Run with Node 18+ (needs global fetch):  node tools/build-loot-buyers.js
const fs = require('fs');
const path = require('path');

const ESI = 'https://esi.evetech.net/latest';
const LOOT = {
	blueLootSystems: 30745,	// Sleeper Data Library (blue loot)
	redLootSystems: 91773,	// Rampancy Data Dump (red loot)
};

async function getJson(url) {
	for (let attempt = 0; attempt < 4; attempt++) {
		const resp = await fetch(url);
		if (resp.ok) return { json: await resp.json(), pages: +(resp.headers.get('x-pages') || 1) };
		await new Promise(r => setTimeout(r, 1000 * (attempt + 1)));
	}
	throw new Error('Failed to fetch ' + url);
}

async function buyers(regions, typeID) {
	const stations = {};	// system (ID - 30000000) => station ID; the lowest when a system has several
	await Promise.all(regions.map(async regionID => {
		for (let page = 1, pages = 1; page <= pages; page++) {
			const res = await getJson(`${ESI}/markets/${regionID}/orders/?order_type=buy&type_id=${typeID}&page=${page}`);
			pages = res.pages;
			res.json.filter(o => o.duration >= 365).forEach(o => {
				const sys = o.system_id - 30000000;
				if (!stations[sys] || o.location_id < stations[sys]) stations[sys] = o.location_id;
			});
		}
	}));
	return stations;
}

(async () => {
	const regions = (await getJson(`${ESI}/universe/regions/`)).json.filter(r => r < 11000000);
	const file = path.join(__dirname, '..', 'app', 'js', 'guidance_profiles.js');
	let src = fs.readFileSync(file, 'utf8');
	for (const [key, typeID] of Object.entries(LOOT)) {
		const stations = await buyers(regions, typeID);
		const systems = Object.keys(stations).map(Number).sort((a, b) => a - b);
		if (systems.length < 20) throw new Error(`Only ${systems.length} systems found for ${key}, refusing to write`);
		src = src.replace(new RegExp(key + ': \\[[^\\]]*\\]'), `${key}: [${systems.join(',')}]`);
		const stKey = key.replace('Systems', 'Stations');
		const map = '{' + systems.map(s => s + ':' + stations[s]).join(',') + '}';
		if (!new RegExp(stKey + ': \\{').test(src)) throw new Error(stKey + ' missing from guidance_profiles.js');
		src = src.replace(new RegExp(stKey + ': \\{[^}]*\\}'), `${stKey}: ${map}`);
		console.log(`${key}: ${systems.length} systems`);
	}
	fs.writeFileSync(file, src);
})().catch(e => { console.error(e); process.exit(1); });
