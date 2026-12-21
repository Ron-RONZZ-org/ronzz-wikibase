/**
 * InteractiveSvg — inline an SVG figure marked with data-interactive-svg and
 * turn its numbered markers into hover / focus / tap info bubbles.
 *
 * Server-rendered contract (Hooks::renderInteractiveSvg / InteractiveSvgEmbed):
 *   <div class="interactive-svg isvg-align-center" data-interactive-svg="File:Name.svg"
 *        data-isvg-src="/images/…/Name.svg?_=20261221111656">
 *     <span class="isvg-warning">Warning: this content requires JS.</span>
 *     <p class="isvg-caption">…</p>
 *   </div>
 *
 * The module fetches data-isvg-src (the file URL with the `?_=<timestamp>`
 * cache-buster), NOT the unversioned Special:Redirect/file URL: /images/ is
 * served `immutable` for two weeks, so an unversioned fetch keeps a previous
 * revision in the browser/edge cache after a re-upload.
 *
 * The SVG names its parts with inkscape:label="hotspot-<key>" (the marker
 * group that receives the pointer) and inkscape:label="bubble-<key>" (the
 * info card group that is revealed). Figures exported by svg-mcp also carry
 * a data-svgmcp-motion JSON list; any track whose name contains "tour" is
 * stopped here so the auto tour never plays in the inlined copy.
 *
 * DOMPurify 3.5.1 is bundled in the same ResourceLoader module
 * (resources/purify.min.js), which loads it first.
 */
