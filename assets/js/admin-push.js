/**
 * The push: open a transfer, walk the chunks, show the dry run, wait for a decision.
 *
 * The browser only ever talks to this site's own admin-ajax. It never sees the far site's
 * address, its credential, or its response body; PHP holds all of that. What the browser
 * contributes is the one thing it is good at, which is staying responsive for the ninety
 * seconds a 25MB upload takes and saying which chunk is in flight.
 *
 * Chunks go one at a time rather than in parallel. Parallel would be faster and would also mean
 * that a failure halfway leaves an unknown set of parts on the far side, which is a bad trade
 * for a tool that writes to a live site.
 */
( function () {
	'use strict';

	var cfg = window.cargotidePush || null;
	if ( ! cfg ) {
		return;
	}

	var els = {};
	var state = { transfer: '', chunks: 0, cancelled: false };

	function $( id ) {
		return document.getElementById( id );
	}

	function say( text ) {
		if ( els.status ) {
			els.status.textContent = text;
		}
	}

	function progress( done, total ) {
		if ( ! els.bar ) {
			return;
		}
		var pct = total ? Math.round( ( done / total ) * 100 ) : 0;
		els.bar.style.width = pct + '%';
		els.bar.parentNode.setAttribute( 'aria-valuenow', String( pct ) );
	}

	function post( action, extra ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		body.append( 'conn', els.conn.value );
		if ( state.transfer ) {
			body.append( 'tx', state.transfer );
		}
		for ( var k in extra ) {
			if ( Object.prototype.hasOwnProperty.call( extra, k ) ) {
				body.append( k, extra[ k ] );
			}
		}

		return window.fetch( cfg.ajax, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( r ) {
			return r.json().catch( function () {
				/* A non-JSON reply means something upstream of WordPress answered: a security
				   plugin, a proxy error page, a PHP fatal. Say that, rather than "undefined". */
				throw new Error( cfg.i18n.badReply );
			} );
		} ).then( function ( j ) {
			if ( ! j || ! j.success ) {
				throw new Error( ( j && j.data && j.data.message ) || cfg.i18n.failed );
			}
			return j.data;
		} );
	}

	function fail( err ) {
		els.plan.innerHTML = '';
		els.done.innerHTML = '';
		var box = document.createElement( 'div' );
		box.className = 'notice notice-error inline';
		var p = document.createElement( 'p' );
		p.textContent = err && err.message ? err.message : cfg.i18n.failed;
		box.appendChild( p );
		els.plan.appendChild( box );
		say( '' );
		reset();
	}

	function reset() {
		els.go.disabled = false;
		els.cancel.hidden = true;
		if ( els.pkg ) {
			els.pkg.disabled = false;
		}
		els.conn.disabled = false;
	}

	/* Walks the chunks in order, one request each, resolving when the last one lands. */
	function sendChunks( index ) {
		if ( state.cancelled ) {
			return Promise.reject( new Error( cfg.i18n.cancelled ) );
		}
		if ( index >= state.chunks ) {
			return Promise.resolve();
		}
		say( cfg.i18n.sending.replace( '%1$d', index + 1 ).replace( '%2$d', state.chunks ) );
		return post( 'sitepack_push_chunk', { index: index } ).then( function () {
			progress( index + 1, state.chunks );
			return sendChunks( index + 1 );
		} );
	}

	function start() {
		state.cancelled = false;
		state.transfer = '';
		els.plan.innerHTML = '';
		els.done.innerHTML = '';
		els.progress.hidden = false;
		els.go.disabled = true;
		els.cancel.hidden = false;
		if ( els.pkg ) {
			els.pkg.disabled = true;
		}
		els.conn.disabled = true;
		progress( 0, 1 );
		say( cfg.i18n.opening );

		/* A selection beats a pre-built package: the items field only exists when one arrived
		   from a row action, a bulk action or the export list. */
		var what = els.items ? { items: els.items.value } : { pkg: els.pkg.value };

		post( 'sitepack_push_open', what ).then( function ( d ) {
			state.transfer = d.transfer;
			state.chunks = d.chunks;
			state.note = d.note || '';
			say( cfg.i18n.connected.replace( '%1$s', d.target ).replace( '%2$s', d.size ) );
			return sendChunks( 0 );
		} ).then( function () {
			say( cfg.i18n.planning );
			return post( 'sitepack_push_plan', {} );
		} ).then( function ( d ) {
			say( cfg.i18n.uploaded );
			els.cancel.hidden = true;
			renderPlan( d.html );
		} ).catch( fail );
	}

	/* Resolves when the operator confirms. Falls back to resolving immediately only if the
	   shared modal is somehow absent, so a missing script can never silently block the apply
	   button; the dry run has already been read and accepted at this point. */
	function confirmApply() {
		if ( 'function' !== typeof window.cargotideConfirm ) {
			return Promise.resolve();
		}
		return window.cargotideConfirm( {
			title: cfg.i18n.confirmTitle,
			body: cfg.i18n.confirmBody,
			confirmText: cfg.i18n.confirmOk,
			icon: 'dashicons-upload'
		} );
	}

	function renderPlan( html ) {
		els.plan.innerHTML = html;

		if ( state.note ) {
			var warn = document.createElement( 'div' );
			warn.className = 'notice notice-warning inline';
			var wp = document.createElement( 'p' );
			wp.textContent = state.note;
			warn.appendChild( wp );
			els.plan.insertBefore( warn, els.plan.firstChild );
		}

		var bar = document.createElement( 'p' );

		var apply = document.createElement( 'button' );
		apply.type = 'button';
		apply.className = 'button button-primary';
		apply.textContent = cfg.i18n.apply;
		apply.addEventListener( 'click', function () {
			/* The branded modal from admin-cargotide.js, never window.confirm: this is the last
			   prompt before content is written to a live site, so it must not look like a
			   browser error box. */
			confirmApply().then( function () {
				apply.disabled = true;
				say( cfg.i18n.applying );
				post( 'sitepack_push_apply', {} ).then( function ( d ) {
					els.plan.innerHTML = '';
					els.done.innerHTML = d.html;
					els.progress.hidden = true;
					say( '' );
					reset();
				} ).catch( fail );
			}, function () {} );
		} );

		var discard = document.createElement( 'button' );
		discard.type = 'button';
		discard.className = 'button';
		discard.textContent = cfg.i18n.discard;
		discard.addEventListener( 'click', abort );

		bar.appendChild( apply );
		bar.appendChild( document.createTextNode( ' ' ) );
		bar.appendChild( discard );
		els.plan.appendChild( bar );
	}

	function abort() {
		state.cancelled = true;
		if ( state.transfer ) {
			post( 'sitepack_push_drop', {} ).catch( function () {} );
		}
		els.plan.innerHTML = '';
		els.progress.hidden = true;
		say( '' );
		reset();
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		els.go = $( 'sitepack-push-go' );
		if ( ! els.go ) {
			return;
		}
		els.cancel = $( 'sitepack-push-cancel' );
		els.pkg = $( 'sitepack-pkg' );
		els.items = $( 'sitepack-items' );
		els.conn = $( 'sitepack-conn' );
		els.progress = $( 'sitepack-progress' );
		els.plan = $( 'sitepack-plan' );
		els.done = $( 'sitepack-done' );
		els.bar = els.progress.querySelector( '.sitepack-bar span' );
		els.status = els.progress.querySelector( '.sitepack-status' );

		els.go.addEventListener( 'click', start );
		els.cancel.addEventListener( 'click', abort );

		/* An upload in flight is worth a browser warning: leaving mid-transfer strands parts on
		   the far site until its cleaner sweeps them. */
		window.addEventListener( 'beforeunload', function ( e ) {
			if ( state.transfer && ! els.cancel.hidden ) {
				e.preventDefault();
				e.returnValue = '';
			}
		} );
	} );
} )();
