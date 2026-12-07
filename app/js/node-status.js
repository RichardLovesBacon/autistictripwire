// One status chip per chain map system, instead of a pill per feature.
//
// Intel (chain-intel.js), live kills (live-kills.js), fleet members (fleet.js)
// and recorded wormhole mass (rolling.js) each report what they know about a
// system with set(source, items). The chip shows the most urgent item (its
// glyph and count, coloured by its level) and "+n" for the others; the
// tooltip lists them all. Click does what the most urgent item's badge did
// (open intel, open zKillboard); right-click runs the first item that has a
// right-click action (clear intel).
//
// An item: { nodeid: systemID } or { sigid: wormhole signature id } to find
// the node, level ('danger' | 'warn' | 'good' | 'info' | 'muted'), label
// (short text such as "☠3"), tooltip (HTML), and optional click / context
// functions.
tripwire.nodeStatus = (function() {
	"use strict";

	var RANK = { danger: 4, warn: 3, good: 2, info: 1, muted: 0 };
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

	/** What the chip shows for a node's ranked items. */
	function chip(items) {
		var lead = items[0];
		return {
			level: lead.level || "muted",
			label: lead.label,
			more: items.length - 1,
			tooltip: items.map(function(i) { return i.tooltip; }).filter(Boolean).join("<hr>"),
			click: lead.click || null,
			context: (items.filter(function(i) { return i.context; })[0] || {}).context || null
		};
	}

	var current = {}; // key -> chip, for the click handlers

	// Only draw in the page (real jQuery), not under the unit tests' stand-ins.
	function inPage() { return typeof document !== "undefined" && typeof $ === "function" && !!$.fn && !!$.fn.jquery; }

	function render() {
		pending = false;
		if (!inPage()) { return; }
		$("#chainMap .node-status").each(function() { if (typeof Tooltips !== "undefined") { Tooltips.detach($(this)); } }).remove();
		current = {};
		var all = byNode();
		Object.keys(all).forEach(function(key) {
			var c = chip(all[key]);
			var sel = key.charAt(0) === "s" ? "[data-sigid='" + key.slice(2) + "']" : "[data-nodeid='" + key.slice(2) + "']";
			$("#chainMap " + sel).each(function() {
				var $b = $("<span class='node-status'></span>")
					.addClass("status-" + c.level)
					.toggleClass("clickable", !!c.click)
					.attr("data-status-key", key)
					.attr("data-tooltip", c.tooltip)
					.text(c.label);
				if (c.more) { $b.append($("<small></small>").text(" +" + c.more)); }
				var $icons = $(this).find(".nodeIcons > div").last();
				($icons.length ? $icons : $(this)).prepend($b);
				if (typeof Tooltips !== "undefined") { Tooltips.attach($b); }
			});
			current[key] = c;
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
		$(document).on("click", "#chainMap .node-status", function(e) {
			var c = current[this.getAttribute("data-status-key")];
			if (!c || !c.click) { return; }
			e.preventDefault();
			e.stopPropagation();
			c.click(e);
		});
		$(document).on("contextmenu", "#chainMap .node-status", function(e) {
			var c = current[this.getAttribute("data-status-key")];
			if (!c || !c.context) { return; }
			e.preventDefault();
			e.stopPropagation();
			if (typeof Tooltips !== "undefined" && Tooltips.close) { Tooltips.close(); }
			c.context(e);
		});
	}

	return { set: set, render: render, rank: rank, chip: chip, byNode: byNode, _reset: function() { sources = {}; } };
})();
