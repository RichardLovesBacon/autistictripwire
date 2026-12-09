const tracking = {
	remove: function(characterID) {
		$("#tracking .tracking-clone[data-characterid='"+ characterID +"']").remove();		
	},
	add: function(character) {
		var $clone = $("#tracking-clone").clone();
		$clone.attr("data-characterid", character.characterID);
		$clone.find(".avatar img").addClass("avatar").attr("src", "https://images.evetech.net/characters/"+ character.characterID +"/portrait?size=64");
		$clone.find(".name").html(character.characterName);
		$clone.removeAttr("id");
		$clone.removeClass("hidden");
		$clone.addClass("tracking-clone");

		$("#tracking").append($clone);
		Tooltips.attach($clone.find(".avatar [data-tooltip]"));
		
		const charOptions = tracking.characterOptions(character.characterID);
		if(charOptions.show) { $clone.find('.show').addClass('active'); }
		if(charOptions.showShip) { $clone.find('.show-ship').addClass('active'); }
		if(charOptions.group) { $clone.find('.group').addClass('active'); $clone.addClass('grouped'); }
		if(charOptions.scout) { $clone.find('.scout').addClass('active'); }
		if(charOptions.prop) { $clone.find('.jump-hot').addClass('active'); }
		if(charOptions.higgs) { $clone.find('.jump-higgs').addClass('active'); }
		
		return $clone;
	},
	defaultCharacterOptions: { show: true, showShip: true, group: true, scout: false, prop: false, higgs: false },

	/** Jump mass modifiers for one character, logged with its wormhole jumps (refresh.php) */
	massOptions: function(characterID) {
		const o = tracking.characterOptions(characterID);
		const fit = tripwire.rolling ? tripwire.rolling.fitFor(characterID) : null;
		return { prop: !!o.prop, higgs: !!o.higgs, propMass: fit && fit.prop ? fit.prop.mass : null };
	},

	/**
	 * A fit read from ESI (rolling.js): show it on the card and set the Higgs
	 * toggle from it, unless Higgs was set by hand for this ship.
	 */
	applyFit: function(characterID, fit, note) {
		const $card = $("#tracking .tracking-clone[data-characterid='"+ characterID +"']");
		$card.find('.fit').text(note ? note.text : '').attr('title', note ? note.tip : '');
		$card.find('.jump-hot').toggleClass('no-prop', !!fit && !fit.prop);
		const ch = tripwire.esi.characters[characterID];
		if (!fit || !ch) { return; }
		const o = tracking.characterOptions(characterID);
		if (o.higgsManualShip === String(ch.shipID)) { return; }
		if (!!o.higgs !== !!fit.higgs) {
			tracking.setMassOptions(characterID, undefined, !!fit.higgs);
			options.save();
		} else {
			tripwire.esi.updateTracking(ch);	// sends the prop mod's mass with the next refresh
		}
	},

	/** Set prop / higgs for one character (undefined leaves a flag as it is), update its card and tell the server */
	setMassOptions: function(characterID, prop, higgs) {
		const o = tracking.characterOptions(characterID);
		if (prop !== undefined) { o.prop = !!prop; }
		if (higgs !== undefined) { o.higgs = !!higgs; }
		options.tracking.characterOptions[characterID] = o;
		const $card = $("#tracking .tracking-clone[data-characterid='"+ characterID +"']");
		$card.find('.jump-hot').toggleClass('active', o.prop);
		$card.find('.jump-higgs').toggleClass('active', o.higgs);
		if (tripwire.esi.characters[characterID]) { tripwire.esi.updateTracking(tripwire.esi.characters[characterID]); }
		tracking.syncMassToolbar();
	},

	/** The chain toolbar's hot / higgs buttons show active when every linked character has the flag */
	syncMassToolbar: function() {
		const ids = Object.keys(tripwire.esi.characters || {});
		const all = function(flag) { return ids.length > 0 && ids.every(function(id) { return tracking.massOptions(id)[flag]; }); };
		$("#hot-jump").toggleClass("active", all('prop'));
		$("#higgs-jump").toggleClass("active", all('higgs'));
	},

	/** A character's options with defaults filled in (older saved options have no `group` key) */
	characterOptions: function(characterID) {
		return Object.assign({}, tracking.defaultCharacterOptions, options.tracking.characterOptions[characterID] || {});
	},

	/** Is this character in the tracked group (group navigation + automapping)? */
	isGrouped: function(characterID) {
		return tracking.characterOptions(characterID).group !== false;
	},

	/** Put a character in or out of the tracked group: options, its card, and the server. */
	setGrouped: function(characterID, on) {
		const o = tracking.characterOptions(characterID);
		if (o.group === !!on) { return false; }
		o.group = !!on;
		options.tracking.characterOptions[characterID] = o;
		const $card = $("#tracking .tracking-clone[data-characterid='"+ characterID +"']");
		$card.find('.group').toggleClass('active', o.group);
		$card.toggleClass('grouped', o.group);
		if (tripwire.esi.characters[characterID]) { tripwire.esi.updateTracking(tripwire.esi.characters[characterID]); }
		return true;
	},

	/** Untrack every linked character. */
	untrackAll: function() {
		let changed = false;
		for (const characterID in tripwire.esi.characters) { changed = tracking.setGrouped(characterID, false) || changed; }
		if (changed) { options.save(); }
		set_tracking_text();
	},

	/**
	 * "Track all online characters": tracked follows online. Called when the
	 * box is ticked (every character whose status is known) and when a
	 * character logs in or out; a manual toggle holds until the next change.
	 */
	followOnline: function(character) {
		if (!options.tracking.onlineOnly) { return; }
		const list = character ? [character] : Object.keys(tripwire.esi.characters).map(function(id) { return tripwire.esi.characters[id]; });
		let changed = false;
		list.forEach(function(c) {
			if (c && typeof c.online === 'boolean') { changed = tracking.setGrouped(c.characterID, c.online) || changed; }
		});
		if (changed) { options.save(); }
		set_tracking_text();
	},

	/** The linked characters that are in the tracked group */
	groupCharacters: function() {
		const result = [];
		for (const characterID in tripwire.esi.characters) {
			if (tracking.isGrouped(characterID)) { result.push(tripwire.esi.characters[characterID]); }
		}
		return result;
	},

	/** Set destination (clear = true) or add a waypoint (clear = false) for every tracked character */
	groupNavigate: function(systemID, clear) {
		const characters = tracking.groupCharacters();
		const systemName = tripwire.systems[systemID] ? tripwire.systems[systemID].name : systemID;
		const action = clear ? 'Destination set to ' : 'Waypoint to ';
		if (!characters.length) {
			Notify.trigger('No tracked characters. Turn on the tracked toggle on a character first.', 'yellow', 5000);
			return;
		}

		const requests = characters.map(function(character) {
			const done = $.Deferred();
			tripwire.esi.setDestination(systemID, character.characterID, clear)
				.done(function() { done.resolve({character: character, ok: true}); })
				.fail(function(xhr) { done.resolve({character: character, ok: false, status: xhr && xhr.status}); });
			return done.promise();
		});

		$.when.apply($, requests).done(function() {
			const results = Array.prototype.slice.call(arguments);
			const ok = results.filter(function(r) { return r.ok; }).map(function(r) { return r.character.characterName; });
			const failed = results.filter(function(r) { return !r.ok; }).map(function(r) { return r.character.characterName + (r.status ? ' (' + r.status + ')' : ''); });
			if (ok.length) {
				Notify.trigger(action + systemName + (clear ? '' : ' added') + ' for ' + ok.join(', '), 'green', 5000);
			}
			if (failed.length) {
				Notify.trigger(action + systemName + ' failed for ' + failed.join(', ') + '. Are they logged in? If it keeps failing, re-add the character.', 'red', 10000);
			}
		});
	}
};

