/**
 * File: page toolbar — "Copy internal embed code" (`[[File:xxx]]`) and
 * "Copy direct link" (the media URL, e.g. /images/1/1b/Atom.png) buttons
 * rendered INLINE to the right of the file-name title.
 *
 * The server resolves the file name + media URL (Hooks::onBeforePageDisplay,
 * NS_FILE branch) into wbFileName / wbFileUrl, so the module needs no API
 * roundtrip. Interactive SVGs (wbFileIsInteractiveSvg, detected from the
 * hotspot labels in the SVG source) copy `{{#interactive-svg:Name.svg}}`
 * instead of the plain `[[File:Name.svg]]` embed.
 *
 * The same module completes a Special:Upload submission whose destination is
 * this File: page (BeforePageRedirect appends the hand-off params):
 *  - ?wbuploadcopy=1 — the "Copy internal embed code" checkbox was ticked on
 *    the upload form: copy `[[File:xxx]]` here, where the FINAL file name is
 *    known (the submit-time field may be empty/un-normalized);
 *  - ?wbanother=1 — the "Submit and upload another image from same author"
 *    button was used: this page is the DESTINATION TAB. Send the opener
 *    (the tab that still holds the upload form) back to a fresh form with
 *    the license/author/license-info fields preserved (they ride
 *    wblicense/wbauthor/wblicenseinfo), and render an explicit same-author
 *    hand-off link for when the opener is gone.
 * Both params are one-shot and stripped from the URL afterwards.
 *
 * BROWSER CLIPBOARD LIMIT: a page-load clipboard write is not allowed without
 * a user gesture — Firefox rejects it outright ("lack of user activation")
 * and Chromium only auto-grants it to a focused tab (so the "upload another"
 * NEW-TAB destination is blocked too). The auto-copy is therefore
 * best-effort; when it fails (or is not permitted) a persistent one-click
 * "copy" notice is rendered instead, so the code is always one gesture away.
 */
