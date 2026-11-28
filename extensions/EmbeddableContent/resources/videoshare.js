/**
 * Media player share control.
 *
 * TimedMediaHandler's video.js player shows an "end card" at the end of a
 * video (and when paused/idle) with "Link to this media" and "Embed this
 * media in your website". This module suppresses that overlay (CSS) and puts
 * the same two actions behind a share icon in the player's control bar:
 *
 *  - hide `.vjs-mw-endcard` for video AND audio embeds;
 *  - add a share button to the control bar (before the fullscreen toggle),
 *    skipped on players narrower than 200 px (TMH's tiny audio breakpoint);
 *  - open an OOUI dialog with the File: page link (copy + native share where
 *    available) and the iframe embed code (File page + `?embedplayer=true`).
 *
 * Hooks `mw.hook( 'tmh.player.loaded' )` — the hook TMH fires with the
 * video.js player — so both the inline and the dialog player are covered.
 * No TMH fork, no patched endpoint.
 */
( function () {
	'use strict';

	var DIALOG_TITLE = 'embeddablecontent-videoshare-title';

	var windowManager = null;
	var dialog = null;

	/** Copy `text`, notifying on success or failure. */
	function copyText( text ) {
		return new Promise( function ( resolve ) {
			var done = function ( ok ) {
				mw.notify( mw.msg( ok
					? 'embeddablecontent-videoshare-copied'
					: 'embeddablecontent-videoshare-copy-failed'
				), ok ? {} : { type: 'error' } );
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
		var area = document.createElement( 'textarea' );
		area.value = text;
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild( area );
		area.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		} finally {
			document.body.removeChild( area );
		}
		return ok;
	}

	/** The player's File: title (a mw.Title), or null. */
	function mediaTitle( player ) {
		var options = player.options ? player.options() : {};
		if ( options.mwTitle && typeof options.mwTitle.getUrl === 'function' ) {
			return options.mwTitle;
		}
		var element = player.el && player.el();
		var media = element && element.querySelector( 'video, audio' );
		if ( !media ) {
			return null;
		}
		var resource = media.getAttribute( 'resource' ) || '';
		var match = resource.match( /\/wiki\/(.+)$/ );
		if ( match ) {
			try {
				return mw.Title.newFromText( decodeURIComponent( match[ 1 ] ) );
			} catch ( e ) {
				// Fall through to the data attribute.
			}
		}
		var name = media.getAttribute( 'data-mwtitle' ) || $( media ).data( 'mwtitle' );
		return name ? mw.Title.makeTitle( 6, name ) : null;
	}

	function absoluteUrl( url ) {
		try {
			return new URL( url, document.baseURI ).href;
		} catch ( e ) {
			return url;
		}
	}

	/** The embed size: video dimensions, else the rendered player, else 300×54. */
	function embedDimensions( player ) {
		var element = player.el();
		var video = element.querySelector( 'video' );
		var width = 0;
		var height = 0;
		if ( typeof player.videoWidth === 'function' ) {
			width = player.videoWidth();
			height = player.videoHeight();
		}
		if ( ( !width || !height ) && video ) {
			width = parseInt( video.getAttribute( 'width' ), 10 ) || 0;
			height = parseInt( video.getAttribute( 'height' ), 10 ) || 0;
		}
		if ( !width || !height ) {
			width = element.clientWidth || 300;
			height = video ? Math.round( width * 9 / 16 ) : 54;
		}
		return { width: Math.round( width ), height: Math.round( height ) };
	}

	function embedSnippet( pageUrl, dimensions ) {
		var url = new URL( pageUrl );
		url.searchParams.set( 'embedplayer', 'true' );
		return '<iframe width="' + dimensions.width + '" height="' + dimensions.height
			+ '" frameborder="0" loading="lazy"'
			+ ' allow="autoplay; fullscreen; picture-in-picture; clipboard-write; web-share"'
			+ ' allowfullscreen src="' + url.href + '" />';
	}

	function buildBody( pageUrl, filename, dimensions ) {
		var $body = $( '<div>' ).addClass( 'wb-videoshare' );
		var embed = embedSnippet( pageUrl, dimensions );

		var $linkSection = $( '<section>' ).addClass( 'wb-videoshare-section' );
		$linkSection.append(
			$( '<h3>' ).text( mw.msg( 'embeddablecontent-videoshare-link' ) )
		);
		var $linkRow = $( '<div>' ).addClass( 'wb-videoshare-row' );
		var $linkInput = $( '<input>' )
			.addClass( 'wb-videoshare-input' )
			.attr( { type: 'text', readonly: 'readonly', value: pageUrl } );
		var $linkCopy = $( '<button>' )
			.attr( { type: 'button' } )
			.addClass( 'wb-videoshare-btn' )
			.text( mw.msg( 'embeddablecontent-videoshare-copy' ) )
			.on( 'click', function () {
				copyText( pageUrl );
			} );
		$linkRow.append( $linkInput, $linkCopy );
		if ( typeof navigator.share === 'function' ) {
			var $share = $( '<button>' )
				.attr( { type: 'button' } )
				.addClass( 'wb-videoshare-btn' )
				.text( mw.msg( 'embeddablecontent-videoshare-share' ) )
				.on( 'click', function () {
					navigator.share( { url: pageUrl, title: filename } ).catch( function () {} );
				} );
			$linkRow.append( $share );
		}
		$linkSection.append( $linkRow );

		var $embedSection = $( '<section>' ).addClass( 'wb-videoshare-section' );
		$embedSection.append(
			$( '<h3>' ).text( mw.msg( 'embeddablecontent-videoshare-embed' ) )
		);
		var $embedArea = $( '<textarea>' )
			.addClass( 'wb-videoshare-embed' )
			.attr( { readonly: 'readonly', rows: 3 } )
			.text( embed );
		var $embedCopy = $( '<button>' )
			.attr( { type: 'button' } )
			.addClass( 'wb-videoshare-btn' )
			.text( mw.msg( 'embeddablecontent-videoshare-copy' ) )
			.on( 'click', function () {
				copyText( embed );
			} );
		$embedSection.append( $embedArea, $embedCopy );

		return $body.append( $linkSection, $embedSection );
	}

	function getWindowManager() {
		if ( !windowManager ) {
			windowManager = new OO.ui.WindowManager();
			$( document.body ).append( windowManager.$element );
		}
		return windowManager;
	}

	function openDialog( player ) {
		var title = mediaTitle( player );
		if ( !title ) {
			return;
		}
		var pageUrl = absoluteUrl( title.getUrl() );
		var dimensions = embedDimensions( player );

		if ( !dialog ) {
			dialog = new OO.ui.MessageDialog( {
				classes: [ 'wb-videoshare-dialog' ],
				size: 'medium'
			} );
			getWindowManager().addWindows( [ dialog ] );
		}
		getWindowManager().openWindow( dialog, {
			title: mw.msg( DIALOG_TITLE ),
			message: buildBody( pageUrl, title.getMainText(), dimensions ),
			actions: [ {
				action: 'close',
				label: mw.msg( 'embeddablecontent-videoshare-close' ),
				flags: [ 'safe', 'primary' ]
			} ]
		} );
	}

	/** Add the share control to one video.js player (idempotent). */
	function initPlayer( player ) {
		if ( !player || !player.el ) {
			return;
		}
		var element = player.el();
		if ( !element || element.querySelector( '.wb-video-share-btn' ) ) {
			return;
		}
		var bar = element.querySelector( '.vjs-control-bar' );
		if ( !bar ) {
			return;
		}
		// TMH's control bar drops controls below the tiny breakpoint; an
		// inline audio player narrower than 200 px would clip the icon.
		if ( element.clientWidth && element.clientWidth < 200 ) {
			return;
		}
		var label = mw.msg( 'embeddablecontent-videoshare-hint' );
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'vjs-control vjs-button wb-video-share-btn';
		button.title = label;
		button.setAttribute( 'aria-label', label );
		var icon = document.createElement( 'span' );
		icon.className = 'wb-icon wb-icon-share';
		icon.setAttribute( 'aria-hidden', 'true' );
		button.appendChild( icon );
		button.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			event.stopPropagation();
			openDialog( player );
		} );
		var fullscreen = bar.querySelector( '.vjs-fullscreen-control' );
		bar.insertBefore( button, fullscreen || null );
	}

	function initExistingPlayers() {
		if ( !window.videojs || typeof window.videojs.getPlayers !== 'function' ) {
			return;
		}
		var players = window.videojs.getPlayers();
		Object.keys( players ).forEach( function ( id ) {
			initPlayer( players[ id ] );
		} );
	}

	mw.loader.using( [ 'mediawiki.notification', 'mediawiki.util', 'oojs-ui' ] ).then( function () {
		mw.hook( 'tmh.player.loaded' ).add( initPlayer );
		// The iframe (`?embedplayer=true`) and dialog players initialize
		// asynchronously; catch any that were ready before the hook existed.
		$( initExistingPlayers );
		window.setTimeout( initExistingPlayers, 1500 );
	} );
}() );
