/**
 * Training videos: day stepper, status filters, sorting, collapsible days and the popup
 * YouTube player with server-side progress.
 *
 * One state map (video id => status) drives the stepper, the day counts and the unlock of
 * the Training Confirmation row. Rows are only a view of it, so reloading them through a
 * filter never breaks the live unlock. All row events are delegated for the same reason.
 */
( function () {
	'use strict';

	var C = window.WIC_TV;
	if ( ! C ) {
		return;
	}
	var T = C.i18n;
	var state = C.state || {};
	var days = C.days || {};
	var optional = ( C.optional || [] ).map( Number ); // Shown, but not needed for the confirmation.
	var YT_PLAYING = 1, YT_PAUSED = 2, YT_ENDED = 0;

	function qs( sel, el ) { return ( el || document ).querySelector( sel ); }
	function qsa( sel, el ) { return Array.prototype.slice.call( ( el || document ).querySelectorAll( sel ) ); }

	function clock( s ) {
		s = Math.max( 0, Math.floor( s || 0 ) );
		var h = Math.floor( s / 3600 ), m = Math.floor( ( s % 3600 ) / 60 ), r = s % 60;
		var mm = h ? String( m ).padStart( 2, '0' ) : String( m );
		return ( h ? h + ':' : '' ) + mm + ':' + String( r ).padStart( 2, '0' );
	}

	function url( path, params ) {
		var u = C.rest + path;
		if ( params ) {
			u += ( u.indexOf( '?' ) === -1 ? '?' : '&' ) + new URLSearchParams( params ).toString();
		}
		return u;
	}

	function api( path, data, method ) {
		var opts = {
			method: method || 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': C.nonce }
		};
		if ( data && opts.method !== 'GET' ) {
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( data );
		}
		return fetch( method === 'GET' ? url( path, data ) : url( path ), opts ).then( function ( r ) {
			if ( ! r.ok ) {
				throw new Error( r.status );
			}
			return r.json();
		} );
	}

	/** Survives the page closing: the nonce travels in the URL because a beacon cannot set headers. */
	function beacon( data ) {
		var body = new URLSearchParams( data );
		if ( navigator.sendBeacon ) {
			navigator.sendBeacon( url( 'progress', { _wpnonce: C.nonce } ), body );
		}
	}

	var live = qs( '[data-tv-live]' );
	function announce( msg ) {
		if ( live ) {
			live.textContent = '';
			setTimeout( function () { live.textContent = msg; }, 50 );
		}
	}

	/* ------------------------------------------------------------ stepper */

	var statusText = { completed: T.completed, in_progress: T.inProgress, not_started: T.notStarted };
	var badgeClass = { completed: 'complete', in_progress: 'in_progress', not_started: 'not_started' };

	function daysDone() {
		var out = {}, all = 0, done = 0;
		Object.keys( days ).forEach( function ( d ) {
			var c = 0;
			days[ d ].forEach( function ( vid ) {
				if ( state[ vid ] === 'completed' ) {
					c++;
				}
			} );
			out[ d ] = { done: c, total: days[ d ].length };
			if ( optional.indexOf( +d ) === -1 ) {
				all += days[ d ].length;
				done += c;
			}
		} );
		return { days: out, done: done, total: all, all: all > 0 && done === all };
	}

	function renderStepper() {
		var s = daysDone();
		Object.keys( s.days ).forEach( function ( d ) {
			var step = qs( '[data-tv-step="' + d + '"]' );
			var ds = s.days[ d ];
			if ( step ) {
				step.classList.toggle( 'has-progress', ds.done > 0 );
				step.classList.toggle( 'is-complete', ds.done === ds.total );
				qsa( '.tv-seg', step ).forEach( function ( seg, i ) {
					seg.classList.toggle( 'is-filled', i < ds.done );
				} );
			}
			var count = qs( '[data-tv-day="' + d + '"] [data-tv-day-count]' );
			if ( count ) {
				count.textContent = ds.done + ' / ' + ds.total;
			}
		} );
		var fin = qs( '[data-tv-step="final"]' );
		if ( fin ) {
			fin.classList.toggle( 'is-all-done', s.all );
		}
		var sum = qs( '[data-tv-sum]' );
		if ( sum ) {
			sum.textContent = sum.textContent.replace( /^\d+/, s.done );
		}
		unlock( s.all );
	}

	function unlock( all ) {
		var row = qs( '[data-tv-confirm]' );
		if ( ! row || ! all || ! row.classList.contains( 'is-locked' ) ) {
			return;
		}
		row.classList.remove( 'is-locked' );
		row.removeAttribute( 'title' );
		var link = qs( '.tv-confirm-link', row );
		link.removeAttribute( 'aria-disabled' );
		link.removeAttribute( 'tabindex' );
		var tip = qs( '[data-tv-confirm-tip]', row );
		if ( tip ) {
			tip.hidden = true;
		}
		var ico = qs( '.tv-confirm-ico', row );
		if ( ico ) {
			ico.textContent = '✎';
		}
		var st = qs( '[data-tv-confirm-state]', row );
		if ( st ) {
			st.innerHTML = '<span class="wic-badge wic-badge--in_progress"></span>';
			st.firstChild.textContent = T.ready;
		}
		announce( T.unlocked );
	}

	function setStatus( vid, st ) {
		if ( state[ vid ] === 'completed' ) {
			st = 'completed';
		}
		var changed = state[ vid ] !== st;
		state[ vid ] = st;
		qsa( '.tv-row[data-vid="' + vid + '"]' ).forEach( function ( row ) {
			row.dataset.status = st;
			var b = qs( '[data-tv-badge]', row );
			if ( b ) {
				b.className = 'wic-badge wic-badge--' + badgeClass[ st ] + ' tv-badge';
				b.textContent = statusText[ st ];
			}
		} );
		if ( changed ) {
			renderStepper();
			if ( st === 'completed' ) {
				announce( statusText.completed + ': ' + ( cur ? cur.title : '' ) );
			}
		}
	}

	var stepper = qs( '[data-tv-stepper]' );
	if ( stepper ) {
		stepper.addEventListener( 'click', function ( e ) {
			var a = e.target.closest( 'a.tv-step__circle' );
			if ( ! a ) {
				return;
			}
			var target = qs( a.getAttribute( 'href' ) );
			if ( target ) {
				e.preventDefault();
				window.scrollTo( { top: target.getBoundingClientRect().top + window.pageYOffset - 80, behavior: 'smooth' } );
				var h = qs( 'h3', target );
				if ( h ) {
					h.setAttribute( 'tabindex', '-1' );
					h.focus( { preventScroll: true } );
				}
			}
		} );
		var sections = qsa( '[data-tv-day]' ).filter( function ( el ) { return el.tagName === 'SECTION'; } );
		var onScroll = function () {
			var active = sections[ 0 ];
			sections.forEach( function ( sec ) {
				if ( sec.getBoundingClientRect().top <= 100 ) {
					active = sec;
				}
			} );
			qsa( '.tv-step', stepper ).forEach( function ( st ) {
				var on = active && st.dataset.tvStep === active.dataset.tvDay;
				st.classList.toggle( 'is-active', on );
				var a = qs( 'a', st );
				if ( a ) {
					if ( on ) {
						a.setAttribute( 'aria-current', 'step' );
					} else {
						a.removeAttribute( 'aria-current' );
					}
				}
			} );
		};
		window.addEventListener( 'scroll', onScroll, { passive: true } );
		onScroll();
	}

	/* -------------------------------------------------------------- table */

	var sortState = {};
	var statusRank = { completed: 0, in_progress: 1, not_started: 2 };

	function sortRows( day ) {
		var sec = qs( 'section[data-tv-day="' + day + '"]' );
		var ss = sortState[ day ];
		if ( ! sec || ! ss ) {
			return;
		}
		var body = qs( '[data-tv-rows]', sec );
		var rows = qsa( 'tr.tv-row', body );
		var dir = ss.dir === 'ascending' ? 1 : -1;
		rows.sort( function ( a, b ) {
			var x, y;
			switch ( ss.key ) {
				case 'status':
					x = statusRank[ a.dataset.status ]; y = statusRank[ b.dataset.status ];
					break;
				case 'title':
					return dir * a.dataset.title.localeCompare( b.dataset.title );
				case 'duration':
					x = +a.dataset.duration; y = +b.dataset.duration;
					break;
				default:
					x = +a.dataset.order; y = +b.dataset.order;
			}
			return dir * ( x - y ) || ( +a.dataset.order - +b.dataset.order );
		} );
		rows.forEach( function ( r ) { body.appendChild( r ); } );
		qsa( 'th[aria-sort]', sec ).forEach( function ( th ) {
			var btn = qs( '[data-tv-sort]', th );
			th.setAttribute( 'aria-sort', btn && btn.dataset.tvSort === ss.key ? ss.dir : 'none' );
		} );
	}

	var filterState = {};
	var rowRequests = {};

	function loadRows( sec ) {
		var day = sec.dataset.tvDay;
		// Only the latest request per day may fill the table; a slow earlier one is dropped.
		var ticket = rowRequests[ day ] = ( rowRequests[ day ] || 0 ) + 1;
		var f = filterState[ day ];
		var statuses = f && f.length ? f.join( ',' ) : 'completed,in_progress,not_started';
		var body = qs( '[data-tv-rows]', sec );
		body.setAttribute( 'aria-busy', 'true' );
		api( 'rows', { day: day, statuses: statuses }, 'GET' ).then( function ( res ) {
			if ( ticket !== rowRequests[ day ] ) {
				return;
			}
			body.innerHTML = res.html;
			// Keep the live state authoritative over a response that raced a save.
			qsa( 'tr.tv-row', body ).forEach( function ( r ) {
				if ( state[ r.dataset.vid ] && state[ r.dataset.vid ] !== r.dataset.status ) {
					setStatus( r.dataset.vid, state[ r.dataset.vid ] );
				}
			} );
			sortRows( day );
		} ).catch( function () {
			announce( T.loadFailed );
		} ).then( function () {
			if ( ticket === rowRequests[ day ] ) {
				body.removeAttribute( 'aria-busy' );
			}
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var fb = e.target.closest( '[data-tv-filter]' );
		if ( fb ) {
			var sec = fb.closest( 'section[data-tv-day]' );
			var day = sec.dataset.tvDay;
			var key = fb.dataset.tvFilter;
			var sel = filterState[ day ];
			if ( ! sel ) {
				sel = [ key ]; // First click: only this status.
			} else if ( sel.indexOf( key ) === -1 ) {
				sel.push( key );
			} else {
				sel.splice( sel.indexOf( key ), 1 );
			}
			if ( ! sel.length || sel.length === 3 ) {
				sel = null; // Last one off, or all on: back to everything.
			}
			filterState[ day ] = sel;
			qsa( '[data-tv-filter]', sec ).forEach( function ( b ) {
				var on = ! sel || sel.indexOf( b.dataset.tvFilter ) !== -1;
				b.classList.toggle( 'is-on', on );
				b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			} );
			loadRows( sec );
			return;
		}

		var sb = e.target.closest( '[data-tv-sort]' );
		if ( sb ) {
			var sday = sb.closest( 'section[data-tv-day]' ).dataset.tvDay;
			var prev = sortState[ sday ] || { key: 'module', dir: 'ascending' };
			sortState[ sday ] = {
				key: sb.dataset.tvSort,
				dir: prev.key === sb.dataset.tvSort && prev.dir === 'ascending' ? 'descending' : 'ascending'
			};
			sortRows( sday );
			return;
		}

		var tg = e.target.closest( '[data-tv-toggle]' );
		if ( tg ) {
			var tsec = tg.closest( 'section[data-tv-day]' );
			setCollapsed( tsec, tg.getAttribute( 'aria-expanded' ) === 'true', true );
			return;
		}

		var confirmRow = e.target.closest( '[data-tv-confirm]' );
		if ( confirmRow ) {
			if ( confirmRow.classList.contains( 'is-locked' ) ) {
				e.preventDefault();
				return;
			}
			if ( ! e.target.closest( 'a' ) ) {
				window.location.href = confirmRow.dataset.confirmUrl;
			}
			return;
		}

		var th = e.target.closest( '.tv-thumb' );
		if ( th ) {
			openFrom( th.closest( 'tr.tv-row' ) );
		}
	} );

	document.addEventListener( 'keydown', function ( e ) {
		var row = e.target;
		if ( ( e.key === 'Enter' || e.key === ' ' ) && row.classList && row.classList.contains( 'tv-row' ) && ! row.hasAttribute( 'data-tv-confirm' ) ) {
			e.preventDefault();
			openFrom( row );
		}
	} );

	/* ------------------------------------------------------------ collapse */

	var STORE = 'tvCollapsedDays';
	function readCollapsed() {
		try {
			return JSON.parse( localStorage.getItem( STORE ) || '[]' );
		} catch ( err ) {
			return [];
		}
	}
	function writeCollapsed( list ) {
		try {
			localStorage.setItem( STORE, JSON.stringify( list ) );
		} catch ( err ) { /* private mode: collapse still works for this visit */ }
	}

	function setCollapsed( sec, collapse, animate ) {
		var body = qs( '[data-tv-body]', sec );
		var btn = qs( '[data-tv-toggle]', sec );
		var sign = qs( '.tv-toggle__sign', btn );
		var day = sec.dataset.tvDay;
		btn.setAttribute( 'aria-expanded', collapse ? 'false' : 'true' );
		sign.textContent = collapse ? '+' : '−';
		var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		if ( ! animate || reduce ) {
			body.hidden = collapse;
			body.style.height = '';
		} else if ( collapse ) {
			body.style.height = body.scrollHeight + 'px';
			body.offsetHeight; // eslint-disable-line no-unused-expressions
			body.style.height = '0px';
			body.addEventListener( 'transitionend', function done() {
				body.removeEventListener( 'transitionend', done );
				if ( btn.getAttribute( 'aria-expanded' ) === 'false' ) {
					body.hidden = true; // Hidden content leaves the tab order.
				}
			} );
		} else {
			body.hidden = false;
			body.style.height = '0px';
			body.offsetHeight; // eslint-disable-line no-unused-expressions
			body.style.height = body.scrollHeight + 'px';
			body.addEventListener( 'transitionend', function done() {
				body.removeEventListener( 'transitionend', done );
				body.style.height = '';
			} );
		}
		var list = readCollapsed().filter( function ( d ) { return String( d ) !== String( day ); } );
		if ( collapse ) {
			list.push( day );
		}
		writeCollapsed( list );
	}

	readCollapsed().forEach( function ( d ) {
		var sec = qs( 'section[data-tv-day="' + d + '"]' );
		if ( sec ) {
			setCollapsed( sec, true, false );
		}
	} );

	/* -------------------------------------------------------------- player */

	var modal = qs( '[data-tv-modal]' );
	if ( ! modal ) {
		return;
	}
	var dialog = qs( '.tv-modal__dialog', modal );
	var poster = qs( '[data-tv-poster]', modal );
	var posterImg = qs( '[data-tv-poster-img]', modal );
	var toastEl = qs( '[data-tv-toast]', modal );
	var timeEl = qs( '[data-tv-time]', modal );
	var btnPrev = qs( '[data-tv-prev]', modal );
	var btnNext = qs( '[data-tv-next]', modal );
	var btnPlay = qs( '[data-tv-play]', modal );
	var btnFs = qs( '[data-tv-fs]', modal );

	// `player` is whichever of the two is showing the current video: the YouTube player or the
	// HTML5 adapter for uploaded files. Both answer the same calls, so the rest of the code
	// does not care which it is.
	var player = null, ready = false, pendingPlay = false, createdFor = '';
	var ytp = null, ytReady = false;
	var h5 = null;

	/** An uploaded video file behind the same interface as the YouTube player, with no seeking ahead. */
	function html5Player() {
		var stage = qs( '[data-tv-stage]', modal );
		var v = document.createElement( 'video' );
		v.className = 'tv-video';
		v.setAttribute( 'playsinline', '' );
		v.preload = 'metadata';
		v.hidden = true;
		stage.insertBefore( v, stage.firstChild );
		var furthest = 0;
		v.addEventListener( 'timeupdate', function () {
			if ( ! v.seeking && v.currentTime > furthest ) {
				furthest = v.currentTime;
			}
		} );
		// Nothing on screen can seek, but the browser's own menu or keys might; hold them back.
		v.addEventListener( 'seeking', function () {
			if ( v.currentTime > furthest + 1 ) {
				v.currentTime = furthest;
			}
		} );
		v.addEventListener( 'playing', function () { onState( { data: YT_PLAYING } ); } );
		v.addEventListener( 'pause', function () {
			if ( ! v.ended ) {
				onState( { data: YT_PAUSED } );
			}
		} );
		v.addEventListener( 'ended', function () { onState( { data: YT_ENDED } ); } );
		v.addEventListener( 'contextmenu', function ( e ) { e.preventDefault(); } );
		return {
			el: v,
			load: function ( src, start, autoplay ) {
				furthest = start || 0;
				v.src = src;
				v.addEventListener( 'loadedmetadata', function once() {
					v.removeEventListener( 'loadedmetadata', once );
					if ( start ) {
						v.currentTime = start;
					}
					if ( autoplay !== false ) {
						v.play().catch( function () { /* autoplay blocked: the poster stays */ } );
					}
				} );
			},
			seekTo: function ( t ) {
				furthest = Math.min( furthest, t );
				v.currentTime = t;
			},
			getCurrentTime: function () { return v.currentTime || 0; },
			getDuration: function () { return isFinite( v.duration ) ? v.duration : 0; },
			playVideo: function () { v.play().catch( function () {} ); },
			pauseVideo: function () { v.pause(); },
			getPlayerState: function () { return v.paused ? YT_PAUSED : YT_PLAYING; },
			stop: function () {
				v.pause();
				v.removeAttribute( 'src' );
				v.load();
			}
		};
	}
	var playlist = [], idx = 0, cur = null, opener = null;
	var timers = { save: 0, time: 0, check: 0, advance: 0, toast: 0 };
	var resumeMsg = '', startedThisLoad = false, skipPauseSave = false;

	var ytPromise = null;
	function loadYT() {
		if ( ytPromise ) {
			return ytPromise;
		}
		ytPromise = new Promise( function ( resolve ) {
			if ( window.YT && window.YT.Player ) {
				resolve();
				return;
			}
			var prev = window.onYouTubeIframeAPIReady;
			window.onYouTubeIframeAPIReady = function () {
				if ( typeof prev === 'function' ) {
					prev();
				}
				resolve();
			};
			var s = document.createElement( 'script' );
			s.src = 'https://www.youtube.com/iframe_api';
			s.async = true;
			document.head.appendChild( s );
		} );
		return ytPromise;
	}

	function toast( msg, ms ) {
		clearTimeout( timers.toast );
		toastEl.textContent = msg;
		toastEl.hidden = false;
		timers.toast = setTimeout( function () { toastEl.hidden = true; }, ms || 3000 );
	}

	function pos() {
		return player && ready && player.getCurrentTime ? player.getCurrentTime() : 0;
	}
	function dur() {
		var d = player && ready && player.getDuration ? player.getDuration() : 0;
		return d || ( cur ? cur.duration : 0 );
	}

	function payload( extra ) {
		var p = { video: cur.vid, position: Math.round( pos() * 100 ) / 100, duration: Math.floor( dur() ) };
		return Object.assign( p, extra || {} );
	}

	function rememberPosition( vid, p ) {
		qsa( '.tv-row[data-vid="' + vid + '"]' ).forEach( function ( r ) { r.dataset.position = p; } );
		playlist.forEach( function ( item ) {
			if ( item.vid === vid ) {
				item.position = p;
			}
		} );
	}

	function save( extra ) {
		if ( ! cur || ! ready || ! startedThisLoad ) {
			return Promise.resolve();
		}
		var data = payload( extra );
		var vid = cur.vid;
		rememberPosition( vid, state[ vid ] === 'completed' ? 0 : Math.floor( data.position ) );
		return api( 'progress', data ).then( function ( res ) {
			setStatus( vid, res.status );
			if ( res.status === 'completed' ) {
				rememberPosition( vid, 0 );
			}
		} ).catch( function () {
			announce( T.saveFailed );
		} );
	}

	function saveBeacon() {
		if ( cur && ready && startedThisLoad ) {
			var data = payload();
			rememberPosition( cur.vid, Math.floor( data.position ) );
			beacon( data );
		}
	}

	function checkComplete( ended ) {
		if ( ! cur || state[ cur.vid ] === 'completed' ) {
			return Promise.resolve();
		}
		var d = dur();
		if ( d && ( ended || pos() >= d * C.threshold ) ) {
			return save( { status: 'completed', position: ended ? d : pos() } );
		}
		return Promise.resolve();
	}

	function stopTimers() {
		clearInterval( timers.save );
		clearInterval( timers.time );
		clearInterval( timers.check );
		timers.save = timers.time = timers.check = 0;
	}

	function startTimers() {
		stopTimers();
		timers.save = setInterval( function () { save(); }, 15000 );
		timers.time = setInterval( renderTime, 500 );
		timers.check = setInterval( function () { checkComplete( false ); }, 5000 );
	}

	function renderTime() {
		timeEl.textContent = clock( pos() ) + ' / ' + clock( dur() );
	}

	function setPlayingUi( playing ) {
		btnPlay.classList.toggle( 'is-playing', playing );
		btnPlay.setAttribute( 'aria-label', playing ? btnPlay.dataset.labelPause : btnPlay.dataset.labelPlay );
	}

	function onState( e ) {
		if ( e.data === YT_PLAYING ) {
			if ( document.activeElement === poster ) {
				btnPlay.focus(); // Keep focus inside the dialog when the poster goes away.
			}
			poster.hidden = true;
			setPlayingUi( true );
			if ( ! startedThisLoad ) {
				startedThisLoad = true;
				if ( state[ cur.vid ] === 'not_started' ) {
					save( { status: 'in_progress' } );
				}
				if ( resumeMsg ) {
					toast( resumeMsg, 3000 );
					resumeMsg = '';
				}
			}
			startTimers();
		} else if ( e.data === YT_PAUSED ) {
			setPlayingUi( false );
			stopTimers();
			renderTime();
			if ( skipPauseSave ) {
				skipPauseSave = false;
			} else {
				save();
			}
		} else if ( e.data === YT_ENDED ) {
			setPlayingUi( false );
			stopTimers();
			renderTime();
			checkComplete( true ).then( function () {
				if ( idx < playlist.length - 1 ) {
					timers.advance = setTimeout( function () { go( idx + 1, true ); }, 800 );
				}
			} );
		}
	}

	function setPoster( item ) {
		var tries = item.yt ? [
			'https://i.ytimg.com/vi/' + item.yt + '/maxresdefault.jpg',
			'https://i.ytimg.com/vi/' + item.yt + '/hqdefault.jpg',
			item.thumb
		] : [ item.thumb ];
		posterImg.hidden = ! tries[ 0 ];
		var n = 0;
		posterImg.onerror = function () {
			n++;
			if ( n < tries.length ) {
				posterImg.src = tries[ n ];
			}
		};
		// YouTube answers a missing maxres with a 120px placeholder rather than an error.
		posterImg.onload = function () {
			if ( n === 0 && posterImg.naturalWidth <= 120 ) {
				posterImg.onerror();
			}
		};
		posterImg.src = tries[ 0 ];
		poster.hidden = false;
	}

	function go( i, autoplay ) {
		clearTimeout( timers.advance );
		if ( i < 0 || i >= playlist.length ) {
			return;
		}
		var switching = cur && i !== idx;
		// save() reads the position synchronously, so the switch need not wait for the reply.
		if ( switching && startedThisLoad ) {
			save();
		}
		stopTimers();
		if ( switching && player && ready ) {
			skipPauseSave = true;
			player.pauseVideo();
		}
		( function () {
			idx = i;
			cur = playlist[ i ];
			startedThisLoad = false;
			qs( '[data-tv-title]', modal ).textContent = cur.title;
			qs( '[data-tv-module]', modal ).textContent = cur.module;
			qs( '[data-tv-counter]', modal ).textContent = ( i + 1 ) + ' / ' + playlist.length;
			btnPrev.disabled = i === 0;
			btnNext.disabled = i === playlist.length - 1;
			setPoster( cur );
			var start = state[ cur.vid ] !== 'completed' && cur.position > 5 ? cur.position : 0;
			resumeMsg = start ? T.resuming.replace( '%s', clock( start ) ) : '';
			timeEl.textContent = clock( start ) + ' / ' + clock( cur.duration );
			setPlayingUi( false );
			var ytFrame = qs( '#tv-player', modal ) || ( ytp && ytp.getIframe && ytp.getIframe() );
			if ( cur.file ) {
				if ( ! h5 ) {
					h5 = html5Player();
				}
				if ( ytp && ytReady ) {
					ytp.stopVideo();
				}
				if ( ytFrame ) {
					ytFrame.hidden = true;
				}
				h5.el.hidden = false;
				player = h5;
				ready = true;
				h5.load( cur.file, start, autoplay );
				return;
			}
			if ( h5 ) {
				h5.stop();
				h5.el.hidden = true;
			}
			if ( ytFrame ) {
				ytFrame.hidden = false;
			}
			player = ytp;
			ready = ytReady;
			loadYT().then( function () {
				if ( ! ytp ) {
					createdFor = cur.yt;
					player = ytp = new window.YT.Player( 'tv-player', {
						videoId: cur.yt,
						playerVars: {
							autoplay: 1,
							controls: 0,
							disablekb: 1,
							rel: 0,
							modestbranding: 1,
							iv_load_policy: 3,
							playsinline: 1,
							fs: 1,
							start: Math.floor( start ),
							origin: window.location.origin
						},
						events: {
							onReady: function () {
								ytReady = true;
								if ( player !== ytp ) {
									return; // An uploaded file is showing; YouTube waits.
								}
								ready = true;
								// The person moved on before the player finished loading.
								if ( cur && cur.yt !== createdFor ) {
									player.loadVideoById( { videoId: cur.yt, startSeconds: cur.position > 5 && state[ cur.vid ] !== 'completed' ? cur.position : 0 } );
									return;
								}
								if ( pendingPlay ) {
									pendingPlay = false;
									player.playVideo();
								}
							},
							onStateChange: onState
						}
					} );
				} else if ( ytReady ) {
					if ( autoplay !== false ) {
						player.loadVideoById( { videoId: cur.yt, startSeconds: start } );
					} else {
						player.cueVideoById( { videoId: cur.yt, startSeconds: start } );
					}
				}
			} );
		}() );
	}

	function openFrom( row ) {
		if ( ! row || ! row.dataset.vid ) {
			return;
		}
		var body = row.closest( 'tbody' );
		playlist = qsa( 'tr.tv-row[data-vid]', body ).filter( function ( r ) {
			return r.offsetParent !== null || r === row;
		} ).map( function ( r ) {
			return {
				vid: r.dataset.vid,
				yt: r.dataset.yt,
				file: r.dataset.file || '',
				title: r.dataset.title,
				module: r.dataset.module,
				duration: +r.dataset.duration,
				position: +r.dataset.position,
				thumb: ( qs( 'img', r ) || {} ).src || ''
			};
		} );
		var start = 0;
		playlist.forEach( function ( item, i ) {
			if ( item.vid === row.dataset.vid ) {
				start = i;
			}
		} );
		opener = row.dataset.vid;
		cur = null;
		modal.hidden = false;
		document.documentElement.classList.add( 'tv-lock' );
		qs( '.tv-modal__close', modal ).focus();
		go( start, true );
	}

	function close() {
		if ( modal.hidden ) {
			return;
		}
		clearTimeout( timers.advance );
		var wasStarted = startedThisLoad;
		stopTimers();
		if ( player && ready ) {
			skipPauseSave = true;
			player.pauseVideo();
		}
		if ( wasStarted ) {
			save();
		}
		if ( document.fullscreenElement ) {
			document.exitFullscreen();
		}
		modal.hidden = true;
		document.documentElement.classList.remove( 'tv-lock' );
		var back = qs( '.tv-row[data-vid="' + opener + '"] .tv-thumb' ) || qs( '.tv-row[data-vid="' + opener + '"]' );
		if ( back ) {
			back.focus();
		}
	}

	modal.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '[data-tv-close]' ) ) {
			close();
		} else if ( e.target.closest( '[data-tv-prev]' ) ) {
			go( idx - 1, true );
		} else if ( e.target.closest( '[data-tv-next]' ) ) {
			go( idx + 1, true );
		} else if ( e.target.closest( '[data-tv-poster]' ) || e.target.closest( '[data-tv-play]' ) ) {
			if ( ! ready ) {
				pendingPlay = true;
				return;
			}
			if ( player.getPlayerState() === YT_PLAYING ) {
				player.pauseVideo();
			} else {
				player.playVideo();
			}
		} else if ( e.target.closest( '[data-tv-restart]' ) ) {
			if ( ! cur || ! ready ) {
				return;
			}
			clearTimeout( timers.advance );
			api( 'restart', { video: cur.vid } ).catch( function () { announce( T.saveFailed ); } );
			rememberPosition( cur.vid, 0 );
			player.seekTo( 0, true );
			player.playVideo();
			toast( T.restarted, 3000 );
		} else if ( e.target.closest( '[data-tv-fs]' ) ) {
			if ( document.fullscreenElement ) {
				document.exitFullscreen();
			} else if ( dialog.requestFullscreen ) {
				dialog.requestFullscreen();
			}
		}
	} );

	document.addEventListener( 'fullscreenchange', function () {
		btnFs.classList.toggle( 'is-fs', !! document.fullscreenElement );
	} );

	// On the document, not the dialog: focus can sit on the page or inside the video frame.
	document.addEventListener( 'keydown', function ( e ) {
		if ( modal.hidden ) {
			return;
		}
		if ( ! dialog.contains( document.activeElement ) && e.key !== 'Tab' ) {
			dialog.focus();
		}
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			close();
		} else if ( e.key === 'ArrowLeft' && ! btnPrev.disabled ) {
			e.preventDefault();
			go( idx - 1, true );
		} else if ( e.key === 'ArrowRight' && ! btnNext.disabled ) {
			e.preventDefault();
			go( idx + 1, true );
		} else if ( e.key === 'Tab' ) {
			var f = qsa( 'button:not([disabled]):not([hidden]), [href], iframe', dialog ).filter( function ( el ) {
				return el.offsetParent !== null || el.tagName === 'IFRAME';
			} );
			if ( ! f.length ) {
				return;
			}
			var first = f[ 0 ], last = f[ f.length - 1 ];
			if ( ! dialog.contains( document.activeElement ) ) {
				e.preventDefault();
				first.focus();
			} else if ( e.shiftKey && document.activeElement === first ) {
				e.preventDefault();
				last.focus();
			} else if ( ! e.shiftKey && document.activeElement === last ) {
				e.preventDefault();
				first.focus();
			}
		}
	} );

	/* A hidden tab or minimised browser always pauses; the position goes by beacon. */
	function pauseAway() {
		if ( modal.hidden || ! player || ! ready || player.getPlayerState() !== YT_PLAYING ) {
			return;
		}
		saveBeacon();
		skipPauseSave = true;
		player.pauseVideo();
		toast( T.paused, 6000 );
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'hidden' ) {
			pauseAway();
		}
	} );

	if ( C.pauseBlur ) {
		window.addEventListener( 'blur', function () {
			// Clicking into the video moves focus to its frame, which also blurs the window.
			setTimeout( function () {
				var a = document.activeElement;
				if ( a && a.tagName === 'IFRAME' && modal.contains( a ) ) {
					return;
				}
				pauseAway();
			}, 0 );
		} );
	}

	window.addEventListener( 'beforeunload', function () {
		if ( ! modal.hidden ) {
			saveBeacon();
		}
	} );
}() );
