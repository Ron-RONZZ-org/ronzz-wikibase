/**
 * "Fetch abstract" button for the AddSource review/manual form.
 *
 * A DOI or OpenAlex id typed for the first time on the form (a non-harvested
 * record, or a manual entry) has no autofilled abstract yet. The button
 * calls action=sourceabstract (login-gated, read-only) and fills:
 *   - the abstract cloner's source-language row (language + text +
 *     provenance kind), or asks before overwriting a different non-empty row;
 *   - the keywords textarea and its provenance fields, when empty (else asks).
 *
 * The button is hidden while both the DOI and the OpenAlex id are empty
 * (resolved from the CURRENT DOM: the OOUI HTMLForm autoinfusion replaces
 * field nodes client-side).
 */
( function () {
	'use strict';

	var seq = 0;

	function inputByName( name ) {
		var els = document.getElementsByName( name );
		return els.length ? els[ 0 ] : null;
	}

	function valueOf( name ) {
		var el = inputByName( name );
		return el ? String( el.value || '' ).trim() : '';
	}

	function infusedWidget( el ) {
		var wrapper = el && el.closest ? el.closest( '[data-ooui]' ) : null;
		if ( !wrapper || !window.OO || !OO.ui || !OO.ui.Widget || !OO.ui.Widget.static ) {
			return null;
		}
		try {
			return OO.ui.Widget.static.infuse( wrapper );
		} catch ( e ) {
			return null;
		}
	}

	function setField( name, value ) {
		var el = inputByName( name );
		if ( !el ) {
			return false;
		}
		var widget = infusedWidget( el );
		if ( widget && typeof widget.setValue === 'function' ) {
			try {
				widget.setValue( value );
				if ( String( el.value || '' ) === value ) {
					return true;
				}
			} catch ( e ) {
				// Fall through to the DOM write.
			}
		}
		el.value = value;
		el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		return true;
	}

	function defaultLanguage( btn ) {
		var pattern = /^[a-z]{2,8}(?:-[a-z0-9]{2,8})*$/i;
		var language = valueOf( btn.getAttribute( 'data-language' ) || 'wplanguage' );
		if ( language !== '' && language.toLowerCase() !== 'other' && pattern.test( language ) ) {
			return language;
		}
		var label = valueOf( btn.getAttribute( 'data-label-language' ) || 'wplabelLanguage' );
		if ( label !== '' && pattern.test( label ) ) {
			return label;
		}
		return 'en';
	}

	function provenanceFor( provider ) {
		var known = [ 'openalex', 'crossref', 'wikipedia' ];
		var source = String( provider || '' ).trim();
		if ( source === '' ) {
			return { kind: '', detail: '' };
		}
		if ( known.indexOf( source.toLowerCase() ) !== -1 ) {
			return { kind: source.toLowerCase(), detail: '' };
		}
		return { kind: 'other', detail: source };
	}

	function abstractRowIndexes() {
		var indexes = [];
		var els = document.querySelectorAll( '[name^="wpabstract["]' );
		var seen = {};
		for ( var i = 0; i < els.length; i++ ) {
			var m = /^wpabstract\[(\d+)\]\[/.exec( els[ i ].getAttribute( 'name' ) || '' );
			if ( m && !seen[ m[ 1 ] ] ) {
				seen[ m[ 1 ] ] = true;
				indexes.push( parseInt( m[ 1 ], 10 ) );
			}
		}
		indexes.sort( function ( a, b ) { return a - b; } );
		return indexes;
	}

	function ensureAbstractRow() {
		if ( abstractRowIndexes().length > 0 ) {
			return Promise.resolve();
		}
		var addButton = document.querySelector( '.mw-htmlform-cloner-create-button' );
		if ( !addButton ) {
			return Promise.resolve();
		}
		addButton.click();
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, 120 );
		} );
	}

	function confirmOverwrite( message ) {
		return new Promise( function ( resolve ) {
			OO.ui.confirm( message ).done( function ( confirmed ) {
				resolve( true === confirmed );
			} ).fail( function () {
				resolve( false );
			} );
		} );
	}

	function applyResult( btn, data ) {
		var provider = String( data.source || '' ).trim();
		var prov = provenanceFor( provider );
		var abstractText = String( data.abstract || '' ).trim();
		var keywordsText = String( data.keywords || '' ).trim();

		return ensureAbstractRow().then( function () {
			var fills = Promise.resolve( true );
			if ( abstractText !== '' ) {
				fills = fills.then( function () {
					var indexes = abstractRowIndexes();
					if ( !indexes.length ) {
						return false;
					}
					var targetIndex = null;
					var targetText = '';
					for ( var i = 0; i < indexes.length; i++ ) {
						var name = 'wpabstract[' + indexes[ i ] + '][text]';
						var value = valueOf( name );
						if ( value === '' ) {
							targetIndex = indexes[ i ];
							targetText = value;
							break;
						}
						if ( targetIndex === null ) {
							targetIndex = indexes[ i ];
							targetText = value;
						}
					}
					var proceed = Promise.resolve( true );
					if ( targetText !== '' && targetText !== abstractText ) {
						proceed = confirmOverwrite( mw.msg( 'libresciencetools-abstractfetch-overwrite' ) );
					}
					return proceed.then( function ( ok ) {
						if ( !ok ) {
							return false;
						}
						var prefix = 'wpabstract[' + targetIndex + ']';
						var langName = prefix + '[language]';
						if ( valueOf( langName ) === '' ) {
							setField( langName, defaultLanguage( btn ) );
						}
						setField( prefix + '[text]', abstractText );
						if ( prov.kind !== '' ) {
							setField( prefix + '[provenanceKind]', prov.kind );
							setField( prefix + '[provenanceDetail]', prov.detail );
						}
						return true;
					} );
				} );
			}
			return fills;
		} ).then( function () {
			if ( keywordsText === '' ) {
				return;
			}
			var keywordsName = btn.getAttribute( 'data-keywords' ) || 'wpkeywords';
			if ( !inputByName( keywordsName ) ) {
				return;
			}
			var current = valueOf( keywordsName );
			var proceed = Promise.resolve( true );
			if ( current !== '' && current !== keywordsText ) {
				proceed = confirmOverwrite( mw.msg( 'libresciencetools-abstractfetch-overwrite' ) );
			}
			return proceed.then( function ( ok ) {
				if ( !ok ) {
					return;
				}
				setField( keywordsName, keywordsText );
				if ( prov.kind !== '' ) {
					setField( btn.getAttribute( 'data-keywords-kind' ) || 'wpkeywordsProvenanceKind', prov.kind );
					setField( btn.getAttribute( 'data-keywords-detail' ) || 'wpkeywordsProvenanceDetail', prov.detail );
				}
			} );
		} );
	}

	function setStatus( btn, text ) {
		var status = btn.parentNode ? btn.parentNode.querySelector( '.wb-abstract-fetch-status' ) : null;
		if ( status ) {
			status.textContent = text;
		}
	}

	function updateVisibility() {
		var buttons = document.querySelectorAll( '.wb-abstract-fetch-button' );
		for ( var i = 0; i < buttons.length; i++ ) {
			var btn = buttons[ i ];
			var container = btn.closest( '.wb-abstract-fetch' );
			if ( !container ) {
				continue;
			}
			var doi = valueOf( btn.getAttribute( 'data-doi' ) || 'wpdoi' );
			var openalex = valueOf( btn.getAttribute( 'data-openalex' ) || 'wpopenalexId' );
			container.hidden = !( doi !== '' || openalex !== '' );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var btn = event.target && event.target.closest
			? event.target.closest( '.wb-abstract-fetch-button' )
			: null;
		if ( !btn ) {
			return;
		}
		event.preventDefault();
		var doi = valueOf( btn.getAttribute( 'data-doi' ) || 'wpdoi' );
		var openalex = valueOf( btn.getAttribute( 'data-openalex' ) || 'wpopenalexId' );
		if ( doi === '' && openalex === '' ) {
			return;
		}
		var mySeq = ++seq;
		btn.disabled = true;
		setStatus( btn, mw.msg( 'libresciencetools-abstractfetch-fetching' ) );
		var params = { action: 'sourceabstract', format: 'json' };
		if ( doi !== '' ) {
			params.doi = doi;
		} else {
			params.openalexId = openalex;
		}
		new mw.Api().get( params ).done( function ( result ) {
			if ( mySeq !== seq ) {
				return;
			}
			var data = result && result.sourceabstract;
			if ( !data || ( !String( data.abstract || '' ).trim() && !String( data.keywords || '' ).trim() ) ) {
				btn.disabled = false;
				setStatus( btn, mw.msg( 'libresciencetools-abstractfetch-empty' ) );
				return;
			}
			applyResult( btn, data ).then( function () {
				if ( mySeq !== seq ) {
					return;
				}
				btn.disabled = false;
				setStatus( btn, mw.msg( 'libresciencetools-abstractfetch-done' ) );
			} ).catch( function () {
				btn.disabled = false;
				setStatus( btn, mw.msg( 'libresciencetools-abstractfetch-failed' ) );
			} );
		} ).fail( function () {
			if ( mySeq !== seq ) {
				return;
			}
			btn.disabled = false;
			setStatus( btn, mw.msg( 'libresciencetools-abstractfetch-failed' ) );
		} );
	} );

	mw.loader.using( [ 'mediawiki.api', 'oojs-ui' ] ).then( function () {
		updateVisibility();
		$( document ).on( 'input change', '[name="wpdoi"], [name="wpopenalexId"]', updateVisibility );
		var pending = null;
		new MutationObserver( function () {
			if ( pending ) {
				return;
			}
			pending = window.setTimeout( function () {
				pending = null;
				updateVisibility();
			}, 100 );
		} ).observe( document.body, { childList: true, subtree: true } );
	} );
}() );
