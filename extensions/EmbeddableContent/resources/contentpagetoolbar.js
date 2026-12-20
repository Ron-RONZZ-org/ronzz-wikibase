/**
 * Classic content-page / Template-page action toolbar, rendered INLINE to the
 * right of the page title (the File: page copy-button pattern). Its actions:
 *
 *   - "Copy internal mention" — copies `[[Page name]]` so an editor can link
 *     to this page from anywhere on the wiki (the snippet is resolved by
 *     Hooks + Spec\MentionSnippet into wbReferenceSnippet);
 *   - "Copy category tag" — Category: pages only (wbCategoryTag): copies
 *     `[[Category:Foo]]` (NO leading colon) so an editor can add a page to
 *     the category;
 *   - "Copy embed code" — Template: pages only (wbTemplateSnippet): copies
 *     the transclusion snippet `{{Template name}}`;
 *   - "Copy citation" — opens the shared citation popup
 *     (resources/citationpopup.js) for the PAGE itself (wbCitePage): its
 *     title, canonical URL and last-revision date, formatted in APA /
 *     Vancouver / BibTeX / RIS.
 *
 * The module is deliberately generic (a page-title action toolbar): future
 * page-level actions join the same inline row.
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

	mw.loader.using( [ 'mediawiki.notification', 'mediawiki.util' ] ).then( function () {
		var snippet = mw.config.get( 'wbReferenceSnippet' );
		var capitalizedSnippet = mw.config.get( 'wbReferenceSnippetCapitalized' ) || snippet;
		var categoryTag = mw.config.get( 'wbCategoryTag' );
		var citePage = mw.config.get( 'wbCitePage' );
		var templateSnippet = mw.config.get( 'wbTemplateSnippet' );
		if ( ( !snippet && !categoryTag && !citePage && !templateSnippet )
			|| $( '#firstHeading' ).length === 0
		) {
			return;
		}
		if ( $( '#ca-wb-content-copymention' ).length > 0
			|| $( '#ca-wb-content-copycategory' ).length > 0
			|| $( '#ca-wb-content-copycite' ).length > 0
			|| $( '#ca-wb-template-copyembed' ).length > 0
		) {
			return;
		}
		// The shared inline title-bar row (also used by print.js and the
		// Animation:/GeoGebra: page toolbars).
		var toolbar = mw.embeddableContent.toolbar;
		var $toolbar = toolbar.inlineRow();

		if ( snippet ) {
			var $mention = $( '<button>' )
				.attr( 'id', 'ca-wb-content-copymention' )
				.attr( 'type', 'button' )
				.addClass( 'wb-embed-toolbar-btn' )
				.attr( 'title', mw.msg( 'embeddablecontent-contentpage-copymention-hint' ) )
				.text( mw.msg( 'embeddablecontent-contentpage-copymention' ) )
				.on( 'click', function () { copyText( snippet ); } );
			mw.embeddableContent.mentionContext.attach( $mention, {
				plain: function () { return snippet; },
				capitalized: function () { return capitalizedSnippet; },
				copy: copyText
			} );
			toolbar.add( $toolbar, $mention, toolbar.ORDER.mention );
		}

		if ( categoryTag ) {
			var $category = $( '<button>' )
				.attr( 'id', 'ca-wb-content-copycategory' )
				.attr( 'type', 'button' )
				.addClass( 'wb-embed-toolbar-btn' )
				.attr( 'title', mw.msg( 'embeddablecontent-contentpage-copycategory-hint' ) )
				.text( mw.msg( 'embeddablecontent-contentpage-copycategory' ) )
				.on( 'click', function () { copyText( categoryTag ); } );
			toolbar.add( $toolbar, $category, toolbar.ORDER.categoryTag );
		}

		if ( templateSnippet ) {
			var $embed = $( '<button>' )
				.attr( 'id', 'ca-wb-template-copyembed' )
				.attr( 'type', 'button' )
				.addClass( 'wb-embed-toolbar-btn' )
				.attr( 'title', mw.msg( 'embeddablecontent-contentpage-copyembed-hint' ) )
				.text( mw.msg( 'embeddablecontent-gadget-copyembed' ) )
				.on( 'click', function () { copyText( templateSnippet ); } );
			toolbar.add( $toolbar, $embed, toolbar.ORDER.embed );
		}

		if ( citePage ) {
			var $cite = $( '<button>' )
				.attr( 'id', 'ca-wb-content-copycite' )
				.attr( 'type', 'button' )
				.addClass( 'wb-embed-toolbar-btn' )
				.attr( 'title', mw.msg( 'embeddablecontent-contentpage-copycite-hint' ) )
				.text( mw.msg( 'embeddablecontent-gadget-copycitation' ) )
				.on( 'click', function () {
					mw.embeddableContent.citationPopup.open( $cite, { page: citePage } );
				} );
			toolbar.add( $toolbar, $cite, toolbar.ORDER.citation );
		}
	} );
}() );
