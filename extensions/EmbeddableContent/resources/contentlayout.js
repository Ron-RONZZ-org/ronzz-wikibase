/**
 * Content-page layout enhancements.
 *
 *  - Wraps a wikitable in `.wb-table-block` + `.wb-table-scroll` so a wide
 *    table fits the content column and scrolls horizontally instead of
 *    overflowing it. The toolbar carries an icon-only Fullscreen control
 *    (`fullScreen` four-corners glyph) that turns into a Close cross (X)
 *    while the table is fullscreen.
 *  - Constrains a thumbnail/frame to its media's width. A long caption (or
 *    the image credit line) otherwise sets the figure's max-content width —
 *    a 250 px video rendered in a 542 px figure with a large empty side
 *    margin (the Solid oxide fuel cell report).
 *  - Moves a thumbnail that is much taller than the text beside it below the
 *    text, centred (and groups consecutive qualifying figures in one centred
 *    row) so the float no longer leaves a large empty column. The rule is
 *    deterministic: the text beside the float ends more than 100 px above
 *    the figure's bottom. Positions are restored via a placeholder comment
 *    before every re-measure (debounced resize).
 *  - Exposes the native Fullscreen API helpers for
 *    resources/mediaviewer.js (the image viewer). Native API only — no
 *    fixed-position wrapper (the reason the old PDF fullscreen control was
 *    removed, see docs/decisions/fullscreen-removed-open-newtab.md).
 *
 * The float-clearing rules live in contentlayout.css.
 */
