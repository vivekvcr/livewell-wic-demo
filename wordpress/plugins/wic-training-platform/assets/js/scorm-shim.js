/*
 * Minimal SCORM runtime for imported packages (#34).
 *
 * Injected at the top of every package page served by WIC_Scorm::serve(). The page runs in a
 * sandboxed, unique-origin frame, so it cannot reach the player's window; this file defines
 * window.API (SCORM 1.2) and window.API_1484_11 (SCORM 2004) inside the frame, answers
 * GetValue from a local copy seeded by the server (window.WIC_SCORM_INIT), and posts every
 * change to the lesson player (window.top, or the opener for a pop-out) on Commit/Finish.
 * The player relays it to /wic/v1/scorm/commit, where status and score are decided.
 */
(function () {
	'use strict';

	var init = window.WIC_SCORM_INIT || {};
	var data = {};
	var k;
	for (k in (init.data || {})) { if (Object.prototype.hasOwnProperty.call(init.data, k)) { data[k] = String(init.data[k]); } }
	var dirty = {};
	var target = window.top !== window ? window.top : window.opener;
	var origin = init.origin || '*';
	var state = { started: false, ended: false, err: 0 };

	function post(type, finished) {
		if (!target) { return; }
		var msg = { wicScorm: 1, type: type, slide: init.slide, data: dirty, finished: !!finished };
		try { target.postMessage(msg, origin); } catch (e) { /* the player has gone */ }
		dirty = {};
	}

	var RO12 = ['cmi.core.student_id', 'cmi.core.student_name', 'cmi.core.credit', 'cmi.core.entry', 'cmi.core.total_time', 'cmi.core.lesson_mode', 'cmi.launch_data', 'cmi.student_data.mastery_score', 'cmi._version'];
	var WO12 = ['cmi.core.exit', 'cmi.core.session_time'];
	var RO04 = ['cmi.learner_id', 'cmi.learner_name', 'cmi.credit', 'cmi.entry', 'cmi.total_time', 'cmi.mode', 'cmi.launch_data', 'cmi.scaled_passing_score', 'cmi.completion_threshold', 'cmi._version'];
	var WO04 = ['cmi.exit', 'cmi.session_time'];

	data['cmi._version'] = init.version === '2004' ? '1.0' : '3.4';
	data['cmi.core._children'] = 'student_id,student_name,lesson_location,credit,lesson_status,entry,score,total_time,lesson_mode,exit,session_time';
	data['cmi.core.score._children'] = 'raw,min,max';
	data['cmi.score._children'] = 'scaled,raw,min,max';

	function countOf(key) {
		// "cmi.interactions._count": how many "cmi.interactions.N." indexes have been set.
		var base = key.replace(/\._count$/, '.');
		var max = -1;
		Object.keys(data).forEach(function (x) {
			if (x.indexOf(base) === 0) {
				var n = parseInt(x.slice(base.length), 10);
				if (!isNaN(n) && n > max) { max = n; }
			}
		});
		return String(max + 1);
	}

	function get(key, ro, wo, notInit, notImpl, writeOnly) {
		if (!state.started || state.ended) { state.err = notInit; return ''; }
		key = String(key);
		if (wo.indexOf(key) !== -1) { state.err = writeOnly; return ''; }
		state.err = 0;
		if (/\._count$/.test(key)) { return countOf(key); }
		if (Object.prototype.hasOwnProperty.call(data, key)) { return data[key]; }
		if (/^(cmi\.core\.lesson_location|cmi\.location|cmi\.suspend_data|cmi\.core\.score\.(raw|min|max)|cmi\.score\.(scaled|raw|min|max)|cmi\.comments|cmi\.progress_measure)$/.test(key)) { return ''; }
		if (/^(cmi|adl)\./.test(key)) { return ''; }
		state.err = notImpl;
		return '';
	}

	function set(key, value, ro, notInit, readOnly, badKey) {
		if (!state.started || state.ended) { state.err = notInit; return 'false'; }
		key = String(key);
		if (ro.indexOf(key) !== -1) { state.err = readOnly; return 'false'; }
		if (!/^(cmi|adl)\.[A-Za-z0-9_.]+$/.test(key) || /\._(count|children)$/.test(key)) { state.err = badKey; return 'false'; }
		data[key] = String(value);
		dirty[key] = String(value);
		state.err = 0;
		return 'true';
	}

	var messages = { 0: 'No error', 101: 'General exception', 103: 'Already initialized', 104: 'Content instance terminated', 112: 'Termination before initialization', 113: 'Termination after termination', 122: 'Retrieve data before initialization', 123: 'Retrieve data after termination', 132: 'Store data before initialization', 133: 'Store data after termination', 142: 'Commit before initialization', 143: 'Commit after termination', 201: 'Invalid argument', 301: 'Not initialized', 351: 'General set failure', 401: 'Not implemented / undefined data model element', 403: 'Element is read only', 404: 'Element is write only', 405: 'Element is write only' };
	function errString(c) { return messages[parseInt(c, 10)] || ''; }

	// SCORM 1.2
	var api12 = {
		LMSInitialize: function () {
			if (state.started && !state.ended) { state.err = 101; return 'false'; }
			state.started = true; state.ended = false; state.err = 0;
			if (!data['cmi.core.lesson_status'] || data['cmi.core.lesson_status'] === 'not attempted') {
				data['cmi.core.lesson_status'] = 'incomplete';
				dirty['cmi.core.lesson_status'] = 'incomplete';
			}
			post('initialize', false);
			return 'true';
		},
		LMSFinish: function () {
			if (!state.started || state.ended) { state.err = 301; return 'false'; }
			post('commit', true);
			state.ended = true; state.err = 0;
			return 'true';
		},
		LMSGetValue: function (key) { return get(key, RO12, WO12, 301, 401, 404); },
		LMSSetValue: function (key, value) { return set(key, value, RO12, 301, 403, 201); },
		LMSCommit: function () {
			if (!state.started || state.ended) { state.err = 301; return 'false'; }
			post('commit', false); state.err = 0; return 'true';
		},
		LMSGetLastError: function () { return String(state.err); },
		LMSGetErrorString: function (c) { return errString(c); },
		LMSGetDiagnostic: function (c) { return errString(c === '' || c === undefined ? state.err : c); }
	};

	// SCORM 2004
	var navRequest = '';
	var api2004 = {
		Initialize: function () {
			if (state.ended) { state.err = 104; return 'false'; }
			if (state.started) { state.err = 103; return 'false'; }
			state.started = true; state.err = 0;
			post('initialize', false);
			return 'true';
		},
		Terminate: function () {
			if (!state.started) { state.err = 112; return 'false'; }
			if (state.ended) { state.err = 113; return 'false'; }
			navRequest = data['adl.nav.request'] || '';
			post('commit', true);
			state.ended = true; state.err = 0;
			if (navRequest && navRequest !== '_none_' && target) {
				try { target.postMessage({ wicScorm: 1, type: 'nav', slide: init.slide, request: navRequest }, origin); } catch (e) { /* ignore */ }
			}
			return 'true';
		},
		GetValue: function (key) {
			if (!state.started) { state.err = 122; return ''; }
			if (state.ended) { state.err = 123; return ''; }
			return get(key, RO04, WO04, 122, 401, 405);
		},
		SetValue: function (key, value) {
			if (!state.started) { state.err = 132; return 'false'; }
			if (state.ended) { state.err = 133; return 'false'; }
			return set(key, value, RO04, 132, 404, 401);
		},
		Commit: function () {
			if (!state.started) { state.err = 142; return 'false'; }
			if (state.ended) { state.err = 143; return 'false'; }
			post('commit', false); state.err = 0; return 'true';
		},
		GetLastError: function () { return String(state.err); },
		GetErrorString: function (c) { return errString(c); },
		GetDiagnostic: function (c) { return errString(c === '' || c === undefined ? state.err : c); }
	};

	/*
	 * Fixed properties: many SCOs declare their own global `var API = null;` before looking for
	 * the LMS. In a real LMS that is harmless because the API lives on a parent window; here
	 * the parent is another origin, so the API has to live on this window and must survive it.
	 */
	[['API', api12], ['API_1484_11', api2004]].forEach(function (p) {
		try {
			Object.defineProperty(window, p[0], { value: p[1], writable: false, configurable: false, enumerable: true });
		} catch (e) { window[p[0]] = p[1]; }
	});

	// A SCO that closes without LMSFinish/Terminate still keeps what it saved.
	window.addEventListener('pagehide', function () {
		if (state.started && !state.ended && Object.keys(dirty).length) { post('commit', false); }
	});
})();
