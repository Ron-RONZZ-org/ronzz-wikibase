/**
 * Return to the edited section when a section edit is CANCELLED.
 *
 * The server (Hooks::wireSectionReturnAnchor) resolves the section's anchor
 * for a core section edit, "Add section below" and the page-level "Add
 * section", and exposes it as wbSectionReturnAnchor. The SAVE path already
 * scrolls: core puts `sectionanchor` in the post-save redirect, and
 * AppendSectionEditPage does the same for the append flows. Only Cancel (and
 * the "Read" tab) went back to the top of the page.
 *
 * The Cancel control is core's OOUI button (`#mw-editform-cancel`, an <a>);
 * the Read tab is `#ca-view`. Both get the fragment appended.
 */
( function () {
	'use strict';

	var anchor = mw.config.get( 'wbSectionReturnAnchor' );
	if ( typeof anchor !== 'string' || anchor === '' ) {
		return;
	}
	if ( anchor.charAt( 0 ) !== '#' ) {
		anchor = '#' + anchor;
	}

	/** Replace any existing fragment on `href` with the section anchor. */
	function withAnchor( href ) {
		if ( !href ) {
			return href;
		}
		return String( href ).split( '#' )[ 0 ] + anchor;
	}

	function wire() {
		// OOUI renders the Cancel ButtonWidget as a wrapper carrying the id,
		// with an <a> holding the href; older/plain markup puts the id on the
		// <a> itself. Handle both.
		var cancel = document.getElementById( 'mw-editform-cancel' );
		if ( cancel ) {
			var link = cancel.tagName === 'A' ? cancel : cancel.querySelector( 'a' );
			if ( link ) {
				link.href = withAnchor( link.href );
			}
		}
		var read = document.querySelector( '#ca-view a' );
		if ( read ) {
			read.href = withAnchor( read.href );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', wire );
	} else {
		wire();
	}
}() );
