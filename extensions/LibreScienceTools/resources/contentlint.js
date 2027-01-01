/**
 * Content lint toolbar badge (editors only).
 *
 * Server-side, Hooks::wireContentLint() lints the page and, for editors of a
 * page with problems, prepends a collapsible warning banner and sets
 * `wbContentLint` ({ count, problems, specialPage }). This module adds the
 * matching "Lint (N)" button to the page-title toolbar; clicking it opens a
 * popup listing the same problems (line, message, hint, source excerpt).
 */
( function () {
	'use strict';

	var config = mw.config.get( 'wbContentLint' );
	if ( !config || !config.count ) {
		return;
	}

	mw.loader.using( [ 'mediawiki.util', 'ext.libreScienceTools.toolbar' ] ).then( function () {
		if ( $( '#ca-wb-content-lint' ).length > 0 || $( '#firstHeading' ).length === 0 ) {
			return;
		}
		var toolbar = mw.libreScienceTools.toolbar;
		var $row = toolbar.inlineRow();
		var $button = $( '<button>' )
			.attr( 'id', 'ca-wb-content-lint' )
			.attr( 'type', 'button' )
			.addClass( 'wb-embed-toolbar-btn wb-contentlint-btn' )
			.attr( 'title', mw.msg( 'libresciencetools-contentlint-hint' ) )
			.text( mw.msg( 'libresciencetools-contentlint-badge', config.count ) )
			.on( 'click', function ( e ) {
				e.preventDefault();
				togglePopup( $button );
			} );
		toolbar.add( $row, $button, toolbar.ORDER.lint );
	} );

	function buildPopup() {
		var $popup = $( '<div>' )
			.attr( 'id', 'wb-contentlint-popup' )
			.attr( 'role', 'dialog' )
			.addClass( 'wb-contentlint-popup' );
		var $header = $( '<div>' ).addClass( 'wb-contentlint-popup-header' );
		$header.append(
			$( '<strong>' ).text( mw.msg( 'libresciencetools-contentlint-popup-title' ) )
		);
		$header.append(
			$( '<button>' )
				.attr( 'type', 'button' )
				.addClass( 'wb-contentlint-popup-close' )
				.attr( 'aria-label', mw.msg( 'libresciencetools-contentlint-popup-close' ) )
				.text( '×' )
				.on( 'click', function () {
					$popup.remove();
				} )
		);
		$popup.append( $header );

		var $list = $( '<ul>' ).addClass( 'wb-contentlint-list' );
		( config.problems || [] ).forEach( function ( problem ) {
			var $item = $( '<li>' );
			$item.append(
				$( '<span>' )
					.addClass( 'wb-contentlint-loc' )
					.text( 'L' + problem.line + ':' + problem.column + ' (' + problem.rule + ')' )
			);
			$item.append( $( '<div>' ).addClass( 'wb-contentlint-msg' ).text( problem.message ) );
			if ( problem.hint ) {
				$item.append( $( '<div>' ).addClass( 'wb-contentlint-hint' ).text( problem.hint ) );
			}
			$item.append(
				$( '<div>' )
					.addClass( 'wb-contentlint-excerpt' )
					.append( buildExcerpt( problem ) )
			);
			$list.append( $item );
		} );
		$popup.append( $list );

		if ( config.repairUrl ) {
			$popup.append(
				$( '<p>' ).append(
					$( '<a>' )
						.attr( 'href', config.repairUrl )
						.addClass( 'mw-ui-button mw-ui-progressive wb-contentlint-repair' )
						.text( mw.msg( 'libresciencetools-contentlint-repair' ) )
				)
			);
		}
		if ( config.specialPage ) {
			$popup.append(
				$( '<p>' ).append(
					$( '<a>' )
						.attr( 'href', config.specialPage )
						.text( mw.msg( 'libresciencetools-contentlint-special-link' ) )
				)
			);
		}
		return $popup;
	}

	/**
	 * The excerpt with the offending token marked. The config's highlight
	 * offsets are character (UTF-8 code point) offsets — the same index
	 * space as the JS string here for BMP text; slice by code points to stay
	 * correct for astral characters too.
	 */
	function buildExcerpt( problem ) {
		var $code = $( '<code>' );
		var excerpt = problem.excerpt || '';
		var start = problem.highlightStart || 0;
		var length = problem.highlightLength || 0;
		if ( length <= 0 || start < 0 || start >= excerpt.length ) {
			return $code.text( excerpt );
		}
		var prefix = Array.from( excerpt ).slice( 0, start ).join( '' );
		var mark = Array.from( excerpt ).slice( start, start + length ).join( '' );
		var suffix = Array.from( excerpt ).slice( start + length ).join( '' );
		$code.append( document.createTextNode( prefix ) );
		$code.append( $( '<mark>' ).addClass( 'wb-contentlint-mark' ).text( mark ) );
		$code.append( document.createTextNode( suffix ) );
		return $code;
	}

	function togglePopup( $button ) {
		var $existing = $( '#wb-contentlint-popup' );
		if ( $existing.length > 0 ) {
			$existing.remove();
			return;
		}
		var $popup = buildPopup();
		$popup.insertAfter( $button );
	}
}() );
