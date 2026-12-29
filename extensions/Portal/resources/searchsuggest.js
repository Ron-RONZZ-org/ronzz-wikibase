/**
 * Typing suggestions for the Portal search form (home page + Special:Browse).
 *
 * Calls LibreScienceTools's `action=titlesuggest` (CONTAINS over classic page
 * titles, ranked exact > prefix > contains) and renders a simple accessible
 * listbox under the search input. Keyboard: ArrowUp/ArrowDown move, Enter
 * opens the highlighted suggestion, Escape closes.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	var counter = 0;

	function entityNamespaces() {
		var ids = ( window.mw && mw.config.get( 'wgNamespaceIds' ) ) || {};
		return [ ids.item, ids.property ].filter( function ( id ) {
			return typeof id === 'number';
		} );
	}

	function searchNamespaces() {
		var namespaces = [];
		var entities = entityNamespaces();
		var formatted = ( window.mw && mw.config.get( 'wgFormattedNamespaces' ) ) || {};
		Object.keys( formatted ).forEach( function ( id ) {
			var ns = Number( id );
			if ( ns >= 0 && entities.indexOf( ns ) === -1
				&& mw.user.options.get( 'searchNs' + ns )
			) {
				namespaces.push( ns );
			}
		} );
		return namespaces;
	}

	function wire( input ) {
		var form = input.closest( 'form' );
		if ( !form ) {
			return;
		}
		var api = new mw.Api();
		var list = document.createElement( 'ul' );
		list.className = 'wb-portal-search-suggestions';
		list.id = 'wb-portal-search-suggestions-' + ( ++counter );
		list.setAttribute( 'role', 'listbox' );
		list.hidden = true;
		form.appendChild( list );

		input.setAttribute( 'role', 'combobox' );
		input.setAttribute( 'aria-autocomplete', 'list' );
		input.setAttribute( 'aria-controls', list.id );
		input.setAttribute( 'aria-expanded', 'false' );

		var timer = null;
		var sequence = 0;
		var items = [];
		var active = -1;

		function clear() {
			list.hidden = true;
			list.textContent = '';
			items = [];
			active = -1;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
		}

		function updateActive() {
			Array.prototype.forEach.call( list.children, function ( li, index ) {
				var link = li.querySelector( 'a' );
				if ( link ) {
					link.classList.toggle( 'wb-portal-search-suggestion--active', index === active );
				}
				li.setAttribute( 'aria-selected', index === active ? 'true' : 'false' );
			} );
			if ( active >= 0 && list.children[ active ] ) {
				input.setAttribute( 'aria-activedescendant', list.children[ active ].id );
			} else {
				input.removeAttribute( 'aria-activedescendant' );
			}
		}

		function choose( item ) {
			clear();
			if ( item && item.url ) {
				window.location.assign( item.url );
			}
		}

		function render( rows ) {
			items = rows.slice( 0, 10 );
			active = -1;
			list.textContent = '';
			if ( items.length === 0 ) {
				clear();
				return;
			}
			items.forEach( function ( item, index ) {
				var li = document.createElement( 'li' );
				li.id = list.id + '-' + index;
				li.setAttribute( 'role', 'option' );
				li.setAttribute( 'aria-selected', 'false' );
				var link = document.createElement( 'a' );
				link.className = 'wb-portal-search-suggestion';
				link.href = item.url || '#';
				link.textContent = item.title;
				link.tabIndex = -1;
				link.addEventListener( 'mousedown', function ( event ) {
					event.preventDefault();
					choose( item );
				} );
				li.appendChild( link );
				list.appendChild( li );
			} );
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
		}

		function fetchSuggestions( query ) {
			var mine = ++sequence;
			var params = {
				action: 'titlesuggest',
				search: query,
				limit: 10,
				format: 'json',
				formatversion: 2
			};
			var namespaces = searchNamespaces();
			if ( namespaces.length ) {
				params.namespaces = namespaces.join( '|' );
			}
			api.get( params ).then( function ( data ) {
				if ( mine !== sequence ) {
					return;
				}
				render( ( data && data.results ) || [] );
			} ).catch( function () {
				if ( mine === sequence ) {
					clear();
				}
			} );
		}

		input.addEventListener( 'input', function () {
			var query = input.value.trim();
			clearTimeout( timer );
			if ( query === '' ) {
				sequence++;
				clear();
				return;
			}
			timer = setTimeout( function () {
				fetchSuggestions( query );
			}, 150 );
		} );

		input.addEventListener( 'keydown', function ( event ) {
			if ( list.hidden ) {
				return;
			}
			if ( event.key === 'ArrowDown' ) {
				event.preventDefault();
				active = ( active + 1 ) % items.length;
				updateActive();
			} else if ( event.key === 'ArrowUp' ) {
				event.preventDefault();
				active = ( active - 1 + items.length ) % items.length;
				updateActive();
			} else if ( event.key === 'Enter' ) {
				if ( active >= 0 && items[ active ] ) {
					event.preventDefault();
					choose( items[ active ] );
				}
			} else if ( event.key === 'Escape' ) {
				clear();
			}
		} );

		input.addEventListener( 'blur', function () {
			setTimeout( clear, 100 );
		} );
		form.addEventListener( 'submit', function () {
			clear();
		} );
		document.addEventListener( 'click', function ( event ) {
			if ( !form.contains( event.target ) ) {
				clear();
			}
		} );
	}

	function init() {
		if ( !window.mw || !mw.Api ) {
			return;
		}
		var inputs = document.querySelectorAll( '.wb-portal-search-input' );
		Array.prototype.forEach.call( inputs, wire );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
