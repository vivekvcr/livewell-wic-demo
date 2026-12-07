/**
 * Live Well interactive slides for the WIC lesson player.
 *
 * The platform's player draws every slide (heading, narration, transcript, notes, progress).
 * For slides whose layout is "lw", this script adds the interactive part underneath the
 * heading, built from the slide's `lw` block. The plain-text version of the slide stays in
 * the page for print, search and as a fallback if this script cannot run.
 *
 * Everything is keyboard and screen-reader friendly: real buttons, ARIA tabs, live
 * announcements, and no motion when the person has asked for reduced motion.
 */
(function () {
	'use strict';

	var D = window.WIC_PLAYER;
	var slideEl = document.getElementById('wicp-slide');
	if (!D || !slideEl) { return; }

	var byId = {};
	D.modules.forEach(function (m) { m.slides.forEach(function (s) { byId[String(s.id)] = s; }); });

	var memory = {}; // slide id => state, kept while the lesson is open
	var announceEl = document.getElementById('wicp-announce');
	var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	/* ----------------------------------------------------------- helpers */

	function h(tag, attrs, kids) {
		var n = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'text') { n.textContent = v; }
			else if (k === 'html') { n.innerHTML = v; }
			else if (k === 'class') { n.className = v; }
			else if (k.indexOf('on') === 0) { n.addEventListener(k.slice(2), v); }
			else if (k === 'style' && typeof v === 'object') { Object.keys(v).forEach(function (p) { n.style.setProperty(p, v[p]); }); }
			else { n.setAttribute(k, v === true ? '' : v); }
		});
		(kids || []).forEach(function (c) {
			if (c === null || c === undefined || c === false) { return; }
			n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return n;
	}

	function say(msg) {
		if (!announceEl) { return; }
		announceEl.textContent = '';
		window.setTimeout(function () { announceEl.textContent = msg; }, 40);
	}

	function state(id, init) {
		if (!memory[id]) { memory[id] = init; }
		return memory[id];
	}

	var ICONS = {
		check: '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
		cross: '<path d="M6 6l12 12M18 6L6 18"/>',
		arrow: '<path d="M5 12h14M13 6l6 6-6 6"/>',
		clock: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
		overdue: '<path d="M12 3.5l9 16H3z"/><path d="M12 10v4M12 17v.2"/>',
		approv: '<circle cx="12" cy="12" r="8.5"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/>',
		heart: '<path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"/>',
		spark: '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5L18 18M6 18l2.5-2.5M15.5 8.5L18 6"/>',
		target: '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.5"/><circle cx="12" cy="12" r="1"/>',
		chat: '<path d="M4 5h16v11H9l-5 4z"/>',
		bulb: '<path d="M9 18h6M10 21h4"/><path d="M12 3a6 6 0 0 0-3.5 10.9V16h7v-2.1A6 6 0 0 0 12 3z"/>'
	};
	function icon(name, cls) {
		var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		s.setAttribute('viewBox', '0 0 24 24');
		s.setAttribute('aria-hidden', 'true');
		s.setAttribute('focusable', 'false');
		s.setAttribute('class', 'lw-ico' + (cls ? ' ' + cls : ''));
		s.innerHTML = ICONS[name] || ICONS.spark;
		return s;
	}

	function figure(src, alt, cls) {
		if (!src) { return null; }
		return h('figure', { 'class': 'lw-figure' + (cls ? ' ' + cls : '') }, [h('img', { src: src, alt: alt || '', loading: 'lazy' })]);
	}

	function lead(text) { return text ? h('p', { 'class': 'lw-lead', html: text }) : null; }

	function goNext() {
		var n = document.getElementById('wicp-next');
		if (n && !n.disabled) { n.click(); }
	}

	/** Animate in children when they scroll into view (no-op with reduced motion). */
	function reveal(root) {
		var els = root.querySelectorAll('[data-lw-in]');
		if (reduce || !('IntersectionObserver' in window)) {
			els.forEach(function (e) { e.classList.add('is-in'); });
			return;
		}
		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (en) {
				if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); }
			});
		}, { threshold: 0.2 });
		els.forEach(function (e) { io.observe(e); });
	}

	/* --------------------------------------------------------- renderers */

	var R = {};

	R.hero = function (b) {
		return h('div', { 'class': 'lw-hero' }, [
			figure(b.image, '', 'lw-hero__img'),
			h('div', { 'class': 'lw-hero__body' }, [
				lead(b.lead),
				h('h3', { 'class': 'lw-mini', text: 'In this module you will' }),
				h('ul', { 'class': 'lw-objectives' }, (b.objectives || []).map(function (o, i) {
					return h('li', { 'data-lw-in': '', style: { '--i': i } }, [icon('check'), h('span', { text: o })]);
				})),
				h('ul', { 'class': 'lw-meta' }, (b.meta || []).map(function (m) { return h('li', { text: m }); })),
				h('button', { type: 'button', 'class': 'lw-btn lw-btn--go', onclick: goNext }, ['Let’s begin ', icon('arrow')])
			])
		]);
	};

	R.plate = function (b, sid) {
		var st = state(sid, { seen: {}, current: null });
		var groups = b.groups || [];
		var n = groups.length;
		var NS = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(NS, 'svg');
		svg.setAttribute('viewBox', '-110 -110 220 220');
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('class', 'lw-plate__svg');
		var rim = document.createElementNS(NS, 'circle');
		rim.setAttribute('r', '106'); rim.setAttribute('class', 'lw-plate__rim');
		svg.appendChild(rim);
		var wedges = {};
		var labels = h('div', { 'class': 'lw-plate__labels' });
		groups.forEach(function (g, i) {
			var a0 = (i / n) * 2 * Math.PI - Math.PI / 2;
			var a1 = ((i + 1) / n) * 2 * Math.PI - Math.PI / 2;
			var r = 92;
			var d = 'M0 0 L' + (r * Math.cos(a0)).toFixed(2) + ' ' + (r * Math.sin(a0)).toFixed(2) +
				' A' + r + ' ' + r + ' 0 0 1 ' + (r * Math.cos(a1)).toFixed(2) + ' ' + (r * Math.sin(a1)).toFixed(2) + ' Z';
			var p = document.createElementNS(NS, 'path');
			p.setAttribute('d', d);
			p.setAttribute('fill', g.color);
			p.setAttribute('class', 'lw-plate__wedge');
			var mid = (a0 + a1) / 2;
			p.style.setProperty('--dx', (Math.cos(mid) * 7).toFixed(1) + 'px');
			p.style.setProperty('--dy', (Math.sin(mid) * 7).toFixed(1) + 'px');
			svg.appendChild(p);
			wedges[g.id] = p;
			var lx = 50 + Math.cos(mid) * 27, ly = 50 + Math.sin(mid) * 27;
			labels.appendChild(h('button', {
				type: 'button', 'class': 'lw-plate__label', 'data-id': g.id, 'aria-pressed': 'false',
				style: { left: lx + '%', top: ly + '%' },
				onclick: function () { pick(g.id); }
			}, [g.label]));
		});
		var hub = document.createElementNS(NS, 'circle');
		hub.setAttribute('r', '24'); hub.setAttribute('class', 'lw-plate__hub');
		svg.appendChild(hub);

		var panel = h('div', { 'class': 'lw-plate__panel', 'aria-live': 'polite' });
		var count = h('p', { 'class': 'lw-count' });
		var after = h('div', { 'class': 'lw-callout lw-callout--plum', hidden: true }, [
			icon('spark'), h('div', {}, [h('strong', { text: (b.after && b.after.title) || '' }), h('p', { html: (b.after && b.after.text) || '' })])
		]);

		function pick(id) {
			st.current = id;
			st.seen[id] = true;
			draw();
		}
		function draw() {
			var g = groups.filter(function (x) { return x.id === st.current; })[0];
			labels.querySelectorAll('button').forEach(function (bt) {
				var on = bt.getAttribute('data-id') === st.current;
				bt.setAttribute('aria-pressed', on ? 'true' : 'false');
				bt.classList.toggle('is-seen', !!st.seen[bt.getAttribute('data-id')]);
			});
			Object.keys(wedges).forEach(function (k) {
				wedges[k].classList.toggle('is-on', k === st.current);
				wedges[k].classList.toggle('is-dim', !!st.current && k !== st.current);
			});
			panel.innerHTML = '';
			if (g) {
				panel.style.setProperty('--group', g.color);
				panel.appendChild(h('h3', { text: g.label }));
				panel.appendChild(h('ul', { 'class': 'lw-chips' }, g.foods.map(function (f) { return h('li', { text: f }); })));
				panel.appendChild(h('p', { 'class': 'lw-tip' }, [icon('bulb'), h('span', { text: g.tip })]));
			} else {
				panel.appendChild(h('p', { 'class': 'lw-placeholder', text: 'Choose a food group on the plate to see examples.' }));
			}
			var seen = Object.keys(st.seen).length;
			count.textContent = seen + ' of ' + n + ' food groups explored';
			if (seen === n && after.hidden) { after.hidden = false; say('All five food groups explored. ' + after.textContent); }
		}
		draw();

		return h('div', { 'class': 'lw-plate' }, [
			lead(b.lead),
			h('div', { 'class': 'lw-plate__grid' }, [
				h('div', { 'class': 'lw-plate__stage' }, [svg, labels]),
				h('div', {}, [panel, count])
			]),
			after
		]);
	};

	R.mythfact = function (b, sid) {
		var st = state(sid, { answers: {} });
		var cards = b.cards || [];
		var score = h('p', { 'class': 'lw-count', 'aria-live': 'polite' });
		function tally() {
			var done = Object.keys(st.answers).length;
			var right = cards.filter(function (c, i) { return st.answers[i] === c.answer; }).length;
			score.textContent = done < cards.length ? done + ' of ' + cards.length + ' answered' : 'You got ' + right + ' of ' + cards.length + ' right.';
		}
		var list = h('ol', { 'class': 'lw-mf' }, cards.map(function (c, i) {
			var li = h('li', { 'class': 'lw-mf__card', 'data-lw-in': '', style: { '--i': i } });
			function paint() {
				li.innerHTML = '';
				var picked = st.answers[i];
				li.appendChild(h('p', { 'class': 'lw-mf__text', text: c.text }));
				if (picked === undefined) {
					li.appendChild(h('div', { 'class': 'lw-mf__btns', role: 'group', 'aria-label': 'Myth or fact?' }, ['myth', 'fact'].map(function (k) {
						return h('button', { type: 'button', 'class': 'lw-btn lw-btn--' + k, onclick: function () {
							st.answers[i] = k; paint(); tally();
							say((k === c.answer ? 'Correct. ' : 'Not quite. ') + 'It’s a ' + c.answer + '. ' + c.why);
						} }, [k === 'myth' ? 'Myth' : 'Fact']);
					})));
				} else {
					var ok = picked === c.answer;
					li.classList.add('is-done', ok ? 'is-right' : 'is-wrong');
					li.appendChild(h('div', { 'class': 'lw-mf__verdict' }, [
						icon(ok ? 'check' : 'cross'),
						h('strong', { text: (ok ? 'Right — ' : 'Not quite — ') + 'it’s a ' + c.answer + '.' }),
						h('span', { text: c.why })
					]));
				}
			}
			paint();
			return li;
		}));
		tally();
		return h('div', { 'class': 'lw-mythfact' }, [
			h('div', { 'class': 'lw-split' }, [lead(b.lead), figure(b.image, '', 'lw-figure--round')]),
			list, score
		]);
	};

	R.sorter = function (b, sid) {
		var st = state(sid, { placed: {}, picked: null });
		var items = b.items || [];
		var msg = h('p', { 'class': 'lw-sort__msg', 'aria-live': 'polite' });
		var pool = h('ul', { 'class': 'lw-sort__pool', 'aria-label': 'Foods to sort' });
		var bins = {};
		var binWrap = h('div', { 'class': 'lw-sort__bins' }, (b.buckets || []).map(function (bk, bi) {
			var ul = h('ul', { 'class': 'lw-sort__in' });
			bins[bk.id] = ul;
			var btn = h('button', { type: 'button', 'class': 'lw-sort__bin lw-sort__bin--' + bi, 'data-bucket': bk.id,
				onclick: function () { drop(bk.id); },
				ondragover: function (e) { e.preventDefault(); btn.classList.add('is-over'); },
				ondragleave: function () { btn.classList.remove('is-over'); },
				ondrop: function (e) { e.preventDefault(); btn.classList.remove('is-over'); var i = e.dataTransfer.getData('text/plain'); if (i !== '') { st.picked = parseInt(i, 10); drop(bk.id); } }
			}, [h('span', { 'class': 'lw-sort__label', text: bk.label }), ul]);
			return btn;
		}));
		function drop(bucket) {
			if (st.picked === null) { msg.textContent = 'First choose a food, then choose where it goes.'; return; }
			var it = items[st.picked];
			if (it.bucket === bucket) {
				st.placed[st.picked] = bucket;
				msg.textContent = it.text + ' — correct!';
				st.picked = null;
			} else {
				msg.textContent = 'Not quite: ' + it.text + (it.bucket === 'natural' ? ' is naturally high in folate.' : ' is one of the foods sometimes fortified with folic acid.') + ' Try the other group.';
				var chip = pool.querySelector('[data-i="' + st.picked + '"]');
				if (chip && !reduce) { chip.classList.remove('is-shake'); void chip.offsetWidth; chip.classList.add('is-shake'); }
			}
			draw();
		}
		function draw() {
			pool.innerHTML = '';
			Object.keys(bins).forEach(function (k) { bins[k].innerHTML = ''; });
			items.forEach(function (it, i) {
				if (st.placed[i]) {
					bins[st.placed[i]].appendChild(h('li', {}, [icon('check'), it.text]));
					return;
				}
				pool.appendChild(h('li', {}, [h('button', {
					type: 'button', 'class': 'lw-food', 'data-i': i, draggable: 'true', 'aria-pressed': st.picked === i ? 'true' : 'false',
					onclick: function () { st.picked = i; msg.textContent = it.text + ' selected. Now choose a group.'; draw(); },
					ondragstart: function (e) { e.dataTransfer.setData('text/plain', String(i)); st.picked = i; }
				}, [it.text])]));
			});
			var left = items.length - Object.keys(st.placed).length;
			if (!left) {
				pool.appendChild(h('li', { 'class': 'lw-sort__done' }, [icon('spark'), 'All sorted! Folate is in many everyday foods — and some staples are fortified with folic acid.']));
			}
			binWrap.querySelectorAll('.lw-sort__bin').forEach(function (bt) { bt.classList.toggle('is-ready', st.picked !== null); });
		}
		draw();
		return h('div', { 'class': 'lw-sorter' }, [
			h('div', { 'class': 'lw-split' }, [lead(b.lead), figure(b.image, '', 'lw-figure--round')]),
			h('div', { 'class': 'lw-doses' }, (b.doses || []).map(function (d, i) {
				return h('div', { 'class': 'lw-dose', 'data-lw-in': '', style: { '--i': i } }, [
					h('span', { 'class': 'lw-dose__n', text: d.n }), h('span', { 'class': 'lw-dose__u', text: d.unit }), h('span', { 'class': 'lw-dose__who', text: d.who })
				]);
			})),
			h('div', { 'class': 'lw-panel' }, [h('h3', { 'class': 'lw-mini', text: 'Sort the foods' }), h('p', { 'class': 'lw-help', text: b.prompt + ' Choose a food, then a group — or drag it.' }), pool, binWrap, msg])
		]);
	};

	R.stat = function (b, sid) {
		var st = state(sid, { step: 0 });
		var chain = b.chain || [];
		var list = h('ol', { 'class': 'lw-chain' });
		var more = h('button', { type: 'button', 'class': 'lw-btn', onclick: function () { st.step = Math.min(chain.length, st.step + 1); draw(); say(chain[st.step - 1].text); } }, ['Show the next step ', icon('arrow')]);
		function draw() {
			list.innerHTML = '';
			chain.forEach(function (c, i) {
				if (i > st.step) { return; }
				list.appendChild(h('li', { 'class': 'lw-chain__step' + (i === st.step ? ' is-new' : '') }, [h('b', { text: c.big }), h('span', { text: c.text })]));
			});
			more.hidden = st.step >= chain.length - 1;
		}
		draw();
		var bars = b.bars || {};
		var max = bars.max || 1;
		var chart = h('figure', { 'class': 'lw-bars', 'data-lw-in': '' }, [
			h('figcaption', { text: bars.title + ' (' + bars.unit + ')' }),
			h('ul', {}, (bars.rows || []).map(function (r) {
				return h('li', { 'class': r.hi ? 'is-hi' : '' }, [
					h('span', { 'class': 'lw-bars__l', text: r.label }),
					h('span', { 'class': 'lw-bars__track' }, [h('span', { 'class': 'lw-bars__fill', style: { '--w': (r.n / max * 100) + '%' } }, [h('b', { text: r.n + ' mg' })])])
				]);
			})),
			bars.note ? h('p', { 'class': 'lw-note' }, [icon('spark'), h('span', { text: bars.note })]) : null
		]);
		return h('div', { 'class': 'lw-stat' }, [
			h('div', { 'class': 'lw-stat__grid' }, [h('div', {}, [list, more]), figure(b.image, '', 'lw-figure--round')]),
			chart
		]);
	};

	R.tabs = function (b, sid) {
		var st = state(sid, { tab: 0, iron: null, vitc: null });
		var tabs = b.tabs || [];
		var tl = h('div', { role: 'tablist', 'class': 'lw-tabs__list', 'aria-label': 'Iron deficiency anemia' });
		var panel = h('div', { role: 'tabpanel', 'class': 'lw-tabs__panel', tabindex: '0' });
		var btns = tabs.map(function (t, i) {
			var id = 'lw-tab-' + sid + '-' + i;
			return h('button', { type: 'button', role: 'tab', id: id, 'class': 'lw-tab',
				onclick: function () { st.tab = i; draw(true); },
				onkeydown: function (e) {
					if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
						e.preventDefault();
						st.tab = (st.tab + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length;
						draw(true);
					}
				}
			}, [icon(t.icon), t.label]);
		});
		btns.forEach(function (x) { tl.appendChild(x); });
		function draw(focus) {
			btns.forEach(function (x, i) {
				var on = i === st.tab;
				x.setAttribute('aria-selected', on ? 'true' : 'false');
				x.tabIndex = on ? 0 : -1;
				if (on && focus) { x.focus(); }
			});
			var t = tabs[st.tab];
			panel.setAttribute('aria-labelledby', btns[st.tab].id);
			panel.className = 'lw-tabs__panel lw-tabs__panel--' + st.tab;
			panel.innerHTML = '';
			panel.appendChild(h('h3', { text: t.title }));
			panel.appendChild(h('ul', { 'class': 'lw-ticks' }, t.items.map(function (x, i) { return h('li', { style: { '--i': i } }, [icon(st.tab === 1 ? 'overdue' : 'check'), h('span', { text: x })]); })));
		}
		draw(false);

		var pair = b.pair;
		var pairEl = null;
		if (pair) {
			var out = h('div', { 'class': 'lw-pair__out', 'aria-live': 'polite' });
			var group = function (key, title, opts) {
				return h('fieldset', { 'class': 'lw-pair__set lw-pair__set--' + key }, [h('legend', { text: title })].concat(opts.map(function (o) {
					var b2 = h('button', { type: 'button', 'class': 'lw-chipbtn', 'aria-pressed': st[key] === o ? 'true' : 'false', onclick: function () {
						st[key] = o;
						b2.parentNode.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-pressed', x === b2 ? 'true' : 'false'); });
						result();
					} }, [o]);
					return b2;
				})));
			};
			var result = function () {
				out.innerHTML = '';
				if (st.iron && st.vitc) {
					out.appendChild(h('p', { 'class': 'lw-pair__plate' }, [h('b', { text: st.iron }), ' + ', h('b', { text: st.vitc }), icon('heart')]));
					out.appendChild(h('p', { text: 'A great pair. The vitamin C in ' + st.vitc.toLowerCase() + ' helps the body absorb the iron in ' + st.iron.toLowerCase() + '.' }));
				} else {
					out.appendChild(h('p', { 'class': 'lw-placeholder', text: 'Choose one of each to build the meal.' }));
				}
			};
			result();
			pairEl = h('section', { 'class': 'lw-pair lw-panel' }, [
				h('h3', { 'class': 'lw-mini', text: pair.title }), h('p', { 'class': 'lw-help', text: pair.text }),
				h('div', { 'class': 'lw-pair__grid' }, [group('iron', 'Iron food', pair.iron), group('vitc', 'Vitamin C food', pair.vitc), out])
			]);
		}
		return h('div', { 'class': 'lw-tabs' }, [
			h('div', { 'class': 'lw-split lw-split--wide' }, [lead(b.lead), figure(b.image, b.alt, 'lw-figure--plain')]),
			h('div', { 'class': 'lw-tabs__box' }, [tl, panel]),
			pairEl
		]);
	};

	R.compare = function (b, sid) {
		var st = state(sid, { teen: false });
		var max = Math.max.apply(null, (b.rows || []).map(function (r) { return Math.max(r.a, r.b); }));
		var sw = h('button', { type: 'button', role: 'switch', 'class': 'lw-switch', 'aria-checked': 'false', onclick: function () { st.teen = !st.teen; draw(); say(st.teen ? 'Showing pregnant teen needs.' : 'Showing adult pregnancy needs.'); } }, [
			h('span', { 'class': 'lw-switch__a', text: b.a }), h('span', { 'class': 'lw-switch__knob', 'aria-hidden': 'true' }), h('span', { 'class': 'lw-switch__b', text: b.b })
		]);
		var rows = h('ul', { 'class': 'lw-cmp' });
		function draw() {
			sw.setAttribute('aria-checked', st.teen ? 'true' : 'false');
			rows.innerHTML = '';
			(b.rows || []).forEach(function (r) {
				var v = st.teen ? r.b : r.a;
				var txt = st.teen ? r.b + ' mg' : (r.a_text || r.a + ' mg');
				var diff = r.b - r.a;
				rows.appendChild(h('li', { 'class': st.teen ? 'is-teen' : '' }, [
					h('span', { 'class': 'lw-cmp__l', text: r.label }),
					h('span', { 'class': 'lw-cmp__track' }, [h('span', { 'class': 'lw-cmp__fill', style: { '--w': (v / max * 100) + '%' } })]),
					h('span', { 'class': 'lw-cmp__v' }, [h('b', { text: txt }), st.teen && diff > 0 ? h('small', { text: '+' + diff + ' mg' }) : null])
				]));
			});
		}
		draw();
		return h('div', { 'class': 'lw-compare' }, [
			h('div', { 'class': 'lw-split' }, [lead(b.lead), figure(b.image, '', 'lw-figure--round')]),
			h('div', { 'class': 'lw-panel' }, [
				h('div', { 'class': 'lw-cmp__head' }, [h('h3', { 'class': 'lw-mini', text: 'Daily needs (' + b.unit + ')' }), sw]),
				rows
			]),
			h('div', { 'class': 'lw-risks' }, [
				h('ul', { 'class': 'lw-ticks lw-ticks--warn' }, (b.risks || []).map(function (r) { return h('li', {}, [icon('overdue'), h('span', { text: r })]); })),
				h('p', { 'class': 'lw-callout lw-callout--sage' }, [icon('heart'), h('span', { text: b.support })])
			])
		]);
	};

	R.scenario = function (b, sid) {
		var st = state(sid, { step: 0, log: [], done: false });
		var steps = b.steps || [];
		var chat = h('ol', { 'class': 'lw-chat', 'aria-live': 'polite' });
		var opts = h('div', { 'class': 'lw-chat__opts' });
		var tip = h('p', { 'class': 'lw-callout lw-callout--sky', hidden: true }, [icon('bulb'), h('span', { text: b.tip || '' })]);
		var who = (b.who || '').split('·')[0].trim();

		function bubble(kind, text, extra) {
			var li = h('li', { 'class': 'lw-chat__row lw-chat__row--' + kind + (extra ? ' ' + extra : '') });
			if (kind === 'them') { li.appendChild(h('img', { 'class': 'lw-chat__ava', src: b.image, alt: '' })); }
			li.appendChild(h('div', { 'class': 'lw-chat__bubble' }, [h('span', { 'class': 'lw-chat__who', text: kind === 'them' ? who : (kind === 'me' ? 'You' : '') }), h('span', { text: text })]));
			return li;
		}
		function draw() {
			chat.innerHTML = '';
			st.log.forEach(function (e) {
				if (e.k === 'fb') {
					chat.appendChild(h('li', { 'class': 'lw-chat__fb ' + (e.best ? 'is-best' : 'is-not') }, [icon(e.best ? 'check' : 'cross'), h('div', {}, [h('strong', { text: e.best ? 'Great response' : 'Not the best response' }), h('span', { text: e.text })])]));
				} else {
					chat.appendChild(bubble(e.k, e.text));
				}
			});
			opts.innerHTML = '';
			if (st.done) {
				tip.hidden = false;
				opts.appendChild(h('p', { 'class': 'lw-sort__done' }, [icon('spark'), 'Conversation complete — nicely done.']));
				return;
			}
			var s = steps[st.step];
			opts.appendChild(h('p', { 'class': 'lw-mini', text: s.ask }));
			s.options.forEach(function (o) {
				opts.appendChild(h('button', { type: 'button', 'class': 'lw-reply', onclick: function () { choose(o); } }, [o.text]));
			});
		}
		function choose(o) {
			var s = steps[st.step];
			st.log.push({ k: 'me', text: o.text });
			st.log.push({ k: 'fb', best: o.best, text: o.why });
			if (o.best) {
				if (s.reply) { st.log.push({ k: 'them', text: s.reply }); }
				st.step++;
				if (st.step < steps.length) { st.log.push({ k: 'them', text: steps[st.step].says }); } else { st.done = true; }
			}
			say((o.best ? 'Great response. ' : 'Not the best response. ') + o.why);
			draw();
			var last = chat.lastElementChild;
			if (last && last.scrollIntoView) { last.scrollIntoView({ block: 'nearest', behavior: reduce ? 'auto' : 'smooth' }); }
		}
		if (!st.log.length && steps.length) { st.log.push({ k: 'them', text: steps[0].says }); }
		draw();
		return h('div', { 'class': 'lw-scenario' }, [
			h('div', { 'class': 'lw-scenario__head' }, [h('img', { src: b.image, alt: '', 'class': 'lw-scenario__photo' }), h('div', {}, [h('p', { 'class': 'lw-mini', text: 'Practice conversation' }), h('p', { 'class': 'lw-scenario__who', text: b.who }), h('p', { 'class': 'lw-help', text: b.note })])]),
			h('div', { 'class': 'lw-panel lw-chat__wrap' }, [chat, opts]),
			tip
		]);
	};

	R.takeaways = function (b) {
		var tones = ['peach', 'sky', 'butter', 'sage', 'blush'];
		return h('div', { 'class': 'lw-take' }, [
			lead(b.lead),
			h('ol', { 'class': 'lw-take__grid' }, (b.items || []).map(function (it, i) {
				return h('li', { 'class': 'lw-take__card lw-t--' + tones[i % tones.length], 'data-lw-in': '', style: { '--i': i } }, [
					h('span', { 'class': 'lw-take__big', text: it.big }), h('span', { 'class': 'lw-take__small', text: it.small }), h('p', { text: it.text })
				]);
			})),
			b.next ? h('p', { 'class': 'lw-next' }, [icon('arrow'), h('span', { text: b.next })]) : null
		]);
	};

	/* ------------------------------------------------------------ mount */

	function currentId() {
		try { return new URL(window.location.href).searchParams.get('slide'); } catch (e) { return null; }
	}

	function mount() {
		var id = currentId();
		var s = id ? byId[id] : null;
		var results = slideEl.classList.contains('wicp-slide--results'); // the player's "Course complete" screen
		var has = !results && s && s.layout === 'lw' && s.lw && R[s.lw.type];
		slideEl.classList.toggle('lw-on', !!has);
		if (!has) { return; }
		if (slideEl.querySelector('.lw-block[data-for="' + id + '"]')) { return; }
		var root = h('div', { 'class': 'lw-block lw-block--' + s.lw.type, 'data-for': id });
		try {
			root.appendChild(R[s.lw.type](s.lw, id));
		} catch (err) {
			slideEl.classList.remove('lw-on'); // the plain-text version stays visible
			if (window.console) { window.console.error(err); }
			return;
		}
		var content = slideEl.querySelector('.wicp-content');
		if (content) { content.setAttribute('hidden', ''); }
		slideEl.appendChild(root);
		reveal(root);
	}

	var queued = false;
	new MutationObserver(function () {
		if (queued) { return; }
		queued = true;
		window.requestAnimationFrame(function () { queued = false; mount(); });
	}).observe(slideEl, { childList: true });
	mount();
}());