( function () {
	'use strict';

	/** A figure qualifies when the text beside it ends this far above its bottom. */
	var TALL_FIGURE_GAP_PX = 100;

	/** Resize re-measure debounce. */
	var RESIZE_DEBOUNCE_MS = 250;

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
				// The caller decides what a refused request means; the
				// browser's rejection is expected when the gesture is gone.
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
				// The browser has already left fullscreen.
			}
		}
	}

	function toggleFullscreen( element ) {
		if ( fullscreenElement() ) {
			exitFullscreen();
			return;
		}
		requestFullscreen( element );
	}

	/** Sync the table toolbar buttons with the current fullscreen element. */
	function syncTableButtons() {
		var active = fullscreenElement();
		var fullLabel = mw.msg( 'embeddablecontent-media-fullscreen' );
		var exitLabel = mw.msg( 'embeddablecontent-media-exit-fullscreen' );
		$( '.wb-fullscreen-btn' ).each( function () {
			var on = !!active && $( this ).closest( '.wb-table-block' )[ 0 ] === active;
			$( this )
				.toggleClass( 'wb-fullscreen-on', on )
				.attr( 'title', on ? exitLabel : fullLabel )
				.attr( 'aria-label', on ? exitLabel : fullLabel );
			$( this ).find( '.wb-icon' )
				.toggleClass( 'wb-icon-fullscreen', !on )
				.toggleClass( 'wb-icon-close', on );
		} );
	}

	function onFullscreenChange() {
		$( '.wb-fullscreen-active' ).removeClass( 'wb-fullscreen-active' );
		var active = fullscreenElement();
		if ( active ) {
			$( active ).addClass( 'wb-fullscreen-active' );
		}
		syncTableButtons();
	}

	/**
	 * Wrap `table` in `.wb-table-block > .wb-table-tools + .wb-table-scroll`
	 * and return the block. Idempotent.
	 *
	 * @param {HTMLTableElement} table
	 * @return {jQuery}
	 */
	function wrapTable( table ) {
		var $table = $( table );
		var $block = $table.closest( '.wb-table-block' );
		if ( $block.length ) {
			return $block;
		}
		var $scroll = $( '<div>' ).addClass( 'wb-table-scroll' );
		var $tools = $( '<div>' ).addClass( 'wb-table-tools noprint' );
		$block = $( '<div>' ).addClass( 'wb-table-block' );
		$table.before( $block );
		$scroll.append( $table );
		$block.append( $tools ).append( $scroll );

		if ( supportsFullscreen() ) {
			var label = mw.msg( 'embeddablecontent-media-fullscreen' );
			var $button = $( '<button>' )
				.attr( {
					type: 'button',
					title: label,
					'aria-label': label
				} )
				.addClass( 'wb-fullscreen-btn' )
				.append(
					$( '<span>' )
						.addClass( 'wb-icon wb-icon-fullscreen' )
						.attr( 'aria-hidden', 'true' )
				);
			$button.on( 'click', function ( event ) {
				event.preventDefault();
				toggleFullscreen( $block[ 0 ] );
			} );
			$tools.append( $button );
		}
		return $block;
	}

	/**
	 * A figure's width is max-content by default: a long caption or credit
	 * line widens it far beyond the media. Pin it to the media's declared
	 * width and let the caption wrap.
	 */
	function constrainFigure( figure ) {
		var $figure = $( figure );
		if ( $figure.data( 'wbWidthConstrained' ) ) {
			return;
		}
		var media = figure.querySelector( 'video, img' );
		if ( !media ) {
			return;
		}
		var width = parseInt( media.getAttribute( 'width' ), 10 );
		if ( !width || width <= 0 ) {
			return;
		}
		$figure.data( 'wbWidthConstrained', true );
		figure.style.width = width + 'px';
		figure.style.maxWidth = '100%';
		media.style.maxWidth = '100%';
	}

	// ------------------------------------------------------------------
	// Tall thumbnails: float → centred row below the text
	// ------------------------------------------------------------------

	function contentRoot() {
		return document.getElementById( 'mw-content-text' );
	}

	/** A block that ends a floated figure's text run. */
	function isRunBreak( element ) {
		if ( !element || element.nodeType !== 1 ) {
			return false;
		}
		if ( /^(H1|H2|H3|H4|H5|H6|TABLE|HR)$/.test( element.tagName ) ) {
			return true;
		}
		var classes = element.classList;
		return classes.contains( 'mw-heading' )
			|| classes.contains( 'wb-table-block' )
			|| classes.contains( 'gallery' )
			|| classes.contains( 'mw-references-wrap' )
			|| classes.contains( 'wb-figure-row' );
	}

	/** A floated content figure the tall-figure rule may move. */
	function isEligibleFigure( figure ) {
		if ( !figure || figure.tagName !== 'FIGURE' ) {
			return false;
		}
		if ( figure.hasAttribute( 'data-wb-figure-moved' ) ) {
			return false;
		}
		if ( figure.closest( '.wb-infobox, .wb-image-gallery, .gallery, table, .wb-figure-row' ) ) {
			return false;
		}
		if ( !figure.querySelector( 'img, video' ) ) {
			return false;
		}
		var float = window.getComputedStyle( figure ).float;
		return float === 'left' || float === 'right';
	}

	/** The siblings after `figure` that wrap beside it, up to the next run break. */
	function followingRun( figure ) {
		var run = [];
		var element = figure.nextElementSibling;
		while ( element && !isRunBreak( element ) ) {
			run.push( element );
			element = element.nextElementSibling;
		}
		return { blocks: run, anchor: element || null };
	}

	/**
	 * The bottom of the last text line that lies BESIDE the float (not below
	 * it), in viewport coordinates. -Infinity when no text wraps beside it.
	 */
	function besideTextBottom( figure, blocks ) {
		var figureRect = figure.getBoundingClientRect();
		var float = window.getComputedStyle( figure ).float;
		var bottom = -Infinity;
		blocks.forEach( function ( block ) {
			var walker = document.createTreeWalker( block, NodeFilter.SHOW_TEXT, null );
			var node;
			while ( ( node = walker.nextNode() ) ) {
				if ( !node.data.trim() ) {
					continue;
				}
				var range = document.createRange();
				range.selectNodeContents( node );
				var rects = range.getClientRects();
				for ( var i = 0; i < rects.length; i++ ) {
					var rect = rects[ i ];
					if ( rect.height === 0
						|| rect.bottom <= figureRect.top
						|| rect.top >= figureRect.bottom
					) {
						continue;
					}
					// Beside, not overlapping: a right float has its text on
					// the left, a left float on the right.
					if ( float === 'right' && rect.right > figureRect.left + 4 ) {
						continue;
					}
					if ( float === 'left' && rect.left < figureRect.right - 4 ) {
						continue;
					}
					if ( rect.bottom > bottom ) {
						bottom = rect.bottom;
					}
				}
			}
		} );
		return bottom;
	}

	function moveFigure( figure ) {
		var placeholder = document.createComment( 'wb-tall-figure' );
		figure.parentNode.insertBefore( placeholder, figure );
		figure.wbPlaceholder = placeholder;
		figure.setAttribute( 'data-wb-figure-moved', '1' );
		figure.style.float = 'none';
		figure.style.margin = '0';
	}

	function restoreMovedFigures() {
		var root = contentRoot();
		if ( !root ) {
			return;
		}
		root.querySelectorAll( 'figure[data-wb-figure-moved]' ).forEach( function ( figure ) {
			var placeholder = figure.wbPlaceholder;
			if ( placeholder && placeholder.parentNode ) {
				placeholder.parentNode.insertBefore( figure, placeholder.nextSibling );
			}
			if ( placeholder ) {
				placeholder.remove();
			}
			delete figure.wbPlaceholder;
			figure.removeAttribute( 'data-wb-figure-moved' );
			// The float/margin came from the stylesheet, not an inline style.
			figure.style.float = '';
			figure.style.margin = '';
		} );
		root.querySelectorAll( '.wb-figure-row' ).forEach( function ( row ) {
			row.remove();
		} );
	}

	/** Measure every eligible figure, then move/group the qualifying ones. */
	function layoutTallFigures() {
		var root = contentRoot();
		if ( !root ) {
			return;
		}
		restoreMovedFigures();

		var candidates = [];
		root.querySelectorAll( 'figure' ).forEach( function ( figure ) {
			if ( !isEligibleFigure( figure ) ) {
				return;
			}
			var figureRect = figure.getBoundingClientRect();
			var run = followingRun( figure );
			var textBottom = besideTextBottom( figure, run.blocks );
			// No text beside the float at all (the whole figure is empty
			// space): measure the gap as the figure's full height.
			if ( !isFinite( textBottom ) ) {
				textBottom = figureRect.top;
			}
			if ( figureRect.bottom - textBottom <= TALL_FIGURE_GAP_PX ) {
				return;
			}
			candidates.push( { figure: figure, anchor: run.anchor, parent: figure.parentNode } );
		} );

		var row = null;
		var rowAnchor = undefined;
		var rowParent = undefined;
		candidates.forEach( function ( candidate ) {
			// Group only figures that share BOTH the next run break and the
			// parent container. A figure inside a collapsed block ({{Hidden
			// solution}}) has no following sibling, so its anchor is null;
			// grouping on the anchor alone merged figures from DIFFERENT
			// blocks into the first block's row (the Ordinary derivative /
			// Practice report: Exercise 2's figure rendered under Exercise 1).
			if ( !row || rowAnchor !== candidate.anchor || rowParent !== candidate.parent ) {
				row = document.createElement( 'div' );
				row.className = 'wb-figure-row';
				if ( candidate.anchor && candidate.anchor.parentNode ) {
					candidate.anchor.parentNode.insertBefore( row, candidate.anchor );
				} else if ( candidate.figure.parentNode ) {
					candidate.figure.parentNode.appendChild( row );
				}
				rowAnchor = candidate.anchor;
				rowParent = candidate.parent;
			}
			moveFigure( candidate.figure );
			row.appendChild( candidate.figure );
		} );
	}

	function scheduleLayout() {
		window.clearTimeout( scheduleLayout.timer );
		scheduleLayout.timer = window.setTimeout( layoutTallFigures, RESIZE_DEBOUNCE_MS );
	}

	function init() {
		$( '#mw-content-text table.wikitable' ).each( function () {
			if ( $( this ).closest( '.wb-infobox' ).length === 0 ) {
				wrapTable( this );
			}
		} );
		$( '#mw-content-text figure[typeof~="mw:File/Thumb"], #mw-content-text figure[typeof~="mw:File/Frame"]' ).each( function () {
			constrainFigure( this );
		} );
		$( document ).on( 'fullscreenchange webkitfullscreenchange', onFullscreenChange );

		// The rule is height-based: wait for the images (and webfonts) so the
		// first measurement is the laid-out one, then re-measure on resize.
		if ( document.readyState === 'complete' ) {
			layoutTallFigures();
		} else {
			window.addEventListener( 'load', layoutTallFigures );
		}
		window.addEventListener( 'resize', scheduleLayout );
	}

	// Set synchronously: mediaopen.js depends on this module and calls
	// wrapTable() before its own async pass runs.
	mw.embeddableContent = mw.embeddableContent || {};
	mw.embeddableContent.contentLayout = {
		wrapTable: wrapTable,
		toggleFullscreen: toggleFullscreen,
		supportsFullscreen: supportsFullscreen,
		fullscreenElement: fullscreenElement,
		requestFullscreen: requestFullscreen,
		exitFullscreen: exitFullscreen,
		layoutTallFigures: layoutTallFigures
	};

	mw.loader.using( [ 'mediawiki.util' ] ).then( function () {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', init );
		} else {
			init();
		}
	} );
}() );
