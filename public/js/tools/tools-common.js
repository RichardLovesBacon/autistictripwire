// Small helpers shared by the standalone tools pages (intel.php, appraisal.php).
// Plain browser JS, no build step: these pages don't load the app bundle.
window.tpTools = (function() {
	"use strict";

	// 15210.83 -> "15.2k", 450100000 -> "450.1m", 1.2e9 -> "1.2b"
	function isk(v) {
		v = Number(v) || 0;
		var a = Math.abs(v);
		if (a >= 1e12) { return (v / 1e12).toFixed(2) + "t"; }
		if (a >= 1e9) { return (v / 1e9).toFixed(2) + "b"; }
		if (a >= 1e6) { return (v / 1e6).toFixed(1) + "m"; }
		if (a >= 1e3) { return (v / 1e3).toFixed(1) + "k"; }
		return v.toFixed(a > 0 && a < 100 ? 2 : 0);
	}

	function iskFull(v) {
		return (Number(v) || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " ISK";
	}

	// el("a", {href: "...", text: "x"}, [children]) -- never parses HTML.
	function el(tag, attrs, children) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function(k) {
			if (k === "text") { e.textContent = attrs[k]; }
			else if (k === "className") { e.className = attrs[k]; }
			else if (attrs[k] !== null && attrs[k] !== undefined) { e.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function(c) { if (c) { e.appendChild(typeof c === "string" ? document.createTextNode(c) : c); } });
		return e;
	}

	function json(url, body) {
		var opts = { credentials: "same-origin", headers: { Accept: "application/json" } };
		if (body !== undefined) {
			opts.method = "POST";
			opts.headers["Content-Type"] = "application/json";
			opts.body = JSON.stringify(body);
		}
		return fetch(url, opts).then(function(r) {
			if (r.status === 403) { throw new Error("Your Tripwire session has ended. Log in again in the main window."); }
			return r.json().catch(function() { return {}; }).then(function(data) {
				if (!r.ok) { throw new Error(data.error || ("HTTP " + r.status)); }
				return data;
			});
		});
	}

	// Run the look-up shortly after a paste lands in the textarea.
	function onPaste(textarea, checkbox, run) {
		textarea.addEventListener("paste", function() {
			if (checkbox && !checkbox.checked) { return; }
			setTimeout(run, 0);
		});
		textarea.addEventListener("keydown", function(e) {
			if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); run(); }
		});
	}

	return { isk: isk, iskFull: iskFull, el: el, json: json, onPaste: onPaste };
})();
