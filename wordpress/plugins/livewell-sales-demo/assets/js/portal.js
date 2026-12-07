/**
 * Live Well portal: copy buttons with a toast, the Ready messages fill-in fields,
 * category chips and search, and simple text filters. Every page works without it.
 */
(function () {
	'use strict';

	var toast = document.querySelector('[data-lwsd-toast]');
	var timer = null;
	function say(msg) {
		if (!toast) { return; }
		toast.textContent = msg;
		toast.classList.add('is-on');
		window.clearTimeout(timer);
		timer = window.setTimeout(function () { toast.classList.remove('is-on'); }, 2200);
	}

	function copy(text, done) {
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(done, function () { fallback(text); done(); });
		} else { fallback(text); done(); }
	}
	function fallback(text) {
		var t = document.createElement('textarea');
		t.value = text; t.setAttribute('readonly', ''); t.style.position = 'absolute'; t.style.left = '-9999px';
		document.body.appendChild(t); t.select();
		try { document.execCommand('copy'); } catch (e) { /* nothing more to try */ }
		document.body.removeChild(t);
	}

	// Copy a link or a piece of text.
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-lwsd-copy-text]');
		if (b) {
			copy(b.getAttribute('data-lwsd-copy-text'), function () { say('Link copied — anyone can use it to check this certificate.'); });
			return;
		}
		b = e.target.closest('[data-lwsd-copy]');
		if (b) {
			var src = document.getElementById(b.getAttribute('data-lwsd-copy'));
			if (src) {
				copy(src.innerText.trim(), function () {
					say('Copied. Paste it into your text or email.');
					var label = b.firstChild;
					var was = label.nodeValue;
					label.nodeValue = 'Copied ✓';
					window.setTimeout(function () { label.nodeValue = was; }, 1600);
				});
			}
		}
	});

	// Simple text filter for lists of cards (certificates).
	document.querySelectorAll('[data-lwsd-filter]').forEach(function (input) {
		var items = document.querySelectorAll(input.getAttribute('data-lwsd-filter'));
		var empty = document.querySelector('[data-lwsd-filter-empty]');
		input.addEventListener('input', function () {
			var q = input.value.trim().toLowerCase();
			var shown = 0;
			items.forEach(function (el) {
				var ok = !q || (el.getAttribute('data-text') || '').indexOf(q) !== -1;
				el.hidden = !ok;
				if (ok) { shown++; }
			});
			if (empty) { empty.hidden = shown !== 0; }
		});
	});

	// Ready messages.
	var box = document.querySelector('[data-lwsd-msgs]');
	if (!box) { return; }
	var fields = box.querySelectorAll('[data-lwsd-field]');
	var msgs = box.querySelectorAll('.lwsd-msg');
	var search = box.querySelector('[data-lwsd-msg-search]');
	var emptyMsg = box.querySelector('[data-lwsd-msg-empty]');
	var cat = '';

	function esc(s) { return s.replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

	function values() {
		var v = {};
		fields.forEach(function (f) { if (f.value.trim()) { v[f.getAttribute('data-lwsd-field')] = f.value.trim(); } });
		return v;
	}

	function render() {
		var v = values();
		msgs.forEach(function (m) {
			var bubble = m.querySelector('[data-lwsd-template]');
			var tpl = bubble.getAttribute('data-lwsd-template');
			var html = esc(tpl).replace(/\[([^\]\[]{2,30})\]/g, function (all, name) {
				var key = name.toLowerCase().trim();
				return v[key] ? '<span class="lwsd-filled">' + esc(v[key]) + '</span>' : '<span class="lwsd-ph">' + esc(all) + '</span>';
			}).replace(/\n/g, '<br>');
			bubble.innerHTML = html;
			var count = m.querySelector('[data-lwsd-count]');
			if (count) {
				var n = bubble.innerText.trim().length;
				count.textContent = n + ' characters' + (n > 160 ? ' · ' + Math.ceil(n / 153) + ' texts' : ' · 1 text');
			}
		});
	}

	function filter() {
		var q = search ? search.value.trim().toLowerCase() : '';
		var shown = 0;
		msgs.forEach(function (m) {
			var okCat = !cat || (' ' + m.getAttribute('data-cats') + ' ').indexOf(' ' + cat + ' ') !== -1;
			var okQ = !q || m.getAttribute('data-text').indexOf(q) !== -1;
			m.hidden = !(okCat && okQ);
			if (!m.hidden) { shown++; }
		});
		if (emptyMsg) { emptyMsg.hidden = shown !== 0; }
	}

	fields.forEach(function (f) { f.addEventListener('input', render); });
	var clear = box.querySelector('[data-lwsd-clear]');
	if (clear) { clear.addEventListener('click', function () { fields.forEach(function (f) { f.value = ''; }); render(); }); }
	box.querySelectorAll('[data-lwsd-cat]').forEach(function (b) {
		b.addEventListener('click', function () {
			cat = b.getAttribute('data-lwsd-cat');
			box.querySelectorAll('[data-lwsd-cat]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
			filter();
		});
	});
	if (search) { search.addEventListener('input', filter); }
	render();
	filter();
}());