( function () {
	'use strict';

	var SVG_NS = 'http://www.w3.org/2000/svg';
	var XLINK_NS = 'http://www.w3.org/1999/xlink';
	var INK_NS = 'http://www.inkscape.org/namespaces/inkscape';
	var uid = 0;

	function humanise( key ) {
		return key.replace( /-/g, ' ' ).replace( /^./, function ( c ) {
			return c.toUpperCase();
		} );
	}

	function fail( warn, msgKey, detail ) {
		var msg = mw.msg( msgKey );
		if ( window.console && console.warn ) {
			console.warn( 'InteractiveSvg: ' + msg, detail || '' );
		}
		if ( warn ) {
			warn.hidden = false;
			warn.textContent = msg;
		}
	}

	function cssEscape( value ) {
		var s = String( value );
		if ( window.CSS && CSS.escape ) {
			return CSS.escape( s );
		}
		return s.replace( /([^a-zA-Z0-9_-])/g, '\\$1' );
	}

	/* Config lists: allowlisted safe origins/URL prefixes and optional path restrictions. */
	function configList( name ) {
		var raw = window.mw && mw.config ? mw.config.get( name ) : null;
		if ( !raw ) {
			return [];
		}
		if ( Array.isArray( raw ) ) {
			return raw.map( function ( item ) {
				return String( item ).trim();
			} ).filter( Boolean );
		}
		return String( raw ).split( ',' ).map( function ( item ) {
			return item.trim();
		} ).filter( Boolean );
	}

	var SAFE_URLS = configList( 'wgInteractiveSvgAllowlist' );
	var PATH_RESTRICTIONS = configList( 'wgInteractiveSvgPathRestrictions' );

	function allowEntries() {
		var entries = [];
		SAFE_URLS.forEach( function ( value ) {
			try {
				var u = new URL( value, document.baseURI || window.location.href );
				if ( u.protocol === 'http:' || u.protocol === 'https:' ) {
					entries.push( u );
				}
			} catch ( e ) {
				// ignore malformed allowlist entries
			}
		} );
		return entries;
	}

	function pathAllowed( pathname ) {
		if ( !PATH_RESTRICTIONS.length ) {
			return true;
		}
		return PATH_RESTRICTIONS.some( function ( prefix ) {
			return pathname.indexOf( prefix ) === 0;
		} );
	}

	/* Every content URI (href/xlink:href/src, CSS url()) goes through this one policy:
	   fragments, embedded raster data URIs, same-origin URLs, and URLs matching the
	   configured allowlist (origin or path prefix). Path restrictions are optional. */
	function safeUri( uri ) {
		if ( uri === null || uri === undefined ) {
			return true;
		}
		var u = String( uri ).trim();
		if ( u === '' || u.charAt( 0 ) === '#' ) {
			return true;
		}
		if ( /^data:image\/(png|jpe?g|gif|webp|avif)(?:;|,)/i.test( u ) ) {
			return true;
		}
		if ( /^data:/i.test( u ) ) {
			return false;
		}
		var parsed;
		try {
			parsed = new URL( u, document.baseURI || window.location.href );
		} catch ( e ) {
			return false;
		}
		if ( parsed.protocol !== 'http:' && parsed.protocol !== 'https:' ) {
			return false;
		}
		if ( !pathAllowed( parsed.pathname ) ) {
			return false;
		}
		if ( parsed.origin === window.location.origin ) {
			return true;
		}
		return allowEntries().some( function ( entry ) {
			if ( entry.origin !== parsed.origin ) {
				return false;
			}
			if ( entry.pathname === '/' || entry.pathname === '' ) {
				return true;
			}
			var base = entry.pathname.replace( /\/+$/, '' );
			return parsed.pathname === base || parsed.pathname.indexOf( base + '/' ) === 0;
		} );
	}

	function checkStyles( svg ) {
		var styles = svg.querySelectorAll( 'style' );
		var i, css, urls, j;
		for ( i = 0; i < styles.length; i++ ) {
			css = styles[ i ].textContent || '';
			if ( /@import|javascript\s*:|expression\s*\(|behavior\s*:|-moz-binding/i.test( css ) ) {
				throw new Error( 'unsafe style rule' );
			}
			urls = css.match( /url\(\s*['"]?[^)'"]*['"]?\s*\)/g ) || [];
			for ( j = 0; j < urls.length; j++ ) {
				var inner = urls[ j ].replace( /^url\(\s*['"]?/, '' ).replace( /['"]?\s*\)$/, '' );
				if ( !inner.startsWith( 'data:font/' ) && !safeUri( inner ) ) {
					throw new Error( 'unsafe style url' );
				}
			}
		}
	}

	function checkLinks( svg ) {
		var all = svg.querySelectorAll( '*' );
		var i, a = [ 'href', 'xlink:href', 'src' ];
		for ( i = 0; i < all.length; i++ ) {
			var el = all[ i ];
			for ( var k = 0; k < a.length; k++ ) {
				var v = el.getAttribute( a[ k ] ) || el.getAttributeNS( XLINK_NS, 'href' );
				if ( v === null || v === undefined ) {
					continue;
				}
				var allowed = safeUri( v ) ||
					( el.localName === 'a' && /^https?:\/\//i.test( String( v ).trim() ) );
				if ( !allowed ) {
					throw new Error( 'unsafe external reference' );
				}
			}
		}
	}

	function addStyle( text ) {
		var style = document.createElement( 'style' );
		style.appendChild( document.createTextNode( text ) );
		document.head.appendChild( style );
	}

	function stopTour( svg ) {
		var tracks = [];
		try {
			tracks = JSON.parse( svg.getAttribute( 'data-svgmcp-motion' ) || '[]' );
		} catch ( e ) {
			tracks = [];
		}
		tracks.forEach( function ( track ) {
			if ( !track || typeof track.name !== 'string' ||
				track.name.indexOf( 'tour' ) === -1 || !track.target ) {
				return;
			}
			var node = svg.querySelector( '[id="' + cssEscape( track.target ) + '"]' );
			if ( node ) {
				node.style.setProperty( 'animation', 'none', 'important' );
			}
		} );
	}

	function collectParts( svg ) {
		var parts = { hotspots: {}, bubbles: {} };
		var all = svg.querySelectorAll( '*' );
		var i, label;
		for ( i = 0; i < all.length; i++ ) {
			label = all[ i ].getAttributeNS( INK_NS, 'label' ) ||
				all[ i ].getAttribute( 'inkscape:label' );
			if ( !label ) {
				continue;
			}
			if ( label.indexOf( 'hotspot-' ) === 0 ) {
				parts.hotspots[ label.slice( 'hotspot-'.length ) ] = all[ i ];
			} else if ( label.indexOf( 'bubble-' ) === 0 ) {
				parts.bubbles[ label.slice( 'bubble-'.length ) ] = all[ i ];
			}
		}
		return parts;
	}

	function wire( svg, parts ) {
		var keys = Object.keys( parts.hotspots );
		var prefix = 'isvg' + ( ++uid );
		var rules = '';
		var activeKey = null;
		var pinnedKey = null;

		svg.classList.add( 'isvg-svg' );
		svg.setAttribute( 'data-interactive-svg-ready', '1' );

		function show( key ) {
			if ( key ) {
				svg.setAttribute( 'data-interactive-active', key );
			} else {
				svg.removeAttribute( 'data-interactive-active' );
			}
			keys.forEach( function ( k ) {
				var hs = parts.hotspots[ k ];
				hs.setAttribute( 'aria-expanded', k === key ? 'true' : 'false' );
			} );
		}

		function refresh() {
			show( pinnedKey || activeKey );
		}

		keys.forEach( function ( key ) {
			var hs = parts.hotspots[ key ];
			var bub = parts.bubbles[ key ];

			hs.setAttribute( 'data-interactive-hotspot', key );
			hs.setAttribute( 'tabindex', '0' );
			hs.setAttribute( 'role', 'button' );
			hs.setAttribute( 'aria-label', humanise( key ) );
			if ( bub ) {
				if ( !bub.id ) {
					bub.id = prefix + '-bubble-' + key;
				}
				bub.setAttribute( 'data-interactive-bubble', key );
				hs.setAttribute( 'aria-controls', bub.id );
			}
			hs.setAttribute( 'aria-expanded', 'false' );

			hs.addEventListener( 'mouseenter', function () {
				activeKey = key;
				refresh();
			} );
			hs.addEventListener( 'mouseleave', function () {
				if ( activeKey === key ) {
					activeKey = null;
				}
				refresh();
			} );
			hs.addEventListener( 'focus', function () {
				activeKey = key;
				refresh();
			} );
			hs.addEventListener( 'blur', function () {
				if ( activeKey === key ) {
					activeKey = null;
				}
				refresh();
			} );
			hs.addEventListener( 'click', function ( event ) {
				event.stopPropagation();
				pinnedKey = ( pinnedKey === key ) ? null : key;
				refresh();
			} );
			hs.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar' ) {
					event.preventDefault();
					pinnedKey = ( pinnedKey === key ) ? null : key;
					refresh();
				} else if ( event.key === 'Escape' ) {
					pinnedKey = null;
					refresh();
				}
			} );

			rules += '.isvg-svg[data-interactive-active="' + key + '"] ' +
				'[data-interactive-bubble="' + key + '"] { opacity: 1 !important; }\n';
		} );

		document.addEventListener( 'click', function ( event ) {
			if ( !svg.contains( event.target ) && pinnedKey !== null ) {
				pinnedKey = null;
				refresh();
			}
		} );

		addStyle( rules );
	}

	function mount( container, warn, text ) {
		var clean = DOMPurify.sanitize( text, {
			USE_PROFILES: { svg: true, svgFilters: true },
			ADD_ATTR: [ 'inkscape:label' ],
			ADD_DATA_URI_TAGS: [ 'image' ],
			FORBID_TAGS: [ 'script', 'foreignObject', 'iframe', 'embed', 'object' ]
		} );
		// DOMPurify drops namespace declarations, leaving inkscape:label unbound;
		// restore the declarations so the serialised figure parses as XML.
		var decls = '';
		if ( clean.indexOf( 'xmlns:inkscape' ) === -1 ) {
			decls += ' xmlns:inkscape="' + INK_NS + '"';
		}
		if ( clean.indexOf( 'xmlns:xlink' ) === -1 ) {
			decls += ' xmlns:xlink="' + XLINK_NS + '"';
		}
		if ( decls ) {
			clean = clean.replace( /<svg\b/, '<svg' + decls );
		}
		var doc = new DOMParser().parseFromString( clean, 'image/svg+xml' );
		if ( !doc.documentElement || doc.documentElement.localName === 'parsererror' ||
			doc.querySelector( 'parsererror' ) ) {
			throw new Error( 'figure is not valid SVG' );
		}
		var svg = document.importNode( doc.documentElement, true );
		if ( svg.localName !== 'svg' || svg.namespaceURI !== SVG_NS ) {
			throw new Error( 'figure is not valid SVG' );
		}
		checkStyles( svg );
		checkLinks( svg );
		stopTour( svg );

		var parts = collectParts( svg );
		if ( !Object.keys( parts.hotspots ).length ) {
			throw new Error( 'figure has no labelled hotspots' );
		}
		wire( svg, parts );

		if ( warn && warn.parentNode === container ) {
			container.insertBefore( svg, warn );
		} else {
			container.appendChild( svg );
		}
		if ( warn ) {
			warn.hidden = true;
		}
		container.setAttribute( 'data-interactive-svg-state', 'ready' );
	}

	function initContainer( container ) {
		if ( container.getAttribute( 'data-interactive-svg-state' ) ) {
			return;
		}
		container.setAttribute( 'data-interactive-svg-state', 'loading' );
		var title = ( container.getAttribute( 'data-interactive-svg' ) || '' ).trim();
		var warn = container.querySelector( '.isvg-warning' );
		var m = /^(?:File:)?([^\/?#]+\.svg)$/i.exec( title );
		if ( !m ) {
			fail( warn, 'interactivesvg-js-misconfigured' );
			return;
		}
		var url = ( container.getAttribute( 'data-isvg-src' ) || '' ).trim();
		if ( !url ) {
			// Older cached HTML or a hand-built container: use the versioned
			// caption link when present, else the unversioned redirect.
			var full = container.querySelector( '.isvg-caption-fullsize' );
			if ( full && full.href ) {
				url = full.href;
			}
		}
		if ( !url ) {
			url = mw.util.getUrl( 'Special:Redirect/file/' + encodeURIComponent( m[ 1 ] ) );
		}
		fetch( url, { credentials: 'same-origin' } )
			.then( function ( response ) {
				if ( !response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.text();
			} )
			.then( function ( text ) {
				mount( container, warn, text );
			} )
			.catch( function ( err ) {
				container.setAttribute( 'data-interactive-svg-state', 'error' );
				fail( warn, 'interactivesvg-js-load-failed', err );
			} );
	}

	function start() {
		var containers = document.querySelectorAll( '[data-interactive-svg]' );
		Array.prototype.forEach.call( containers, initContainer );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
	if ( window.mw && mw.hook ) {
		mw.hook( 'wikipage.content' ).add( start );
	}
}() );
