/**
 * Content lint "Repair": on an edit form opened via the lint banner's Repair
 * button, select the offending line span (page-global wblintline..wblintend
 * mapped to textbox lines by the server) and scroll the editor to it. The
 * summary is prefilled by core from the link's `summary` parameter.
 */
( function () {
	'use strict';

	var config = mw.config.get( 'wbContentLintEdit' );
	if ( ! config || ! config.firstLine ) {
		return;
	}

	/** Byte/character offset of the start of a 1-based line, or -1. */
	function lineOffset( text, line ) {
		var pos = 0;
		for ( var i = 1; i < line; i++ ) {
			var nl = text.indexOf( '\n', pos );
			if ( nl === -1 ) {
				return -1;
			}
			pos = nl + 1;
		}
		return pos;
	}

	function selectRange() {
		var textarea = document.getElementById( 'wpTextbox1' );
		if ( ! textarea || textarea.value === '' ) {
			return false;
		}
		var text = textarea.value;
		var start = lineOffset( text, config.firstLine );
		if ( start < 0 ) {
			return false;
		}
		var lastStart = lineOffset( text, config.lastLine );
		var end;
		if ( lastStart < 0 ) {
			end = text.length;
		} else {
			var nl = text.indexOf( '\n', lastStart );
			end = nl === -1 ? text.length : nl;
		}
		textarea.focus( { preventScroll: true } );
		textarea.setSelectionRange( start, end );
		var lineHeight = parseFloat( window.getComputedStyle( textarea ).lineHeight );
		if ( isNaN( lineHeight ) || lineHeight <= 0 ) {
			lineHeight = 18;
		}
		textarea.scrollTop = Math.max(
			0,
			( config.firstLine - 1 ) * lineHeight - textarea.clientHeight / 3
		);
		return true;
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', selectRange );
	} else {
		selectRange();
	}
	// WikiEditor (or autofocus) may still collapse the selection while
	// initialising; re-apply once on load when nothing is selected.
	window.addEventListener( 'load', function () {
		var textarea = document.getElementById( 'wpTextbox1' );
		if ( textarea && textarea.selectionStart === textarea.selectionEnd ) {
			selectRange();
		}
	} );
}() );
