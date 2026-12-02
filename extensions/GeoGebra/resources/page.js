( function () {
	'use strict';

	var snippet = mw.config.get( 'wbGeoGebraEmbedSnippet' );
	var button = document.getElementById( 'wb-geogebra-copy-embed' );
	if ( !button || !snippet ) {
		return;
	}

	function copied() {
		mw.notification.notify( mw.msg( 'geogebra-page-copied' ) );
	}

	function failed() {
		mw.notification.notify( mw.msg( 'geogebra-page-copyfailed' ) );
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
}() );
