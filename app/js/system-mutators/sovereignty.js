const sovereignty = new _Sovereignty();
systemAnalysis.addMutator(sovereignty);

// Sovereignty, sov fights and incursions from public ESI (universe_api.php?action=overlay).
//
// - Sov holder: the System panel's faction line names the alliance (or
//   corporation, or NPC faction) holding sovereignty, linked to Dotlan.
// - Sov campaigns: a ⚔ beside the system type on the chain map and the
//   System panel, with what is being fought over, when it starts and the
//   scores so far.
// - Incursions: a ☣ on every infested system (★ on the staging system), with
//   the state and influence.
// - Raidable skyhooks: a ⛏ on systems with an Equinox skyhook whose reagent
//   silo can be stolen from, with each planet and its theft window. It is
//   highlighted while a window is open.
// Loaded at start and every 10 minutes; the chain map and System panel are
// redrawn when anything changes.

function _Sovereignty() {
	const _this = this;
	const REFRESH_MS = 10 * 60 * 1000;
	this.sov = {};
	this.names = {};
	this.campaigns = {};   // systemID -> [campaign]
	this.incursions = {};  // systemID -> incursion
	this.skyhooks = {};    // systemID -> [{planetID, start, end}]
	this.version = null;

	function esc(s) { return String(s === undefined || s === null ? '' : s).replace(/[&<>"']/g, function(c) { return '&#' + c.charCodeAt(0) + ';'; }); }

	/** Index the server's overlay by system. */
	this.load = function(data) {
		this.sov = data.sov || {};
		this.names = data.names || {};
		this.now = data.now || Math.round(Date.now() / 1000);
		const campaigns = {}, incursions = {};
		(data.campaigns || []).forEach(function(c) { (campaigns[c.systemID] = campaigns[c.systemID] || []).push(c); });
		(data.incursions || []).forEach(function(inc) { inc.systems.forEach(function(id) { incursions[id] = inc; }); });
		this.campaigns = campaigns;
		this.incursions = incursions;
		this.skyhooks = data.skyhooks || {};
	};

	this.holder = function(systemID) {
		const s = this.sov[systemID];
		if (!s) { return null; }
		const id = s[0] || s[1] || s[2];
		const kind = s[0] ? 'alliance' : (s[1] ? 'corporation' : 'faction');
		let name = this.names[id];
		if (!name && kind === 'faction' && typeof appData !== 'undefined' && appData.factions && appData.factions[id]) { name = appData.factions[id].name; }
		return { id: id, kind: kind, name: name || String(id) };
	};

	function when(start, now) {
		if (!start) { return ''; }
		const d = start - now, t = new Date(start * 1000).toISOString().substr(11, 5) + ' EVE';
		if (d <= 0) { return 'running since ' + t; }
		const h = Math.floor(d / 3600), m = Math.round((d % 3600) / 60);
		return 'starts ' + t + ' (in ' + (h ? h + 'h ' : '') + m + 'm)';
	}

	this.campaignTip = function(list, now) {
		return list.map(function(c) {
			const defender = _this.names[c.defenderID] || (c.defenderID ? String(c.defenderID) : 'unknown');
			const scores = c.defenderScore !== null && c.attackersScore !== null && (c.defenderScore || c.attackersScore)
				? '<br>Defender ' + Math.round(c.defenderScore * 100) + '% / attackers ' + Math.round(c.attackersScore * 100) + '%' : '';
			return '<b>Sov fight: ' + esc(c.label) + '</b> of ' + esc(defender) + '<br>' + when(c.start, now) + scores;
		}).join('<hr>');
	};

	this.incursionTip = function(inc, systemID) {
		const state = { established: 'Established', mobilizing: 'Mobilizing', withdrawing: 'Withdrawing' }[inc.state] || inc.state;
		return '<b>Incursion' + (inc.staging === +systemID ? ' (staging system)' : '') + '</b><br>' + esc(state) + ', influence ' + Math.round(inc.influence * 100) + '%'
			+ (inc.boss ? '<br>Mothership on field' : '');
	};

	function span(start, end) {
		const t = function(s) { return new Date(s * 1000).toISOString().substr(11, 5); };
		return start && end ? t(start) + '-' + t(end) + ' EVE' : '';
	}

	/** True while any of the system's skyhooks is open to theft. */
	this.skyhookOpen = function(list, now) {
		return list.some(function(h) { return h.start !== null && h.start <= now && (h.end === null || now < h.end); });
	};

	this.skyhookTip = function(list, now) {
		return '<b>Raidable skyhook' + (list.length > 1 ? 's' : '') + '</b>' + list.map(function(h) {
			const name = _this.names[h.planetID] || ('Planet ' + h.planetID);
			const open = h.start !== null && h.start <= now && (h.end === null || now < h.end);
			const state = open ? 'open now' + (h.end ? ', closes in ' + Math.max(1, Math.round((h.end - now) / 60)) + 'm' : '') : when(h.start, now).replace('starts', 'opens');
			return '<br>' + esc(name) + ': ' + state + (span(h.start, h.end) ? ' (' + span(h.start, h.end) + ')' : '');
		}).join('');
	};

	/** Update the system */
	this.mutate = function(system, systemID) {
		const holder = this.holder(systemID);
		if (holder) { system.sovereignty = holder; }
		const now = Math.round(Date.now() / 1000);
		const camps = this.campaigns[systemID];
		if (camps) {
			system.systemTypeModifiers.push('<span class="sov-campaign" data-tooltip="' + esc(this.campaignTip(camps, now)) + '">⚔</span>');
		}
		const inc = this.incursions[systemID];
		if (inc) {
			system.systemTypeModifiers.push('<span class="incursion incursion-' + esc(inc.state) + '" data-tooltip="' + esc(this.incursionTip(inc, systemID)) + '">' + (inc.staging === +systemID ? '★' : '☣') + '</span>');
		}
		const hooks = this.skyhooks[systemID];
		if (hooks && hooks.length) {
			system.systemTypeModifiers.push('<span class="skyhook-raid' + (this.skyhookOpen(hooks, now) ? ' is-open' : '') + '" data-tooltip="' + esc(this.skyhookTip(hooks, now)) + '">⛏</span>');
		}
	};

	/** The System panel's faction line for a sov-held system, or null to leave it to faction warfare. */
	this.infoMarkup = function(system) {
		const h = system.sovereignty;
		if (!h || h.kind === 'faction') { return null; }
		const url = 'https://evemaps.dotlan.net/' + (h.kind === 'alliance' ? 'alliance' : 'corp') + '/' + encodeURIComponent(h.name.replace(/ /g, '_'));
		return 'Sov: <a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">' + esc(h.name) + '</a>';
	};

	this.refresh = function() {
		fetch('universe_api.php?action=overlay', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
			.then(function(r) { return r.ok ? r.json() : null; })
			.then(function(d) {
				if (!d || d.error) { return; }
				if (d.errors && d.errors.length) { console.warn('Sovereignty overlay: ' + d.errors.join('; ')); }
				const version = JSON.stringify([d.sov, d.campaigns, d.incursions, d.skyhooks]);
				if (version === _this.version) { return; }
				_this.version = version;
				_this.load(d);
				if (typeof chain !== 'undefined' && chain.redraw) { chain.redraw(); }
				if (typeof viewingSystemID !== 'undefined' && tripwire.systemChange) { tripwire.systemChange(viewingSystemID); }
			}, function(e) { console.warn('Sovereignty overlay unavailable', e); });
	};

	if (typeof document !== 'undefined' && typeof $ !== 'undefined' && typeof fetch !== 'undefined') {
		$(function() { setTimeout(_this.refresh, 2000); });
		setInterval(this.refresh, REFRESH_MS);
	}
}
