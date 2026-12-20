/*
 * Collapsible blocks: keep the toggle next to the content it controls.
 *
 * The {{Hidden …}} / {{End hidden}} templates are core mw-collapsible blocks.
 * Core puts the toggle at the top of the block; in an expanded block the
 * "Hide …" control then sits far above the content the reader is reading.
 * This module moves the toggle to the BOTTOM while the block is expanded and
 * back to the TOP while it is collapsed. Moving the node keeps core's click
 * handler (it is bound to the element, not its position).
 */
( function () {
	'use strict';

	/** Position one toggle according to its block's collapsed state. */
	function place( toggle ) {
		var block = toggle.closest( '.mw-collapsible' );
		if ( !block ) {
			return;
		}
		if ( block.classList.contains( 'mw-collapsed' ) ) {
			if ( block.firstElementChild !== toggle ) {
				block.insertBefore( toggle, block.firstElementChild );
			}
		} else if ( block.lastElementChild !== toggle ) {
			block.appendChild( toggle );
		}
	}

	function onClick( event ) {
		var target = event.target;
		if ( !( target instanceof Element ) ) {
			return;
		}
		var toggle = target.closest( '.mw-collapsible-toggle' );
		if ( !toggle ) {
			return;
		}
		// Core's own click handler runs first (it is bound to the toggle);
		// defer so the collapsed class and the label are already updated.
		window.setTimeout( function () {
			place( toggle );
		}, 0 );
	}

	function init() {
		document.querySelectorAll( '.mw-collapsible-toggle' ).forEach( place );
	}

	document.addEventListener( 'click', onClick, false );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
	// Core applies mw-collapsible on wikipage.content (after our DOMContentLoaded
	// init on a cold load); run again once the content is ready.
	if ( window.mw && mw.hook ) {
		mw.hook( 'wikipage.content' ).add( function () {
			window.setTimeout( init, 0 );
		} );
	}
}() );
