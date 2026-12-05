/**
 * Animation: page toolbar.
 *
 * The article view renders the animation in a sandboxed frame
 * (Hooks::onArticleViewHeader); the raw source is edited through the normal
 * Edit action. This module adds the page-level actions that need the current
 * page's data (Hooks sets wbAnimationEmbedSnippet / wbAnimationSourceUrl /
 * wbAnimationDownloadName):
 *
 *   - "Open in new tab" — opens the full-size frame (the same `full=1`
 *     view the embed caption uses) in a new tab;
 *   - "Copy internal embed code" — copies `{{#animation:Page}}` (paste it on
 *     any wiki page to embed the animation);
 *   - "Download source" — downloads the page's raw source (the complete HTML
 *     document) through action=raw.
 *
 * The row joins the Vector 2022 title bar INLINE (the File:/classic
 * content-page placement), not as a block below the title.
 */
( function () {
	'use strict';

	var snippet = mw.config.get( 'wbAnimationEmbedSnippet' );
	var sourceUrl = mw.config.get( 'wbAnimationSourceUrl' );
	var openUrl = mw.config.get( 'wbAnimationOpenUrl' );
	var downloadName = mw.config.get( 'wbAnimationDownloadName' ) || 'animation.html';

	/** Copy `text`, resolving true on success and false on failure. */
	function copyText( text ) {
		return new Promise( function ( resolve ) {
			var done = function ( ok ) {
				if ( ok ) {
					mw.notify( mw.msg( 'animations-copied' ) );
				} else {
					mw.notify( mw.msg( 'animations-copyfailed' ), { type: 'error' } );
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

	/** Download the page's raw source (action=raw) as its own file. */
	function downloadSource() {
		var a = document.createElement( 'a' );
		a.href = sourceUrl;
		a.download = downloadName;
		a.style.display = 'none';
		document.body.appendChild( a );
		try {
			a.click();
		} finally {
			document.body.removeChild( a );
		}
	}

	function makeButton( id, messageKey, handler ) {
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.id = id;
		button.className = 'animation-toolbar-btn';
		button.textContent = mw.msg( messageKey );
		button.addEventListener( 'click', handler );
		return button;
	}

	/** An external link styled as a toolbar button (opens in a new tab). */
	function makeLink( id, messageKey, href ) {
		var link = document.createElement( 'a' );
		link.id = id;
		link.className = 'animation-toolbar-btn';
		link.href = href;
		link.target = '_blank';
		link.rel = 'noopener noreferrer';
		link.textContent = mw.msg( messageKey );
		return link;
	}

	/** The toolbar row: inline in the title bar (fallback: before content). */
	function toolbarRow() {
		var row = document.createElement( 'span' );
		row.className = 'animation-page-toolbar';
		var heading = document.getElementById( 'firstHeading' );
		if ( heading ) {
			row.classList.add( 'animation-title-toolbar' );
			heading.appendChild( row );
			return row;
		}
		var contentText = document.getElementById( 'mw-content-text' );
		if ( contentText && contentText.parentNode ) {
			contentText.parentNode.insertBefore( row, contentText );
		} else {
			var body = document.getElementById( 'bodyContent' );
			if ( body ) {
				body.insertBefore( row, body.firstChild );
			} else {
				document.body.appendChild( row );
			}
		}
		return row;
	}

	function init() {
		if ( !snippet && !sourceUrl && !openUrl ) {
			return;
		}
		mw.loader.using( 'mediawiki.notification' ).then( function () {
			if ( document.getElementById( 'ca-wb-animation-copyembed' ) ) {
				return;
			}
			var row = toolbarRow();
			if ( openUrl ) {
				row.appendChild( makeLink(
					'ca-wb-animation-open',
					'animations-opennewtab',
					openUrl
				) );
			}
			if ( snippet ) {
				row.appendChild( makeButton(
					'ca-wb-animation-copyembed',
					'animations-copyembed',
					function () { copyText( snippet ); }
				) );
			}
			if ( sourceUrl ) {
				row.appendChild( makeButton(
					'ca-wb-animation-download',
					'animations-downloadsource',
					downloadSource
				) );
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
