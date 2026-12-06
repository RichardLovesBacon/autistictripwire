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
		
		return $clone;
	},
	defaultCharacterOptions: { show: true, showShip: true, group: true, scout: false },

	/** A character's options with defaults filled in (older saved options have no `group` key) */
	characterOptions: function(characterID) {
		return Object.assign({}, tracking.defaultCharacterOptions, options.tracking.characterOptions[characterID] || {});
	},

	/** Is this character in the tracked group (group navigation + automapping)? */
	isGrouped: function(characterID) {
		return tracking.characterOptions(characterID).group !== false;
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
function set_tracking_text() {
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
