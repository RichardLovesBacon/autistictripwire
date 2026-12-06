// Panel titles and show/hide.
//
// The registry itself (ids, titles, default places and visibility) is
// layout.PANELS in layout.js, which has to know it before the grid is built.
// This file adds the card titles and the hide control.

tripwire.panels = (function() {
    // Positions, sizes and default visibility live with the grid in layout.js.
    var PANELS = layout.PANELS;

    var isVisible = layout.isVisible;

    // Hidden panels are taken out of the grid by layout.js; this only keeps
    // the class in step for anything styling on it.
    function apply() {
        PANELS.forEach(function(p) {
            $("#" + p.id).toggleClass("panel-hidden", !isVisible(p.id));
        });
    }

    function setVisible(id, on) {
        layout.setVisible(id, on);
        apply();
    }

    function toggle(id) { setVisible(id, !isVisible(id)); }

    // Give each panel a titled header so it reads as a card rather than an
    // unlabelled box, and a control to put it away. Runs once; the title is
    // prepended into the existing .controls bar so no markup moves.
    function decorate() {
        PANELS.forEach(function(p) {
            var $w = $("#" + p.id);
            if (!$w.length) { return; }
            var $controls = $w.children(".controls").first();
            if (!$controls.length || $controls.children(".panel-title").length) { return; }

            $controls.prepend($('<span class="panel-title"></span>').text(p.title));

            $('<span class="panel-hide" role="button" tabindex="0" ' +
              'data-tooltip="Hide this panel">&times;</span>')
                .on("click keydown", function(e) {
                    if (e.type === "keydown" && e.key !== "Enter" && e.key !== " ") { return; }
                    e.preventDefault();
                    setVisible(p.id, false);
                })
                .appendTo($controls);
        });
    }

    $(function() {
        decorate();
        apply();
    });

    return {
        all: function() { return PANELS.slice(); },
        isVisible: isVisible,
        setVisible: setVisible,
        toggle: toggle,
        apply: apply
    };
})();
