/* Moksa Kit — OpsUi progressive enhancement (pure DOM construction, no jQuery). */
( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	/* 1. Dismissible notices */
	function initNotices( root ) {
		root.addEventListener( 'click', function ( e ) {
			var btn = e.target && e.target.closest ? e.target.closest( '[data-mk-dismiss]' ) : null;
			if ( ! btn || ! root.contains( btn ) ) {
				return;
			}
			var notice = btn.closest( '.mk-notice' );
			if ( notice && notice.parentNode ) {
				notice.parentNode.removeChild( notice );
			}
		} );
	}

	/* 2. Client-side multi-tab workspace */
	function initTabs( root ) {
		var tablists = root.querySelectorAll( '.mk-tabs[role="tablist"]' );
		tablists.forEach( function ( list ) {
			var tabs = Array.prototype.slice.call( list.querySelectorAll( '[data-mk-tab]' ) );
			if ( ! tabs.length ) {
				return;
			}

			function activate( id, focusTab ) {
				tabs.forEach( function ( tab ) {
					var on = tab.getAttribute( 'data-mk-tab' ) === id;
					tab.classList.toggle( 'is-active', on );
					tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
					tab.setAttribute( 'tabindex', on ? '0' : '-1' );
					if ( on && focusTab ) {
						tab.focus();
					}
					var pane = root.querySelector( '[data-mk-pane="' + id + '"]' );
					if ( pane ) {
						pane.hidden = false;
					}
				} );
				tabs.forEach( function ( tab ) {
					var tid = tab.getAttribute( 'data-mk-tab' );
					var pane = root.querySelector( '[data-mk-pane="' + tid + '"]' );
					if ( pane ) {
						pane.hidden = tid !== id;
					}
				} );
			}

			tabs.forEach( function ( tab, idx ) {
				tab.addEventListener( 'click', function () {
					activate( tab.getAttribute( 'data-mk-tab' ), false );
				} );
				tab.addEventListener( 'keydown', function ( e ) {
					var nextIdx = -1;
					if ( e.key === 'ArrowRight' ) {
						nextIdx = ( idx + 1 ) % tabs.length;
					} else if ( e.key === 'ArrowLeft' ) {
						nextIdx = ( idx - 1 + tabs.length ) % tabs.length;
					} else if ( e.key === 'Home' ) {
						nextIdx = 0;
					} else if ( e.key === 'End' ) {
						nextIdx = tabs.length - 1;
					}
					if ( nextIdx >= 0 ) {
						e.preventDefault();
						activate( tabs[ nextIdx ].getAttribute( 'data-mk-tab' ), true );
					}
				} );
			} );
		} );
	}

	/* 3. Media picker & native HTML5 drag-to-reorder */
	function initMediaSorters( root ) {
		var sorters = root.querySelectorAll( '[data-mk-media]' );
		sorters.forEach( function ( box ) {
			var grid = box.querySelector( '.mk-media__grid' );
			var input = box.querySelector( '.mk-media__input' );
			var empty = box.querySelector( '.mk-media__empty' );
			var clearBtn = box.querySelector( '.mk-media__clear' );
			var addBtn = box.querySelector( '.mk-media__add' );
			if ( ! grid || ! input ) {
				return;
			}

			var labels = {
				cover: box.getAttribute( 'data-mk-cover-label' ) || '#1',
				replace: box.getAttribute( 'data-mk-replace-label' ) || '↻',
				prev: box.getAttribute( 'data-mk-prev-label' ) || '←',
				next: box.getAttribute( 'data-mk-next-label' ) || '→',
				remove: box.getAttribute( 'data-mk-remove-label' ) || '×',
				modalTitle: box.getAttribute( 'data-mk-modal-title' ) || '',
				modalButton: box.getAttribute( 'data-mk-modal-button' ) || '',
				replaceTitle: box.getAttribute( 'data-mk-replace-title' ) || '',
				replaceButton: box.getAttribute( 'data-mk-replace-button' ) || ''
			};

			var addFrame = null;
			var replaceFrame = null;
			var replaceTarget = null;
			var dragItem = null;

			function sync() {
				var cards = Array.prototype.slice.call( grid.children ).filter( function ( el ) {
					return el.classList.contains( 'mk-media__card' );
				} );
				var ids = [];
				cards.forEach( function ( card, idx ) {
					var id = card.getAttribute( 'data-id' );
					if ( id ) {
						ids.push( id );
					}
					var badge = card.querySelector( '.mk-media__badge' );
					if ( badge ) {
						badge.textContent = idx === 0 ? labels.cover : '#' + String( idx + 1 );
						badge.classList.toggle( 'is-cover', idx === 0 );
					}
					var prevBtn = card.querySelector( '.mk-media__prev' );
					var nextBtn = card.querySelector( '.mk-media__next' );
					if ( prevBtn ) {
						prevBtn.disabled = idx === 0;
					}
					if ( nextBtn ) {
						nextBtn.disabled = idx === cards.length - 1;
					}
				} );
				input.value = ids.join( ',' );
				if ( empty ) {
					empty.hidden = ids.length > 0;
				}
				if ( clearBtn ) {
					clearBtn.hidden = ids.length === 0;
				}
			}

			function createCard( id, url, alt ) {
				var li = document.createElement( 'li' );
				li.className = 'mk-media__card';
				li.setAttribute( 'draggable', 'true' );
				li.setAttribute( 'data-id', String( id ) );

				var thumb = document.createElement( 'div' );
				thumb.className = 'mk-media__thumb';
				var badge = document.createElement( 'span' );
				badge.className = 'mk-media__badge';
				var img = document.createElement( 'img' );
				img.setAttribute( 'src', url );
				img.setAttribute( 'alt', alt || '' );
				thumb.appendChild( badge );
				thumb.appendChild( img );

				var acts = document.createElement( 'div' );
				acts.className = 'mk-media__acts';

				var rep = document.createElement( 'button' );
				rep.type = 'button';
				rep.className = 'mk-btn mk-btn--small mk-media__replace';
				rep.textContent = labels.replace;

				var prev = document.createElement( 'button' );
				prev.type = 'button';
				prev.className = 'mk-btn mk-btn--small mk-media__prev';
				prev.setAttribute( 'aria-label', labels.prev );
				prev.textContent = '\u2190';

				var next = document.createElement( 'button' );
				next.type = 'button';
				next.className = 'mk-btn mk-btn--small mk-media__next';
				next.setAttribute( 'aria-label', labels.next );
				next.textContent = '\u2192';

				var rem = document.createElement( 'button' );
				rem.type = 'button';
				rem.className = 'mk-btn mk-btn--danger-ghost mk-media__remove';
				rem.setAttribute( 'aria-label', labels.remove );
				rem.textContent = labels.remove;

				acts.appendChild( rep );
				acts.appendChild( prev );
				acts.appendChild( next );
				acts.appendChild( rem );

				li.appendChild( thumb );
				li.appendChild( acts );
				return li;
			}

			/* Drag-and-drop reordering */
			grid.addEventListener( 'dragstart', function ( e ) {
				var card = e.target && e.target.closest ? e.target.closest( '.mk-media__card' ) : null;
				if ( ! card ) {
					return;
				}
				dragItem = card;
				card.classList.add( 'is-dragging' );
				if ( e.dataTransfer ) {
					e.dataTransfer.effectAllowed = 'move';
					e.dataTransfer.setData( 'text/plain', card.getAttribute( 'data-id' ) || '' );
				}
			} );

			grid.addEventListener( 'dragover', function ( e ) {
				var target = e.target && e.target.closest ? e.target.closest( '.mk-media__card' ) : null;
				if ( ! dragItem || ! target || target === dragItem ) {
					return;
				}
				e.preventDefault();
				target.classList.add( 'is-drag-over' );
			} );

			grid.addEventListener( 'dragleave', function ( e ) {
				var target = e.target && e.target.closest ? e.target.closest( '.mk-media__card' ) : null;
				if ( target ) {
					target.classList.remove( 'is-drag-over' );
				}
			} );

			grid.addEventListener( 'drop', function ( e ) {
				var target = e.target && e.target.closest ? e.target.closest( '.mk-media__card' ) : null;
				if ( ! dragItem || ! target || target === dragItem ) {
					return;
				}
				e.preventDefault();
				target.classList.remove( 'is-drag-over' );
				var cards = Array.prototype.slice.call( grid.children );
				if ( cards.indexOf( dragItem ) < cards.indexOf( target ) ) {
					grid.insertBefore( dragItem, target.nextSibling );
				} else {
					grid.insertBefore( dragItem, target );
				}
				sync();
			} );

			grid.addEventListener( 'dragend', function () {
				if ( dragItem ) {
					dragItem.classList.remove( 'is-dragging' );
					dragItem = null;
				}
				grid.querySelectorAll( '.is-drag-over' ).forEach( function ( el ) {
					el.classList.remove( 'is-drag-over' );
				} );
			} );

			/* Button actions inside grid */
			grid.addEventListener( 'click', function ( e ) {
				var target = e.target;
				if ( ! target || ! target.closest ) {
					return;
				}
				var card = target.closest( '.mk-media__card' );
				if ( ! card ) {
					return;
				}

				if ( target.closest( '.mk-media__prev' ) ) {
					var prev = card.previousElementSibling;
					if ( prev ) {
						grid.insertBefore( card, prev );
						sync();
					}
					return;
				}
				if ( target.closest( '.mk-media__next' ) ) {
					var next = card.nextElementSibling;
					if ( next ) {
						grid.insertBefore( next, card );
						sync();
					}
					return;
				}
				if ( target.closest( '.mk-media__remove' ) ) {
					if ( card.parentNode ) {
						card.parentNode.removeChild( card );
						sync();
					}
					return;
				}
				if ( target.closest( '.mk-media__replace' ) && window.wp && window.wp.media ) {
					replaceTarget = card;
					if ( ! replaceFrame ) {
						replaceFrame = window.wp.media( {
							title: labels.replaceTitle,
							button: { text: labels.replaceButton },
							library: { type: 'image' },
							multiple: false
						} );
						replaceFrame.on( 'select', function () {
							var att = replaceFrame.state().get( 'selection' ).first();
							if ( ! att || ! replaceTarget ) {
								return;
							}
							var data = att.toJSON();
							var src = ( data.sizes && ( data.sizes.medium || data.sizes.large || data.sizes.full ) )
								? ( data.sizes.medium || data.sizes.large || data.sizes.full ).url
								: data.url;
							replaceTarget.setAttribute( 'data-id', String( data.id ) );
							var img = replaceTarget.querySelector( 'img' );
							if ( img && src ) {
								img.setAttribute( 'src', src );
								img.setAttribute( 'alt', data.alt || '' );
							}
							sync();
						} );
					}
					replaceFrame.open();
				}
			} );

			if ( addBtn ) {
				addBtn.addEventListener( 'click', function () {
					if ( ! ( window.wp && window.wp.media ) ) {
						return;
					}
					if ( ! addFrame ) {
						addFrame = window.wp.media( {
							title: labels.modalTitle,
							button: { text: labels.modalButton },
							library: { type: 'image' },
							multiple: 'add'
						} );
						addFrame.on( 'select', function () {
							addFrame.state().get( 'selection' ).each( function ( att ) {
								var data = att.toJSON();
								if ( grid.querySelector( '.mk-media__card[data-id="' + String( data.id ) + '"]' ) ) {
									return;
								}
								var src = ( data.sizes && ( data.sizes.medium || data.sizes.large || data.sizes.full ) )
									? ( data.sizes.medium || data.sizes.large || data.sizes.full ).url
									: data.url;
								if ( src ) {
									grid.appendChild( createCard( data.id, src, data.alt || '' ) );
								}
							} );
							addFrame.state().get( 'selection' ).reset();
							sync();
						} );
					}
					addFrame.open();
				} );
			}

			if ( clearBtn ) {
				clearBtn.addEventListener( 'click', function () {
					while ( grid.firstChild ) {
						grid.removeChild( grid.firstChild );
					}
					sync();
				} );
			}

			sync();
		} );
	}

	/* 4. Danger Zone unlock guard (checkbox and/or confirmation word) */
	function initDangerZones( root ) {
		var zones = root.querySelectorAll( '[data-mk-danger]' );
		zones.forEach( function ( zone ) {
			var id = zone.getAttribute( 'data-mk-danger' );
			if ( ! id ) {
				return;
			}
			var check = zone.querySelector( '[data-mk-danger-check="' + id + '"]' );
			var input = zone.querySelector( '[data-mk-danger-input="' + id + '"]' );
			var submit = zone.querySelector( '[data-mk-danger-submit="' + id + '"]' );
			if ( ! submit || ( ! check && ! input ) ) {
				return;
			}
			var word = input ? ( input.getAttribute( 'data-mk-danger-word' ) || '' ) : '';

			function update() {
				var okCheck = ! check || check.checked;
				var okWord = ! input || input.value.trim() === word;
				var unlocked = okCheck && okWord;
				submit.disabled = ! unlocked;
				submit.setAttribute( 'aria-disabled', unlocked ? 'false' : 'true' );
			}

			if ( check ) {
				check.addEventListener( 'change', update );
			}
			if ( input ) {
				input.addEventListener( 'input', update );
			}
			update();
		} );
	}

	/* 5. Bulk bars, questions before sending, dependent fields. Delegated on the document: row
	 * checkboxes join their form through the `form` attribute and sit outside of it. */
	function rowBoxes( form ) {
		return Array.prototype.filter.call( form.elements, function ( el ) {
			return el.hasAttribute( 'data-mk-row' ) && ! el.disabled;
		} );
	}

	function ticked( form ) {
		return rowBoxes( form ).filter( function ( box ) {
			return box.checked;
		} ).length;
	}

	function counted( text, n ) {
		return text.split( '%1$d' ).join( String( n ) ).split( '%d' ).join( String( n ) );
	}

	function syncBulk( form ) {
		var total = rowBoxes( form ).length;
		var n = ticked( form );
		var all = form.querySelector( '[data-mk-all]' );
		var status = form.querySelector( '.mk-bulk__count' );
		var line = n ? counted( form.getAttribute( 'data-mk-selected' ) || '', n ) : '';
		if ( all ) {
			all.parentNode.hidden = ! total;
			all.checked = total > 0 && n === total;
			all.indeterminate = n > 0 && n < total;
		}
		if ( status && status.textContent !== line ) {
			status.textContent = line;
		}
	}

	function dropConfirmed( form ) {
		var added = form.querySelector( '[data-mk-added]' );
		if ( added ) {
			form.removeChild( added );
		}
	}

	function fieldValue( form, name ) {
		var value = '';
		Array.prototype.forEach.call( form.elements, function ( el ) {
			if ( el.name !== name ) {
				return;
			}
			if ( ( el.type !== 'checkbox' && el.type !== 'radio' ) || el.checked ) {
				value = el.value;
			}
		} );
		return value;
	}

	/* A hidden control must not block the form, since nobody could see why. Its value is still sent,
	 * so it is not disabled: the checks are taken off and put back when it is shown again. */
	var CHECKS = [ 'required', 'pattern', 'minlength' ];
	var TYPED = [ 'number', 'email', 'url', 'date', 'time', 'datetime-local' ];

	function relax( el ) {
		if ( el.hasAttribute( 'data-mk-checks' ) ) {
			return;
		}
		var kept = {};
		CHECKS.forEach( function ( name ) {
			if ( el.hasAttribute( name ) ) {
				kept[ name ] = el.getAttribute( name );
				el.removeAttribute( name );
			}
		} );
		if ( el.tagName === 'INPUT' && TYPED.indexOf( el.getAttribute( 'type' ) ) !== -1 ) {
			// As plain text the format, min, max and step no longer apply and the value stays.
			kept.type = el.getAttribute( 'type' );
			el.setAttribute( 'type', 'text' );
		}
		el.setAttribute( 'data-mk-checks', JSON.stringify( kept ) );
	}

	function restore( el ) {
		if ( ! el.hasAttribute( 'data-mk-checks' ) ) {
			return;
		}
		var kept = JSON.parse( el.getAttribute( 'data-mk-checks' ) );
		Object.keys( kept ).forEach( function ( name ) {
			el.setAttribute( name, kept[ name ] );
		} );
		el.removeAttribute( 'data-mk-checks' );
	}

	function syncWhen() {
		document.querySelectorAll( '.mk-ops [data-mk-when]' ).forEach( function ( field ) {
			var form = field.closest( 'form' );
			if ( ! form ) {
				return;
			}
			var show = fieldValue( form, field.getAttribute( 'data-mk-when' ) ) === field.getAttribute( 'data-mk-value' );
			field.hidden = ! show;
			// Inside another hidden field it stays unseen whatever its own condition says.
			var seen = show && ! ( field.parentElement && field.parentElement.closest( '[data-mk-when][hidden]' ) );
			field.querySelectorAll( 'input, select, textarea' ).forEach( seen ? restore : relax );
		} );
	}

	function syncForms() {
		document.querySelectorAll( '.mk-ops [data-mk-bulk]' ).forEach( function ( form ) {
			dropConfirmed( form );
			syncBulk( form );
		} );
		syncWhen();
	}

	function initForms() {
		document.addEventListener( 'change', function ( e ) {
			var el = e.target;
			var form = el && el.form;
			if ( form && form.hasAttribute( 'data-mk-bulk' ) ) {
				if ( el.hasAttribute( 'data-mk-all' ) ) {
					rowBoxes( form ).forEach( function ( box ) {
						box.checked = el.checked;
					} );
				}
				syncBulk( form );
			}
			syncWhen();
		} );

		document.addEventListener( 'submit', function ( e ) {
			var form = e.target;
			if ( ! form.hasAttribute || ! form.hasAttribute( 'data-mk-bulk' ) ) {
				return;
			}
			dropConfirmed( form );
			var select = form.querySelector( '.mk-bulk__action' );
			if ( ! select || ! select.value ) {
				e.preventDefault();
				if ( select ) {
					select.focus();
				}
				return;
			}
			var n = ticked( form );
			if ( ! n ) {
				e.preventDefault();
				form.querySelector( '.mk-bulk__count' ).textContent = form.getAttribute( 'data-mk-none' ) || '';
				return;
			}
			var ask = select.options[ select.selectedIndex ].getAttribute( 'data-mk-ask' );
			if ( ! ask ) {
				return;
			}
			if ( ! window.confirm( counted( ask, n ) ) ) {
				e.preventDefault();
				return;
			}
			var input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = form.getAttribute( 'data-mk-confirmed' );
			input.value = '1';
			input.setAttribute( 'data-mk-added', '' );
			form.appendChild( input );
		} );

		document.addEventListener( 'click', function ( e ) {
			var button = e.target && e.target.closest ? e.target.closest( '.mk-ops [data-mk-confirm]' ) : null;
			if ( button && ! window.confirm( button.getAttribute( 'data-mk-confirm' ) ) ) {
				e.preventDefault();
			}
		} );

		window.addEventListener( 'pageshow', syncForms );
		syncForms();
	}

	/* 6. Progress bars that ask a REST route of this site for the current numbers. */
	function restUrl( address, root ) {
		try {
			var url = new URL( address, window.location.href );
			var base = new URL( root, window.location.href );
			if ( url.origin !== window.location.origin || url.origin !== base.origin || url.username || url.password ) {
				return null;
			}
			if ( base.searchParams.get( 'rest_route' ) !== null ) {
				return url.pathname === base.pathname && ( url.searchParams.get( 'rest_route' ) || '' ).length > 1 ? url.href : null;
			}
			return url.pathname.indexOf( base.pathname ) === 0 && url.pathname.length > base.pathname.length ? url.href : null;
		} catch ( err ) {
			return null;
		}
	}

	function initProgress( box ) {
		var url = restUrl( box.getAttribute( 'data-mk-poll' ), box.getAttribute( 'data-mk-root' ) || '' );
		var bar = box.querySelector( 'progress' );
		var text = box.querySelector( '.mk-progress__text' );
		if ( ! url || ! bar || ! text || ! window.fetch ) {
			return;
		}
		var wait = Math.max( 5, parseInt( box.getAttribute( 'data-mk-interval' ), 10 ) || 15 ) * 1000;
		var failures = 0;

		// The text is a live region: rewriting the same line would have it read out again.
		function say( line ) {
			if ( line && text.textContent !== line ) {
				text.textContent = line;
			}
		}

		function still( value ) {
			if ( ! bar.hasAttribute( 'value' ) ) {
				bar.setAttribute( 'value', value );
			}
		}

		function lost() {
			box.classList.add( 'is-stale' );
			still( '0' );
			say( box.getAttribute( 'data-mk-offline' ) );
		}

		function later() {
			window.setTimeout( ask, wait );
		}

		function failed() {
			failures++;
			if ( failures >= 3 ) {
				lost();
			} else {
				later();
			}
		}

		function show( data ) {
			var max = parseInt( data.max, 10 );
			var value = parseInt( data.value, 10 );
			failures = 0;
			if ( max > 0 && value >= 0 ) {
				bar.setAttribute( 'max', String( max ) );
				bar.setAttribute( 'value', String( Math.min( value, max ) ) );
			}
			say( typeof data.text === 'string' ? data.text : '' );
			if ( data.state !== 'done' && data.state !== 'stopped' ) {
				later();
				return;
			}
			box.classList.remove( 'is-running' );
			box.classList.add( 'is-' + data.state );
			box.setAttribute( 'data-mk-state', data.state );
			still( data.state === 'done' ? '1' : '0' );
			if ( data.state === 'done' && box.hasAttribute( 'data-mk-reload' ) ) {
				// Not location.reload(): on a posted page that would ask to send the form again.
				var link = box.querySelector( '.mk-progress__refresh' );
				// Only this site: the markup is not proof of where the page may be sent.
				var same = link && link.getAttribute( 'href' ) && link.origin === window.location.origin;
				window.location.replace( ( same ? link.href : window.location.href ).split( '#' )[ 0 ] );
			}
		}

		function ask() {
			if ( document.hidden ) {
				later();
				return;
			}
			window.fetch( url, {
				credentials: 'same-origin',
				redirect: 'error',
				cache: 'no-store',
				headers: { 'X-WP-Nonce': box.getAttribute( 'data-mk-nonce' ) || '' }
			} ).then( function ( response ) {
				if ( response.status === 401 || response.status === 403 ) {
					lost();
					return undefined;
				}
				if ( ! response.ok ) {
					throw new Error( String( response.status ) );
				}
				return response.json().then( show );
			} ).catch( failed );
		}

		later();
	}

	ready( function () {
		document.querySelectorAll( '.mk-ops' ).forEach( function ( root ) {
			initNotices( root );
			initTabs( root );
			initMediaSorters( root );
			initDangerZones( root );
			root.querySelectorAll( '[data-mk-poll]' ).forEach( initProgress );
		} );
		initForms();
	} );
} )();
