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
		options.forEach( function ( option ) {
			var button = new OO.ui.ButtonWidget( {
				label: mw.msg( option.label ),
				framed: false,
				classes: [ 'wb-llmcontext-option' ]
			} );
			button.$element.attr( 'data-llmcontext-option', option.key );
			button.on( 'click', function () {
				closeActive();
				if ( option.key === 'link' ) {
					copyText( url );
				} else if ( option.key === 'snippet' ) {
					copyText( 'Reference: ' + url );
				} else {
					fetchText( url ).then( copyText ).catch( function () {
						mw.notify(
							mw.msg( 'embeddablecontent-llmcontext-failed' ),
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
