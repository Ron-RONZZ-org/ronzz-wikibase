/*
 * Special:FindReplace — the "select all" / "deselect all" result controls.
 * The server renders the checkboxes; this module only flips them.
 */
( function () {
	'use strict';

	function setAll( checked ) {
		document.querySelectorAll( 'input[name="wpMatch[]"]' ).forEach( function ( box ) {
			box.checked = checked;
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-wb-select]' );
		if ( !button ) {
			return;
		}
		event.preventDefault();
		setAll( button.getAttribute( 'data-wb-select' ) === 'all' );
	} );
}() );
