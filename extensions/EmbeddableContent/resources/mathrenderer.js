/**
 * "Math renderer" toggle in the Vector 2022 Appearance panel.
 *
 * Two radio options: KaTeX (faster, the default) and MathJax
 * (compatibility/accessibility). Logged-in users persist the choice via
 * `action=options` (`wb-math-renderer`); anonymous users use a first-party
 * cookie only after granting the "preference" cookie consent. Before that
 * consent the choice applies to the current page only through the `wbmath`
 * URL query parameter (no client-side storage).
 */
( function () {
	'use strict';

	var COOKIE_NAME = 'wb-math-renderer';
	var COOKIE_TTL = 15552000; // 180 days
	var USER_OPTION = 'wb-math-renderer';
	var QUERY_PARAM = 'wbmath';

	function currentValue() {
		return mw.config.get( 'wbMathRenderer' ) === 'mathjax' ? 'mathjax' : 'katex';
	}

	function preferenceConsentGranted() {
		return !!( window.cookieConsent
			&& typeof window.cookieConsent.isConsentGiven === 'function'
			&& window.cookieConsent.isConsentGiven( 'preference' ) );
	}

	function onSelect( value ) {
		if ( value === currentValue() ) {
			return;
		}
		if ( mw.user.isNamed() ) {
			new mw.Api().saveOption( USER_OPTION, value ).then(
				function () { window.location.reload(); },
				function () {
					mw.notify( mw.msg( 'embeddablecontent-mathrenderer-save-failed' ), { type: 'error' } );
				}
			);
			return;
		}
		if ( preferenceConsentGranted() ) {
			mw.cookie.set( COOKIE_NAME, value, { expires: COOKIE_TTL } );
			window.location.reload();
			return;
		}
		// No preference-cookie consent: apply for this request only, no storage.
		var url = new URL( window.location.href );
		url.searchParams.set( QUERY_PARAM, value );
		window.location.assign( url.toString() );
	}

	function buildForm() {
		var form = document.createElement( 'form' );
		form.className = 'wb-mathrenderer-form';
		[ 'katex', 'mathjax' ].forEach( function ( value ) {
			var id = 'wb-math-renderer-' + value;
			var container = document.createElement( 'div' );
			container.className = 'cdx-radio';

			var input = document.createElement( 'input' );
			input.type = 'radio';
			input.name = 'wb-math-renderer-group';
			input.id = id;
			input.value = value;
			input.className = 'cdx-radio__input';
			input.checked = value === currentValue();
			input.setAttribute( 'data-event-name', id );
			input.addEventListener( 'change', function () {
				if ( input.checked ) {
					onSelect( value );
				}
			} );

			var icon = document.createElement( 'span' );
			icon.className = 'cdx-radio__icon';
			icon.setAttribute( 'aria-hidden', 'true' );

			var label = document.createElement( 'label' );
			label.className = 'cdx-label cdx-radio__label';
			label.htmlFor = id;
			var text = document.createElement( 'span' );
			text.className = 'cdx-label__label__text';
			text.textContent = mw.msg(
				value === 'katex'
					? 'embeddablecontent-mathrenderer-katex'
					: 'embeddablecontent-mathrenderer-mathjax'
			);
			label.appendChild( text );

			container.appendChild( input );
			container.appendChild( icon );
			container.appendChild( label );
			form.appendChild( container );
		} );
		return form;
	}

	function injectIntoAppearance() {
		if ( !document.body || !document.body.classList.contains( 'skin-vector-2022' ) ) {
			return;
		}
		var appearance = document.getElementById( 'vector-appearance' );
		if ( !appearance ) {
			return;
		}
		var id = 'skin-client-prefs-wb-math-renderer';
		if ( document.getElementById( id ) ) {
			return;
		}
		// Wait until Vector has rendered its own client-preference portlets,
		// so the toggle is appended after Theme / Width / Font size.
		if ( !appearance.querySelector( '.vector-menu' ) ) {
			return;
		}
		var portlet = mw.util.addPortlet( id, mw.msg( 'embeddablecontent-mathrenderer-name' ) );
		if ( !portlet ) {
			return;
		}
		appearance.appendChild( portlet );
		var form = buildForm();
		var tmp = mw.util.addPortletLink( id, '#', '' );
		if ( tmp ) {
			var link = tmp.querySelector( 'a' );
			if ( link ) {
				link.replaceWith( form );
			}
		}
		if ( !form.parentNode ) {
			var content = portlet.querySelector( '.vector-menu-content' );
			( content || portlet ).appendChild( form );
		}
	}

	$( function () {
		if ( !document.body.classList.contains( 'skin-vector-2022' ) ) {
			return;
		}
		var appearance = document.getElementById( 'vector-appearance' );
		if ( !appearance ) {
			return;
		}
		injectIntoAppearance();
		if ( window.MutationObserver ) {
			var observer = new MutationObserver( function () {
				injectIntoAppearance();
				var portlet = document.getElementById( 'skin-client-prefs-wb-math-renderer' );
				if ( portlet && portlet.parentNode === appearance
					&& portlet !== appearance.lastElementChild
				) {
					appearance.appendChild( portlet );
				}
			} );
			observer.observe( appearance, { childList: true } );
		}
		if ( mw.requestIdleCallback ) {
			mw.requestIdleCallback( injectIntoAppearance );
		}
	} );
}() );
