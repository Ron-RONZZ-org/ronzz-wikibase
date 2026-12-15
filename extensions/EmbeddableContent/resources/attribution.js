/**
 * Shared attribution formatting for content previews (AddQuotation live
 * preview and the embed footer shape). The server-side equivalent is
 * Content/Attribution.php; keeping the DOM shape here means the quotation
 * form preview, the law preview and the saved embed cannot drift.
 *
 * Exposes:
 *   mw.embeddableContent.attribution.renderProvenance(
 *       $el, authors, sources, asQuotationLine )
 */
( function () {
	'use strict';

	function appendSource( $el, source, className ) {
		var span = document.createElement( 'span' );
		span.className = className;
		if ( source instanceof Node ) {
			span.appendChild( source );
		} else {
			span.textContent = source;
		}
		$el.append( span );
	}

	/**
	 * Render the attribution block into $el and toggle its hidden state.
	 *
	 * @param {jQuery} $el
	 * @param {string[]} authors
	 * @param {(string|Node)[]} sources
	 * @param {boolean} asQuotationLine true = `-Author, ''Source''` line;
	 *  false = the embed footer shape (math/code).
	 */
	function renderProvenance( $el, authors, sources, asQuotationLine ) {
		$el.empty();
		if ( authors.length === 0 && sources.length === 0 ) {
			$el.prop( 'hidden', true );
			return;
		}
		$el.prop( 'hidden', false );
		if ( asQuotationLine ) {
			// The real quotation attribution: `-Author, ''Source''`.
			$el.append( document.createTextNode( '-' ) );
			if ( authors.length ) {
				$el.append( document.createTextNode( authors.join( ', ' ) ) );
			}
			if ( sources.length ) {
				if ( authors.length ) {
					$el.append( document.createTextNode( ', ' ) );
				}
				sources.forEach( function ( source, index ) {
					if ( index > 0 ) {
						$el.append( document.createTextNode( ', ' ) );
					}
					appendSource( $el, source, 'wb-form-preview-source' );
				} );
			}
			return;
		}
		// Math/code: the embed's footer shape.
		var footer = document.createElement( 'footer' );
		footer.className = 'wb-embed-footer';
		if ( authors.length ) {
			var cite = document.createElement( 'cite' );
			cite.className = 'wb-embed-author';
			cite.textContent = authors.join( ', ' );
			footer.appendChild( cite );
		}
		if ( sources.length ) {
			if ( authors.length ) {
				footer.appendChild( document.createTextNode( ' · ' ) );
			}
			var sourceSpan = document.createElement( 'span' );
			sourceSpan.className = 'wb-embed-source';
			sourceSpan.textContent = sources.join( ', ' );
			footer.appendChild( sourceSpan );
		}
		$el.append( footer );
	}

	mw.embeddableContent = mw.embeddableContent || {};
	mw.embeddableContent.attribution = { renderProvenance: renderProvenance };
}() );
