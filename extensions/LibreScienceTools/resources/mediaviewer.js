/**
 * Classic-page image viewer.
 *
 * A plain left click on a File:-linked content image opens a native
 * fullscreen viewer instead of the behind-the-scenes description page:
 *
 *  - dark, English-Wikipedia-style chrome: file name (linked to its File:
 *    page), a close cross and, for a gallery, the position and prev/next;
 *  - the caption (including the automatic credit line) below the image;
 *  - the chrome auto-hides after 5 s without mouse movement and reappears on
 *    a mouse move, touch or keyboard focus; Esc leaves fullscreen (native);
 *  - a RIGHT CLICK reveals the authorship card (author / licence / source
 *    from the credit line, plus Licensing and File page links) WITHOUT
 *    calling preventDefault — the browser's native menu (Open image in a new
 *    tab, Save image as, Copy image) stays available, as on Wikimedia;
 *  - a gallery image opens at that image and navigates the gallery with
 *    prev/next or the arrow keys.
 *
 * Native Fullscreen API only (docs/decisions/fullscreen-removed-open-newtab.md):
 * no injected toolbar, no fixed-position layout in normal flow. The viewer
 * element is a fixed layer so a refused fullscreen request degrades to an
 * in-page overlay instead of a broken state.
 *
 * Ctrl/Cmd/Shift/middle click keeps following the File: link.
 */
