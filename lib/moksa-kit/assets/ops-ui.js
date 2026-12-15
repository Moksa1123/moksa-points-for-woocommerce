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

	ready( function () {
		document.querySelectorAll( '.mk-ops' ).forEach( function ( root ) {
			initNotices( root );
			initTabs( root );
			initMediaSorters( root );
			initDangerZones( root );
		} );
	} );
} )();
