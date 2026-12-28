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
			{ key: 'link', label: 'embeddablecontent-llmcontext-link' },
			{ key: 'fulltext', label: 'embeddablecontent-llmcontext-fulltext' },
			{ key: 'snippet', label: 'embeddablecontent-llmcontext-snippet' }
		];
		var $content = $( '<div class="wb-llmcontext-menu"></div>' );

		// Source: pages with an extracted access file: optional page-range
		// fields build the /page/N or /page/N-M suffix on the raw endpoint.
		var rangeEnabled = !!mw.config.get( 'wbLLMContextPageRange' );
		var fromInput = null;
		var toInput = null;
		if ( rangeEnabled ) {
			fromInput = new OO.ui.TextInputWidget( {
				type: 'number',
				placeholder: mw.msg( 'embeddablecontent-llmcontext-page-from' ),
				classes: [ 'wb-llmcontext-page-from' ]
			} );
			toInput = new OO.ui.TextInputWidget( {
				type: 'number',
				placeholder: mw.msg( 'embeddablecontent-llmcontext-page-to' ),
				classes: [ 'wb-llmcontext-page-to' ]
			} );
			var $range = $( '<div class="wb-llmcontext-pagerange"></div>' );
			var $label = $( '<span class="wb-llmcontext-pagerange-label"></span>' )
				.text( mw.msg( 'embeddablecontent-llmcontext-pagerange' ) )
				.attr( 'title', mw.msg( 'embeddablecontent-llmcontext-pagerange-hint' ) );
			$range.append(
				$label,
				fromInput.$element,
				$( '<span class="wb-llmcontext-pagerange-sep">–</span>' ),
				toInput.$element
			);
			$content.append( $range );
		}

		function targetUrl() {
			if ( !rangeEnabled ) {
				return url;
			}
			var fromRaw = String( fromInput.getValue() || '' ).trim();
			var toRaw = String( toInput.getValue() || '' ).trim();
			if ( fromRaw === '' && toRaw === '' ) {
				return url;
			}
			if ( !/^\d+$/.test( fromRaw ) ) {
				return null;
			}
			var from = parseInt( fromRaw, 10 );
			var to = from;
			if ( toRaw !== '' ) {
				if ( !/^\d+$/.test( toRaw ) ) {
					return null;
				}
				to = parseInt( toRaw, 10 );
			}
			if ( from < 1 || to < from ) {
				return null;
			}
			return url + '/page/' + from + ( to !== from ? '-' + to : '' );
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
				if ( target === null ) {
					mw.notify(
						mw.msg( 'embeddablecontent-llmcontext-pagerange-invalid' ),
						{ type: 'error' }
					);
					return;
				}
				closeActive();
				if ( option.key === 'link' ) {
					copyText( target );
				} else if ( option.key === 'snippet' ) {
					copyText( citationPrefix() + 'Reference: ' + target );
				} else {
					fetchText( target ).then( copyText ).catch( function ( err ) {
						mw.notify(
							mw.msg(
								err && err.message === 'HTTP 403'
									? 'embeddablecontent-llmcontext-forbidden'
									: 'embeddablecontent-llmcontext-failed'
							),
							{ type: 'error' }
						);
					} );
				}
			} );
			$content.append( button.$element );
		} );
		var popup = new OO.ui.PopupWidget( {
			$content: $content,
			$floatableContainer: $anchor,
			padded: true,
			autoFlip: true,
			head: true,
			label: mw.msg( 'embeddablecontent-contentpage-llmcontext' )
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
			.attr( 'title', mw.msg( 'embeddablecontent-contentpage-llmcontext-hint' ) )
			.text( mw.msg( 'embeddablecontent-contentpage-llmcontext' ) )
			.on( 'click', function () { openMenu( $( this ), url ); } );
		toolbar.add( $toolbar, $button, toolbar.ORDER.llmContext );
	}

	function init() {
		var url = mw.config.get( 'wbLLMContextUrl' );
		if ( !url || $( '#firstHeading' ).length === 0 ) {
			return;
		}
		if ( $( '#ca-wb-llmcontext' ).length > 0 ) {
			return;
		}
		var toolbar = mw.embeddableContent && mw.embeddableContent.toolbar;
		if ( !toolbar ) {
			return;
		}
		var surface = mw.config.get( 'wbLLMContextToolbar' );
		if ( surface === 'file' ) {
			// The File: toolbar is built by resources/filepage.js; join it
			// once it exists (the embeddableContent.fileToolbarReady hook).
			var $fileToolbar = $( '.wb-file-toolbar' ).first();
			if ( $fileToolbar.length > 0 ) {
				addButton( $fileToolbar, toolbar, url );
				return;
			}
			mw.hook( 'embeddableContent.fileToolbarReady' ).add( function ( $row ) {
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
