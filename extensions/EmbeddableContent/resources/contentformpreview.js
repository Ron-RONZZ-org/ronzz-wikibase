/*
 * Shared live preview for the three content-creation forms
 * (Special:Add/UpdateMath, -Quotation, -CodeSnippet): a Preview button
 * (native OOUI widget, matching the form's own buttons) is injected above the
 * submit button; clicking it renders the typed payload by kind AND the
 * item's `attributed to` / `source` labels, matching what the saved item
 * renders.
 *
 *   - math      — the vendored KaTeX render (delimiter-stripped), with the
 *                 pre-content note above and the post-content note below
 *                 (both are rich wikitext, parsed through action=parse);
 *   - quotation — the payload parsed as wikitext (the server is the
 *                 renderer) in a blockquote, with the attributed-to /
 *                 source line below;
 *   - code      — a <pre class="wb-embed-code" data-lexer> highlighted by the
 *                 shared code.js module (the embedContentAdded hook), with
 *                 the provenance footer below.
 *
 * The attributed-to / source values are entity ids (the combobox submits the
 * Q-ids); labels (and a source's classic page) are resolved through
 * action=wbgetentities. An empty field hides its part; a resolution failure
 * falls back to the ids, so the preview never goes blank.
 */
( function () {
	'use strict';

	var KIND = String( mw.config.get( 'wbContentPreviewKind' ) || '' );
	var API_BATCH = 50;
	var ID_PATTERN = /^Q[1-9]\d*$/;

	/** An HTMLForm field's real <input>/<textarea> (wrapper or name lookup). */
	function findInput( name ) {
		var el = document.getElementById( 'mw-input-wp' + name );
		if ( el && ( el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' ) ) {
			return el;
		}
		if ( el ) {
			var inner = el.querySelector( 'input, textarea' );
			if ( inner ) {
				return inner;
			}
		}
		return document.querySelector( '[name="wp' + name + '"]' );
	}

	function fieldValue( name ) {
		var el = findInput( name );
		return el ? String( el.value || '' ) : '';
	}

	/** The current value of a radio field (the Content-format toggle). */
	function radioValue( name ) {
		var checked = document.querySelector( '[name="wp' + name + '"]:checked' );
		if ( checked ) {
			return String( checked.value || '' );
		}
		// OOUI's RadioSelectInputWidget keeps the selected value in a hidden
		// input named after the field (the visible radios carry no name).
		var state = document.querySelector( 'input[name="wp' + name + '"]' );
		return state ? String( state.value || '' ) : '';
	}

	/** Whether the math payload is the free-wikitext format. */
	function contentIsWikitext() {
		return radioValue( 'contentIsWikitext' ) === 'wikitext';
	}

	function updatePreviewTitle() {
		var title = document.getElementById( 'wb-form-preview-title' );
		if ( !title || KIND !== 'math' ) {
			return;
		}
		// The static title says "rendered with KaTeX"; free-wikitext content
		// is parsed as wikitext, so swap the wording with the toggle.
		title.textContent = mw.msg( contentIsWikitext()
			? 'embeddablecontent-add-math-preview-label-wikitext'
			: 'embeddablecontent-add-math-preview-label' );
	}

	// ------------------------------------------------------------------ math

	function stripDelimiters( input ) {
		// Trim surrounding whitespace FIRST — the server
		// (MathRenderer::stripDelimiters) trims too.
		var s = String( input || '' ).trim();
		var pairs = [
			[ /^\$\$([\s\S]*)\$\$$/, '$1' ],
			[ /^\$([\s\S]*)\$$/, '$1' ],
			[ /^\\\[([\s\S]*)\\\]$/, '$1' ],
			[ /^\\\(([\s\S]*)\\\)$/, '$1' ]
		];
		for ( var i = 0; i < pairs.length; i++ ) {
			var m = s.match( pairs[ i ][ 0 ] );
			if ( m ) {
				return m[ 1 ];
			}
		}
		return s;
	}

	function nextNoteSeq( el ) {
		var seq = ( el.wbNoteSeq || 0 ) + 1;
		el.wbNoteSeq = seq;
		return seq;
	}

	function renderNotePlain( el, text ) {
		el.textContent = String( text || '' );
		if ( mw.embeddableContent && mw.embeddableContent.typesetInlineMath ) {
			mw.embeddableContent.typesetInlineMath( el );
		}
	}

	function renderNote( el, text ) {
		text = String( text || '' );
		el.textContent = '';
		if ( !text.trim() ) {
			return;
		}
		var seq = nextNoteSeq( el );
		new mw.Api().get( {
			action: 'parse',
			contentmodel: 'wikitext',
			prop: 'text',
			disablelimitreport: 1,
			disableeditsection: 1,
			disabletoc: 1,
			text: text
		} ).done( function ( data ) {
			if ( el.wbNoteSeq !== seq ) {
				return;
			}
			var html = data && data.parse && data.parse.text && data.parse.text[ '*' ];
			if ( typeof html !== 'string' ) {
				renderNotePlain( el, text );
				return;
			}
			var tmp = document.createElement( 'div' );
			tmp.innerHTML = html;
			mw.embeddableContent.typesetInlineMath( tmp );
			el.textContent = '';
			while ( tmp.firstChild ) {
				el.appendChild( tmp.firstChild );
			}
		} ).fail( function () {
			if ( el.wbNoteSeq === seq ) {
				renderNotePlain( el, text );
			}
		} );
	}

	function renderNoteBlock( $wrap, $el, $input ) {
		if ( !$el.length ) {
			return;
		}
		var text = $input.length ? String( $input.val() || '' ) : '';
		if ( text.trim() !== '' ) {
			$wrap.prop( 'hidden', false );
			renderNote( $el[ 0 ], text );
		} else {
			$el.text( '' );
			$wrap.prop( 'hidden', true );
		}
	}

	function renderMath( $box, $content ) {
		var latex = stripDelimiters( fieldValue( 'payload' ) );
		$box.removeClass( 'wb-form-preview-error' );
		try {
			if ( !window.katex ) {
				throw new Error( 'KaTeX is not available on this page.' );
			}
			window.katex.render( latex, $content[ 0 ], {
				throwOnError: true,
				displayMode: true
			} );
		} catch ( e ) {
			$content.text( e.message );
			$box.addClass( 'wb-form-preview-error' );
		}
	}

	/**
	 * Free-wikitext math content: parsed by the server (action=parse) exactly
	 * like the accompanying note, so tables/links/`$…$` render faithfully.
	 */
	function renderWikitextContent( $box, $content, wikitext ) {
		$box.removeClass( 'wb-form-preview-error' );
		renderNote( $content[ 0 ], wikitext );
	}

	// ------------------------------------------------------------------ code

	function renderCode( $content, code, lexer ) {
		var pre = document.createElement( 'pre' );
		pre.className = 'wb-embed wb-embed-code';
		pre.setAttribute( 'data-lexer', lexer || 'text' );
		pre.textContent = code;
		$content.empty().append( pre );
		// code.js listens for this hook and highlights the injected block.
		mw.hook( 'ext.embeddableContent.embedContentAdded' ).fire( $content );
	}

	// ------------------------------------------------------------- quotation

	function renderQuotation( $content, wikitext, lang ) {
		var seq = nextNoteSeq( $content[ 0 ] );
		new mw.Api().get( {
			action: 'parse',
			contentmodel: 'wikitext',
			prop: 'text',
			disablelimitreport: 1,
			disableeditsection: 1,
			disabletoc: 1,
			text: wikitext
		} ).done( function ( data ) {
			if ( $content[ 0 ].wbNoteSeq !== seq ) {
				return;
			}
			var html = data && data.parse && data.parse.text && data.parse.text[ '*' ];
			var block = document.createElement( 'blockquote' );
			block.className = 'wb-embed wb-embed-quotation mathjax_ignore';
			if ( lang ) {
				block.setAttribute( 'lang', lang );
			}
			if ( typeof html === 'string' ) {
				var tmp = document.createElement( 'div' );
				tmp.innerHTML = html;
				while ( tmp.firstChild ) {
					block.appendChild( tmp.firstChild );
				}
			} else {
				block.textContent = wikitext;
			}
			$content.empty().append( block );
			if ( mw.embeddableContent && mw.embeddableContent.typesetInlineMath ) {
				mw.embeddableContent.typesetInlineMath( block );
			}
		} ).fail( function () {
			if ( $content[ 0 ].wbNoteSeq !== seq ) {
				return;
			}
			var block = document.createElement( 'blockquote' );
			block.className = 'wb-embed wb-embed-quotation';
			block.textContent = wikitext;
			$content.empty().append( block );
		} );
	}

	// ------------------------------------------------------------- provenance

	function splitIds( value ) {
		var seen = {};
		var out = [];
		String( value || '' ).split( /[,;]\s*/ ).forEach( function ( segment ) {
			var id = String( segment || '' ).trim().toUpperCase();
			if ( ID_PATTERN.test( id ) && !seen[ id ] ) {
				seen[ id ] = true;
				out.push( id );
			}
		} );
		return out;
	}

	function labelsFor( ids ) {
		if ( ids.length === 0 ) {
			return Promise.resolve( {} );
		}
		var lang = mw.config.get( 'wgUserLanguage' ) || 'en';
		var chunks = [];
		for ( var i = 0; i < ids.length; i += API_BATCH ) {
			chunks.push( ids.slice( i, i + API_BATCH ) );
		}
		return Promise.all( chunks.map( function ( chunk ) {
			return new mw.Api().get( {
				action: 'wbgetentities',
				ids: chunk.join( '|' ),
				props: 'labels|sitelinks',
				languages: lang + '|en|mul',
				sitefilter: 'wikibase',
				format: 'json'
			} ).then( function ( data ) {
				var result = {};
				var entities = ( data && data.entities ) || {};
				Object.keys( entities ).forEach( function ( id ) {
					var entity = entities[ id ] || {};
					var labels = entity.labels || {};
					var label = null;
					[ lang, 'en', 'mul' ].some( function ( code ) {
						if ( labels[ code ] && labels[ code ].value ) {
							label = labels[ code ].value;
							return true;
						}
						return false;
					} );
					if ( label === null ) {
						var keys = Object.keys( labels );
						if ( keys.length ) {
							label = labels[ keys[ 0 ] ].value;
						}
					}
					var sitelinks = entity.sitelinks || {};
					result[ id ] = {
						label: label,
						page: sitelinks.wikibase ? sitelinks.wikibase.title : null
					};
				} );
				return result;
			}, function () {
				return {};
			} );
		} ) ).then( function ( parts ) {
			return parts.reduce( function ( acc, part ) {
				return Object.assign( acc, part );
			}, {} );
		} );
	}

	function authorNodes( ids, info ) {
		return ids.map( function ( id ) {
			return ( info[ id ] && info[ id ].label ) || id;
		} );
	}

	function sourceNodes( ids, info, asLinks ) {
		return ids.map( function ( id ) {
			var label = ( info[ id ] && info[ id ].label ) || id;
			var page = info[ id ] && info[ id ].page;
			if ( asLinks && page ) {
				var a = document.createElement( 'a' );
				a.href = mw.util.getUrl( page );
				a.textContent = label;
				return a;
			}
			return label;
		} );
	}

	function renderProvenance( $el, authors, sources, asLinks ) {
		$el.empty();
		if ( authors.length === 0 && sources.length === 0 ) {
			$el.prop( 'hidden', true );
			return;
		}
		$el.prop( 'hidden', false );
		if ( KIND === 'quotation' ) {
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
					var span = document.createElement( 'span' );
					span.className = 'wb-form-preview-source';
					if ( source instanceof Node ) {
						span.appendChild( source );
					} else {
						span.textContent = source;
					}
					$el.append( span );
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

	function refreshProvenance( $el, el ) {
		var authorIds = splitIds( fieldValue( 'attributedTo' ) );
		var sourceIds = splitIds( fieldValue( 'source' ) );
		var seq = nextNoteSeq( el );
		labelsFor( authorIds.concat( sourceIds ) ).then( function ( info ) {
			if ( el.wbNoteSeq !== seq ) {
				return;
			}
			var authors = authorNodes( authorIds, info );
			var sources = sourceNodes( sourceIds, info, KIND === 'quotation' );
			renderProvenance( $el, authors, sources, KIND === 'quotation' );
		} );
	}

	// ------------------------------------------------------------------ init

	$( function () {
		var $box = $( '#wb-form-preview-box' );
		var $content = $( '#wb-form-preview-content' );
		var $provenance = $( '#wb-form-preview-provenance' );
		if ( !$box.length || !$content.length || !KIND ) {
			return;
		}
		var $input = $( findInput( 'payload' ) );
		if ( !$input.length ) {
			return;
		}
		var $noteInput = $( findInput( 'note' ) );
		var $preNoteInput = $( findInput( 'preNote' ) );
		var $noteWrap = $( '#wb-form-preview-note-wrap' );
		var $note = $( '#wb-form-preview-note' );
		var $preNoteWrap = $( '#wb-form-preview-prenote-wrap' );
		var $preNote = $( '#wb-form-preview-prenote' );

		var btn = new OO.ui.ButtonWidget( {
			id: 'wb-form-preview',
			label: mw.msg( 'embeddablecontent-add-math-preview' ),
			flags: [ 'progressive' ],
			classes: [ 'wb-form-preview-btn' ]
		} );
		btn.on( 'click', function () {
			var payload = String( $input.val() || '' );
			if ( KIND === 'math' ) {
				if ( contentIsWikitext() ) {
					renderWikitextContent( $box, $content, payload );
				} else {
					renderMath( $box, $content );
				}
			} else if ( KIND === 'code' ) {
				renderCode( $content, payload, fieldValue( 'lexer' ) );
			} else if ( KIND === 'quotation' ) {
				renderQuotation( $content, payload, fieldValue( 'language' ) );
			}
			if ( KIND === 'math' ) {
				// Free-wikitext content already parses the payload; the notes
				// keep their own blocks above and below it.
				renderNoteBlock( $preNoteWrap, $preNote, $preNoteInput );
				renderNoteBlock( $noteWrap, $note, $noteInput );
			}
			refreshProvenance( $provenance, $provenance[ 0 ] );
			$box.prop( 'hidden', false );
		} );
		// Preview button above the form's submit button.
		$( '.mw-htmlform-submit' ).first().before( btn.$element );

		// The Content-format toggle is an OOUI RadioSelectInputWidget: the
		// visible radios carry no name and the selected value rides a hidden
		// state input, which does not emit a DOM change. Delegate the click/
		// change on the field wrapper and read the value on the next tick.
		$( document ).on( 'click change', '#mw-input-wpcontentIsWikitext', function () {
			window.setTimeout( updatePreviewTitle, 0 );
		} );
		updatePreviewTitle();
	} );
}() );
