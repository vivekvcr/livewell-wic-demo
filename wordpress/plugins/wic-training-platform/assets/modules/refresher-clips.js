/**
 * Refresher clips: record a watch when a library video plays to the end.
 * The "I have watched this" button stays as the fallback for embedded and linked clips.
 */
(function () {
	'use strict';
	if (typeof WIC_PORTAL === 'undefined') { return; }
	document.addEventListener('ended', function (e) {
		var v = e.target;
		if (!v || !v.getAttribute || !v.getAttribute('data-wic-clip') || v.getAttribute('data-wic-sent')) { return; }
		v.setAttribute('data-wic-sent', '1');
		fetch(WIC_PORTAL.rest.replace(/\/$/, '') + '/clip-watched', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': WIC_PORTAL.nonce },
			body: JSON.stringify({ clip: parseInt(v.getAttribute('data-wic-clip'), 10) })
		}).catch(function () {});
	}, true);
}());
