// One status tag per chain map system, hanging off the node's top-left
// corner so it never covers the system's class, name or icons.
//
// Intel (chain-intel.js), live kills (live-kills.js), fleet members (fleet.js)
// and recorded wormhole mass (rolling.js) each report what they know about a
// system with set(source, items). The tag shows each item as its own small
// segment (glyph and count, coloured by its level), most urgent first, at
// most MAX_SHOWN of them and "+n" for the rest. Each segment keeps its own
// tooltip, click (open intel, open zKillboard) and right-click (clear intel).
//
// An item: { nodeid: systemID } or { sigid: wormhole signature id } to find
// the node, level ('danger' | 'warn' | 'good' | 'info' | 'muted'), label
// (short text such as "☠3"), tooltip (HTML), and optional click / context
// functions. flash: 'danger' or 'good' puts a flashing red or green border
// round the whole tag (a kill that just landed: hostile, or by the mask's own
// pilots); red wins when items disagree.
tripwire.nodeStatus = (function() {
	"use strict";

	var RANK = { danger: 4, warn: 3, good: 2, info: 1, muted: 0 };
	var MAX_SHOWN = 3;
	// Which feature leads when two items are equally urgent.
	var SOURCE_ORDER = { kills: 0, intel: 1, mass: 2, fleet: 3 };
	var sources = {}; // source -> [item]
	var pending = false;

	/** Items for one node, most urgent first. */
	function rank(items) {
		return items.slice().sort(function(a, b) {
			var d = (RANK[b.level] || 0) - (RANK[a.level] || 0);
			if (d) { return d; }
			return (SOURCE_ORDER[a.source] !== undefined ? SOURCE_ORDER[a.source] : 9) - (SOURCE_ORDER[b.source] !== undefined ? SOURCE_ORDER[b.source] : 9);
		});
	}

	/** Group every source's items by node: "n:<systemID>" or "s:<sigid>" -> ranked items. */
	function byNode() {
		var out = {};
		Object.keys(sources).forEach(function(source) {
			sources[source].forEach(function(item) {
				var key = item.sigid ? "s:" + item.sigid : "n:" + item.nodeid;
				(out[key] = out[key] || []).push(Object.assign({ source: source }, item));
			});
		});
		Object.keys(out).forEach(function(k) { out[k] = rank(out[k]); });
		return out;
	}

	/** What the tag shows for a node's ranked items: the first MAX_SHOWN, and how many more. */
	function tag(items) {
		var shown = items.slice(0, MAX_SHOWN), hidden = items.slice(MAX_SHOWN);
		return {
			shown: shown,
			more: hidden.length,
			moreTooltip: hidden.map(function(i) { return i.tooltip; }).filter(Boolean).join("<hr>")
		};
	}

	var current = {}; // "key|index" -> item, for the click handlers

	// Only draw in the page (real jQuery), not under the unit tests' stand-ins.
	function inPage() { return typeof document !== "undefined" && typeof $ === "function" && !!$.fn && !!$.fn.jquery; }

	function render() {
		pending = false;
		if (!inPage()) { return; }
		$("#chainMap .node-status, #chainMap .node-status-seg").each(function() { if (typeof Tooltips !== "undefined") { Tooltips.detach($(this)); } });
		$("#chainMap .node-status").remove();
		current = {};
		var all = byNode();
		Object.keys(all).forEach(function(key) {
			var t = tag(all[key]);
			var sel = key.charAt(0) === "s" ? "[data-sigid='" + key.slice(2) + "']" : "[data-nodeid='" + key.slice(2) + "']";
			$("#chainMap " + sel).each(function() {
				var flash = all[key].some(function(i) { return i.flash === "danger" || i.flash === true; }) ? "danger" : (all[key].some(function(i) { return i.flash === "good"; }) ? "good" : null);
				var $tag = $("<span class='node-status'></span>").toggleClass("node-status-flash", !!flash).toggleClass("node-status-flash-good", flash === "good");
				t.shown.forEach(function(item, i) {
					current[key + "|" + i] = item;
					var $seg = $("<span class='node-status-seg'></span>")
						.addClass("status-" + (item.level || "muted"))
						.toggleClass("clickable", !!item.click)
						.attr("data-status-ref", key + "|" + i)
						.attr("data-tooltip", item.tooltip || "")
						.text(item.label);
					$tag.append($seg);
				});
				if (t.more) {
					$tag.append($("<span class='node-status-seg node-status-more'></span>").attr("data-tooltip", t.moreTooltip).text("+" + t.more));
				}
				$(this).append($tag);
				if (typeof Tooltips !== "undefined") { Tooltips.attach($tag.find("[data-tooltip]")); }
			});
		});
	}

	/** Replace one source's items and redraw (once per tick, however many sources report). */
	function set(source, items) {
		sources[source] = items || [];
		if (pending || !inPage()) { return; }
		pending = true;
		setTimeout(render, 0);
	}

	if (inPage()) {
		$(document).on("click", "#chainMap .node-status-seg", function(e) {
			var item = current[this.getAttribute("data-status-ref")];
			e.stopPropagation(); // never select or drag the node under the tag
			if (!item || !item.click) { return; }
			e.preventDefault();
			item.click(e);
		});
		$(document).on("contextmenu", "#chainMap .node-status-seg", function(e) {
			var item = current[this.getAttribute("data-status-ref")];
			if (!item || !item.context) { return; }
			e.preventDefault();
			e.stopPropagation();
			if (typeof Tooltips !== "undefined" && Tooltips.close) { Tooltips.close(); }
			item.context(e);
		});
	}

	return { set: set, render: render, rank: rank, tag: tag, byNode: byNode, _reset: function() { sources = {}; } };
})();