( function () {
	'use strict';

	var CAPTION_HIDE_MS = 5000;

	var state = null;

	function supportsFullscreen() {
		return !!( document.fullscreenEnabled || document.webkitFullscreenEnabled );
	}

	function fullscreenElement() {
		return document.fullscreenElement || document.webkitFullscreenElement || null;
	}

	function requestFullscreen( element ) {
		var request = element.requestFullscreen || element.webkitRequestFullscreen;
		if ( !request ) {
			return false;
		}
		try {
			var result = request.call( element );
			if ( result && typeof result.catch === 'function' ) {
				// A refused request leaves the fixed-layer viewer visible —
				// the graceful fallback.
				result.catch( function () {} );
			}
			return true;
		} catch ( e ) {
			return false;
		}
	}

	function exitFullscreen() {
		var exit = document.exitFullscreen || document.webkitExitFullscreen;
		if ( exit ) {
			try {
				exit.call( document );
			} catch ( e ) {
				// Already out of fullscreen.
			}
		}
	}

	/** Copy `text`, resolving true on success and false on failure. */
	function copyText( text ) {
		return new Promise( function ( resolve ) {
			var done = function ( ok ) {
				if ( ok ) {
					mw.notify( mw.msg( 'libresciencetools-gadget-copied' ) );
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

	/** The plain-text attribution line of a credit HTML fragment. */
	function creditPlainText( creditHtml ) {
		if ( !creditHtml ) {
			return '';
		}
		return $.trim(
			$( '<div>' ).html( creditHtml ).text().replace( /\s+/g, ' ' )
		);
	}

	/** URL/dbkey comparison form (spaces and underscores collapse). */
	function normalize( value ) {
		var text = String( value || '' );
		try {
			text = decodeURIComponent( text );
		} catch ( e ) {
			// Leave the raw text; a malformed URL simply won't match.
		}
		return text.replace( /_/g, ' ' ).trim().toLowerCase();
	}

	function embeddedFiles() {
		return mw.config.get( 'wbEmbeddedFiles' ) || [];
	}

	/** The wbEmbeddedFiles entry for a File: link, or null. */
	function fileForAnchor( anchor ) {
		var href = anchor.getAttribute( 'href' ) || '';
		var match = href.match( /\/wiki\/(File:[^?#]+)/ )
			|| href.match( /[?&]title=(File:[^&#]+)/ );
		if ( !match ) {
			return null;
		}
		var page = normalize( match[ 1 ] );
		var files = embeddedFiles();
		for ( var i = 0; i < files.length; i++ ) {
			if ( normalize( files[ i ].page ) === page ) {
				return files[ i ];
			}
		}
		return null;
	}

	/** The wbEmbeddedFiles entry whose URL contains `url`, or null. */
	function fileForUrl( url ) {
		var wanted = normalize( url );
		if ( wanted === '' ) {
			return null;
		}
		var files = embeddedFiles();
		for ( var i = 0; i < files.length; i++ ) {
			var name = normalize( files[ i ].name );
			if ( name !== '' && wanted.indexOf( name ) !== -1 ) {
				return files[ i ];
			}
		}
		return null;
	}

	function absoluteUrl( href ) {
		try {
			return new URL( href, document.baseURI ).href;
		} catch ( e ) {
			return href;
		}
	}

	/** The file name from a File: URL, without the namespace prefix. */
	function filenameFromUrl( url ) {
		var match = String( url || '' ).match( /File:([^?#]+)/ );
		if ( !match ) {
			return '';
		}
		try {
			return decodeURIComponent( match[ 1 ] ).replace( /_/g, ' ' );
		} catch ( e ) {
			return match[ 1 ];
		}
	}

	/**
	 * One viewer item. `captionEl` is the gallery caption element (absent for
	 * a figure, whose figcaption is cloned by the caller).
	 */
	function itemFor( anchor, image, captionEl ) {
		var file = fileForAnchor( anchor );
		if ( !file ) {
			file = fileForUrl( image.getAttribute( 'src' ) );
		}
		var pageUrl = absoluteUrl( anchor.getAttribute( 'href' ) || ( file ? mw.util.getUrl( file.page ) : '' ) );
		var mediaUrl = image.getAttribute( 'data-wb-media-url' )
			|| ( file && file.url )
			|| image.currentSrc
			|| image.src;
		return {
			mediaUrl: mediaUrl,
			thumbUrl: image.currentSrc || image.src,
			pageUrl: pageUrl,
			filename: file ? String( file.name ).replace( /_/g, ' ' ) : filenameFromUrl( pageUrl ),
			captionHtml: captionEl ? captionEl.innerHTML : '',
			creditHtml: file ? ( file.credit || '' ) : '',
			attribution: file && file.attribution ? file.attribution : 'required',
			licenseWarning: file
				? ( file.licenseWarning === '1' || file.licenseWarning === true )
				: true,
			alt: image.getAttribute( 'alt' ) || '',
			imageEl: image
		};
	}

	/** A figure's item: the figcaption (credit included) is the caption. */
	function figureItem( anchor, image ) {
		var item = itemFor( anchor, image, null );
		var $caption = $( anchor ).closest( 'figure' ).find( 'figcaption' ).first().clone();
		$caption.find( '.wb-media-tools, .wb-media-details, .wb-media-open, .noprint' ).remove();
		item.captionHtml = $caption.html() || '';
		var $credit = $caption.find( '.wb-image-credit' ).first();
		if ( $credit.length ) {
			item.creditHtml = $credit[ 0 ].outerHTML;
		}
		return item;
	}

	/** Every image of a traditional gallery, in page order. */
	function galleryItems( gallery ) {
		var items = [];
		gallery.querySelectorAll( '.gallerybox' ).forEach( function ( box ) {
			var anchor = box.querySelector( 'a.mw-file-description' ) || box.querySelector( 'a' );
			var image = box.querySelector( 'img' );
			if ( !anchor || !image ) {
				return;
			}
			items.push( itemFor( anchor, image, box.querySelector( '.gallerytext' ) ) );
		} );
		return items;
	}

	function buildViewer() {
		var $root = $( '<div>' )
			.addClass( 'wb-media-viewer' )
			.attr( { role: 'dialog', 'aria-modal': 'true', tabindex: '-1' } );

		var $top = $( '<div>' ).addClass( 'wb-mv-chrome wb-mv-top' );
		var $filename = $( '<a>' ).addClass( 'wb-mv-filename' );
		var $count = $( '<span>' ).addClass( 'wb-mv-count' );
		var $close = $( '<button>' )
			.attr( {
				type: 'button',
				'aria-label': mw.msg( 'libresciencetools-mediaviewer-close' ),
				title: mw.msg( 'libresciencetools-mediaviewer-close' )
			} )
			.addClass( 'wb-mv-btn wb-mv-close' )
			.append( $( '<span>' ).addClass( 'wb-icon wb-icon-close' ).attr( 'aria-hidden', 'true' ) );

		var $stage = $( '<div>' ).addClass( 'wb-mv-stage' );
		var $image = $( '<img>' ).addClass( 'wb-mv-image' ).attr( 'alt', '' );

		var $prev = $( '<button>' ).attr( {
			type: 'button',
			'aria-label': mw.msg( 'libresciencetools-mediaviewer-prev' ),
			title: mw.msg( 'libresciencetools-mediaviewer-prev' )
		} ).addClass( 'wb-mv-btn wb-mv-nav wb-mv-prev' ).text( '‹' );
		var $next = $( '<button>' ).attr( {
			type: 'button',
			'aria-label': mw.msg( 'libresciencetools-mediaviewer-next' ),
			title: mw.msg( 'libresciencetools-mediaviewer-next' )
		} ).addClass( 'wb-mv-btn wb-mv-nav wb-mv-next' ).text( '›' );

		var $caption = $( '<div>' ).addClass( 'wb-mv-chrome wb-mv-caption' );

		var $info = $( '<aside>' ).addClass( 'wb-mv-info' ).attr( {
			role: 'complementary',
			'aria-label': mw.msg( 'libresciencetools-mediaviewer-attribution' )
		} ).prop( 'hidden', true );
		var $infoHead = $( '<div>' ).addClass( 'wb-mv-info-head' )
			.append( $( '<span>' ).text( mw.msg( 'libresciencetools-mediaviewer-attribution' ) ) );
		var $infoClose = $( '<button>' )
			.attr( {
				type: 'button',
				'aria-label': mw.msg( 'libresciencetools-mediaviewer-close' )
			} )
			.addClass( 'wb-mv-btn wb-mv-info-close' )
			.append( $( '<span>' ).addClass( 'wb-icon wb-icon-close' ).attr( 'aria-hidden', 'true' ) );
		var $infoRequirement = $( '<div>' ).addClass( 'wb-mv-info-requirement' );
		var $infoWarning = $( '<div>' ).addClass( 'wb-mv-info-warning' )
			.attr( 'role', 'note' )
			.text( mw.msg( 'libresciencetools-mediaviewer-license-warning' ) );
		var $infoAttributionRow = $( '<div>' ).addClass( 'wb-mv-info-attribution' );
		var $infoCopy = $( '<button>' )
			.attr( {
				type: 'button',
				'aria-label': mw.msg( 'libresciencetools-mediaviewer-copy-attribution' ),
				title: mw.msg( 'libresciencetools-mediaviewer-copy-attribution' )
			} )
			.addClass( 'wb-mv-btn wb-mv-info-copy' )
			.append( $( '<span>' ).addClass( 'wb-icon wb-icon-copy' ).attr( 'aria-hidden', 'true' ) );
		$infoAttributionRow.append(
			$( '<span>' ).addClass( 'wb-mv-info-attribution-label' )
				.text( mw.msg( 'libresciencetools-mediaviewer-attribution' ) ),
			$infoCopy
		);
		var $infoCredit = $( '<div>' ).addClass( 'wb-mv-info-credit' );
		var $licensing = $( '<a>' ).addClass( 'wb-mv-info-link' )
			.text( mw.msg( 'libresciencetools-mediaviewer-licensing' ) );
		var $filepage = $( '<a>' ).addClass( 'wb-mv-info-link' )
			.text( mw.msg( 'libresciencetools-mediaviewer-filepage' ) );

		$top.append( $filename, $count, $close );
		$stage.append( $image );
		$infoHead.append( $infoClose );
		$info.append(
			$infoHead,
			$infoRequirement,
			$infoWarning,
			$infoAttributionRow,
			$infoCredit,
			$( '<div>' ).addClass( 'wb-mv-info-links' ).append( $licensing, $filepage )
		);
		$root.append( $top, $stage, $prev, $next, $caption, $info );

		return {
			$root: $root,
			$filename: $filename,
			$count: $count,
			$image: $image,
			$caption: $caption,
			$prev: $prev,
			$next: $next,
			$info: $info,
			$infoRequirement: $infoRequirement,
			$infoWarning: $infoWarning,
			$infoCredit: $infoCredit,
			$infoCopy: $infoCopy,
			$licensing: $licensing,
			$filepage: $filepage,
			$close: $close,
			$infoClose: $infoClose
		};
	}

	function render() {
		var item = state.items[ state.index ];
		var ui = state.ui;
		ui.$image.attr( { src: item.mediaUrl, alt: item.alt } );
		ui.$filename.attr( 'href', item.pageUrl ).text( item.filename );
		ui.$count
			.text( ( state.index + 1 ) + ' / ' + state.items.length )
			.toggle( state.items.length > 1 );
		ui.$prev.toggle( state.items.length > 1 );
		ui.$next.toggle( state.items.length > 1 );

		ui.$caption.empty();
		if ( item.captionHtml ) {
			ui.$caption.append( $( '<div>' ).addClass( 'wb-mv-caption-text' ).html( item.captionHtml ) );
		}
		// A figure's caption already carries the credit line; a gallery's
		// caption does not, so append the map credit there.
		if ( item.creditHtml && item.captionHtml.indexOf( 'wb-image-credit' ) === -1 ) {
			ui.$caption.append( $( '<div>' ).addClass( 'wb-mv-credit' ).html( item.creditHtml ) );
		}
		ui.$caption.toggle( !!item.captionHtml || !!item.creditHtml );

		ui.$infoRequirement
			.text( mw.msg(
				item.attribution === 'optional'
					? 'libresciencetools-mediaviewer-attribution-optional'
					: 'libresciencetools-mediaviewer-attribution-required'
			) )
			.toggleClass( 'wb-mv-info-requirement-required', item.attribution !== 'optional' );
		ui.$infoWarning.toggle( !!item.licenseWarning );
		var plainAttribution = creditPlainText( item.creditHtml );
		ui.$infoCopy.prop( 'disabled', plainAttribution === '' );
		ui.$infoCredit.html( item.creditHtml );
		ui.$licensing.attr( 'href', item.pageUrl + '#Licensing' );
		ui.$filepage.attr( 'href', item.pageUrl );
		hideInfo();
		bumpChrome();
	}

	function go( step ) {
		if ( !state || state.items.length < 2 ) {
			return;
		}
		var total = state.items.length;
		state.index = ( state.index + step + total ) % total;
		render();
	}

	function showInfo() {
		if ( !state ) {
			return;
		}
		state.ui.$info.prop( 'hidden', false );
		state.infoOpen = true;
	}

	function hideInfo() {
		if ( state ) {
			state.ui.$info.prop( 'hidden', true );
			state.infoOpen = false;
		}
	}

	function bumpChrome() {
		if ( !state ) {
			return;
		}
		state.ui.$root.removeClass( 'wb-mv-chrome-hidden' );
		window.clearTimeout( state.chromeTimer );
		state.chromeTimer = window.setTimeout( function () {
			if ( state ) {
				state.ui.$root.addClass( 'wb-mv-chrome-hidden' );
			}
		}, CAPTION_HIDE_MS );
	}

	function cleanup() {
		if ( !state ) {
			return;
		}
		var old = state;
		state = null;
		window.clearTimeout( old.chromeTimer );
		$( document )
			.off( 'keydown.wbMediaViewer', old.onKey )
			.off( 'fullscreenchange.wbMediaViewer webkitfullscreenchange.wbMediaViewer', old.onFullscreenChange );
		old.ui.$root.remove();
		if ( old.restoreFocus && old.restoreFocus.focus ) {
			try {
				old.restoreFocus.focus();
			} catch ( e ) {
				// The focused element went away with the viewer.
			}
		}
	}

	function onKey( event ) {
		if ( !state ) {
			return;
		}
		if ( event.key === 'ArrowRight' ) {
			event.preventDefault();
			go( 1 );
		} else if ( event.key === 'ArrowLeft' ) {
			event.preventDefault();
			go( -1 );
		} else if ( event.key === 'Escape' ) {
			// In fullscreen the browser handles Esc; this covers the fixed
			// fallback layer when fullscreen was refused.
			cleanup();
		}
	}

	function onFullscreenChange() {
		if ( state && fullscreenElement() !== state.ui.$root[ 0 ] ) {
			cleanup();
		}
	}

	function openViewer( anchor, image ) {
		if ( state || !supportsFullscreen() ) {
			return false;
		}

		var gallery = anchor.closest( '.gallery' );
		var items = gallery ? galleryItems( gallery ) : [];
		var index = 0;
		if ( items.length ) {
			for ( var i = 0; i < items.length; i++ ) {
				if ( items[ i ].imageEl === image ) {
					index = i;
					break;
				}
			}
		} else {
			items = [ figureItem( anchor, image ) ];
		}

		var ui = buildViewer();
		state = {
			ui: ui,
			items: items,
			index: index,
			infoOpen: false,
			chromeTimer: null,
			restoreFocus: document.activeElement,
			onKey: onKey,
			onFullscreenChange: onFullscreenChange
		};

		ui.$close.on( 'click', function () {
			cleanup();
		} );
		ui.$infoClose.on( 'click', hideInfo );
		ui.$infoCopy.on( 'click', function ( e ) {
			e.preventDefault();
			var item = state && state.items[ state.index ];
			var text = item ? creditPlainText( item.creditHtml ) : '';
			if ( text !== '' ) {
				copyText( text );
			}
		} );
		ui.$prev.on( 'click', function () {
			go( -1 );
		} );
		ui.$next.on( 'click', function () {
			go( 1 );
		} );
		ui.$image.on( 'error', function () {
			var item = state && state.items[ state.index ];
			if ( item && item.thumbUrl && this.getAttribute( 'src' ) !== item.thumbUrl ) {
				this.setAttribute( 'src', item.thumbUrl );
			}
		} );

		// Auto-hide chrome; any pointer/keyboard activity brings it back.
		ui.$root.on( 'mousemove touchstart focusin', bumpChrome );
		// Right click: reveal the attribution card but NEVER preventDefault —
		// the browser's native image menu must stay available.
		ui.$root.on( 'contextmenu', showInfo );

		$( document )
			.on( 'keydown.wbMediaViewer', onKey )
			.on( 'fullscreenchange.wbMediaViewer webkitfullscreenchange.wbMediaViewer', onFullscreenChange );

		$( document.body ).append( ui.$root );
		render();
		ui.$root[ 0 ].focus();

		if ( !requestFullscreen( ui.$root[ 0 ] ) ) {
			cleanup();
			return false;
		}
		return true;
	}

	function onClick( event ) {
		if ( event.which !== 1 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) {
			return;
		}
		var anchor = event.currentTarget;
		if ( $( anchor ).closest( '.wb-infobox, .wb-image-gallery' ).length ) {
			return;
		}
		if ( !supportsFullscreen() ) {
			return;
		}
		var image = anchor.querySelector( 'img' );
		if ( !image ) {
			return;
		}
		if ( openViewer( anchor, image ) ) {
			event.preventDefault();
		}
	}

	function init() {
		if ( mw.config.get( 'wgAction' ) !== 'view' ) {
			return;
		}
		$( document ).on( 'click', '#mw-content-text a.mw-file-description', onClick );
		$( '#mw-content-text a.mw-file-description' ).each( function () {
			if ( !this.getAttribute( 'title' ) ) {
				this.setAttribute( 'title', mw.msg( 'libresciencetools-media-fullscreen-hint' ) );
			}
			$( this ).addClass( 'wb-media-zoom' );
		} );
	}

	mw.loader.using( [ 'mediawiki.util', 'ext.libreScienceTools.contentlayout' ] ).then( function () {
		$( init );
	} );
}() );
