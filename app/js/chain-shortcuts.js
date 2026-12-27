// Chain map shortcuts:
//  - Undo / redo buttons on the map pane's toolbar. They work the same undo
//    stack as the signature pane's (tripwire/undo.js, per viewing system), so
//    they just click those and copy their enabled state.
//  - Class hotkeys: click a node whose system isn't known yet (a new
//    signature's "leads to" a class or nothing) and press 1-6 for Class 1-6,
//    q for High-Sec, w for Low-Sec or e for Null-Sec to set where it leads.
//    With Shift held the hole is marked EOL (under 4 hours) as well.
tripwire.chainShortcuts = (function() {
	"use strict";

	var KEYS = { "1": "Class-1", "2": "Class-2", "3": "Class-3", "4": "Class-4", "5": "Class-5", "6": "Class-6",
		"q": "High-Sec", "w": "Low-Sec", "e": "Null-Sec" };
	var picked = null;    // {wormholeID, nearSigID} of the node clicked

	/** The generic system type for a key (1-6, q, w, e), or null */
	function typeForKey(key) {
		return KEYS[String(key || "").toLowerCase()] || null;
	}

	/**
	 * The type for a key event. Shift changes e.key ("!" for 1, "Q" for q) and
	 * what it changes to depends on the keyboard layout, so with Shift held the
	 * physical key (e.code) is read instead.
	 */
	function typeForEvent(e) {
		// jQuery 3.3's event object has no .code: it is on the browser's own event.
		var code = e && (e.code || (e.originalEvent && e.originalEvent.code)) || "";
		var m = e && e.shiftKey && /^(?:Digit([1-6])|Key([QWE]))$/.exec(code);
		return m ? typeForKey(m[1] || m[2]) : typeForKey(e && e.key);
	}

	/** Is a signature's system a real one (not a class or blank)? */
	function knownSystem(systemID, systems) {
		return !!(systemID && systems && systems[systemID]);
	}

	/**
	 * The update for setting where a node's wormhole leads: the far side's
	 * system becomes the generic type's index. Returns {payload, undo} or null
	 * when the wormhole is gone or the far side is a real system already.
	 * eol: mark it EOL as well (a hole already under 1 hour stays so).
	 */
	function leadsToChange(wormholeID, nearSigID, type, client, systems, generic, payloadLib, eol) {
		var wh = client.wormholes && client.wormholes[wormholeID];
		if (!wh) { return null; }
		var farID = String(wh.initialID) === String(nearSigID) ? wh.secondaryID : wh.initialID;
		var a = client.signatures[wh.initialID], b = client.signatures[wh.secondaryID], far = client.signatures[farID];
		if (!a || !b || !far || knownSystem(far.systemID, systems)) { return null; }
		var idx = generic.indexOf(type);
		if (idx < 0) { return null; }
		var recA = payloadLib.signatureRecord(a), recB = payloadLib.signatureRecord(b);
		(String(farID) === String(a.id) ? recA : recB).systemID = idx;
		var recWh = payloadLib.wormholeRecord(wh);
		if (eol && recWh.life !== "<1h") { recWh.life = "critical"; }
		return {
			payload: payloadLib.wormholeUpdatePayload(recWh, recA, recB),
			undo: [payloadLib.undoEntryFor(a.id)]
		};
	}

	function clearPick() {
		picked = null;
		if (typeof $ === "function") { $("#chainMap .hotkey-target").removeClass("hotkey-target"); }
	}

	function apply(type, eol) {
		if (!picked) { return; }
		var built = leadsToChange(picked.wormholeID, picked.nearSigID, type, tripwire.client, tripwire.systems,
			appData.genericSystemTypes, tripwire.signaturePayload, eol);
		if (!built) { clearPick(); return; }
		var systemID = viewingSystemID;
		tripwire.refresh("refresh", built.payload, function(data) {
			if (data.resultSet && data.resultSet[0].result == true) {
				tripwire.signaturePayload.recordUndo(systemID, "update", built.undo);
				if (typeof Notify !== "undefined") { Notify.trigger("Leads to " + type.replace("-", " ") + (eol ? ", EOL" : "")); }
			}
		});
		clearPick();
	}

	function syncUndoButtons() {
		$("#chain-undo").toggleClass("disabled", $("#undo").hasClass("disabled"));
		$("#chain-redo").toggleClass("disabled", $("#redo").hasClass("disabled"));
	}

	if (typeof document !== "undefined" && typeof $ === "function" && $.fn) {
		$(function() {
			// Undo / redo on the map pane follow the signature pane's buttons.
			$("body").on("click", "#chain-undo:not(.disabled)", function() { $("#undo").click(); });
			$("body").on("click", "#chain-redo:not(.disabled)", function() { $("#redo").click(); });
			if (window.MutationObserver) {
				var obs = new MutationObserver(syncUndoButtons);
				["undo", "redo"].forEach(function(id) {
					var el = document.getElementById(id);
					if (el) { obs.observe(el, { attributes: true, attributeFilter: ["class"] }); }
				});
			}
			syncUndoButtons();

			// Pick a node whose system isn't known: its outline shows it's waiting for a key.
			$(document).on("click", "#chainMap [data-nodeid]", function(e) {
				if ($(e.target).closest("a, input, button, .node-status-seg").length) { return; }
				var $n = $(this), whID = $n.attr("data-sigid"), nearID = $n.attr("data-inSigid") || $n.attr("data-insigid");
				var wh = whID && tripwire.client.wormholes && tripwire.client.wormholes[whID];
				if (!wh || !nearID) { clearPick(); return; }
				var farID = String(wh.initialID) === String(nearID) ? wh.secondaryID : wh.initialID;
				var far = tripwire.client.signatures[farID];
				if (!far || knownSystem(far.systemID, tripwire.systems)) { clearPick(); return; }
				clearPick();
				picked = { wormholeID: whID, nearSigID: nearID };
				$n.addClass("hotkey-target");
			});
			$(document).on("mousedown", function(e) {
				if (picked && !$(e.target).closest("#chainMap [data-nodeid]").length) { clearPick(); }
			});
			$(document).on("keydown", function(e) {
				if (!picked || e.ctrlKey || e.metaKey || e.altKey) { return; }
				if (e.key === "Escape") { clearPick(); return; }
				if ($(e.target).is("input, textarea, select, [contenteditable]")) { return; }
				var type = typeForEvent(e);
				if (!type) { return; }
				e.preventDefault();
				apply(type, e.shiftKey);
			});
		});
	}

	return { typeForKey: typeForKey, typeForEvent: typeForEvent, leadsToChange: leadsToChange, knownSystem: knownSystem };
})();
