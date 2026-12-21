/**
 * Precise interlinking: a selection toolbar and the arrival highlighter.
 *
 * Select text on a classic page and a two-button toolbar appears above it:
 *
 *  - link  — copy `[[Page#wb-sel=<payload>]]` (bare internal link);
 *  - share — copy the absolute URL of the same selection.
 *
 * The payload is a base64url JSON object { t: selected text (≤200 chars),
 * p/s: ~30 chars of context, h: nearest heading id }. A custom fragment is
 * used because MediaWiki normalizes a native `#:~:text=` fragment (spaces
 * become underscores) and the browser then matches nothing; `#wb-sel=` and
 * base64url characters survive the parser unchanged.
 *
 * On arrival the same module decodes `#wb-sel=`, finds the text in the page
 * (whitespace- and case-normalized, scored by the stored context and
 * heading), scrolls it into view and wraps it in `.wb-sel-highlight`. The
 * highlight stays until the reader clicks or presses Esc.
 *
 * The "Copy wikitext" action was dropped: the legacy parser output carries
 * no DOM→source offset map, so a selection cannot be copied as exact source
 * wikitext without silently copying the wrong region.
 */
( function () {
	'use strict';

	var MAX_TEXT = 200;
	var CONTEXT = 30;
	var TOOLBAR_HIDE_ON_SCROLL = true;

	var $toolbar = null;
	var selectionTimer = null;

	// ------------------------------------------------------------------
	// Payload encoding
	// ------------------------------------------------------------------

	function toBase64Url( text ) {
		var bytes = new TextEncoder().encode( text );
		var binary = '';
		bytes.forEach( function ( byte ) {
			binary += String.fromCharCode( byte );
		} );
		return btoa( binary ).replace( /\+/g, '-' ).replace( /\//g, '_' ).replace( /=+$/, '' );
	}

	function fromBase64Url( value ) {
		var padded = value.replace( /-/g, '+' ).replace( /_/g, '/' );
		while ( padded.length % 4 ) {
			padded += '=';
		}
		var binary = atob( padded );
		var bytes = new Uint8Array( binary.length );
		for ( var i = 0; i < binary.length; i++ ) {
			bytes[ i ] = binary.charCodeAt( i );
		}
		return new TextDecoder().decode( bytes );
	}

	function normalizeText( text ) {
		return String( text || '' ).replace( /\s+/g, ' ' ).trim();
	}

	// Hidden math accessibility clones (KaTeX MathML + MathJax assistive
	// MathML) duplicate the visible rendered glyph text. Selection payloads
	// and the arrival index must walk the same text nodes, or a selection
	// spanning `$…$` math encodes text that arrival cannot find.
	var IGNORED_TEXT_SELECTOR = 'script, style, noscript, .wb-selection-toolbar, ' +
		'.wb-media-viewer, .katex-mathml, mjx-assistive-mml';

	function isIgnoredTextNode( node ) {
		var parent = node.parentElement;
		return !parent || !!parent.closest( IGNORED_TEXT_SELECTOR );
	}

	function textNodeFilter( node ) {
		return isIgnoredTextNode( node )
			? NodeFilter.FILTER_REJECT
			: NodeFilter.FILTER_ACCEPT;
	}

	// ------------------------------------------------------------------
	// Clipboard
	// ------------------------------------------------------------------

	function copyText( text ) {
		return new Promise( function ( resolve ) {
			var done = function ( ok ) {
				mw.notify( mw.msg( ok
					? 'embeddablecontent-gadget-copied'
					: 'embeddablecontent-selection-copy-failed'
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

	// ------------------------------------------------------------------
	// Selection
	// ------------------------------------------------------------------

	function contentRoot() {
		return document.getElementById( 'mw-content-text' );
	}

	function editableAncestor( node ) {
		var element = node && node.nodeType === 1 ? node : node && node.parentElement;
		return element ? element.closest( 'input, textarea, select, [contenteditable]' ) : null;
	}

	function nearestHeadingId( node ) {
		var root = contentRoot();
		if ( !root ) {
			return '';
		}
		var headings = root.querySelectorAll( 'h1, h2, h3, h4, h5, h6' );
		for ( var i = headings.length - 1; i >= 0; i-- ) {
			if ( headings[ i ].compareDocumentPosition( node ) & Node.DOCUMENT_POSITION_FOLLOWING ) {
				return headings[ i ].id || '';
			}
		}
		return '';
	}

	/**
	 * The range's text using the same ignored nodes and whitespace collapse as
	 * buildIndex(), so a selection spanning rendered math encodes the visible
	 * text arrival will search for.
	 */
	function selectedText( range ) {
		var container = range.commonAncestorContainer;
		if ( container.nodeType !== 1 ) {
			container = container.parentNode;
		}
		if ( !container ) {
			return '';
		}
		var walker = document.createTreeWalker( container, NodeFilter.SHOW_TEXT, {
			acceptNode: textNodeFilter
		} );
		var text = '';
		var node;
		while ( ( node = walker.nextNode() ) ) {
			if ( !range.intersectsNode( node ) ) {
				continue;
			}
			var start = node === range.startContainer ? range.startOffset : 0;
			var end = node === range.endContainer ? range.endOffset : node.data.length;
			if ( end > start ) {
				text += node.data.slice( start, end );
			}
		}
		return normalizeText( text );
	}

	/** The current selection as { text, prefix, suffix, heading, rect }, or null. */
	function selectionInfo() {
		var selection = window.getSelection();
		if ( !selection || selection.rangeCount === 0 || selection.isCollapsed ) {
			return null;
		}
		var range = selection.getRangeAt( 0 );
		var root = contentRoot();
		if ( !root || !root.contains( range.commonAncestorContainer ) ) {
			return null;
		}
		if ( editableAncestor( range.commonAncestorContainer ) ) {
			return null;
		}
		var text = selectedText( range );
		if ( text.length < 2 ) {
			return null;
		}
		var rect = range.getBoundingClientRect();
		if ( !rect || ( !rect.width && !rect.height ) ) {
			var rects = range.getClientRects();
			rect = rects.length ? rects[ 0 ] : null;
		}
		if ( !rect ) {
			return null;
		}
		var prefix = '';
		var suffix = '';
		if ( range.startContainer.nodeType === 3 ) {
			prefix = range.startContainer.data.slice(
				Math.max( 0, range.startOffset - CONTEXT ), range.startOffset
			);
		}
		if ( range.endContainer.nodeType === 3 ) {
			suffix = range.endContainer.data.slice(
				range.endOffset, range.endOffset + CONTEXT
			);
		}
		return {
			text: text.slice( 0, MAX_TEXT ),
			prefix: normalizeText( prefix ),
			suffix: normalizeText( suffix ),
			heading: nearestHeadingId( range.startContainer ),
			rect: rect
		};
	}

	function pageName() {
		return mw.config.get( 'wgPageName' );
	}

	function payloadFor( info ) {
		return toBase64Url( JSON.stringify( {
			t: info.text,
			p: info.prefix,
			s: info.suffix,
			h: info.heading
		} ) );
	}

	// ------------------------------------------------------------------
	// Toolbar
	// ------------------------------------------------------------------

	function hideToolbar() {
		if ( $toolbar ) {
			$toolbar.remove();
			$toolbar = null;
		}
	}

	function makeButton( labelKey, iconClass ) {
		var label = mw.msg( labelKey );
		return $( '<button>' )
			.attr( { type: 'button', title: label, 'aria-label': label } )
			.addClass( 'wb-selection-btn' )
			.append( $( '<span>' ).addClass( 'wb-icon ' + iconClass ).attr( 'aria-hidden', 'true' ) );
	}

	function copySelection( internal ) {
		var info = selectionInfo();
		if ( !info ) {
			hideToolbar();
			return;
		}
		var fragment = 'wb-sel=' + payloadFor( info );
		var text = internal
			? '[[' + pageName() + '#' + fragment + ']]'
			: location.origin + mw.util.getUrl( pageName() ) + '#' + fragment;
		hideToolbar();
		copyText( text );
	}

	function showToolbar( info ) {
		hideToolbar();
		var $link = makeButton( 'embeddablecontent-selection-link', 'wb-icon-link' );
		var $url = makeButton( 'embeddablecontent-selection-url', 'wb-icon-share' );
		// mousedown must not collapse the selection before the click lands.
		$link.on( 'mousedown', function ( event ) {
			event.preventDefault();
		} );
		$url.on( 'mousedown', function ( event ) {
			event.preventDefault();
		} );
		$link.on( 'click', function () {
			copySelection( true );
		} );
		$url.on( 'click', function () {
			copySelection( false );
		} );

		$toolbar = $( '<div>' )
			.addClass( 'wb-selection-toolbar' )
			.attr( 'role', 'toolbar' )
			.append( $link, $url );
		$( document.body ).append( $toolbar );

		var rect = info.rect;
		var toolbarRect = $toolbar[ 0 ].getBoundingClientRect();
		var top = rect.top - 8;
		var transform = 'translate(-50%, -100%)';
		if ( top - toolbarRect.height < 4 ) {
			top = rect.bottom + 8;
			transform = 'translate(-50%, 0)';
		}
		var left = rect.left + rect.width / 2;
		left = Math.max(
			4 + toolbarRect.width / 2,
			Math.min( left, window.innerWidth - toolbarRect.width / 2 - 4 )
		);
		$toolbar.css( { left: left, top: top, transform: transform } );
	}

	function maybeShow() {
		var info = selectionInfo();
		if ( !info ) {
			hideToolbar();
			return;
		}
		showToolbar( info );
	}

	// ------------------------------------------------------------------
	// Arrival highlighter
	// ------------------------------------------------------------------

	/**
	 * A searchable copy of the content text: whitespace-collapsed,
	 * lowercased, plus a map from every normalized index back to its
	 * source text node and offset.
	 */
	function buildIndex( root ) {
		var normalized = '';
		var map = [];
		var lastWasSpace = true;
		var walker = document.createTreeWalker( root, NodeFilter.SHOW_TEXT, {
			acceptNode: textNodeFilter
		} );
		var node;
		while ( ( node = walker.nextNode() ) ) {
			var data = node.data;
			for ( var i = 0; i < data.length; i++ ) {
				if ( /\s/.test( data[ i ] ) ) {
					if ( !lastWasSpace ) {
						normalized += ' ';
						map.push( { node: node, offset: i } );
						lastWasSpace = true;
					}
				} else {
					normalized += data[ i ];
					map.push( { node: node, offset: i } );
					lastWasSpace = false;
				}
			}
		}
		return { text: normalized.toLowerCase(), map: map };
	}

	/** The best occurrence of the payload text, or null. */
	function findMatch( index, payload ) {
		var needle = normalizeText( payload.t ).toLowerCase();
		if ( !needle ) {
			return null;
		}
		var haystack = index.text;
		var prefix = normalizeText( payload.p || '' ).toLowerCase();
		var suffix = normalizeText( payload.s || '' ).toLowerCase();
		var heading = payload.h ? document.getElementById( payload.h ) : null;
		var best = null;
		var bestScore = -1;
		var from = 0;
		while ( true ) {
			var position = haystack.indexOf( needle, from );
			if ( position === -1 ) {
				break;
			}
			var score = 0;
			if ( prefix && haystack.slice( Math.max( 0, position - prefix.length ), position ) === prefix ) {
				score += 2;
			}
			if ( suffix && haystack.slice( position + needle.length, position + needle.length + suffix.length ) === suffix ) {
				score += 2;
			}
			if ( heading ) {
				var node = index.map[ position ].node;
				if ( heading.compareDocumentPosition( node ) & Node.DOCUMENT_POSITION_FOLLOWING ) {
					score += 1;
				}
			}
			if ( score > bestScore ) {
				bestScore = score;
				best = { start: position, end: position + needle.length };
			}
			from = position + 1;
		}
		return best;
	}

	function wrapTextPart( node, start, end ) {
		if ( !node || start >= end ) {
			return null;
		}
		var target = node;
		if ( start > 0 ) {
			target = target.splitText( start );
		}
		var length = end - start;
		if ( length < target.data.length ) {
			target.splitText( length );
		}
		var mark = document.createElement( 'mark' );
		mark.className = 'wb-sel-highlight';
		target.parentNode.insertBefore( mark, target );
		mark.appendChild( target );
		return mark;
	}

	/** Wrap the matched range (which may span elements) in highlight marks. */
	function highlightMatch( index, start, end ) {
		var first = index.map[ start ];
		var last = index.map[ end - 1 ];
		if ( !first || !last ) {
			return [];
		}
		if ( first.node === last.node ) {
			var single = wrapTextPart( first.node, first.offset, last.offset + 1 );
			return single ? [ single ] : [];
		}
		var range = document.createRange();
		range.setStart( first.node, first.offset );
		range.setEnd( last.node, last.offset + 1 );

		var nodes = [];
		var walker = document.createTreeWalker( range.commonAncestorContainer, NodeFilter.SHOW_TEXT, {
			acceptNode: textNodeFilter
		} );
		var node;
		while ( ( node = walker.nextNode() ) ) {
			if ( node.data.trim() && range.intersectsNode( node ) ) {
				nodes.push( node );
			}
		}
		var marks = [];
		nodes.forEach( function ( textNode ) {
			var localStart = textNode === first.node ? first.offset : 0;
			var localEnd = textNode === last.node ? last.offset + 1 : textNode.data.length;
			var mark = wrapTextPart( textNode, localStart, localEnd );
			if ( mark ) {
				marks.push( mark );
			}
		} );
		return marks;
	}

	function removeHighlights() {
		var marks = document.querySelectorAll( '.wb-sel-highlight' );
		marks.forEach( function ( mark ) {
			while ( mark.firstChild ) {
				mark.parentNode.insertBefore( mark.firstChild, mark );
			}
			mark.remove();
		} );
	}

	function applyFragment() {
		var hash = window.location.hash || '';
		if ( hash.indexOf( '#wb-sel=' ) !== 0 ) {
			return;
		}
		var payload;
		try {
			payload = JSON.parse( fromBase64Url( hash.slice( '#wb-sel='.length ) ) );
		} catch ( e ) {
			return;
		}
		if ( !payload || typeof payload.t !== 'string' || !payload.t ) {
			return;
		}
		var root = contentRoot();
		if ( !root ) {
			return;
		}
		removeHighlights();
		var index = buildIndex( root );
		var match = findMatch( index, payload );
		if ( !match ) {
			return;
		}
		var marks = highlightMatch( index, match.start, match.end );
		if ( marks.length ) {
			marks[ 0 ].scrollIntoView( { block: 'center' } );
		}
	}

	// ------------------------------------------------------------------
	// Init
	// ------------------------------------------------------------------

	function scheduleShow() {
		window.clearTimeout( selectionTimer );
		selectionTimer = window.setTimeout( maybeShow, 200 );
	}

	$( function () {
		if ( mw.config.get( 'wgAction' ) !== 'view' || !contentRoot() ) {
			return;
		}

		$( document ).on( 'mouseup', function ( event ) {
			if ( event.which === 1 ) {
				scheduleShow();
			}
		} );
		$( document ).on( 'touchend', scheduleShow );
		$( document ).on( 'selectionchange', scheduleShow );
		$( document ).on( 'mousedown', function ( event ) {
			if ( $toolbar && !$( event.target ).closest( '.wb-selection-toolbar' ).length ) {
				hideToolbar();
			}
		} );
		$( document ).on( 'keydown', function ( event ) {
			if ( event.key === 'Escape' ) {
				hideToolbar();
				removeHighlights();
			}
		} );
		if ( TOOLBAR_HIDE_ON_SCROLL ) {
			$( window ).on( 'scroll', hideToolbar );
		}

		applyFragment();
		$( window ).on( 'hashchange', function () {
			applyFragment();
		} );
		document.addEventListener( 'pointerdown', removeHighlights );
	} );
}() );
