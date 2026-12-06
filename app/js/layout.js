// The panel grid.
//
// The grid used to be fixed 50px cells laid out for a 1260px wide page, so
// every panel added since (Intel, Price check, Structures, Route, Fleet) was
// stacked further down and the page grew to well over two screens tall.
//
// Now the grid is a fixed number of cells (COLS x ROWS) stretched over the
// window, so a layout always fills the screen it is shown on: the default one
// fits every panel without scrolling, and a layout you arrange yourself keeps
// its proportions on a bigger or smaller monitor. Cell sizes are recomputed
// when the window is resized or the UI scale changes.
//
// PANELS is the one place that says what panels exist, where they sit by
// default and whether they are shown by default (panels.js builds the
// titles and the show/hide controls from it).

var layout = (function() {
	var COLS = 24;
	var ROWS = 16;
	var MARGIN = 5;          // gridster's margin, on every side of a cell
	var TOP = 50;            // .gridster top padding, below the fixed top bar
	var BOTTOM = 10;         // breathing room under the last row
	var SIDE = 10;           // breathing room left and right
	var MIN_CELL = [28, 22]; // below this the page scrolls rather than squash panels

	// Layouts saved before this version are set aside once (not deleted: the
	// saved copy is only replaced when you next save a layout).
	// 1: 50px cells, which would be stretched out of shape on this grid.
	// 2: the first fitted default, with Intel and Signatures the other way round.
	var VERSION = 3;

	var PANELS = [
		{id: "infoWidget",       title: "System",      col: 1,  row: 1,  sizex: 6,  sizey: 6, minx: 4, miny: 3, visible: true},
		{id: "signaturesWidget", title: "Signatures",  col: 1,  row: 7,  sizex: 6,  sizey: 5, minx: 4, miny: 2, visible: true},
		{id: "appraisalWidget",  title: "Price check", col: 1,  row: 12, sizex: 6,  sizey: 5, minx: 4, miny: 3, visible: true},
		{id: "chainWidget",      title: "Chain",       col: 7,  row: 1,  sizex: 12, sizey: 9, minx: 4, miny: 3, visible: true},
		{id: "intelWidget",      title: "Intel",       col: 7,  row: 10, sizex: 12, sizey: 7, minx: 4, miny: 3, visible: true},
		{id: "routeWidget",      title: "Route",       col: 19, row: 1,  sizex: 6,  sizey: 6, minx: 4, miny: 3, visible: true},
		{id: "fleetWidget",      title: "Fleet",       col: 19, row: 7,  sizex: 6,  sizey: 5, minx: 4, miny: 3, visible: true},
		{id: "structuresWidget", title: "Structures",  col: 19, row: 12, sizex: 6,  sizey: 5, minx: 4, miny: 3, visible: true},
		// Comments: off by default. Its data is untouched; show it again from
		// the layout menu and it drops into the first free space.
		{id: "notesWidget",      title: "Comments",    col: 1,  row: 17, sizex: 6,  sizey: 5, minx: 4, miny: 2, visible: false}
	];

	var grid = null;
	var $holder = null;

	function def(id) {
		for (var i = 0; i < PANELS.length; i++) {
			if (PANELS[i].id === id) { return PANELS[i]; }
		}
		return null;
	}

	function isVisible(id) {
		var saved = options.panels || {};
		if (Object.prototype.hasOwnProperty.call(saved, id)) { return !!saved[id]; }
		var p = def(id);
		return !p || p.visible !== false;
	}

	function savedGrid() {
		if (options.gridVersion !== VERSION) { return []; }
		var g = options.grid;
		if (!g) { return []; }
		var list = $.isArray(g) ? g : $.map(g, function(w) { return w; });
		return $.grep(list, function(w) { return w && w.id && def(w.id); });
	}

	function cellSize() {
		var zoom = parseFloat($("body").css("zoom")) || 1;
		var w = document.documentElement.clientWidth / zoom - 2 * SIDE;
		var h = window.innerHeight / zoom - TOP - BOTTOM;
		return [
			Math.max(MIN_CELL[0], Math.floor(w / COLS) - 2 * MARGIN),
			Math.max(MIN_CELL[1], Math.floor(h / ROWS) - 2 * MARGIN)
		];
	}

	// Put every panel at its saved place, or its default one, and set the
	// shown ones in the grid and the hidden ones aside so they take no space.
	function place() {
		var saved = {};
		$.each(savedGrid(), function() { saved[this.id] = this; });

		var $ul = $(".gridster > ul");
		PANELS.forEach(function(p) {
			var $w = $("#" + p.id);
			if (!$w.length) { return; }
			var s = saved[p.id];
			$w.attr({
				"data-col": s ? s.col : p.col,
				"data-row": s ? s.row : p.row,
				"data-sizex": s ? s.size_x : p.sizex,
				"data-sizey": s ? s.size_y : p.sizey,
				"data-min-sizex": p.minx,
				"data-min-sizey": p.miny
			}).css({width: "", height: ""}).removeClass("panel-hidden");

			if (isVisible(p.id)) {
				$w.appendTo($ul);
			} else {
				$w.appendTo($holder);
			}
		});
	}

	function build() {
		if (grid) {
			if (grid.resize_api) { grid.resize_api.destroy(); }
			grid.destroy();
			$(".gridster > ul > li").removeClass("gs-w player-revert").removeData("coords");
			$(".gridster .grid-resize").remove();
		}

		place();

		grid = $(".gridster ul").gridster({
			widget_selector: "li.gridWidget",
			avoid_overlapped_widgets: true,
			widget_base_dimensions: cellSize(),
			widget_margins: [MARGIN, MARGIN],
			autogrow_cols: true,
			min_rows: 1,
			helper: "clone",
			draggable: {
				start: function(e, ui) {
					$("div.gridster").width($("div.gridster ul").width());
				}
			},
			resize: {
				enabled: true,
				handle_class: "grid-resize",
				min_size: [2, 2],
				start: function(e) {
					$("div.gridster").width($("div.gridster ul").width());
				},
				stop: function(e, ui, $widget) {
					redrawContents($widget.attr("id"));
				}
			},
			serialize_params: function($w, wgd) {
				return {id: $w.attr("id"), col: wgd.col, row: wgd.row, size_x: wgd.size_x, size_y: wgd.size_y};
			}
		}).data("gridster");

		// Gridster sizes the wrapper for its own column count; let it span the
		// window again so the grid stays centred.
		$("div.gridster").css("width", "");

		if ($("#layout").hasClass("active")) {
			grid.enable();
			grid.enable_resize();
			$(".grid-resize").removeClass("hidden");
		} else {
			grid.disable();
			grid.disable_resize();
			$(".grid-resize").addClass("hidden");
		}
		$(".grid-resize").attr("data-icon", "resize");

		redrawContents();
	}

	function redrawContents(id) {
		if (!id || id === "infoWidget") {
			setTimeout(function() {
				if (typeof activity !== "undefined" && activity && activity.redraw) { activity.redraw(); }
			}, 300);
		}
		$(window).trigger("tripwire:layout");
	}

	function save() {
		options.grid = grid.serialize();
		options.gridVersion = VERSION;
		options.save();
	}

	function reset() {
		options.grid = [];
		options.gridVersion = VERSION;
		options.panels = {};
		build();
		options.save();
		if (window.tripwire && tripwire.panels) { tripwire.panels.apply(); }
	}

	function setVisible(id, on) {
		if (!options.panels) { options.panels = {}; }
		options.panels[id] = !!on;

		// Keep where everything else is. A panel being shown goes back to its
		// saved place, or its default one; gridster moves it down to free
		// space if something else is there now.
		if (grid) {
			options.grid = grid.serialize();
			options.gridVersion = VERSION;
		}
		build();
		options.save();
	}

	$holder = $('<div id="panel-holder" style="display: none"></div>').appendTo(".gridster");
	build();

	$(".gridster").css({visibility: "visible"});
	$(".gridster > *").addClass("gridster-transition");

	var resizeTimer = null;
	$(window).on("resize", function() {
		clearTimeout(resizeTimer);
		resizeTimer = setTimeout(function() {
			var dims = cellSize();
			var cur = grid.options.widget_base_dimensions;
			if (dims[0] !== cur[0] || dims[1] !== cur[1]) {
				options.grid = grid.serialize();
				options.gridVersion = VERSION;
				build();
			}
		}, 200);
	});

	// The layout menu: drag and resize while it is open, show or hide panels,
	// or go back to the default layout.
	var $menu = $(
		'<div id="layout-menu" class="toggle-panel" style="display: none">' +
			'<div class="layout-menu-title">Panels</div>' +
			'<div class="layout-menu-panels"></div>' +
			'<hr class="bar" />' +
			'<a href="#" id="layout-reset">Reset to default layout</a>' +
			'<div class="layout-menu-hint">Drag panels by their header, resize from the corner. Click the layout icon again to save.</div>' +
		'</div>'
	).appendTo("body");

	function renderMenu() {
		var $list = $menu.find(".layout-menu-panels").empty();
		PANELS.forEach(function(p) {
			if (!$("#" + p.id).length) { return; }
			var $label = $("<label></label>");
			$('<input type="checkbox" />').prop("checked", isVisible(p.id)).on("change", function() {
				setVisible(p.id, this.checked);
			}).appendTo($label);
			$label.append(document.createTextNode(" " + p.title));
			$list.append($label);
		});
	}

	function positionMenu() {
		var $btn = $("#layout");
		var zoom = parseFloat($("body").css("zoom")) || 1;
		var off = $btn.offset();
		$menu.css({
			top: (off.top + $btn.outerHeight()) / zoom + 6,
			right: Math.max(6, (document.documentElement.clientWidth / zoom) - off.left / zoom - $btn.outerWidth())
		});
	}

	$menu.on("click", "#layout-reset", function(e) {
		e.preventDefault();
		reset();
		renderMenu();
	});

	$("#layout").click(function() {
		if (!$(this).hasClass("active")) {
			grid.enable();
			grid.enable_resize();
			$(".grid-resize").removeClass("hidden");
			$(".gridster").addClass("editing");
			$(this).addClass("active");

			renderMenu();
			positionMenu();
			$menu.show();
		} else {
			grid.disable();
			grid.disable_resize();
			$(".grid-resize").addClass("hidden");
			$(".gridster").removeClass("editing");
			$(this).removeClass("active");
			$menu.hide();

			save();
		}
	});

	return {
		PANELS: PANELS,
		VERSION: VERSION,
		isVisible: isVisible,
		setVisible: setVisible,
		reset: reset,
		rebuild: build,
		grid: function() { return grid; }
	};
})();
