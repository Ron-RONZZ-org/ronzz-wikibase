/**
 * GeoGebra: page toolbar.
 *
 * The server renders the action toolbar next to the applet (so it works
 * without JavaScript); this module moves that row INLINE into the
 * Vector-2022 page title bar — the same placement the File: and classic
 * content-page toolbars use. The buttons are "Open in new tab" (the player's
 * `full=1` mode), "Copy embed code" and "Open commands".
 */
( function () {
	'use strict';

	var snippet = mw.config.get( 'wbGeoGebraEmbedSnippet' );
	var button = document.getElementById( 'wb-geogebra-copy-embed' );

	/** Move the server-rendered buttons into the shared title-bar row. */
	function moveToolbar() {
		var toolbar = document.getElementById( 'wb-geogebra-page-toolbar' );
		if ( !toolbar ) {
			return;
		}
		var row = mw.embeddableContent.toolbar.inlineRow();
		while ( toolbar.firstChild ) {
			row.append( toolbar.firstChild );
		}
		toolbar.remove();
		row.find( '.wb-embed-toolbar-btn' ).addClass( 'wb-embed-toolbar-btn--compact' );
		// Keep the canonical ranks (including the shared Copy LLM context
		// button) regardless of which module appended first.
		mw.embeddableContent.toolbar.sort( row );
	}

	function copied() {
		mw.notification.notify( mw.msg( 'geogebra-page-copied' ) );
	}

	function failed() {
		mw.notification.notify( mw.msg( 'geogebra-page-copyfailed' ) );
	}

	function init() {
		moveToolbar();
		if ( !button || !snippet ) {
			return;
		}
		button.addEventListener( 'click', function () {
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( snippet ).then( copied, failed );
				return;
			}
			var area = document.createElement( 'textarea' );
			area.value = snippet;
			area.setAttribute( 'readonly', '' );
			area.style.position = 'absolute';
			area.style.left = '-9999px';
			document.body.appendChild( area );
			area.select();
			try {
				document.execCommand( 'copy' );
				copied();
			} catch ( e ) {
				failed();
			}
			document.body.removeChild( area );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
