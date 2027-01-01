/**
 * Content provenance controls (the abstract cloner rows and the page-prose
 * fields): a kind select (none / OpenAlex / Crossref / Wikipedia / URL /
 * other) plus a detail text field.
 *
 * The detail field is only meaningful for the `url` and `other` kinds:
 * HTMLForm's hide-if hides it for the content prose fields; the cloner rows
 * are dynamic (the cloner adds rows at runtime), so this module toggles the
 * detail layout per row and clears the detail value whenever the kind is
 * not url/other (a leftover detail would fail the server-side compose).
 *
 * Wired through delegated DOM events + a debounced MutationObserver (the
 * additionalstatements.js pattern), and through the infused OOUI widget's
 * change event (an OOUI dropdown does not fire a native change on its
 * hidden input).
 */
( function () {
	'use strict';

	function detailNameFor( kindName ) {
		if ( /\[provenanceKind\]$/.test( kindName ) ) {
			return kindName.replace( /\[provenanceKind\]$/, '[provenanceDetail]' );
		}
		if ( /ProvenanceKind$/.test( kindName ) ) {
			return kindName.replace( /ProvenanceKind$/, 'ProvenanceDetail' );
		}
		return null;
	}

	function inputByName( name ) {
		var els = document.getElementsByName( name );
		return els.length ? els[ 0 ] : null;
	}

	function infusedWidget( el ) {
		var wrapper = el && el.closest ? el.closest( '[data-ooui]' ) : null;
		if ( !wrapper || !window.OO || !OO.ui || !OO.ui.Widget || !OO.ui.Widget.static ) {
			return null;
		}
		try {
			return OO.ui.Widget.static.infuse( wrapper );
		} catch ( e ) {
			return null;
		}
	}

	function setValue( el, value ) {
		if ( !el ) {
			return;
		}
		var widget = infusedWidget( el );
		if ( widget && typeof widget.setValue === 'function' ) {
			try {
				widget.setValue( value );
				if ( String( el.value || '' ) === value ) {
					return;
				}
			} catch ( e ) {
				// Fall through to the DOM write.
			}
		}
		if ( String( el.value || '' ) !== value ) {
			el.value = value;
			el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	function sync( kindEl ) {
		var name = kindEl.getAttribute( 'name' ) || '';
		var detailName = detailNameFor( name );
		if ( !detailName ) {
			return;
		}
		var detailEl = inputByName( detailName );
		if ( !detailEl ) {
			return;
		}
		var kind = String( kindEl.value || '' );
		var show = kind === 'url' || kind === 'other';
		if ( name.indexOf( '[' ) !== -1 ) {
			// Cloner row: HTMLForm hide-if does not reach dynamic rows.
			var layout = detailEl.closest
				? detailEl.closest( '.oo-ui-fieldLayout, .mw-htmlform-field' )
				: null;
			var target = layout || detailEl;
			target.style.display = show ? '' : 'none';
		}
		if ( !show ) {
			setValue( detailEl, '' );
		}
	}

	function wireKind( kindEl ) {
		if ( !kindEl || kindEl.getAttribute( 'data-wb-provenance-wired' ) ) {
			return;
		}
		kindEl.setAttribute( 'data-wb-provenance-wired', '1' );
		var handler = function () {
			sync( kindEl );
		};
		var widget = infusedWidget( kindEl );
		if ( widget && typeof widget.on === 'function' ) {
			widget.on( 'change', handler );
		}
		kindEl.addEventListener( 'change', handler );
		handler();
	}

	function wireAll() {
		var els = document.querySelectorAll( 'input[name], select[name]' );
		for ( var i = 0; i < els.length; i++ ) {
			var name = els[ i ].getAttribute( 'name' ) || '';
			if ( /ProvenanceKind(\])?$/.test( name ) || /\[provenanceKind\]$/.test( name ) ) {
				wireKind( els[ i ] );
			}
		}
	}

	mw.loader.using( 'oojs-ui' ).then( function () {
		wireAll();
		var pending = null;
		new MutationObserver( function () {
			if ( pending ) {
				return;
			}
			pending = window.setTimeout( function () {
				pending = null;
				wireAll();
			}, 100 );
		} ).observe( document.body, { childList: true, subtree: true } );
	} );
}() );