( function () {
	'use strict';

	/** Copy `text`, resolving true on success and false on failure. */
	function copyText( text ) {
		return new Promise( function ( resolve ) {
			var done = function ( ok ) {
				if ( ok ) {
					mw.notify( mw.msg( 'embeddablecontent-gadget-copied' ) );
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

	function makeButton( id, messageKey, hintKey, handler ) {
		return $( '<button>' )
			.attr( 'id', id )
			.attr( 'type', 'button' )
			.addClass( 'wb-embed-toolbar-btn' )
			.attr( 'title', hintKey ? mw.msg( hintKey ) : '' )
			.text( mw.msg( messageKey ) )
			.on( 'click', handler );
	}

	/** A link styled like the toolbar buttons (opens the media in a new tab). */
	function makeOpenLink( id, href ) {
		return $( '<a>' )
			.attr( 'id', id )
			.attr( 'href', href )
			.attr( 'target', '_blank' )
			.attr( 'rel', 'noopener' )
			.addClass( 'wb-embed-toolbar-btn' )
			.attr( 'title', mw.msg( 'embeddablecontent-file-open-newtab' ) )
			.text( mw.msg( 'embeddablecontent-file-open-newtab' ) );
	}

	/**
	 * Persistent fallback shown when the automatic clipboard write is blocked:
	 * the snippet plus a copy button that works on the user's click.
	 */
	function showCopyNotice( snippet ) {
		if ( $( '#wb-uploadcopy-notice' ).length > 0 ) {
			return;
		}
		var $notice = $( '<div>' )
			.attr( 'id', 'wb-uploadcopy-notice' )
			.addClass( 'wb-uploadcopy-notice' )
			.append( $( '<p>' ).text( mw.msg( 'embeddablecontent-upload-copyembed-notice' ) ) )
			.append( $( '<code>' ).text( snippet ) )
			.append( ' ' )
			.append( makeButton(
				'wb-uploadcopy-copy',
				'embeddablecontent-file-copyembed',
				null,
				function () { copyText( snippet ); }
			) );
		$( '#mw-content-text' ).first().prepend( $notice );
	}

	/**
	 * "Delete all previous versions" (users with the delete right).
	 *
	 * Core renders one delete link per archived revision; this tool deletes
	 * every older revision through action=delete&oldimage=<archivename> and
	 * keeps the current one. Irreversible from the interface (an admin can
	 * still undelete), so it always goes through a destructive confirmation.
	 */
	function wireDeleteAllVersions( name ) {
		if ( !mw.config.get( 'wbFileCanDeleteVersions' ) ) {
			return;
		}

		var api = new mw.Api();
		var title = 'File:' + name;

		function collect( cont ) {
			var params = {
				action: 'query',
				prop: 'imageinfo',
				iiprop: 'timestamp|archivename',
				iilimit: 'max',
				titles: title
			};
			if ( cont ) {
				params.iicontinue = cont;
			}
			return api.get( params ).then( function ( data ) {
				var pages = ( data.query && data.query.pages ) || {};
				var rows = [];
				Object.keys( pages ).forEach( function ( key ) {
					( pages[ key ].imageinfo || [] ).forEach( function ( row ) {
						if ( row.archivename ) {
							rows.push( row );
						}
					} );
				} );
				var next = data.continue && data.continue.iicontinue;
				if ( next ) {
					return collect( next ).then( function ( more ) {
						return rows.concat( more );
					} );
				}
				return rows;
			} );
		}

		function deleteRows( rows ) {
			var total = rows.length;
			var failed = 0;
			var index = 0;

			function finish() {
				if ( failed ) {
					mw.notify(
						mw.msg( 'embeddablecontent-file-deleteversions-failed', failed, total - failed ),
						{ type: 'error' }
					);
				} else {
					mw.notify( mw.msg( 'embeddablecontent-file-deleteversions-done' ) );
				}
				window.setTimeout( function () {
					window.location.reload();
				}, 800 );
			}

			function next() {
				if ( index >= total ) {
					finish();
					return;
				}
				var row = rows[ index ];
				mw.notify(
					mw.msg( 'embeddablecontent-file-deleteversions-progress', index + 1, total ),
					{ tag: 'wb-file-deleteversions' }
				);
				api.postWithToken( 'csrf', {
					action: 'delete',
					title: title,
					oldimage: row.archivename,
					reason: mw.msg( 'embeddablecontent-file-deleteversions-reason' )
				} ).then( function () {
					index++;
					next();
				}, function () {
					failed++;
					index++;
					next();
				} );
			}

			next();
		}

		function confirmDelete( rows ) {
			mw.loader.using( 'oojs-ui-windows' ).then( function () {
				var manager = new OO.ui.WindowManager();
				var dialog = new OO.ui.MessageDialog();
				$( document.body ).append( manager.$element );
				manager.addWindows( [ dialog ] );
				manager.openWindow( dialog, {
					title: mw.msg( 'embeddablecontent-file-deleteversions-confirm-title' ),
					message: mw.msg( 'embeddablecontent-file-deleteversions-confirm', rows.length ),
					actions: [
						{
							action: 'accept',
							label: mw.msg( 'embeddablecontent-file-deleteversions-confirm-action' ),
							flags: [ 'primary', 'destructive' ]
						},
						{
							action: 'reject',
							label: mw.msg( 'embeddablecontent-file-deleteversions-cancel' ),
							flags: [ 'safe' ]
						}
					]
				} ).closed.then( function ( data ) {
					manager.clearWindows();
					$( manager.$element ).remove();
					if ( data && data.action === 'accept' ) {
						deleteRows( rows );
					}
				} );
			} );
		}

		collect().then( function ( rows ) {
			if ( !rows.length || $( '#wb-file-deleteversions' ).length ) {
				return;
			}
			var $box = $( '.mw-imagepage-upload-links' ).first();
			if ( !$box.length ) {
				return;
			}
			var $button = $( '<button>' )
				.attr( { id: 'wb-file-deleteversions', type: 'button' } )
				.addClass( 'mw-ui-button mw-ui-quiet wb-file-deleteversions' )
				.attr( 'title', mw.msg( 'embeddablecontent-file-deleteversions-hint' ) )
				.text( mw.msg( 'embeddablecontent-file-deleteversions' ) )
				.on( 'click', function () {
					confirmDelete( rows );
				} );

			// To the LEFT of "Upload a new version of this file" (the core
			// link lives in a <p> inside the upload-links block).
			var $reupload = $( '#mw-imagepage-reupload-link' );
			if ( $reupload.length ) {
				$reupload.before( $button ).before( ' ' );
			} else {
				$box.prepend( $button, ' ' );
			}
		} ).catch( function ( error ) {
			mw.log.warn( 'wb-file-deleteversions: ' + error );
		} );
	}

	mw.loader.using( [
		'mediawiki.notification',
		'mediawiki.util',
		'ext.embeddableContent.toolbar'
	] ).then( function () {
		var name = mw.config.get( 'wbFileName' );
		var url = mw.config.get( 'wbFileUrl' );
		if ( !name || $( '#firstHeading' ).length === 0 ) {
			return;
		}
		var interactive = !!mw.config.get( 'wbFileIsInteractiveSvg' );
		var snippet = interactive
			? '{{#interactive-svg:' + name + '}}'
			: '[[File:' + name + ']]';
		var copyEmbedHint = interactive
			? 'embeddablecontent-file-copyembed-interactive-hint'
			: 'embeddablecontent-file-copyembed-hint';

		// The File page's action toolbar, inline to the right of the title
		// (created once). The update button (resources/updatebutton.js)
		// joins this SAME row — it used to create its own block row below
		// the title. The ranks keep the canonical order (update → open →
		// copy embed → copy link → upload another).
		if ( $( '#ca-wb-file-copyembed' ).length === 0 ) {
			var $toolbar = $( '<span class="wb-file-toolbar"></span>' );
			var extractedUrl = mw.config.get( 'wbExtractedTextUrl' );
			if ( extractedUrl ) {
				$toolbar.append(
					$( '<a>' )
						.attr( {
							id: 'ca-wb-file-extractedtext',
							href: extractedUrl,
							target: '_blank',
							rel: 'noopener'
						} )
						.addClass( 'wb-embed-toolbar-btn' )
						.attr( 'data-wb-order', 38 )
						.text( mw.msg( 'embeddablecontent-file-extractedtext' ) )
				);
			}
			if ( url ) {
				$toolbar.append( makeOpenLink( 'ca-wb-file-open', url )
					.attr( 'data-wb-order', 39 ) );
			}
			$toolbar.append( makeButton(
				'ca-wb-file-copyembed',
				'embeddablecontent-file-copyembed',
				copyEmbedHint,
				function () { copyText( snippet ); }
			).attr( 'data-wb-order', 40 ) );
			if ( url ) {
				$toolbar.append( makeButton(
					'ca-wb-file-copylink',
					'embeddablecontent-file-copylink',
					'embeddablecontent-file-copylink-hint',
					function () { copyText( url ); }
				).attr( 'data-wb-order', 41 ) );
			}
			$( '#firstHeading' ).append( $toolbar );
			mw.hook( 'embeddableContent.fileToolbarReady' ).fire( $toolbar );
		}

		// Admins: bulk-delete every older revision (keeps the current one).
		wireDeleteAllVersions( name );

		// PDFs: embed the browser's native viewer (no third-party PDF
		// library; same same-origin iframe mechanism as Special:SourceFile).
		// The fullscreen control was removed — the browser viewer has its own,
		// and the wrapper caused layout regressions. The toolbar above carries
		// the "Open in a new tab" link.
		if ( url && mw.config.get( 'wbFileMime' ) === 'application/pdf'
			&& $( '.wb-pdf-viewer' ).length === 0
		) {
			var $viewer = $( '<div class="wb-pdf-viewer"></div>' )
				.append( $( '<iframe>' ).attr( {
					src: url,
					title: name,
					loading: 'lazy'
				} ) );
			$( '#mw-content-text' ).first().prepend( $viewer );
		}

		// Upload hand-off (one-shot params appended by BeforePageRedirect).
		var params = new URLSearchParams( window.location.search );

		/** The prefilled Special:Upload query for the next same-author file. */
		function handoffQuery() {
			var query = {};
			[ [ 'wblicense', 'wpLicense' ], [ 'wbauthor', 'wpUploadAuthor' ],
				// Author/source mode + the entity/plain-text variants.
				[ 'wbauthorisentity', 'wpUploadAuthorIsEntity' ],
				[ 'wbauthorentity', 'wpUploadAuthorEntity' ],
				[ 'wbsourceistext', 'wpUploadSourceIsText' ],
				[ 'wbsource', 'wpUploadSource' ],
				[ 'wbsourcetext', 'wpUploadSourceText' ],
				[ 'wblicenseinfo', 'wpUploadLicenseInfo' ],
				// Remember the source radio (File | Url) the user picked.
				[ 'wbsourcetype', 'wbsourcetype' ] ]
				.forEach( function ( pair ) {
					var value = params.get( pair[ 0 ] );
					if ( value ) {
						query[ pair[ 1 ] ] = value;
					}
				} );
			return query;
		}

		if ( params.get( 'wbuploadcopy' ) === '1' ) {
			// Best-effort automatic copy; a blocked write falls back to a
			// visible one-click notice (no gesture on a fresh page load).
			copyText( snippet ).then( function ( ok ) {
				if ( !ok ) {
					showCopyNotice( snippet );
				}
			} );
		}
		if ( params.get( 'wbanother' ) === '1' ) {
			// The destination tab's opener is the tab that held the upload
			// form. Send it back to a fresh, prefilled form so it is ready
			// for the next image.
			if ( window.opener && !window.opener.closed ) {
				try {
					window.opener.location.href = mw.util.getUrl( 'Special:Upload', handoffQuery() );
				} catch ( e ) {
					// Cross-origin opener (never on this instance) — ignore.
				}
			}
			// Fallback for a directly-opened / reopened File: page: make the
			// same-author hand-off an explicit, clickable link.
			var $anotherToolbar = $( '.wb-file-toolbar' ).first();
			if ( $anotherToolbar.length ) {
				$anotherToolbar.append(
					$( '<a>' )
						.attr( {
							href: mw.util.getUrl( 'Special:Upload', handoffQuery() ),
							target: '_blank',
							rel: 'noopener'
						} )
						.addClass( 'wb-embed-toolbar-btn' )
						.attr( 'data-wb-order', 45 )
						.text( mw.msg( 'embeddablecontent-upload-another-next' ) )
				);
			}
		}
		if ( params.get( 'wbuploadcopy' ) === '1' || params.get( 'wbanother' ) === '1' ) {
			[ 'wbuploadcopy', 'wbanother', 'wblicense', 'wbauthor',
				'wbauthorisentity', 'wbauthorentity', 'wbsourceistext',
				'wbsource', 'wbsourcetext', 'wblicenseinfo', 'wbsourcetype' ]
				.forEach( function ( key ) { params.delete( key ); } );
			var clean = window.location.pathname + ( params.toString() ? '?' + params.toString() : '' );
			window.history.replaceState( null, '', clean );
		}
	} );
}() );