$("#track").on("click", ".tracking-clone", function() {
	var characterID =$(this).attr("data-characterid");
	$("#tracking .tracking-clone").removeClass("active");

	if (options.tracking.active == characterID) {
		options.tracking.active = null;
		tripwire.EVE(false, true);
		$("#removeESI").attr("disabled", "disabled");
	} else {
		options.tracking.active = characterID;

		if (tripwire.esi.characters[options.tracking.active]) {
			$("#tracking .tracking-clone[data-characterid='"+ options.tracking.active +"']").addClass("active");
			tripwire.EVE(tripwire.esi.characters[options.tracking.active], true);
		}

		$("#removeESI").removeAttr("disabled");
	}
	set_tracking_text();
	options.save();
});

$("#track").on("click", ".tracking-clone i.interactable", function(e) {
	const elem = e.target;
	const container = $(elem).closest('.tracking-clone')[0];
	const characterID = container.dataset.characterid;
	const wasActive = $(elem).hasClass('active');
	if(wasActive) {
		$(elem).removeClass('active');
	} else {
		$(elem).addClass('active');
	}
	e.stopPropagation();
	
	// copy, so characters don't share (and overwrite) one options object
	options.tracking.characterOptions[characterID] = tracking.characterOptions(characterID);
	options.tracking.characterOptions[characterID][elem.dataset.property] = !wasActive;
	// Higgs set by hand wins over the fit read from ESI, for this ship
	if (elem.dataset.property === 'higgs' && tripwire.esi.characters[characterID]) {
		options.tracking.characterOptions[characterID].higgsManualShip = String(tripwire.esi.characters[characterID].shipID);
	}
	if (elem.dataset.property === 'group') { $(container).toggleClass('grouped', !wasActive); }
	// One scout at a time: flagging this character unflags the others.
	if (elem.dataset.property === 'scout' && !wasActive) {
		for (const otherID in options.tracking.characterOptions) {
			if (otherID !== characterID && options.tracking.characterOptions[otherID].scout) {
				options.tracking.characterOptions[otherID] = Object.assign({}, options.tracking.characterOptions[otherID], { scout: false });
			}
		}
		$("#tracking .tracking-clone").not(container).find(".scout").removeClass("active");
	}
	options.save();
	set_tracking_text();
	if (tripwire.esi.characters[characterID]) { tripwire.esi.updateTracking(tripwire.esi.characters[characterID]); }
	if (elem.dataset.property === 'prop' || elem.dataset.property === 'higgs') {
		tracking.syncMassToolbar();
		if (tripwire.rolling) { tripwire.rolling.refreshDialog(); }
	}
});

