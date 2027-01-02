/**
 * "Copy LLM context" page-toolbar dropdown.
 *
 * Opens a menu with three ways to hand this page to an LLM:
 *   - "Link only"      → the page's LLM-friendly URL;
 *   - "Full text"      → the URL's response body (the expanded wikitext, or
 *                        the entity JSON on Item:/Property: pages);
 *   - "Prompt snippet" → `Reference: <url>` (the original copy format).
 *
 * The URL is the page's `?action=raw&templates=expand` endpoint (templates,
 * embedded content and `<ref>` citations recursively expanded — see
 * Hooks::onRawPageViewBeforeOutput and Spec\NestedRefExpansion). Wikibase
 * entity pages carry Special:EntityData/<id>.json instead: their content
 * model rejects action=raw. `Hooks::wireLLMContext` sets `wbLLMContextUrl`
 * and `wbLLMContextToolbar` (`file` / `embed` / `content`).
 */
( function () {
	'use strict';

	var activePopup = null;

	/**
	 * The Source item's APA citation (server config var; empty elsewhere).
	 * Source LLM-context copies put it above the Reference line, matching
	 * the raw source-text endpoint's body.
	 */
	function citationPrefix() {
		var citation = String( mw.config.get( 'wbLLMContextCitation' ) || '' ).trim();
		return citation ? citation + '\n\n' : '';
	}

	function closeActive() {
		if ( activePopup ) {
			activePopup.$element.remove();
			activePopup = null;
		}
	}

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

	/**
	 * Copy one of the three LLM-context options for a fully resolved target
	 * URL (token already appended). Shared with the per-section "Copy LLM
	 * context" flyout (resources/sectionactions.js).
	 *
	 * @param {string} key 'link' | 'fulltext' | 'snippet'
	 * @param {string} url the target URL
	 */
	function copyOption( key, url ) {
		if ( key === 'snippet' ) {
			return copyText( citationPrefix() + 'Reference: ' + url );
		}
		if ( key === 'fulltext' ) {
			return fetchText( url ).then( copyText ).catch( function ( err ) {
				mw.notify(
					mw.msg(
						err && err.message === 'HTTP 403'
							? 'libresciencetools-llmcontext-forbidden'
							: 'libresciencetools-llmcontext-failed'
					),
					{ type: 'error' }
				);
			} );
		}
		return copyText( url );
	}

	/**
	 * The access token minted for an access-gated resource (empty when the
	 * resource is public). The token is valid for any part of the same
	 * resource until it expires.
	 */
	function tokenValue() {
		return String( mw.config.get( 'wbLLMContextToken' ) || '' );
	}

	/** Attach the access token as the wbllmtoken query parameter (keeps any #fragment last). */
	function withToken( url ) {
		var token = tokenValue();
		if ( !token ) {
			return url;
		}
		var hash = '';
		var i = url.indexOf( '#' );
		if ( i >= 0 ) {
			hash = url.slice( i );
			url = url.slice( 0, i );
		}
		return url + ( url.indexOf( '?' ) >= 0 ? '&' : '?' )
			+ 'wbllmtoken=' + encodeURIComponent( token ) + hash;
	}

	/** Fetch the LLM-friendly URL body (same-origin session cookies apply). */
	function fetchText( url ) {
		return fetch( url, { credentials: 'same-origin' } ).then( function ( response ) {
			if ( !response.ok ) {
				throw new Error( 'HTTP ' + response.status );
			}
			return response.text();
		} );
	}

	function openMenu( $anchor, url ) {
		closeActive();
		var options = [
			{ key: 'link', label: 'libresciencetools-llmcontext-link' },
			{ key: 'fulltext', label: 'libresciencetools-llmcontext-fulltext' },
			{ key: 'snippet', label: 'libresciencetools-llmcontext-snippet' }
		];
		var $content = $( '<div class="wb-llmcontext-menu"></div>' );

		// Source: pages with an extracted access file: optional page-range
		// and section-range fields build one /page/N[-M] or /section/N[-M]
		// suffix on the raw endpoint (one range per URL).
		function addRangeRow( kind, labelKey, hintKey, max ) {
			var enabled = !!mw.config.get(
				kind === 'page' ? 'wbLLMContextPageRange' : 'wbLLMContextSectionRange'
			);
			if ( !enabled ) {
				return null;
			}
			var prefix = kind === 'page' ? 'page' : 'section';
			var containerClass = kind === 'page' ? 'wb-llmcontext-pagerange' : 'wb-llmcontext-sectionrange';
			var fromInput = new OO.ui.TextInputWidget( {
				type: 'number',
				placeholder: mw.msg( 'libresciencetools-llmcontext-' + prefix + '-from' ),
				classes: [ 'wb-llmcontext-' + prefix + '-from' ]
			} );
			var toInput = new OO.ui.TextInputWidget( {
				type: 'number',
				placeholder: mw.msg( 'libresciencetools-llmcontext-' + prefix + '-to' ),
				classes: [ 'wb-llmcontext-' + prefix + '-to' ]
			} );
			var label = mw.msg( labelKey );
			if ( max > 0 ) {
				label += ' ' + mw.msg( 'libresciencetools-llmcontext-range-max', String( max ) );
			}
			var $label = $( '<span class="wb-llmcontext-range-label"></span>' )
				.text( label )
				.attr( 'title', mw.msg( hintKey ) );
			var $range = $( '<div class="' + containerClass + '"></div>' ).append(
				$label,
				fromInput.$element,
				$( '<span class="wb-llmcontext-range-sep">–</span>' ),
				toInput.$element
			);
			$content.append( $range );
			return { from: fromInput, to: toInput, max: max };
		}

		var pageMax = parseInt( mw.config.get( 'wbLLMContextPageRangeMax' ), 10 ) || 0;
		var sectionMax = parseInt( mw.config.get( 'wbLLMContextSectionRangeMax' ), 10 ) || 0;
		var pageRow = addRangeRow(
			'page', 'libresciencetools-llmcontext-pagerange',
			'libresciencetools-llmcontext-pagerange-hint', pageMax
		);
		var sectionRow = addRangeRow(
			'section', 'libresciencetools-llmcontext-sectionrange',
			'libresciencetools-llmcontext-sectionrange-hint', sectionMax
		);
		if ( pageRow || sectionRow ) {
			$content.append(
				$( '<div class="wb-llmcontext-range-hint"></div>' )
					.text( mw.msg( 'libresciencetools-llmcontext-range-hint' ) )
			);
		}
		if ( tokenValue() ) {
			$content.append(
				$( '<div class="wb-llmcontext-token-hint"></div>' )
					.text( mw.msg(
						'libresciencetools-llmcontext-token-hint',
						String( mw.config.get( 'wbLLMContextTokenValidity' ) || '' )
					) )
			);
		}

		// Read one range row: { empty: true }, { error: key, arg: max } or
		// { from: n, to: n }.
		function readRange( row, orderKey, outOfRangeKey ) {
			if ( !row ) {
				return { empty: true };
			}
			var fromRaw = String( row.from.getValue() || '' ).trim();
			var toRaw = String( row.to.getValue() || '' ).trim();
			if ( fromRaw === '' && toRaw === '' ) {
				return { empty: true };
			}
			if ( !/^\d+$/.test( fromRaw ) ) {
				return { error: outOfRangeKey, arg: row.max };
			}
			var from = parseInt( fromRaw, 10 );
			var to = from;
			if ( toRaw !== '' ) {
				if ( !/^\d+$/.test( toRaw ) ) {
					return { error: outOfRangeKey, arg: row.max };
				}
				to = parseInt( toRaw, 10 );
			}
			if ( row.max > 0 && ( from < 1 || from > row.max || to > row.max ) ) {
				return { error: outOfRangeKey, arg: row.max };
			}
			if ( from < 1 ) {
				return { error: outOfRangeKey, arg: row.max };
			}
			if ( to < from ) {
				return { error: orderKey };
			}
			return { from: from, to: to };
		}

		function targetUrl() {
			var page = readRange(
				pageRow,
				'libresciencetools-llmcontext-pagerange-order',
				'libresciencetools-llmcontext-pagerange-outofrange'
			);
			var section = readRange(
				sectionRow,
				'libresciencetools-llmcontext-sectionrange-order',
				'libresciencetools-llmcontext-sectionrange-outofrange'
			);
			if ( page.error ) {
				return page;
			}
			if ( section.error ) {
				return section;
			}
			if ( !page.empty && !section.empty ) {
				return { error: 'libresciencetools-llmcontext-range-both' };
			}
			if ( !page.empty ) {
				return withToken(
					url + '/page/' + page.from + ( page.to !== page.from ? '-' + page.to : '' )
				);
			}
			if ( !section.empty ) {
				return withToken(
					url + '/section/' + section.from
						+ ( section.to !== section.from ? '-' + section.to : '' )
				);
			}
			return withToken( url );
		}

		options.forEach( function ( option ) {
			var button = new OO.ui.ButtonWidget( {
				label: mw.msg( option.label ),
				framed: false,
				classes: [ 'wb-llmcontext-option' ]
			} );
			button.$element.attr( 'data-llmcontext-option', option.key );
			button.on( 'click', function () {
				var target = targetUrl();
				if ( target && target.error ) {
					mw.notify(
						target.arg !== undefined
							? mw.msg( target.error, String( target.arg ) )
							: mw.msg( target.error ),
						{ type: 'error' }
					);
					return;
				}
				closeActive();
				copyOption( option.key, target );
			} );
			$content.append( button.$element );
		} );
		var popup = new OO.ui.PopupWidget( {
			$content: $content,
			$floatableContainer: $anchor,
			padded: true,
			autoFlip: true,
			head: true,
			label: mw.msg( 'libresciencetools-contentpage-llmcontext' )
		} );
		popup.on( 'toggle', function ( visible ) {
			if ( !visible ) {
				popup.$element.remove();
				if ( activePopup === popup ) {
					activePopup = null;
				}
			}
		} );
		$( document.body ).append( popup.$element );
		activePopup = popup;
		popup.toggle( true );
	}

	function addButton( $toolbar, toolbar, url ) {
		if ( $( '#ca-wb-llmcontext' ).length > 0 ) {
			return;
		}
		var $button = $( '<button>' )
			.attr( 'id', 'ca-wb-llmcontext' )
			.attr( 'type', 'button' )
			.attr( 'aria-haspopup', 'true' )
			.addClass( 'wb-embed-toolbar-btn wb-llmcontext-btn' )
			.attr( 'title', mw.msg( 'libresciencetools-contentpage-llmcontext-hint' ) )
			.text( mw.msg( 'libresciencetools-contentpage-llmcontext' ) )
			.on( 'click', function () { openMenu( $( this ), url ); } );
		toolbar.add( $toolbar, $button, toolbar.ORDER.llmContext );
	}

	mw.libreScienceTools = mw.libreScienceTools || {};
	mw.libreScienceTools.llmContext = {
		copyOption: copyOption,
		withToken: withToken
	};

	function init() {
		var url = mw.config.get( 'wbLLMContextUrl' );
		if ( !url || $( '#firstHeading' ).length === 0 ) {
			return;
		}
		if ( $( '#ca-wb-llmcontext' ).length > 0 ) {
			return;
		}
		var toolbar = mw.libreScienceTools && mw.libreScienceTools.toolbar;
		if ( !toolbar ) {
			return;
		}
		var surface = mw.config.get( 'wbLLMContextToolbar' );
		if ( surface === 'file' ) {
			// The File: toolbar is built by resources/filepage.js; join it
			// once it exists (the libreScienceTools.fileToolbarReady hook).
			var $fileToolbar = $( '.wb-file-toolbar' ).first();
			if ( $fileToolbar.length > 0 ) {
				addButton( $fileToolbar, toolbar, url );
				return;
			}
			mw.hook( 'libreScienceTools.fileToolbarReady' ).add( function ( $row ) {
				if ( $row && $( '#ca-wb-llmcontext' ).length === 0 ) {
					addButton( $row, toolbar, url );
				}
			} );
			return;
		}
		var $toolbar = surface === 'embed' ? toolbar.getRow() : toolbar.inlineRow();
		addButton( $toolbar, toolbar, url );
	}

	$( function () {
		mw.loader.using( [ 'mediawiki.notification', 'oojs-ui' ] ).then( init );
	} );
}() );
