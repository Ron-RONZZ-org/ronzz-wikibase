/**
 * KaTeX right-click menu: "Show TeX code" and "Copy TeX code", mirroring
 * MathJax's contextual menu entries (Show Math As → TeX Commands / Copy to
 * Clipboard → TeX Commands). Works on every KaTeX surface (content pages,
 * AddMath preview, Item-page preview, embed math) by reading the
 * <annotation encoding="application/x-tex"> element KaTeX emits.
 */
( function () {
	'use strict';

	var active = null;

	function closeActive() {
		if ( !active ) {
			return;
		}
		if ( active.node && active.node.parentNode ) {
			active.node.parentNode.removeChild( active.node );
		}
		if ( active.onDown ) {
			document.removeEventListener( 'mousedown', active.onDown, true );
		}
		if ( active.onKey ) {
			document.removeEventListener( 'keydown', active.onKey );
		}
		active = null;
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

	function texFor( katexEl ) {
		var holder = katexEl.closest( '[data-wb-tex]' );
		if ( holder ) {
			return holder.getAttribute( 'data-wb-tex' ) || '';
		}
		var ann = katexEl.querySelector( 'annotation[encoding="application/x-tex"]' );
		return ann ? ann.textContent : '';
	}

	function installOutsideHandlers( node ) {
		var onDown = function ( event ) {
			if ( !node.contains( event.target ) ) {
				closeActive();
			}
		};
		var onKey = function ( event ) {
			if ( event.key === 'Escape' ) {
				closeActive();
			}
		};
		document.addEventListener( 'mousedown', onDown, true );
		document.addEventListener( 'keydown', onKey );
		active = { node: node, onDown: onDown, onKey: onKey };
	}

	function showTexModal( tex ) {
		closeActive();
		var overlay = document.createElement( 'div' );
		overlay.className = 'wb-mathmodal-overlay';
		var dialog = document.createElement( 'div' );
		dialog.className = 'wb-mathmodal';
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );

		var head = document.createElement( 'div' );
		head.className = 'wb-mathmodal-head';
		var title = document.createElement( 'strong' );
		title.textContent = mw.msg( 'embeddablecontent-mathmenu-tex-title' );
		var close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'wb-mathmenu-close';
		close.textContent = mw.msg( 'embeddablecontent-mathmenu-close' );
		close.addEventListener( 'click', closeActive );
		head.appendChild( title );
		head.appendChild( close );

		var pre = document.createElement( 'pre' );
		pre.className = 'wb-mathmenu-tex';
		pre.textContent = tex;

		var actions = document.createElement( 'div' );
		actions.className = 'wb-mathmodal-actions';
		var copy = document.createElement( 'button' );
		copy.type = 'button';
		copy.className = 'wb-mathmenu-copy';
		copy.textContent = mw.msg( 'embeddablecontent-mathmenu-copy-tex' );
		copy.addEventListener( 'click', function () { copyText( tex ); } );
		actions.appendChild( copy );

		dialog.appendChild( head );
		dialog.appendChild( pre );
		dialog.appendChild( actions );
		overlay.appendChild( dialog );
		overlay.addEventListener( 'click', function ( event ) {
			if ( event.target === overlay ) {
				closeActive();
			}
		} );
		document.body.appendChild( overlay );
		// Track the full overlay so closing removes the backdrop too (not just
		// the inner dialog, which would leave a click-blocking overlay behind).
		installOutsideHandlers( overlay );
		close.focus();
	}

	function openMenu( event, tex ) {
		closeActive();
		var menu = document.createElement( 'div' );
		menu.className = 'wb-mathmenu';
		menu.setAttribute( 'role', 'menu' );
		menu.setAttribute( 'aria-label', mw.msg( 'embeddablecontent-mathmenu-title' ) );

		var showBtn = document.createElement( 'button' );
		showBtn.type = 'button';
		showBtn.className = 'wb-mathmenu-item';
		showBtn.setAttribute( 'role', 'menuitem' );
		showBtn.textContent = mw.msg( 'embeddablecontent-mathmenu-show-tex' );
		showBtn.addEventListener( 'click', function () { showTexModal( tex ); } );

		var copyBtn = document.createElement( 'button' );
		copyBtn.type = 'button';
		copyBtn.className = 'wb-mathmenu-item';
		copyBtn.setAttribute( 'role', 'menuitem' );
		copyBtn.textContent = mw.msg( 'embeddablecontent-mathmenu-copy-tex' );
		copyBtn.addEventListener( 'click', function () {
			copyText( tex );
			closeActive();
		} );

		menu.appendChild( showBtn );
		menu.appendChild( copyBtn );
		document.body.appendChild( menu );
		installOutsideHandlers( menu );

		var rect = menu.getBoundingClientRect();
		var maxLeft = Math.max( 8, window.innerWidth - rect.width - 8 );
		var maxTop = Math.max( 8, window.innerHeight - rect.height - 8 );
		menu.style.left = Math.min( Math.max( 8, event.clientX ), maxLeft ) + 'px';
		menu.style.top = Math.min( Math.max( 8, event.clientY ), maxTop ) + 'px';
		showBtn.focus();
	}

	$( function () {
		document.addEventListener( 'contextmenu', function ( event ) {
			var target = event.target;
			if ( !target || typeof target.closest !== 'function' ) {
				return;
			}
			var katexEl = target.closest( '.katex' );
			if ( !katexEl ) {
				return;
			}
			var tex = texFor( katexEl );
			if ( !tex ) {
				return;
			}
			event.preventDefault();
			openMenu( event, tex );
		} );
	} );
}() );