$("#login").on("click", "#removeESI", function() {
	var characterID = options.tracking.active;

	options.tracking.active = null;
	tripwire.EVE(false, true);
	options.save();

	$("#tracking .tracking-clone[data-characterid='"+ characterID +"']").remove();

	$("#removeESI").attr("disabled", "disabled");

	if ($.isArray(tripwire.data.esi.delete)) {
		tripwire.data.esiDelete.push(characterID);
	} else {
		tripwire.data.esiDelete = [characterID];
	}
});


/** Set UI text based on the current tracked character */
$("#track").on("click", "#untrack-all", function(e) {
	e.preventDefault();
	tracking.untrackAll();
});

$("#track").on("change", "#track-online", function() {
	options.tracking.onlineOnly = this.checked;
	options.save();
	tracking.followOnline();
});

function set_tracking_text() {
	$("#track-online").prop("checked", !!options.tracking.onlineOnly);
	var character = tripwire.esi.characters[options.tracking.active];
	var characterID = character ? character.characterID : options.character.id;
	document.getElementById('user-avatar').src = 'https://images.evetech.net/characters/' + characterID + '/portrait?size=128';

	if(character) {
		const others = tracking.groupCharacters().filter(function(c) { return c.characterID != character.characterID; }).length;
		document.getElementById('user-track-name').textContent = character.characterName + (others ? ' +' + others : '');
		document.getElementById('user-track').style.display = '';
		document.getElementById('user-no-track').style.display = 'none';
	} else {
		document.getElementById('user-track').style.display = 'none';
		document.getElementById('user-no-track').style.display = '';	
	}
}
