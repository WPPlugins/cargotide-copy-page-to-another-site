/**
 * CargoTide admin behaviour. No dependencies, no inline blocks.
 *
 * The confirmation modal lives here rather than in each screen's own script, because a prompt
 * that appears in three places and is written three times eventually says three different
 * things. It is exposed as window.cargotideConfirm so the push screen can use the same one.
 */
( function () {
	'use strict';

	var D = window.cargotideAdmin || {};
	var i18n = D.i18n || {};

	/* ------------------------------------------------------------------ modal */

	/**
	 * Branded confirmation, in place of the browser's grey system dialog.
	 *
	 * The modal is appended to <body>, OUTSIDE .shorezella-admin, so the admin layout cannot
	 * clip it. That also puts it outside the scoped brand stylesheet, which is why its own CSS
	 * paints the buttons explicitly rather than relying on the kit.
	 *
	 * @param {Object} opts title, body, confirmText, cancelText, danger, icon, alert.
	 * @return {Promise} Resolves on confirm, rejects on cancel.
	 */
	function cargotideConfirm( opts ) {
		opts = opts || {};

		return new Promise( function ( resolve, reject ) {
			var previous = document.activeElement;
			var danger = !! opts.danger;
			var isAlert = !! opts.alert;

			var root = document.createElement( 'div' );
			root.className = 'cargotide-modal-root';
			root.setAttribute( 'role', 'presentation' );

			var overlay = document.createElement( 'div' );
			overlay.className = 'cargotide-modal-overlay';

			var box = document.createElement( 'div' );
			box.className = 'cargotide-modal' + ( danger ? ' is-danger' : '' );
			box.setAttribute( 'role', 'dialog' );
			box.setAttribute( 'aria-modal', 'true' );
			box.setAttribute( 'aria-labelledby', 'cargotide-modal-title' );

			var head = document.createElement( 'div' );
			head.className = 'cargotide-modal-head';

			var chip = document.createElement( 'span' );
			chip.className = 'cargotide-modal-icon';
			var glyph = document.createElement( 'span' );
			glyph.className = 'dashicons ' + ( opts.icon || ( danger ? 'dashicons-warning' : 'dashicons-upload' ) );
			chip.appendChild( glyph );

			var title = document.createElement( 'h2' );
			title.className = 'cargotide-modal-title';
			title.id = 'cargotide-modal-title';
			title.textContent = opts.title || i18n.confirmTitle || 'Are you sure?';

			head.appendChild( chip );
			head.appendChild( title );

			var body = document.createElement( 'p' );
			body.className = 'cargotide-modal-body';
			body.textContent = opts.body || '';

			var actions = document.createElement( 'div' );
			actions.className = 'cargotide-modal-actions';

			var cancel = document.createElement( 'button' );
			cancel.type = 'button';
			cancel.className = 'button cargotide-modal-cancel';
			cancel.textContent = opts.cancelText || i18n.cancel || 'Cancel';

			var ok = document.createElement( 'button' );
			ok.type = 'button';
			ok.className = 'button button-primary cargotide-modal-confirm' + ( danger ? ' is-danger' : '' );
			ok.textContent = opts.confirmText || i18n.confirm || 'Confirm';

			/* An alert has nothing to decline, so it gets one button and no Cancel. */
			if ( ! isAlert ) {
				actions.appendChild( cancel );
			}
			actions.appendChild( ok );

			box.appendChild( head );
			box.appendChild( body );
			box.appendChild( actions );
			root.appendChild( overlay );
			root.appendChild( box );

			function close( confirmed ) {
				document.removeEventListener( 'keydown', onKey, true );
				if ( root.parentNode ) {
					root.parentNode.removeChild( root );
				}
				if ( previous && previous.focus ) {
					previous.focus();
				}
				if ( confirmed ) {
					resolve();
				} else {
					reject();
				}
			}

			function onKey( e ) {
				if ( 'Escape' === e.key ) {
					e.preventDefault();
					close( isAlert );
				} else if ( 'Enter' === e.key ) {
					e.preventDefault();
					close( true );
				}
			}

			ok.addEventListener( 'click', function () { close( true ); } );
			cancel.addEventListener( 'click', function () { close( false ); } );
			overlay.addEventListener( 'click', function () { close( isAlert ); } );
			document.addEventListener( 'keydown', onKey, true );

			document.body.appendChild( root );
			ok.focus();
		} );
	}

	window.cargotideConfirm = cargotideConfirm;

	/* A rejected confirmation is an ordinary outcome, not an error. Swallow it so it never
	   surfaces as an unhandled promise rejection in the console. */
	function ignore() {}

	/* ------------------------------------------------------------------ screen */

	document.addEventListener( 'DOMContentLoaded', function () {
		// Header tick box selects or clears every row.
		var all = document.querySelector( '[data-cargotide="check-all"]' );
		if ( all ) {
			all.addEventListener( 'change', function () {
				var boxes = document.querySelectorAll( '[data-cargotide="row"]' );
				for ( var i = 0; i < boxes.length; i++ ) {
					boxes[ i ].checked = all.checked;
				}
			} );
		}

		/* Do not submit an empty selection; say so instead of building nothing. Both buttons
		   on the export form need a tick, so the guard keys off the form rather than one of
		   them. */
		var form = document.querySelector( '[data-cargotide="export-form"]' );
		if ( form ) {
			form.addEventListener( 'submit', function ( e ) {
				var name = e.submitter ? e.submitter.name : '';
				if ( 'sitepack_export' !== name && 'sitepack_push_selected' !== name ) {
					return;
				}
				if ( ! form.querySelector( '[data-cargotide="row"]:checked' ) ) {
					e.preventDefault();
					cargotideConfirm( {
						title: i18n.nothingTitle,
						body: i18n.nothingBody,
						confirmText: i18n.nothingOk,
						icon: 'dashicons-info',
						alert: true
					} ).then( ignore, ignore );
				}
			} );
		}

		/* Confirmations, bound here rather than as inline onclick attributes. The button names
		   its own prompt through data-cargotide-confirm; the strings live in the localised
		   bundle so they stay translatable. */
		document.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest ? e.target.closest( '[data-cargotide-confirm]' ) : null;
			if ( ! btn || '1' === btn.getAttribute( 'data-cargotide-confirmed' ) ) {
				return;
			}
			var key = btn.getAttribute( 'data-cargotide-confirm' );
			if ( ! i18n[ key + 'Title' ] ) {
				return;
			}
			e.preventDefault();

			cargotideConfirm( {
				title: i18n[ key + 'Title' ],
				body: i18n[ key + 'Body' ],
				confirmText: i18n[ key + 'Ok' ],
				danger: 'delete' === key || 'revoke' === key || 'drop' === key,
				icon: 'apply' === key ? 'dashicons-upload' : 'dashicons-warning'
			} ).then( function () {
				/* Re-click the real control so the form submits with this button's name and
				   value intact, which a programmatic form.submit() would drop. */
				btn.setAttribute( 'data-cargotide-confirmed', '1' );
				btn.click();
			}, ignore );
		} );

		/* Copy a one-time secret.

		   navigator.clipboard needs a secure context, and a great many real wp-admins are
		   served over plain HTTP, including every Local by Flywheel site. So execCommand is
		   not a legacy fallback here, it is the branch that actually runs most of the time,
		   and it has to work: the thing being copied cannot be fetched again.

		   Either way the field is selected first, so a failure still leaves the key highlighted
		   and Ctrl+C away rather than leaving the person with nothing. */
		document.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest ? e.target.closest( '[data-cargotide-copy]' ) : null;
			if ( ! btn ) {
				return;
			}
			var field = document.getElementById( btn.getAttribute( 'data-cargotide-copy' ) );
			if ( ! field ) {
				return;
			}
			e.preventDefault();

			var status = document.querySelector( '[data-cargotide-copy-status]' );
			if ( ! btn.getAttribute( 'data-cargotide-copy-label' ) ) {
				btn.setAttribute( 'data-cargotide-copy-label', btn.textContent );
			}

			function say( text ) {
				if ( status ) {
					status.textContent = text;
				}
				btn.textContent = text;
				window.clearTimeout( btn.cargotideTimer );
				btn.cargotideTimer = window.setTimeout( function () {
					btn.textContent = btn.getAttribute( 'data-cargotide-copy-label' );
					if ( status ) {
						status.textContent = '';
					}
				}, 2500 );
			}

			field.focus();
			field.select();
			if ( field.setSelectionRange ) {
				field.setSelectionRange( 0, field.value.length );
			}

			function byCommand() {
				var ok = false;
				try {
					ok = document.execCommand( 'copy' );
				} catch ( err ) {
					ok = false;
				}
				say( ok ? ( i18n.copied || 'Copied' ) : ( i18n.copyFailed || 'Press Ctrl+C' ) );
			}

			if ( window.isSecureContext && window.navigator.clipboard ) {
				window.navigator.clipboard.writeText( field.value ).then( function () {
					say( i18n.copied || 'Copied' );
				}, byCommand );
			} else {
				byCommand();
			}
		} );

		/* Clicking anywhere in the key selects all of it, so the manual route is one click
		   and a Ctrl+C rather than a careful drag across 64 characters. */
		var keyField = document.getElementById( 'cargotide-pairing-key' );
		if ( keyField ) {
			keyField.addEventListener( 'focus', function () {
				keyField.select();
			} );
		}

		/* Which credential, and where it comes from.
		   Both hints are in the markup; this hides the one that does not apply, so a browser
		   with no JavaScript shows both rather than neither. Same for the username row, which
		   belongs to an application password only: an account owns a password, nothing owns a
		   pairing key. */
		var authRadios = document.querySelectorAll( 'input[name="conn_auth"]' );
		if ( authRadios.length ) {
			var applyAuth = function () {
				var mode = 'app';
				for ( var i = 0; i < authRadios.length; i++ ) {
					if ( authRadios[ i ].checked ) {
						mode = authRadios[ i ].value;
					}
				}

				[].forEach.call( document.querySelectorAll( '[data-cargotide-authhint]' ),
					function ( el ) {
						el.hidden = el.getAttribute( 'data-cargotide-authhint' ) !== mode;
					} );

				[].forEach.call( document.querySelectorAll( '[data-cargotide-authrow]' ),
					function ( el ) {
						el.hidden = el.getAttribute( 'data-cargotide-authrow' ) !== mode;
					} );

				var secret = document.getElementById( 'conn_secret' );
				if ( secret ) {
					var ph = secret.getAttribute( 'data-cargotide-placeholder-' + mode );
					if ( ph ) {
						secret.placeholder = ph;
					}
				}

				var label = document.querySelector( '[data-cargotide-authlabel]' );
				if ( label ) {
					var text = label.getAttribute( 'data-cargotide-label-' + mode );
					if ( text ) {
						label.textContent = text;
					}
				}
			};

			for ( var a = 0; a < authRadios.length; a++ ) {
				authRadios[ a ].addEventListener( 'change', applyAuth );
			}
			applyAuth();
		}

		// Rows that do nothing until "Accept pushes" is on, kept in step as it is flipped.
		//
		// The server renders this state too, so the page is correct with JavaScript off and
		// there is no flash of enabled controls. This only keeps it honest while the toggle
		// moves, without a save and reload in between.
		//
		// The textarea is made READONLY and never disabled: a disabled field is not
		// submitted, so saving with the toggle off would post no allow list at all and the
		// handler would store an empty one, wiping a list somebody spent time on. Buttons
		// carry an action rather than a value, so disabling those loses nothing.
		var receive = document.querySelector( 'input[name="receive_enabled"]' );
		var gated = document.querySelectorAll( 'tr.cargotide-gated' );
		if ( receive && gated.length ) {
			var applyGate = function () {
				var on = receive.checked;
				for ( var g = 0; g < gated.length; g++ ) {
					var row = gated[ g ];
					if ( on ) {
						row.classList.remove( 'is-off' );
					} else {
						row.classList.add( 'is-off' );
					}

					var areas = row.querySelectorAll( 'textarea, input[type="text"]' );
					for ( var i = 0; i < areas.length; i++ ) {
						areas[ i ].readOnly = ! on;
						if ( on ) {
							areas[ i ].removeAttribute( 'aria-disabled' );
						} else {
							areas[ i ].setAttribute( 'aria-disabled', 'true' );
						}
					}

					var buttons = row.querySelectorAll( 'button, input[type="submit"]' );
					for ( var b = 0; b < buttons.length; b++ ) {
						buttons[ b ].disabled = ! on;
					}
				}
			};
			receive.addEventListener( 'change', applyGate );
			applyGate();
		}

		// Dismiss the upgrade panel (hidden for 24 hours, server side).
		var card = document.getElementById( 'cargotide-pro-card' );
		var close = document.getElementById( 'cargotide-pro-card-close' );
		if ( card && close ) {
			close.addEventListener( 'click', function () {
				card.parentNode.removeChild( card );
				var body = new FormData();
				body.append( 'action', 'sitepack_dismiss_upgrade' );
				body.append( 'nonce', D.nonce );
				window.fetch( D.ajax, {
					method: 'POST',
					credentials: 'same-origin',
					body: body
				} ).catch( ignore );
			} );
		}
	} );
} )();
