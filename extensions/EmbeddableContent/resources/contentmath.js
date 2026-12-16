/**
 * KaTeX renderer for classic content pages (the default of the dual-track
 * math renderer; MathJax remains the opt-in compatibility/accessibility
 * renderer).
 *
 * Mirrors SimpleMathJax's server-side delimiter/preprocessing contract:
 *  - text-node delimiters from wgSmjDisplayMath / wgSmjExtraInlineMath
 *    (longest-first, escapes, braced groups, blank-line stop) plus
 *    `[math]…[/math]` and bare `\begin{env}…\end{env}` environments;
 *  - server-rendered `span.smj-container` markers from the `<math>`/`<chem>`
 *    tags ([math]…[/math] inline; \begin{displaymjx}…\end{displaymjx} display);
 *  - skips pre/code/syntaxhighlight/mathjax_ignore and already-rendered
 *    KaTeX/MathJax output.
 * The macro table mirrors ext.SimpleMathJax.js (supported KaTeX subset);
 * `\ce`/`\pu` come from the vendored mhchem contrib in the katex module.
 */
( function () {
	'use strict';

	// Mirrors extensions/SimpleMathJax/resources/ext.SimpleMathJax.js macros.
	// Keys carry the leading backslash as KaTeX's `macros` option expects;
	// macros whose value uses MathJax-only \unicode/\unicodeInt are omitted.
	var MACROS = {
		"\\AA": "{Å}",
		"\\alef": "{\\aleph}",
		"\\alefsym": "{\\aleph}",
		"\\Alpha": "{\\mathrm{A}}",
		"\\and": "{\\land}",
		"\\ang": "{\\angle}",
		"\\Beta": "{\\mathrm{B}}",
		"\\bull": "{\\bullet}",
		"\\C": "{\\mathbb{C}}",
		"\\Chi": "{\\mathrm{X}}",
		"\\clubs": "{\\clubsuit}",
		"\\cnums": "{\\mathbb{C}}",
		"\\Complex": "{\\mathbb{C}}",
		"\\coppa": "{ϙ}",
		"\\Coppa": "{Ϙ}",
		"\\Dagger": "{\\ddagger}",
		"\\Digamma": "{Ϝ}",
		"\\darr": "{\\downarrow}",
		"\\dArr": "{\\Downarrow}",
		"\\Darr": "{\\Downarrow}",
		"\\diamonds": "{\\diamondsuit}",
		"\\empty": "{\\emptyset}",
		"\\Epsilon": "{\\mathrm{E}}",
		"\\Eta": "{\\mathrm{H}}",
		"\\euro": "{€}",
		"\\exist": "{\\exists}",
		"\\geneuro": "{€}",
		"\\geneuronarrow": "{€}",
		"\\geneurowide": "{€}",
		"\\H": "{\\mathbb{H}}",
		"\\hAar": "{\\Leftrightarrow}",
		"\\harr": "{\\leftrightarrow}",
		"\\Harr": "{\\Leftrightarrow}",
		"\\hearts": "{\\heartsuit}",
		"\\image": "{\\Im}",
		"\\infin": "{\\infty}",
		"\\Iota": "{\\mathrm{I}}",
		"\\isin": "{\\in}",
		"\\Kappa": "{\\mathrm{K}}",
		"\\koppa": "{ϟ}",
		"\\Koppa": "{Ϟ}",
		"\\lang": "{\\langle}",
		"\\larr": "{\\leftarrow}",
		"\\Larr": "{\\Leftarrow}",
		"\\lArr": "{\\Leftarrow}",
		"\\lrarr": "{\\leftrightarrow}",
		"\\Lrarr": "{\\Leftrightarrow}",
		"\\lrArr": "{\\Leftrightarrow}",
		"\\Mu": "{\\mathrm{M}}",
		"\\N": "{\\mathbb{N}}",
		"\\natnums": "{\\mathbb{N}}",
		"\\Nu": "{\\mathrm{N}}",
		"\\O": "{\\emptyset}",
		"\\officialeuro": "{€}",
		"\\Omicron": "{\\mathrm{O}}",
		"\\or": "{\\lor}",
		"\\P": "{¶}",
		"\\part": "{\\partial}",
		"\\plusmn": "{\\pm}",
		"\\Q": "{\\mathbb{Q}}",
		"\\R": "{\\mathbb{R}}",
		"\\rang": "{\\rangle}",
		"\\rarr": "{\\rightarrow}",
		"\\Rarr": "{\\Rightarrow}",
		"\\rArr": "{\\Rightarrow}",
		"\\real": "{\\Re}",
		"\\reals": "{\\mathbb{R}}",
		"\\Reals": "{\\mathbb{R}}",
		"\\Rho": "{\\mathrm{P}}",
		"\\sdot": "{\\cdot}",
		"\\sampi": "{ϡ}",
		"\\Sampi": "{Ϡ}",
		"\\sect": "{\\S}",
		"\\spades": "{\\spadesuit}",
		"\\stigma": "{ϛ}",
		"\\Stigma": "{Ϛ}",
		"\\sub": "{\\subset}",
		"\\sube": "{\\subseteq}",
		"\\supe": "{\\supseteq}",
		"\\Tau": "{\\mathrm{T}}",
		"\\textvisiblespace": "{␣}",
		"\\thetasym": "{\\vartheta}",
		"\\uarr": "{\\uparrow}",
		"\\uArr": "{\\Uparrow}",
		"\\Uarr": "{\\Uparrow}",
		"\\varcoppa": "{ϙ}",
		"\\varstigma": "{ϛ}",
		"\\weierp": "{\\wp}",
		"\\Z": "{\\mathbb{Z}}",
		"\\Zeta": "{\\mathrm{Z}}"
	};

	var SKIP_SELECTOR = [
		'pre', 'code', 'kbd', 'samp', 'tt', 'syntaxhighlight', 'script', 'style',
		'textarea', 'noscript', 'math', '.katex', 'mjx-container',
		'.mathjax_ignore', '.comment', '.diff-context', '.diff-addedline',
		'.diff-deletedline', '.smj-container', '.wb-content-math'
	].join( ', ' );

	function isParagraphBreak( text, i ) {
		var j = i + 1;
		while ( j < text.length && ( text[j] === ' ' || text[j] === '\t' || text[j] === '\r' ) ) {
			j++;
		}
		return j < text.length && text[j] === '\n';
	}

	function findClose( text, from, close ) {
		var len = text.length;
		var cL = close.length;
		var braces = 0;
		var i = from;
		while ( i + cL <= len ) {
			if ( text.substr( i, cL ) === close ) {
				if ( braces === 0 ) {
					return i + cL;
				}
				i += cL;
				continue;
			}
			if ( text[i] === '\n' && isParagraphBreak( text, i ) ) {
				return -1;
			}
			var ch = text[i];
			if ( ch === '\\' ) {
				i += 2;
			} else if ( ch === '{' ) {
				braces++;
				i++;
			} else if ( ch === '}' ) {
				if ( braces > 0 ) {
					braces--;
				}
				i++;
			} else {
				i++;
			}
		}
		return -1;
	}

	function buildDelimiters() {
		var display = mw.config.get( 'wgSmjDisplayMath' ) || [ [ '$$', '$$' ] ];
		var inline = mw.config.get( 'wgSmjExtraInlineMath' ) || [ [ '$', '$' ] ];
		var all = [];
		display.forEach( function ( pair ) {
			all.push( { open: pair[ 0 ], close: pair[ 1 ], display: true } );
		} );
		inline.forEach( function ( pair ) {
			all.push( { open: pair[ 0 ], close: pair[ 1 ], display: false } );
		} );
		all.push( { open: '[math]', close: '[/math]', display: false } );
		// Longest opener first ($$ before $, \[ before \(, [math] before $).
		all.sort( function ( a, b ) {
			return b.open.length - a.open.length;
		} );
		return all;
	}

	function renderSpan( tex, display ) {
		var span = document.createElement( 'span' );
		span.className = 'wb-content-math' + ( display ? ' wb-content-math-display' : '' );
		span.setAttribute( 'data-wb-tex', tex );
		try {
			window.katex.render( tex, span, {
				displayMode: !!display,
				throwOnError: true,
				strict: 'ignore',
				macros: MACROS
			} );
			return span;
		} catch ( e ) {
			return null;
		}
	}

	function renderServerMarkers( root ) {
		var spans = root.querySelectorAll( 'span.smj-container' );
		Array.prototype.forEach.call( spans, function ( span ) {
			if ( span.getAttribute( 'data-wb-math-done' ) === '1' ) {
				return;
			}
			var text = span.textContent || '';
			var tex = '';
			var display = false;
			var m = text.match( /^\s*\[math\]([\s\S]*)\[\/math\]\s*$/ );
			if ( m ) {
				tex = m[ 1 ];
			} else {
				m = text.match( /^\s*\\begin\{displaymjx\}([\s\S]*)\\end\{displaymjx\}\s*$/ );
				if ( m ) {
					tex = m[ 1 ];
					display = true;
				}
			}
			if ( tex === '' ) {
				return;
			}
			span.setAttribute( 'data-wb-math-done', '1' );
			var rendered = renderSpan( tex, display );
			if ( rendered ) {
				span.textContent = '';
				span.appendChild( rendered );
			}
			span.style.opacity = '1';
		} );
	}

	function processTextNode( textNode, delims ) {
		var text = textNode.nodeValue;
		if ( !text || ( text.indexOf( '$' ) === -1 && text.indexOf( '\\' ) === -1
			&& text.indexOf( '[math]' ) === -1 )
		) {
			return;
		}
		var frag = document.createDocumentFragment();
		var last = 0;
		var i = 0;
		var matched = false;

		while ( i < text.length ) {
			var ch = text.charAt( i );
			// processEscapes: \$ and \\ are literal text.
			if ( ch === '\\' && i + 1 < text.length
				&& ( text.charAt( i + 1 ) === '\\' || text.charAt( i + 1 ) === '$' )
			) {
				i += 2;
				continue;
			}
			// Bare \begin{env}…\end{env} (processEnvironments: true).
			if ( text.substr( i, 7 ) === '\\begin{' ) {
				var envEnd = text.indexOf( '}', i + 7 );
				if ( envEnd !== -1 ) {
					var env = text.slice( i + 7, envEnd );
					var closeEnv = '\\end{' + env + '}';
					var endEnv = findClose( text, envEnd + 1, closeEnv );
					if ( endEnv !== -1 ) {
						if ( i > last ) {
							frag.appendChild( document.createTextNode( text.slice( last, i ) ) );
						}
						var envTex = text.slice( i, endEnv );
						var envRendered = renderSpan( envTex, true );
						if ( envRendered ) {
							frag.appendChild( envRendered );
						} else {
							frag.appendChild( document.createTextNode( envTex ) );
						}
						i = endEnv;
						last = i;
						matched = true;
						continue;
					}
				}
			}

			var advanced = false;
			for ( var d = 0; d < delims.length; d++ ) {
				var delim = delims[ d ];
				if ( text.substr( i, delim.open.length ) !== delim.open ) {
					continue;
				}
				var end = findClose( text, i + delim.open.length, delim.close );
				if ( end === -1 ) {
					i += delim.open.length;
					advanced = true;
					break;
				}
				if ( i > last ) {
					frag.appendChild( document.createTextNode( text.slice( last, i ) ) );
				}
				var content = text.slice( i + delim.open.length, end - delim.close.length );
				var rendered = renderSpan( content, delim.display );
				if ( rendered ) {
					frag.appendChild( rendered );
				} else {
					frag.appendChild( document.createTextNode( text.slice( i, end ) ) );
				}
				i = end;
				last = i;
				matched = true;
				advanced = true;
				break;
			}
			if ( !advanced ) {
				i++;
			}
		}

		if ( !matched ) {
			return;
		}
		if ( last < text.length ) {
			frag.appendChild( document.createTextNode( text.slice( last ) ) );
		}
		textNode.parentNode.replaceChild( frag, textNode );
	}

	function renderAll( root ) {
		if ( !window.katex ) {
			return;
		}
		var container = root || document.querySelector( '#mw-content-text' ) || document.body;
		if ( !container ) {
			return;
		}
		renderServerMarkers( container );
		var delims = buildDelimiters();
		var walker = document.createTreeWalker( container, NodeFilter.SHOW_TEXT, null );
		var textNodes = [];
		var node;
		while ( ( node = walker.nextNode() ) ) {
			if ( !node.nodeValue ) {
				continue;
			}
			var parent = node.parentNode;
			if ( !parent || !parent.closest || parent.closest( SKIP_SELECTOR ) ) {
				continue;
			}
			if ( node.nodeValue.indexOf( '$' ) !== -1
				|| node.nodeValue.indexOf( '\\' ) !== -1
				|| node.nodeValue.indexOf( '[math]' ) !== -1
			) {
				textNodes.push( node );
			}
		}
		textNodes.forEach( function ( textNode ) {
			processTextNode( textNode, delims );
		} );
	}

	$( function () {
		renderAll();
	} );
	mw.hook( 'wikipage.content' ).add( function ( $content ) {
		renderAll( $content && $content[ 0 ] ? $content[ 0 ] : undefined );
	} );
}() );
