// Jump mass modifiers (prop mod on, Higgs Anchor fitted) are kept per character
// in its tracking options (tracking.js) and logged with each wormhole jump that
// character makes (refresh.php -> the jumpHistory trigger). The chain toolbar
// buttons set a flag on every linked character at once.

/** A character changed ship: its old prop and higgs state no longer applies */
tripwire.resetMassOptions = function(characterID) {
	if (!characterID) { return; }
	const o = tracking.massOptions(characterID);
	if (o.prop || o.higgs) {
		tracking.setMassOptions(characterID, false, false);
		options.save();
	}
};

function toggleMassForAll(flag) {
	const ids = Object.keys(tripwire.esi.characters || {});
	if (!ids.length) {
		Notify.trigger('No linked characters. Add a character under Tracking first.', 'yellow', 5000);
		return;
	}
	const turnOn = !ids.every(function(id) { return tracking.massOptions(id)[flag]; });
	ids.forEach(function(id) {
		tracking.setMassOptions(id, flag === 'prop' ? turnOn : undefined, flag === 'higgs' ? turnOn : undefined);
	});
	options.save();
	if (tripwire.rolling) { tripwire.rolling.refreshDialog(); }
}

$("#hot-jump").click(function() { toggleMassForAll('prop'); });
$("#higgs-jump").click(function() { toggleMassForAll('higgs'); });
