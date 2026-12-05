/**
 * Content-page media affordances.
 *
 * The server resolves every file used by the page (ParserOutput::getImages())
 * into wbEmbeddedFiles — { name, url, page, credit, tableCredit } — and loads
 * this module from Hooks::onParserAfterTidy. The module:
 *   - records the raw media URL on every content image (`data-wb-media-url`,
 *     read by the fullscreen viewer in resources/mediaviewer.js);
 *   - adds the automatic credit for captionless embeds and galleries;
 *   - for a WIKITABLE, moves the credits out of the cells into ONE paragraph
 *     below the table (Image: file · author · source · licence). A credit
 *     line in an 80 px cell otherwise widens the table far beyond the content
 *     column and misaligns every row;
 *   - keeps the small noprint "Open in a new tab" / "File page" links for
 *     AUDIO, VIDEO and PDF, which have no viewer. Content images no longer
 *     get visible text links: their File: page and raw media are in the
 *     viewer's right-click attribution card.
 *
 * Skipped: infobox galleries (.wb-image-gallery) and anything inside
 * .wb-infobox — a compact data summary, not a content figure.
 */
( function () {
	'use strict';

	/** URL/DBkey → comparable form (spaces and underscores collapse). */
	function normalize( value ) {
		var text = String( value || '' );
		try {
			text = decodeURIComponent( text );
		} catch ( e ) {
			// Leave the raw text; a malformed URL simply won't match.
		}
		return text.replace( /_/g, ' ' ).toLowerCase();
	}

	/** The wbEmbeddedFiles entry whose name occurs in `url`, or null. */
	function fileForUrl( url, files ) {
		var normalized = normalize( url );
		if ( normalized === '' ) {
			return null;
		}
		// Longest name first: a short name that is a prefix of another must
		// not win.
		for ( var i = 0; i < files.length; i++ ) {
			var name = normalize( files[ i ].name );
			if ( name !== '' && normalized.indexOf( name ) !== -1 ) {
				return files[ i ];
			}
		}
		return null;
	}

	function openLink( file ) {
		return $( '<a>' )
			.attr( {
				href: file.url,
				target: '_blank',
				rel: 'noopener'
			} )
			.addClass( 'wb-media-open-link' )
			.attr( 'title', mw.msg( 'embeddablecontent-file-open-newtab' ) )
			.text( mw.msg( 'embeddablecontent-file-open-newtab' ) );
	}

	function openSpan( file ) {
		if ( file.internal === '1' && mw.user.isAnon() ) {
			return null;
		}
		return $( '<span>' )
			.addClass( 'wb-media-open noprint' )
			.append( ' · ' )
			.append( openLink( file ) );
	}

	function creditSpan( file ) {
		if ( !file.credit ) {
			return null;
		}
		return $( '<span>' )
			.addClass( 'wb-image-credit wb-image-credit-inline' )
			.attr( 'data-wb-file', file.name )
			.html( file.credit );
	}

	function detailsSpan( file ) {
		if ( !file.page ) {
			return null;
		}
		if ( file.internal === '1' && mw.user.isAnon() ) {
			return null;
		}
		return $( '<span>' )
			.addClass( 'wb-media-details noprint' )
			.append( ' · ' )
			.append(
				$( '<a>' )
					.attr( {
						href: mw.util.getUrl( file.page ),
						title: mw.msg( 'embeddablecontent-file-details-hint' )
					} )
					.addClass( 'wb-media-details-link' )
					.text( mw.msg( 'embeddablecontent-file-details' ) )
			);
	}

	function isNoCredit( element ) {
		if ( !element ) {
			return false;
		}
		if ( element.classList && element.classList.contains( 'noCredit' ) ) {
			return true;
		}
		return $( element ).closest( '.wb-no-credit' ).length > 0;
	}

	/** Ensure the credit (and, for audio/video/PDF, the open links) is added
	 * once per captionless embed. Images get the credit only — the viewer's
	 * right-click card carries the File: page and raw-media actions. */
	function placeAfter( $target, file, noCredit ) {
		if ( $target.next( '.wb-media-tools' ).length ) {
			return;
		}
		var isImage = $target.is( 'img' );
		var $tools = $( '<span>' ).addClass( 'wb-media-tools' );
		if ( !noCredit ) {
			var $credit = creditSpan( file );
			if ( $credit ) {
				$tools.append( $credit );
			}
		}
		if ( !isImage ) {
			var $open = openSpan( file );
			if ( $open ) {
				$tools.append( $open );
			}
			var $details = detailsSpan( file );
			if ( $details ) {
				$tools.append( $details );
			}
		}
		if ( $tools.children().length ) {
			$target.after( $tools );
		}
	}

	/**
	 * Record the file marker on a figure's credit (used by the wikitable
	 * relocation) and add the credit when the server did not. Content images
	 * get no visible open/File-page links: the fullscreen viewer exposes them
	 * on right click (resources/mediaviewer.js).
	 */
	function placeInCaption( $caption, file, noCredit ) {
		var $existingCredit = $caption.find( '.wb-image-credit' ).first();
		if ( $existingCredit.length ) {
			if ( !$existingCredit.attr( 'data-wb-file' ) ) {
				$existingCredit.attr( 'data-wb-file', file.name );
			}
			return;
		}
		if ( noCredit ) {
			return;
		}
		var $credit = creditSpan( file );
		if ( $credit ) {
			$caption.append( $credit );
		}
	}

	function inExcludedContainer( element ) {
		return $( element ).closest( '.wb-infobox, .wb-image-gallery, .gallery' ).length > 0;
	}

	/**
	 * Collapse a credit block behind a text button. The credits are hidden
	 * by default (a table/gallery otherwise carries a wall of attribution);
	 * the button toggles them and updates its label/aria state.
	 */
	function creditToggle( $content ) {
		var $wrapper = $( '<div>' ).addClass( 'wb-image-credits' );
		var $button = $( '<button>' )
			.attr( 'type', 'button' )
			.addClass( 'wb-image-credits-toggle' )
			.attr( 'aria-expanded', 'false' )
			.text( mw.msg( 'embeddablecontent-imagecredits-show' ) );
		var $body = $( '<div>' )
			.addClass( 'wb-image-credits-body' )
			.attr( 'hidden', '' )
			.append( $content );
		$button.on( 'click', function () {
			var expanded = $button.attr( 'aria-expanded' ) === 'true';
			$button.attr( 'aria-expanded', expanded ? 'false' : 'true' )
				.text( mw.msg( expanded
					? 'embeddablecontent-imagecredits-show'
					: 'embeddablecontent-imagecredits-hide' ) );
			if ( expanded ) {
				$body.attr( 'hidden', '' );
			} else {
				$body.removeAttr( 'hidden' );
			}
		} );
		return $wrapper.append( $button ).append( $body );
	}

	/**
	 * One gallery credit paragraph (no open/File-page links — gallery images
	 * open the fullscreen viewer, whose right-click card carries them). The
	 * paragraph is NOT noprint: attribution belongs on the printed page.
	 */
	function addGalleryLink( $gallery, files ) {
		var seen = {};
		var parts = [];
		$gallery.find( 'img' ).each( function () {
			var file = fileForUrl( this.getAttribute( 'src' ), files );
			if ( !file || seen[ file.name ] ) {
				return;
			}
			$( this ).attr( 'data-wb-media-url', file.url );
			seen[ file.name ] = true;
			if ( !file.credit ) {
				return;
			}
			parts.push(
				$( '<span>' )
					.addClass( 'wb-image-credit wb-gallery-credit-item' )
					.attr( 'data-wb-file', file.name )
					.html( file.credit )
			);
		} );
		if ( parts.length === 0 || $gallery.next( '.wb-gallery-credits' ).length ) {
			return;
		}
		var $paragraph = $( '<div>' ).addClass( 'wb-gallery-credits' );
		var $items = $( '<div>' );
		parts.forEach( function ( $part, index ) {
			if ( index > 0 ) {
				$items.append( ' · ' );
			}
			$items.append( $part );
		} );
		$paragraph.append( creditToggle( $items ) );
		$gallery.after( $paragraph );
	}

	/** The wbEmbeddedFiles entry whose name matches `name`, or null. */
	function fileByName( name, files ) {
		var wanted = normalize( name );
		if ( wanted === '' ) {
			return null;
		}
		for ( var i = 0; i < files.length; i++ ) {
			if ( normalize( files[ i ].name ) === wanted ) {
				return files[ i ];
			}
		}
		return null;
	}

	/** The file a credit element belongs to: its data marker first, then the
	 * nearest image/video in the same cell or figure. */
	function fileForCredit( $credit, files ) {
		var direct = fileByName( $credit.attr( 'data-wb-file' ), files );
		if ( direct ) {
			return direct;
		}
		var $container = $credit.closest( 'figure, td, th, li' );
		if ( !$container.length ) {
			$container = $credit.parent();
		}
		var media = $container.find( 'img, video' ).first();
		var source = media.attr( 'src' )
			|| media.find( 'source' ).first().attr( 'src' )
			|| '';
		return fileForUrl( source, files );
	}

	/** Drop a `.wb-media-tools` wrapper the credit move left empty. */
	function removeCredit( $credit ) {
		var $tools = $credit.closest( '.wb-media-tools' );
		$credit.remove();
		if ( $tools.length && $tools.children().length === 0 ) {
			$tools.remove();
		}
	}

	/**
	 * A wikitable's image credits are the table's tall-cell / overflow
	 * problem: a long credit line in an 80 px cell widens the table to
	 * 1432 px in a 752 px column. Move every credit out of the cells into
	 * ONE paragraph below the table (file · author · source · licence), one
	 * line per file. The `.wb-media-open`/details links stay inline.
	 */
	function relocateTableCredits( files ) {
		$( '#mw-content-text table.wikitable' ).each( function () {
			var $table = $( this );
			if ( $table.closest( '.wb-infobox' ).length ) {
				return;
			}
			var credits = $table.find( '.wb-image-credit' );
			if ( !credits.length ) {
				return;
			}
			var seen = {};
			var parts = [];
			credits.each( function () {
				var $credit = $( this );
				var file = fileForCredit( $credit, files );
				if ( !file ) {
					// No map entry: leave the credit where it is rather than
					// deleting an attribution we cannot rebuild.
					return;
				}
				var line = file.tableCredit || file.credit || '';
				if ( seen[ file.name ] || !line ) {
					removeCredit( $credit );
					return;
				}
				seen[ file.name ] = true;
				parts.push( $( '<span>' ).addClass( 'wb-table-credit-item' ).html( line ) );
				removeCredit( $credit );
			} );
			if ( parts.length === 0 ) {
				return;
			}
			var $block = mw.embeddableContent.contentLayout.wrapTable( $table[ 0 ] );
			if ( $block.next( '.wb-table-credits' ).length ) {
				return;
			}
			var $paragraph = $( '<p>' );
			parts.forEach( function ( $part, index ) {
				if ( index > 0 ) {
					$paragraph.append( '<br>' );
				}
				$paragraph.append( $part );
			} );
			$block.after(
				$( '<div>' ).addClass( 'wb-table-credits' ).append( creditToggle( $paragraph ) )
			);
		} );
	}

	mw.loader.using( [ 'mediawiki.util' ] ).then( function () {
		var files = mw.config.get( 'wbEmbeddedFiles' ) || [];
		if ( !files.length ) {
			return;
		}
		// Longest file name first (see fileForUrl).
		files = files.slice().sort( function ( a, b ) {
			return String( b.name ).length - String( a.name ).length;
		} );

		// Galleries: ONE paragraph for all their images, not one per thumb.
		$( '#mw-content-text .gallery' ).each( function () {
			if ( $( this ).closest( '.wb-infobox' ).length === 0 ) {
				addGalleryLink( $( this ), files );
			}
		} );

		// Images (figures/captions and plain images).
		$( '#mw-content-text img' ).each( function () {
			if ( inExcludedContainer( this ) ) {
				return;
			}
			var file = fileForUrl( this.getAttribute( 'src' ), files );
			if ( !file ) {
				return;
			}
			// The fullscreen viewer swaps the (possibly 250 px) thumbnail for
			// the original media; resources/contentlayout.js reads this.
			$( this ).attr( 'data-wb-media-url', file.url );
			var noCredit = isNoCredit( this );
			var $figure = $( this ).closest( 'figure' );
			var $caption = $figure.find( 'figcaption' ).first();
			if ( $caption.length ) {
				placeInCaption( $caption, file, noCredit );
				return;
			}
			var $anchor = $( this ).closest( 'a' );
			placeAfter( $anchor.length ? $anchor : $( this ), file, noCredit );
		} );

		// Audio / video players.
		$( '#mw-content-text audio, #mw-content-text video' ).each( function () {
			if ( inExcludedContainer( this ) ) {
				return;
			}
			var source = this.getAttribute( 'src' )
				|| $( this ).find( 'source' ).first().attr( 'src' )
				|| '';
			var file = fileForUrl( source, files );
			if ( file ) {
				placeAfter( $( this ), file, false );
			}
		} );

		// PDF/EPUB/DJVU link embeds (no media handler): one link after the
		// anchor. Only extension-bearing File: links, never ordinary inline
		// links to a File page.
		$( '#mw-content-text a[href*="/wiki/File:"]' ).each( function () {
			var href = this.getAttribute( 'href' ) || '';
			if ( !/\.(pdf|epub|djvu)(?:$|[?#])/i.test( href ) ) {
				return;
			}
			if ( $( this ).closest( '.wb-infobox, .gallery' ).length > 0
				|| $( this ).find( 'img, audio, video' ).length > 0
			) {
				return;
			}
			var file = fileForUrl( href, files );
			if ( file ) {
				placeAfter( $( this ), file, false );
			}
		} );

		// One paragraph after each wikitable instead of a per-cell credit.
		relocateTableCredits( files );
	} );
}() );
