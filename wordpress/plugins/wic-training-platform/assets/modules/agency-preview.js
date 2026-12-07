/**
 * Look-and-feel preview: re-renders a sample of the portal from the form's values as they
 * change, and previews the same contrast checks the server enforces on save (white text on
 * primary and accent, text and links on the background, the accent focus ring). Nothing is saved until the form is submitted.
 */
(function () {
	'use strict';

	function lum(hex) {
		var m = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(hex || '');
		if (!m) { return null; }
		var h = m[1].length === 3 ? m[1].replace(/./g, '$&$&') : m[1];
		var c = [0, 2, 4].map(function (i) {
			var v = parseInt(h.substr(i, 2), 16) / 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
		});
		return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
	}

	function ratio(a, b) {
		var la = lum(a), lb = lum(b);
		if (la === null || lb === null) { return null; }
		var hi = Math.max(la, lb), lo = Math.min(la, lb);
		return (hi + 0.05) / (lo + 0.05);
	}

	document.querySelectorAll('[data-wic-brand-form]').forEach(function (form) {
		var box = form.querySelector('[data-wic-brand-preview]');
		if (!box) { return; }
		var frame = box.querySelector('[data-preview-frame]');
		var nameEl = box.querySelector('[data-preview-name]');
		var logo = box.querySelector('[data-preview-logo]');
		var out = box.querySelector('[data-preview-contrast]');

		function val(key) {
			var f = form.querySelector('[data-brand="' + key + '"]');
			return f ? f.value.trim() : '';
		}

		function update() {
			var p = val('color_primary') || '#1f5f8b';
			var a = val('color_accent') || '#e0a100';
			var ink = val('color_ink') || '#1d2430';
			var bg = val('color_surface') || '#ffffff';
			frame.style.setProperty('--pv-primary', p);
			frame.style.setProperty('--pv-accent', a);
			frame.style.setProperty('--pv-ink', ink);
			frame.style.setProperty('--pv-surface', bg);
			if (val('name')) { nameEl.textContent = val('name'); }
			var url = val('logo_url');
			if (url && /^https?:\/\//i.test(url)) {
				logo.src = url;
				logo.alt = val('name') || '';
				logo.hidden = false;
			} else {
				logo.hidden = true;
				logo.removeAttribute('src');
			}
			// The same pairs and thresholds the server enforces (WIC_Agency::contrast_failures):
			// a failing combination is refused on save, so this line is a preview, not the check.
			var checks = [
				['White text on the primary colour:', ratio('#ffffff', p), 4.5],
				['White button text on the accent colour:', ratio('#ffffff', a), 4.5],
				['Text on the background:', ratio(ink, bg), 4.5],
				['Links (primary colour) on the background:', ratio(p, bg), 4.5],
				['Accent focus ring on the background:', ratio(a, bg), 3]
			];
			var parts = [];
			var fail = false;
			checks.forEach(function (c) {
				if (c[1] === null) { return; }
				// Floor to two places, as the server does, so the preview never says "passes" for a refused pair.
				var ok = c[1] + 1e-9 >= c[2];
				fail = fail || !ok;
				parts.push(c[0] + ' ' + (Math.floor(c[1] * 100) / 100).toFixed(2) + ':1 — ' + (ok ? 'passes AA' : 'FAILS AA (needs ' + c[2].toFixed(1) + ':1) — will not be saved'));
			});
			out.textContent = parts.join(' · ');
			out.classList.toggle('is-fail', fail);
		}

		form.addEventListener('input', update);
		form.addEventListener('change', update);
		update();
	});
})();
