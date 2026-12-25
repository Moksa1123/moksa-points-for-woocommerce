/**
 * Moksa Kit — settings screen behaviour.
 *
 * Enhances a plugin's own settings form (form[data-moksa-screen="<id>"]):
 *  - remembers every field's value at load and marks the ones that differ;
 *  - "N unsaved" counter, save button disabled while nothing changed, leave-page warning, Ctrl/Cmd+S;
 *  - saves only the changed fields through REST, without reloading the page;
 *  - 409: lets the user keep their value or take the one saved meanwhile; 422: errors under fields;
 *  - after a save the form fires `moksa:kit:saved` (bubbles) with { id, page, saved, base, reload };
 *    secrets in `saved` only say whether one is stored.
 * If anything here fails to start, the form keeps submitting the classic way; if the save route
 * answers 404 / rest_no_route, the form is handed back to the classic submit.
 *
 * All sentences come from the plugin (window.moksaKitScreens[id].messages).
 */
( function () {
	'use strict';

	var screens = window.moksaKitScreens || {};

	function msg( cfg, key, fallback ) {
		var m = cfg.messages || {};
		return typeof m[ key ] === 'string' ? m[ key ] : ( fallback || '' );
	}

	function errorText( cfg, code ) {
		var errors = ( cfg.messages && cfg.messages.errors ) || {};
		return typeof errors[ code ] === 'string' ? errors[ code ] : ( errors.bad_format || code );
	}

	function cssEscape( s ) {
		return window.CSS && CSS.escape ? CSS.escape( s ) : String( s ).replace( /["\\\]\[]/g, '\\$&' );
	}

	function Screen( cfg, form ) {
		this.cfg = cfg;
		this.form = form;
		this.fields = {};
		this.initial = {};
		this.base = {};
		this.force = {};
		this.saving = false;
		this.ready = false;
		this.classic = false;
	}

	/* ---------- reading the form ---------- */

	Screen.prototype.inputs = function ( id ) {
		var sel = '[name="' + cssEscape( id ) + '"],[name="' + cssEscape( id + '[]' ) + '"]';
		if ( this.fields[ id ] && this.fields[ id ].type === 'rows' ) {
			sel = '[name^="' + cssEscape( id + '[' ) + '"]';
		}
		return Array.prototype.slice.call( this.form.querySelectorAll( sel ) );
	};

	Screen.prototype.read = function ( id ) {
		var type = this.fields[ id ].type;
		var els = this.inputs( id );
		if ( type === 'rows' ) {
			// Names look like id[<row>][<column>]; rows keep their order on the page.
			var rows = [];
			var index = Object.create( null );
			var prefix = id + '[';
			els.forEach( function ( el ) {
				var m = el.name.slice( prefix.length ).match( /^([^\]]*)\]\[([^\]]+)\]$/ );
				if ( ! m ) {
					return;
				}
				if ( ! ( m[ 1 ] in index ) ) {
					index[ m[ 1 ] ] = rows.length;
					rows.push( {} );
				}
				var cell = el.type === 'checkbox' ? ( el.checked ? el.value : '' ) : el.value;
				rows[ index[ m[ 1 ] ] ][ m[ 2 ] ] = cell;
			} );
			return rows;
		}
		if ( ! els.length ) {
			return undefined;
		}
		if ( type === 'toggle' ) {
			return els[ 0 ].checked ? 'yes' : 'no';
		}
		if ( type === 'multiselect' ) {
			var out = [];
			els.forEach( function ( el ) {
				if ( el.tagName === 'SELECT' ) {
					Array.prototype.forEach.call( el.selectedOptions || [], function ( o ) {
						out.push( o.value );
					} );
				} else if ( el.checked ) {
					out.push( el.value );
				}
			} );
			return out;
		}
		if ( type === 'secret' ) {
			var clear = this.form.querySelector( '[name="' + cssEscape( id + '__clear' ) + '"]' );
			if ( clear && clear.checked ) {
				return { action: 'clear' };
			}
			var v = els[ 0 ].value;
			return v.trim() !== '' ? { action: 'replace', value: v } : undefined;
		}
		return els[ 0 ].value;
	};

	Screen.prototype.write = function ( id, value ) {
		var type = this.fields[ id ].type;
		this.inputs( id ).forEach( function ( el ) {
			if ( type === 'toggle' ) {
				el.checked = value === 'yes';
			} else if ( type === 'multiselect' ) {
				var list = Array.isArray( value ) ? value.map( String ) : [];
				if ( el.tagName === 'SELECT' ) {
					Array.prototype.forEach.call( el.options, function ( o ) {
						o.selected = list.indexOf( o.value ) !== -1;
					} );
				} else {
					el.checked = list.indexOf( el.value ) !== -1;
				}
			} else if ( type !== 'secret' ) {
				el.value = value === null || value === undefined ? '' : String( value );
			}
			el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	};

	Screen.prototype.same = function ( a, b ) {
		return JSON.stringify( a === undefined ? null : a ) === JSON.stringify( b === undefined ? null : b );
	};

	Screen.prototype.dirtyIds = function () {
		var self = this;
		return Object.keys( this.fields ).filter( function ( id ) {
			var now = self.read( id );
			if ( self.fields[ id ].type === 'secret' ) {
				return now !== undefined;
			}
			return now !== undefined && ! self.same( now, self.initial[ id ] );
		} );
	};

	/* ---------- UI ---------- */

	Screen.prototype.repeater = function ( id ) {
		return this.form.querySelector( '[data-moksa-rows="' + cssEscape( id ) + '"]' );
	};

	Screen.prototype.holder = function ( id ) {
		var el = ( this.fields[ id ] && this.fields[ id ].type === 'rows' ) ? this.repeater( id ) : this.inputs( id )[ 0 ];
		if ( ! el ) {
			return null;
		}
		return el.closest( '[data-moksa-field],.mowp-field,.mowp-card,tr,p' ) || el.parentNode;
	};

	Screen.prototype.labelOf = function ( id ) {
		var holder = this.holder( id );
		var label = holder && holder.querySelector( '[data-moksa-label],.mowp-field__label,.mowp-card__name,th,label' );
		return label ? label.textContent.trim() : id;
	};

	Screen.prototype.buildUi = function () {
		var form = this.form;
		// A button placed here but pointing at another form (the form attribute) belongs to that form.
		this.buttons = Array.prototype.slice.call( form.querySelectorAll( '[type="submit"]' ) ).filter( function ( b ) {
			return b.form === form;
		} );
		var submit = this.buttons[ 0 ];
		this.status = document.createElement( 'span' );
		this.status.className = 'moksa-screen__status';
		this.status.setAttribute( 'aria-live', 'polite' );
		if ( submit && submit.parentNode ) {
			submit.parentNode.appendChild( this.status );
		} else {
			this.form.appendChild( this.status );
		}
		this.toast = document.createElement( 'div' );
		this.toast.className = 'moksa-toast';
		this.toast.setAttribute( 'role', 'status' );
		this.toast.hidden = true;
		document.body.appendChild( this.toast );
	};

	Screen.prototype.refresh = function () {
		var self = this;
		var dirty = this.dirtyIds();
		Object.keys( this.fields ).forEach( function ( id ) {
			var h = self.holder( id );
			if ( h ) {
				h.classList.toggle( 'moksa-is-dirty', dirty.indexOf( id ) !== -1 );
			}
		} );
		var n = dirty.length;
		this.status.classList.toggle( 'is-saved', n === 0 && !! this.savedAt );
		if ( n === 0 ) {
			this.status.textContent = this.savedAt ? msg( this.cfg, 'saved_at' ).replace( '%s', this.savedAt ) : '';
		} else {
			this.status.textContent = n === 1 ? msg( this.cfg, 'unsaved_one' ) : msg( this.cfg, 'unsaved_many' ).replace( '%d', String( n ) );
		}
		this.buttons.forEach( function ( b ) {
			b.disabled = n === 0 || self.saving;
		} );
		return n;
	};

	Screen.prototype.notify = function ( text, kind, action ) {
		var self = this;
		this.toast.className = 'moksa-toast moksa-toast--' + ( kind || 'success' );
		this.toast.textContent = text;
		if ( action ) {
			var b = document.createElement( 'button' );
			b.type = 'button';
			b.className = 'button button-small';
			b.textContent = action.label;
			b.addEventListener( 'click', action.run );
			this.toast.appendChild( document.createTextNode( ' ' ) );
			this.toast.appendChild( b );
		}
		this.toast.hidden = false;
		if ( window.wp && wp.a11y && wp.a11y.speak ) {
			wp.a11y.speak( text, kind === 'error' ? 'assertive' : 'polite' );
		}
		clearTimeout( this.toastTimer );
		if ( ! action ) {
			this.toastTimer = setTimeout( function () {
				self.toast.hidden = true;
			}, kind === 'error' ? 8000 : 3000 );
		}
	};

	Screen.prototype.clearErrors = function () {
		Array.prototype.forEach.call( this.form.querySelectorAll( '.moksa-field-error' ), function ( el ) {
			el.parentNode.removeChild( el );
		} );
		Array.prototype.forEach.call( this.form.querySelectorAll( '.moksa-has-error' ), function ( el ) {
			el.classList.remove( 'moksa-has-error' );
		} );
	};

	Screen.prototype.showErrors = function ( errors ) {
		var self = this;
		var first = null;
		Object.keys( errors ).forEach( function ( id ) {
			var h = self.holder( id );
			if ( ! h ) {
				return;
			}
			h.classList.add( 'moksa-has-error' );
			var p = document.createElement( 'p' );
			p.className = 'moksa-field-error';
			p.textContent = errorText( self.cfg, errors[ id ] );
			// A paragraph directly in a table row would become a column of its own.
			var into = h.tagName === 'TR' && h.lastElementChild ? h.lastElementChild : h;
			into.appendChild( p );
			first = first || h;
		} );
		if ( first ) {
			self.reveal( first );
			first.scrollIntoView( { block: 'center', behavior: 'smooth' } );
		}
		this.notify( msg( this.cfg, 'invalid' ), 'error' );
	};

	/** Open a collapsed card / hidden pill pane that contains el. */
	Screen.prototype.reveal = function ( el ) {
		var card = el.closest( '.mowp-section-card.is-collapsed' );
		if ( card ) {
			card.classList.remove( 'is-collapsed' );
		}
		var pane = el.closest( '[data-pane]' );
		if ( pane && ( pane.style.display === 'none' || pane.classList.contains( 'is-inactive' ) ) ) {
			var tab = this.form.querySelector( '[data-tab="' + cssEscape( pane.getAttribute( 'data-pane' ) ) + '"]' );
			if ( tab ) {
				tab.click();
			}
		}
	};

	/** A stored value as the user sees it on this form (option text, checkbox label, on / off). */
	Screen.prototype.shown = function ( id, value ) {
		var self = this;
		var type = this.fields[ id ] ? this.fields[ id ].type : '';
		var els = this.inputs( id );
		if ( type === 'toggle' ) {
			return value === 'yes' ? msg( this.cfg, 'on', 'yes' ) : msg( this.cfg, 'off', 'no' );
		}
		function labelFor( v ) {
			for ( var i = 0; i < els.length; i++ ) {
				var el = els[ i ];
				if ( el.tagName === 'SELECT' ) {
					for ( var j = 0; j < el.options.length; j++ ) {
						if ( el.options[ j ].value === String( v ) ) {
							return el.options[ j ].textContent.trim();
						}
					}
				} else if ( el.value === String( v ) && ( el.type === 'checkbox' || el.type === 'radio' ) ) {
					var l = el.closest( 'label' );
					return l ? l.textContent.trim() : String( v );
				}
			}
			return String( v );
		}
		if ( Array.isArray( value ) ) {
			return value.length ? value.map( labelFor ).join( '、' ) : msg( self.cfg, 'empty', '—' );
		}
		if ( value === null || value === undefined || value === '' ) {
			return msg( self.cfg, 'empty', '—' );
		}
		return type === 'select' ? labelFor( value ) : String( value );
	};

	Screen.prototype.conflictDialog = function ( data ) {
		var self = this;
		var conflicts = data.conflicts || [];
		var secrets = data.secret_changed || [];
		var box = document.createElement( 'div' );
		box.className = 'moksa-conflict';
		box.setAttribute( 'role', 'alertdialog' );
		box.setAttribute( 'aria-modal', 'false' );
		var h = document.createElement( 'h3' );
		h.textContent = msg( this.cfg, 'conflict_title' );
		box.appendChild( h );
		var p = document.createElement( 'p' );
		p.textContent = msg( this.cfg, 'conflict_desc' );
		box.appendChild( p );
		var ul = document.createElement( 'ul' );
		conflicts.forEach( function ( c ) {
			var li = document.createElement( 'li' );
			li.textContent = self.labelOf( c.id ) + ' — ' + msg( self.cfg, 'theirs' ) + ' ' + self.shown( c.id, c.current );
			ul.appendChild( li );
		} );
		secrets.forEach( function ( id ) {
			var li = document.createElement( 'li' );
			li.textContent = self.labelOf( id ) + ' — ' + msg( self.cfg, 'secret_changed' );
			ul.appendChild( li );
		} );
		box.appendChild( ul );

		function close() {
			box.parentNode.removeChild( box );
			self.refresh();
		}
		function button( label, primary, run ) {
			var b = document.createElement( 'button' );
			b.type = 'button';
			b.className = 'button' + ( primary ? ' button-primary' : '' );
			b.textContent = label;
			b.addEventListener( 'click', run );
			box.appendChild( b );
			return b;
		}
		var mine = button( msg( this.cfg, 'use_mine' ), true, function () {
			conflicts.forEach( function ( c ) {
				self.force[ c.id ] = true;
			} );
			secrets.forEach( function ( id ) {
				self.force[ id ] = true;
			} );
			close();
			self.save();
		} );
		// Row lists and plugin-drawn fields cannot be redrawn here; for those, reload to see theirs.
		var redrawable = conflicts.every( function ( c ) {
			var t = self.fields[ c.id ] ? self.fields[ c.id ].type : '';
			return t !== 'rows' && t !== 'custom';
		} );
		if ( conflicts.length && redrawable ) {
			button( msg( this.cfg, 'use_theirs' ), false, function () {
				conflicts.forEach( function ( c ) {
					self.initial[ c.id ] = c.current;
					self.base[ c.id ] = c.current_base;
					self.write( c.id, c.current );
				} );
				close();
			} );
		}
		button( msg( this.cfg, 'cancel' ), false, close );

		var anchor = this.status.parentNode || this.form;
		anchor.parentNode.insertBefore( box, anchor );
		mine.focus();
	};

	/* ---------- saving ---------- */

	/** Send the form the classic way (the plugin's own non-JS save path). */
	Screen.prototype.submitClassic = function () {
		this.classic = true;
		this.form.classList.remove( 'moksa-is-saving' );
		this.buttons.forEach( function ( b ) {
			b.disabled = false;
		} );
		this.writeBases();
		var button = this.submitter || this.buttons[ 0 ] || null;
		if ( typeof this.form.requestSubmit === 'function' ) {
			try {
				this.form.requestSubmit( button );
			} catch ( e ) {
				// The pressed button has left the form meanwhile.
				this.form.requestSubmit();
			}
		} else {
			HTMLFormElement.prototype.submit.call( this.form );
		}
	};

	/**
	 * Before a classic submit, give the form the versions this page now holds (the printed ones are
	 * stale after a save without reload). A field the user chose to overwrite carries none.
	 */
	Screen.prototype.writeBases = function () {
		var self = this;
		var input = this.form.querySelector( 'input[name="moksa_base"]' );
		// A plugin that does not print the field does not read it either.
		if ( ! input ) {
			return;
		}
		var versions = {};
		try {
			versions = JSON.parse( input.value ) || {};
		} catch ( e ) {}
		Object.keys( this.base ).forEach( function ( id ) {
			versions[ id ] = self.base[ id ];
		} );
		Object.keys( this.force ).forEach( function ( id ) {
			delete versions[ id ];
		} );
		input.value = JSON.stringify( versions );
	};

	Screen.prototype.save = function () {
		var self = this;
		if ( this.saving ) {
			return;
		}
		if ( this.classic ) {
			this.submitClassic();
			return;
		}
		var dirty = this.dirtyIds();
		if ( ! dirty.length ) {
			return;
		}
		var changes = {};
		var base = {};
		dirty.forEach( function ( id ) {
			changes[ id ] = self.read( id );
			base[ id ] = self.base[ id ];
		} );
		var force = Object.keys( this.force ).filter( function ( id ) {
			return dirty.indexOf( id ) !== -1;
		} );

		this.saving = true;
		this.clearErrors();
		this.refresh();
		this.form.classList.add( 'moksa-is-saving' );

		wp.apiFetch( { path: this.cfg.path, method: 'POST', data: { changes: changes, base: base, force: force } } )
			.then( function ( res ) {
				Object.keys( res.saved || {} ).forEach( function ( id ) {
					if ( self.fields[ id ].type === 'secret' ) {
						self.inputs( id ).forEach( function ( el ) {
							el.value = '';
						} );
						var clear = self.form.querySelector( '[name="' + cssEscape( id + '__clear' ) + '"]' );
						if ( clear ) {
							clear.checked = false;
						}
					} else {
						self.initial[ id ] = self.read( id );
					}
					self.base[ id ] = res.base[ id ];
					delete self.force[ id ];
				} );
				self.form.dispatchEvent( new CustomEvent( 'moksa:kit:saved', {
					bubbles: true,
					detail: { id: self.cfg.id, page: self.cfg.page, saved: res.saved || {}, base: res.base || {}, reload: !! res.reload },
				} ) );
				try {
					self.savedAt = new Date().toLocaleTimeString( document.documentElement.lang || undefined, { hour: '2-digit', minute: '2-digit' } );
				} catch ( e ) {
					self.savedAt = new Date().toTimeString().slice( 0, 5 );
				}
				if ( res.reload ) {
					self.notify( msg( self.cfg, 'saved_reload' ), 'success', {
						label: msg( self.cfg, 'reload' ),
						run: function () {
							window.location.reload();
						},
					} );
				} else {
					self.notify( msg( self.cfg, 'saved' ), 'success' );
				}
			} )
			.catch( function ( err ) {
				// apiFetch rethrows a WP REST error body as is: { code, message, data: { status } }.
				var code = err && err.code;
				var data = ( err && err.data ) || {};
				function fallback() {
					// The save route is gone (not registered on this request, or answered 404 upstream):
					// stop intercepting and hand the form to the plugin's own non-JS save path.
					// Next tick: a submit requested while the first submit is still being dispatched is ignored.
					self.classic = true;
					window.setTimeout( function () {
						self.submitClassic();
					}, 0 );
				}
				function networkError() {
					self.notify( msg( self.cfg, 'network_error' ), 'error', {
						label: msg( self.cfg, 'retry' ),
						run: function () {
							self.toast.hidden = true;
							self.save();
						},
					} );
				}
				if ( code === 'moksa_conflict' ) {
					self.conflictDialog( data );
				} else if ( code === 'moksa_invalid' ) {
					self.showErrors( data.errors || {} );
				} else if ( code === 'rest_no_route' || 404 === data.status ) {
					fallback();
				} else if ( code === 'invalid_json' ) {
					// A non-JSON answer (HTML from a firewall or cache layer) carries no status. Ask the read
					// route, which never writes: only a 404 there means the route is gone. Anything else
					// (5xx, 403, offline) stays a retryable error, so nothing is sent twice.
					return wp.apiFetch( { path: self.cfg.path, parse: false } )
						.then( networkError, function ( res ) {
							if ( res && 404 === res.status ) {
								fallback();
							} else {
								networkError();
							}
						} );
				} else if ( code === 'rest_cookie_invalid_nonce' || code === 'rest_forbidden' || code === 'rest_not_logged_in' ) {
					self.notify( msg( self.cfg, 'session_expired' ), 'error' );
					if ( window.jQuery ) {
						window.jQuery( document ).trigger( 'heartbeat-tick.wp-auth-check', [ { 'wp-auth-check': false } ] );
					}
				} else {
					networkError();
				}
			} )
			.then( function () {
				self.saving = false;
				self.form.classList.remove( 'moksa-is-saving' );
				self.refresh();
			} );
	};

	/* ---------- on-demand content ---------- */

	/**
	 * <details class="mowp-lazy" data-moksa-lazy="<field id>"><summary>…</summary><div class="mowp-lazy__body"></div></details>
	 * The first time it opens, GET …/lazy/<field>. A returned `html` (already filtered on the server)
	 * fills the body; the full response is also sent as a `moksa-lazy-loaded` event for pages that
	 * draw it themselves.
	 */
	Screen.prototype.bindLazy = function () {
		var self = this;
		Array.prototype.forEach.call( this.form.querySelectorAll( 'details[data-moksa-lazy]' ), function ( box ) {
			var body = box.querySelector( '.mowp-lazy__body' ) || box;
			function state( text, retry ) {
				body.textContent = '';
				var p = document.createElement( 'p' );
				p.className = 'mowp-lazy__state';
				p.textContent = text;
				if ( retry ) {
					var b = document.createElement( 'button' );
					b.type = 'button';
					b.className = 'button button-small';
					b.textContent = msg( self.cfg, 'retry' );
					b.addEventListener( 'click', load );
					p.appendChild( document.createTextNode( ' ' ) );
					p.appendChild( b );
				}
				body.appendChild( p );
			}
			function load() {
				box.setAttribute( 'data-moksa-lazy-state', 'loading' );
				state( msg( self.cfg, 'loading', '…' ), false );
				wp.apiFetch( { path: self.cfg.path + '/lazy/' + encodeURIComponent( box.getAttribute( 'data-moksa-lazy' ) ) } )
					.then( function ( data ) {
						box.setAttribute( 'data-moksa-lazy-state', 'loaded' );
						if ( data && typeof data.html === 'string' ) {
							body.innerHTML = data.html;
						} else {
							body.textContent = '';
						}
						box.dispatchEvent( new CustomEvent( 'moksa-lazy-loaded', { bubbles: true, detail: { field: box.getAttribute( 'data-moksa-lazy' ), data: data } } ) );
					} )
					.catch( function () {
						box.setAttribute( 'data-moksa-lazy-state', 'failed' );
						state( msg( self.cfg, 'load_failed' ), true );
					} );
			}
			box.addEventListener( 'toggle', function () {
				if ( box.open && ! box.hasAttribute( 'data-moksa-lazy-state' ) ) {
					load();
				}
			} );
			if ( box.open ) {
				load();
			}
		} );
	};

	/* ---------- start ---------- */

	Screen.prototype.start = function ( payload ) {
		var self = this;
		this.fields = payload.fields || {};
		Object.keys( this.fields ).forEach( function ( id ) {
			var isRows = self.fields[ id ].type === 'rows';
			if ( isRows ? ! self.repeater( id ) : ! self.inputs( id ).length ) {
				delete self.fields[ id ];
				return;
			}
			self.base[ id ] = self.fields[ id ].base;
			self.initial[ id ] = self.read( id );
		} );
		this.buildUi();
		this.bindLazy();
		this.ready = true;

		this.form.addEventListener( 'input', function () {
			self.refresh();
		} );
		this.form.addEventListener( 'change', function () {
			self.refresh();
		} );
		this.form.addEventListener( 'submit', function ( e ) {
			self.submitter = e.submitter || null;
			if ( self.classic ) {
				return;
			}
			e.preventDefault();
			self.save();
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( ( e.ctrlKey || e.metaKey ) && ! e.altKey && ( e.key === 's' || e.key === 'S' ) ) {
				e.preventDefault();
				self.submitter = null;
				self.save();
			}
		} );
		window.addEventListener( 'beforeunload', function ( e ) {
			if ( ! self.classic && self.dirtyIds().length ) {
				e.preventDefault();
				e.returnValue = '';
				return '';
			}
		} );
		this.form.setAttribute( 'data-moksa-ready', '1' );
		this.refresh();
	};

	function boot( cfg ) {
		var form = document.querySelector( 'form[data-moksa-screen="' + cssEscape( cfg.id ) + '"]' );
		if ( ! form || ! window.wp || ! wp.apiFetch ) {
			return;
		}
		var screen = new Screen( cfg, form );
		wp.apiFetch( { path: cfg.path } )
			.then( function ( payload ) {
				screen.start( payload );
			} )
			.catch( function () {
				/* Leave the classic form untouched. */
			} );
	}

	var start = function () {
		Object.keys( screens ).forEach( function ( id ) {
			boot( screens[ id ] );
		} );
	};
	if ( window.wp && wp.domReady ) {
		wp.domReady( start );
	} else {
		document.addEventListener( 'DOMContentLoaded', start );
	}
}() );
