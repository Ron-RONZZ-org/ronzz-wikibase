/**
 * "Copy URL" page view action (Hooks::addCopyUrlAction inserts it to the
 * left of View history on every page whose default Views toolbar has a
 * history action).
 *
 * The link's href is the page's canonical URL (Title::getFullURL()), so a
 * modified/middle click still opens it normally; a plain click is intercepted
 * and copies the URL to the clipboard.
 */
( function () {
	'use strict';

	function copyText( text ) {
		return new Promise( function ( resolve ) {
			var done = function ( ok ) {
				if ( ok ) {
					mw.notify( mw.msg( 'embeddablecontent-gadget-copied' ) );
				} else {
					mw.notify( mw.msg( 'embeddablecontent-copyurl-failed' ), { type: 'error' } );
				}
				resolve( ok );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then(
					function () { done( true ); },
					function () { done( fallbackCopy( text ) ); }
				);
				return;
			}
			done( fallbackCopy( text ) );
		} );
	}

	/** @return {boolean} whether the legacy copy command reported success */
	function fallbackCopy( text ) {
		var ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild( ta );
		ta.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		} finally {
			document.body.removeChild( ta );
		}
		return ok;
	}

	$( function () {
		mw.loader.using( [ 'mediawiki.notification' ] ).then( function () {
			$( document ).on( 'click', 'a.ca-wb-copyurl, .ca-wb-copyurl a, #ca-copyurl a', function ( e ) {
				// Keep the browser default for modified / middle clicks.
				if ( e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey ) {
					return;
				}
				e.preventDefault();
				var url = $( this ).attr( 'href' ) || '';
				if ( url ) {
					copyText( url );
				}
			} );
		} );
	} );
}() );
