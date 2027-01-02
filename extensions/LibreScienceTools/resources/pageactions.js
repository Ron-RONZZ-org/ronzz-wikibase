/**
 * Core page-action / tools icons on Vector 2022 (resources/pageactions.css).
 *
 * The stylesheet turns these core links into icon-only Codex-mask controls:
 *
 *   Edit / View source (plus the More-menu mirrors), View history,
 *   Move, Delete, Protect / Unprotect, What links here, Related changes,
 *   Printable version, Page information, Cite this page (dormant selector).
 *
 * The Watch star is NOT mapped: core Vector already renders it as an icon,
 * so this module leaves #ca-watch / #ca-unwatch untouched.
 *
 * The CSS alone hides the label text and draws the mask through each link's
 * `::before`; the rules are scoped under the `wb-core-action-icons` class on
 * <html> that this module adds, so a JS failure (or no JS) keeps the plain
 * text labels. This module's only other job is the hover tooltip: every
 * mapped link needs a `title`. Core already supplies a localized title for
 * the tabs/tools links, but the More-menu mirrors (`#ca-more-history`, …)
 * are cloned without one, so missing titles are filled from the link's own
 * (localized) label text. The label span stays in the DOM (visually hidden
 * by CSS, not `display: none`) and remains the accessible name.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	/** Stable core link ids that get the icon-only treatment. */
	var MAPPED_IDS = [
		'#ca-edit',
		'#ca-more-edit',
		'#ca-viewsource',
		'#ca-more-viewsource',
		'#ca-history',
		'#ca-more-history',
		'#ca-move',
		'#ca-delete',
		'#ca-protect',
		'#ca-unprotect',
		'#t-whatlinkshere',
		'#t-recentchangeslinked',
		'#t-print',
		'#t-info',
		'#t-cite'
	];

	function init() {
		if ( !document.body || !document.body.classList.contains( 'skin-vector-2022' ) ) {
			return;
		}
		var items = document.querySelectorAll( MAPPED_IDS.join( ',' ) );
		if ( items.length === 0 ) {
			return;
		}
		Array.prototype.forEach.call( items, function ( item ) {
			var link = item.querySelector( 'a' );
			if ( !link ) {
				return;
			}
			var label = ( link.textContent || '' ).trim();
			if ( !link.getAttribute( 'title' ) && label ) {
				link.setAttribute( 'title', label );
			}
		} );
		document.documentElement.classList.add( 'wb-core-action-icons' );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
