/**
 * Home page "May we suggest" random-page row.
 *
 * Fetches a handful of random main-namespace pages client-side so the home
 * page can stay parser-cached and the suggestions vary per visit. File icons
 * (wb_page_icon = File:...) are resolved in a second batch imageinfo call;
 * named icons and pages without icons use a small folder fallback.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	var FALLBACK_ICON = '<svg class="wb-portal-icon wb-portal-icon--symbolic"'
		+ ' xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="48" height="48"'
		+ ' aria-hidden="true"><path fill="currentColor"'
		+ ' d="M1.5 3.5A1.5 1.5 0 0 1 3 2h3.1l1.4 1.5H13A1.5 1.5 0 0 1 14.5 5v7A1.5 1.5 0 0 1 13 13.5H3A1.5 1.5 0 0 1 1.5 12V3.5Z"/>'
		+ '</svg>';

	function normalizeTitle( title ) {
		return String( title ).replace( /_/g, ' ' );
	}

	function iconNode( url, alt ) {
		var iconWrap = document.createElement( 'span' );
		iconWrap.className = 'wb-portal-tile-icon';
		if ( url ) {
			var img = document.createElement( 'img' );
			img.className = 'wb-portal-icon wb-portal-icon--file';
			img.src = url;
			img.width = 48;
			img.height = 48;
			img.alt = alt;
			img.loading = 'lazy';
			iconWrap.appendChild( img );
		} else {
			iconWrap.innerHTML = FALLBACK_ICON;
		}
		return iconWrap;
	}

	function tileNode( page, iconUrl ) {
		var link = document.createElement( 'a' );
		link.className = 'wb-portal-tile';
		link.href = page.fullurl
			|| ( '/wiki/' + encodeURIComponent( page.title.replace( / /g, '_' ) ) );
		link.appendChild( iconNode( iconUrl, '' ) );
		var label = document.createElement( 'span' );
		label.className = 'wb-portal-tile-label';
		label.textContent = page.title;
		link.appendChild( label );
		return link;
	}

	function render( grid, pages, imageUrls ) {
		grid.textContent = '';
		pages.forEach( function ( page ) {
			var iconValue = page.pageprops && page.pageprops.wb_page_icon;
			var url = null;
			if ( typeof iconValue === 'string'
				&& /^file\s*:/i.test( iconValue ) ) {
				url = imageUrls[ normalizeTitle( iconValue ) ] || null;
			}
			grid.appendChild( tileNode( page, url ) );
		} );
	}

	function init() {
		var section = document.querySelector( '[data-wb-portal-suggestions]' );
		if ( !section || !window.mw || !mw.Api ) {
			return;
		}
		var grid = section.querySelector( '[data-wb-portal-suggestion-grid]' );
		var status = section.querySelector( '[data-wb-portal-suggestion-status]' );
		if ( !grid ) {
			return;
		}
		var limit = parseInt( section.getAttribute( 'data-wb-portal-suggestions' ) || '6', 10 ) || 6;
		var api = new mw.Api();

		api.get( {
			action: 'query',
			formatversion: 2,
			generator: 'random',
			grnnamespace: 0,
			grnlimit: limit,
			prop: 'pageprops|info',
			inprop: 'url',
			ppprop: 'wb_page_icon'
		} ).then( function ( data ) {
			var pages = ( data && data.query && data.query.pages ) || [];
			if ( !Array.isArray( pages ) || pages.length === 0 ) {
				return;
			}
			var fileTitles = [];
			pages.forEach( function ( page ) {
				var value = page.pageprops && page.pageprops.wb_page_icon;
				if ( typeof value === 'string' && /^file\s*:/i.test( value ) ) {
					fileTitles.push( normalizeTitle( value ) );
				}
			} );
			var imagePromise = Promise.resolve( {} );
			if ( fileTitles.length > 0 ) {
				imagePromise = api.get( {
					action: 'query',
					formatversion: 2,
					prop: 'imageinfo',
					iiprop: 'url',
					iiurlwidth: 96,
					titles: fileTitles.join( '|' )
				} ).then( function ( imageData ) {
					var urls = {};
					var imagePages = ( imageData && imageData.query && imageData.query.pages ) || [];
					imagePages.forEach( function ( page ) {
						var info = page.imageinfo && page.imageinfo[ 0 ];
						if ( !info ) {
							return;
						}
						urls[ normalizeTitle( page.title ) ] = info.thumburl || info.url || null;
					} );
					return urls;
				} ).catch( function () {
					return {};
				} );
			}
			return imagePromise.then( function ( imageUrls ) {
				render( grid, pages, imageUrls );
			} );
		} ).catch( function () {
			if ( status ) {
				status.hidden = false;
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
