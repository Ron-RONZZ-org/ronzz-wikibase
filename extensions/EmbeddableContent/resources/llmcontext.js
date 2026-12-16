/**
 * "Copy LLM context" page-toolbar button.
 *
 * Copies `Reference: <LLM-friendly URL>` where the URL is the page's
 * `?action=raw&templates=expand` endpoint (templates, embedded content and
 * `<ref>` citations recursively expanded — see Hooks::onRawPageViewBeforeOutput
 * and Spec\NestedRefExpansion).
 */
( function () {
	'use strict';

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

	$( function () {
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
		var $toolbar = mw.config.get( 'wbPrintToolbar' ) === 'content'
			? toolbar.inlineRow()
			: toolbar.getRow();
		var $button = $( '<button>' )
			.attr( 'id', 'ca-wb-llmcontext' )
			.attr( 'type', 'button' )
			.addClass( 'wb-embed-toolbar-btn' )
			.attr( 'title', mw.msg( 'embeddablecontent-contentpage-llmcontext-hint' ) )
			.text( mw.msg( 'embeddablecontent-contentpage-llmcontext' ) )
			.on( 'click', function () {
				copyText( 'Reference: ' + url );
			} );
		toolbar.add( $toolbar, $button, toolbar.ORDER.llmContext );
	} );
}() );
