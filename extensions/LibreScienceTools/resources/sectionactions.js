/**
 * Per-section icon controls on classic article pages, rendered INSIDE each
 * heading's `.mw-editsection`:
 *
 *   [pencil] [copy ▾] [+ ▾] [trash]
 *
 *   - pencil   — the core `[edit]` section link, its bracket text replaced by
 *                the Codex edit icon (the href/title stay untouched);
 *   - copy ▾   — opens a dropdown: "Copy internal mention" (copies
 *                `[[Page title#section anchor|` — NO closing brackets — so
 *                the contributor types the display text themselves),
 *                "Copy URL" (the absolute URL of the section) and
 *                "Copy LLM context" whose hover flyout to the right offers
 *                the same three options as the page-level Copy LLM context
 *                function (Link only / Full text / Prompt snippet) targeting
 *                this section's expanded wikitext (`…&action=raw&
 *                templates=expand&section=<n>`);
 *   - + ▾      — opens a dropdown: "Add section above" / "Add section
 *                below", opening `?action=appendsection&wbsection=<n>`
 *                (with `wbplacement=above` for the above flow);
 *   - trash    — opens the delete confirmation
 *                (`?action=deletesection&section=<n>`).
 *
 * The icons are Codex masks (resources/icons.css) painted with currentColor,
 * so they follow the active theme. The copy/mention right-click "Capitalise
 * first letter" menu is intentionally NOT attached here: it remains on the
 * page-level title toolbar only.
 *
 * The page-title part of the mention reuses the server-resolved
 * `wbReferenceSnippet` (`Spec\MentionSnippet`, the same Main-namespace
 * case-normalized `[[Page name]]` the page-level "Copy internal mention"
 * button copies) — this module only strips the closing brackets and inserts
 * the section anchor after a pipe-less `#`. `wbSectionLLMContextUrl` is the
 * page's `?action=raw&templates=expand` URL; the section number comes from
 * the core `[edit]` link's `section=<n>` parameter.
 *
 * The section anchor preference is:
 *   1. an explicit `{{anchor|…}}` target (the contributor's choice);
 *   2. the automatic anchor the server injects for a heading whose generated
 *      id contains math or an illegal fragment character
 *      (`Spec\HeadingAnchors`, `<span class="wb-section-auto-anchor">`);
 *   3. the heading's own `id`.
 * MediaWiki normalizes all three (spaces → underscores), so they are valid
 * both in a wikitext `#…` fragment and in a URL.
 */
( function () {
	'use strict';

	/** Copy `text`, resolving true on success and false on failure. */
	function copyText( text ) {
		return new Promise( function ( resolve ) {
			var done = function ( ok ) {
				if ( ok ) {
					mw.notify( mw.msg( 'libresciencetools-gadget-copied' ) );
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

	/**
	 * The explicit `{{anchor|…}}` target inside a heading, if any.
	 *
	 * MediaWiki prepends its own empty legacy anchor span when the heading id
	 * contains characters that cannot appear in a link (e.g. the math heading
	 * `<h4 id="$\operatorname{sign}(…)$"><span id=".24.5C…"></span>`).
	 * `Template:Anchor` then adds one empty span per anchor, so the explicit
	 * anchor(s) follow the legacy span: prefer the LAST empty span whose id
	 * differs from the heading id. A single span on a linkable heading is an
	 * explicit anchor; a single span on an escaped heading is the legacy id.
	 * The server-injected automatic anchor (`wb-section-auto-anchor`) is a
	 * fallback, not an explicit choice, so it is skipped here.
	 *
	 * @param {jQuery} $heading
	 * @return {?string}
	 */
	function explicitAnchor( $heading ) {
		var headingId = $heading.attr( 'id' ) || '';
		var candidates = [];
		$heading.find( 'span[id]' ).each( function () {
			var $span = $( this );
			if ( $span.hasClass( 'wb-section-auto-anchor' ) ) {
				return;
			}
			if ( $span.children().length > 0 || $span.text() !== '' ) {
				return;
			}
			if ( this.id && this.id !== headingId ) {
				candidates.push( this.id );
			}
		} );
		if ( candidates.length === 0 ) {
			return null;
		}
		if ( candidates.length > 1 ) {
			// The legacy escaped span comes first; the explicit anchors follow.
			return candidates[ candidates.length - 1 ];
		}
		// A single span is the explicit anchor when the heading id is linkable;
		// when the heading id needs escaping, the lone span is MediaWiki's
		// legacy encoded id — keep the heading-id fallback instead.
		if ( /[\\${}\[\]|<>]/.test( headingId ) ) {
			return null;
		}
		return candidates[ 0 ];
	}

	/**
	 * The automatic anchor the server injected for a heading whose generated
	 * id cannot be used in a fragment (math / illegal characters). Scoped
	 * class, so an explicit `{{anchor}}` always remains the first choice.
	 *
	 * @param {jQuery} $heading
	 * @return {?string}
	 */
	function autoAnchor( $heading ) {
		var $span = $heading.find( 'span.wb-section-auto-anchor[id]' ).last();
		return $span.length > 0 && $span.attr( 'id' ) ? $span.attr( 'id' ) : null;
	}

	/**
	 * The heading anchor of one `.mw-editsection`. MW 1.43+ wraps the heading:
	 * `<div class="mw-heading"><h2 id="Anchor">…</h2><span class="mw-editsection">…</span></div>`;
	 * the id sits on the heading element (older markup) or, defensively, on
	 * the wrapper. Returns null when no anchor can be resolved.
	 *
	 * @param {jQuery} $edit the `.mw-editsection` element
	 * @return {?string}
	 */
	function sectionAnchor( $edit ) {
		var $wrapper = $edit.parent();
		var $heading = $wrapper.children( 'h1, h2, h3, h4, h5, h6' ).first();
		if ( $heading.length === 0 ) {
			$heading = $edit.prevAll( 'h1, h2, h3, h4, h5, h6' ).first();
		}
		if ( $heading.length ) {
			var explicit = explicitAnchor( $heading );
			if ( explicit ) {
				return explicit;
			}
			var auto = autoAnchor( $heading );
			if ( auto ) {
				return auto;
			}
			if ( $heading.attr( 'id' ) ) {
				return $heading.attr( 'id' );
			}
		}
		if ( $wrapper.length && $wrapper.attr( 'id' ) ) {
			return $wrapper.attr( 'id' );
		}
		return null;
	}

	/**
	 * The section index the core `[edit]` link targets (`?…&section=<n>`), or
	 * null. The same number drives `action=appendsection` / `deletesection`.
	 *
	 * @param {jQuery} $edit the `.mw-editsection` element
	 * @return {?number}
	 */
	function sectionNumber( $edit ) {
		var href = $edit.find( 'a' ).first().attr( 'href' ) || '';
		var value = null;
		try {
			value = new URL( href, window.location.href ).searchParams.get( 'section' );
		} catch ( e ) {
			value = null;
		}
		if ( value === null ) {
			return null;
		}
		var number = parseInt( value, 10 );
		return isNaN( number ) || number <= 0 ? null : number;
	}

	/** The active dropdown menu state, or null. */
	var openState = null;

	/** Close the open menu (and its submenu), if any. */
	function closeMenus() {
		if ( !openState ) {
			return;
		}
		var state = openState;
		openState = null;
		window.clearTimeout( state.closeTimer );
		if ( state.$trigger ) {
			state.$trigger.attr( 'aria-expanded', 'false' );
		}
		$( document ).off( '.wbSectionMenu' );
		$( window ).off( '.wbSectionMenu' );
		state.$menu.remove();
		if ( state.$submenu ) {
			state.$submenu.remove();
		}
	}

	/** Position a fixed menu at (x, y), clamped to the viewport. */
	function placeAt( $menu, x, y ) {
		$menu.css( { left: x, top: y } );
		var rect = $menu[ 0 ].getBoundingClientRect();
		var maxX = window.innerWidth - rect.width - 4;
		var maxY = window.innerHeight - rect.height - 4;
		$menu.css( {
			left: Math.max( 4, Math.min( x, maxX ) ),
			top: Math.max( 4, Math.min( y, maxY ) )
		} );
	}

	/** Build one menu item (button or link) and bind its behaviour. */
	function buildItem( item, state ) {
		var $el;
		if ( item.href ) {
			$el = $( '<a>' ).attr( { href: item.href, role: 'menuitem' } );
		} else {
			$el = $( '<button>' ).attr( { type: 'button', role: 'menuitem' } );
		}
		$el.addClass( 'wb-section-menu-item' )
			.attr( 'id', item.id )
			.text( item.label );
		if ( item.submenu ) {
			$el.attr( { 'aria-haspopup': 'true', 'aria-expanded': 'false' } )
				.append(
					$( '<span>' ).addClass( 'wb-section-menu-caret' )
						.attr( 'aria-hidden', 'true' ).text( '▸' )
				);
			$el.on( 'mouseenter', function () {
				clearSubmenuClose( state );
				openSubmenu( $el, item.submenu, state );
			} );
			$el.on( 'mouseleave', function () {
				scheduleSubmenuClose( state );
			} );
			$el.on( 'click', function ( e ) {
				e.preventDefault();
				openSubmenu( $el, item.submenu, state );
				var $first = state.$submenu
					? state.$submenu.find( '.wb-section-menu-item' ).first()
					: null;
				if ( $first && $first.length ) {
					$first.trigger( 'focus' );
				}
			} );
			$el.on( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowRight' ) {
					e.preventDefault();
					openSubmenu( $el, item.submenu, state );
					var $first = state.$submenu
						? state.$submenu.find( '.wb-section-menu-item' ).first()
						: null;
					if ( $first && $first.length ) {
						$first.trigger( 'focus' );
					}
				}
			} );
		} else if ( item.action ) {
			$el.on( 'click', function ( e ) {
				e.preventDefault();
				closeMenus();
				item.action();
			} );
		} else {
			$el.on( 'click', function () {
				closeMenus();
			} );
		}
		return $el;
	}

	function buildItems( $menu, items, state ) {
		items.forEach( function ( item ) {
			$menu.append( buildItem( item, state ) );
		} );
	}

	function clearSubmenuClose( state ) {
		window.clearTimeout( state.closeTimer );
	}

	function scheduleSubmenuClose( state ) {
		clearSubmenuClose( state );
		state.closeTimer = window.setTimeout( function () {
			closeSubmenu( state );
		}, 200 );
	}

	function closeSubmenu( state ) {
		if ( state.$submenu ) {
			state.$submenu.remove();
			state.$submenu = null;
			state.submenuFor = null;
			if ( state.$submenuTrigger ) {
				state.$submenuTrigger.attr( 'aria-expanded', 'false' );
				state.$submenuTrigger = null;
			}
		}
	}

	function openSubmenu( $item, items, state ) {
		if ( state.$submenu && state.submenuFor === $item[ 0 ] ) {
			return;
		}
		closeSubmenu( state );
		var $sub = $( '<div>' ).addClass( 'wb-section-menu wb-section-menu-sub' )
			.attr( 'role', 'menu' );
		buildItems( $sub, items, state );
		$( document.body ).append( $sub );
		var itemRect = $item[ 0 ].getBoundingClientRect();
		var menuRect = state.$menu[ 0 ].getBoundingClientRect();
		placeAt( $sub, menuRect.right + 2, itemRect.top );
		state.$submenu = $sub;
		state.submenuFor = $item[ 0 ];
		state.$submenuTrigger = $item;
		$item.attr( 'aria-expanded', 'true' );
		$sub.on( 'mouseenter', function () {
			clearSubmenuClose( state );
		} );
		$sub.on( 'mouseleave', function () {
			scheduleSubmenuClose( state );
		} );
	}

	/**
	 * Open a dropdown menu below $trigger.
	 *
	 * @param {jQuery} $trigger
	 * @param {Array} items
	 */
	function openMenu( $trigger, items ) {
		if ( openState && openState.trigger === $trigger[ 0 ] ) {
			closeMenus();
			return;
		}
		closeMenus();
		var state = {
			trigger: $trigger[ 0 ],
			$trigger: $trigger,
			$menu: null,
			$submenu: null,
			submenuFor: null,
			$submenuTrigger: null,
			closeTimer: null
		};
		var $menu = $( '<div>' ).addClass( 'wb-section-menu' ).attr( 'role', 'menu' );
		buildItems( $menu, items, state );
		$( document.body ).append( $menu );
		var rect = $trigger[ 0 ].getBoundingClientRect();
		placeAt( $menu, rect.left, rect.bottom + 2 );
		state.$menu = $menu;
		openState = state;
		$trigger.attr( 'aria-expanded', 'true' );
		$( document ).on( 'mousedown.wbSectionMenu', function ( e ) {
			var target = e.target;
			if ( state.$menu[ 0 ].contains( target )
				|| ( state.$submenu && state.$submenu[ 0 ].contains( target ) )
				|| $trigger[ 0 ].contains( target )
			) {
				return;
			}
			closeMenus();
		} );
		$( document ).on( 'keydown.wbSectionMenu', function ( e ) {
			if ( e.key === 'Escape' ) {
				closeMenus();
				$trigger.trigger( 'focus' );
			}
		} );
		$( window ).on( 'resize.wbSectionMenu scroll.wbSectionMenu', closeMenus );
		$menu.find( '.wb-section-menu-item' ).first().trigger( 'focus' );
	}

	/** The Codex icon span. */
	function iconSpan( name ) {
		return $( '<span>' )
			.addClass( 'wb-icon wb-icon-' + name )
			.attr( 'aria-hidden', 'true' );
	}

	/** One icon-only button matching the section toolbar style. */
	function makeIconButton( id, icon, hintKey ) {
		return $( '<button>' )
			.attr( 'id', id )
			.attr( 'type', 'button' )
			.attr( 'title', mw.msg( hintKey ) )
			.attr( 'aria-label', mw.msg( hintKey ) )
			.addClass( 'wb-section-icon-btn' )
			.append( iconSpan( icon ) );
	}

	/** One icon-only navigation link matching the section toolbar style. */
	function makeIconLink( id, icon, hintKey, href ) {
		return $( '<a>' )
			.attr( 'id', id )
			.attr( 'href', href )
			.attr( 'title', mw.msg( hintKey ) )
			.attr( 'aria-label', mw.msg( hintKey ) )
			.addClass( 'wb-section-icon-btn' )
			.append( iconSpan( icon ) );
	}

	/** Turn the core `[edit]` link into the pencil icon link. */
	function transformCoreEdit( $edit ) {
		var $link = $edit.find( 'a' ).first();
		if ( $link.length ) {
			$link.addClass( 'wb-section-icon-btn wb-section-edit' )
				.attr( 'aria-label', mw.msg( 'libresciencetools-section-edit-hint' ) )
				.empty()
				.append( iconSpan( 'edit' ) );
		}
		$edit.find( '.mw-editsection-bracket' ).remove();
	}

	/** The section-scoped LLM-context URL for a section number, token included. */
	function sectionLlmUrl( number ) {
		var base = mw.config.get( 'wbSectionLLMContextUrl' );
		if ( !base || number === null
			|| !mw.libreScienceTools || !mw.libreScienceTools.llmContext
		) {
			return null;
		}
		var url = base + ( base.indexOf( '?' ) >= 0 ? '&' : '?' ) + 'section=' + number;
		return mw.libreScienceTools.llmContext.withToken( url );
	}

	mw.loader.using( [ 'mediawiki.notification', 'mediawiki.util' ] ).then( function () {
		var snippet = mw.config.get( 'wbReferenceSnippet' );
		if ( !snippet || $( '#firstHeading' ).length === 0 ) {
			return;
		}
		// `[[Page name]]` → `[[Page name` (the mention pipes the anchor in).
		var linkBase = String( snippet ).replace( /\]\]\s*$/, '' );
		var pageName = mw.config.get( 'wgPageName' );
		var pageUrlBase = location.origin + mw.util.getUrl( pageName );

		$( '.mw-editsection' ).each( function () {
			var $edit = $( this );
			if ( $edit.data( 'wbSectionActions' ) ) {
				return;
			}
			$edit.data( 'wbSectionActions', true );
			var anchor = sectionAnchor( $edit );
			if ( !anchor ) {
				return;
			}
			var number = sectionNumber( $edit );

			transformCoreEdit( $edit );

			var $actions = $( '<span class="wb-section-actions"></span>' );

			// Copy dropdown: internal mention / URL / LLM context submenu.
			var $copy = makeIconButton(
				'wb-section-copy-' + anchor,
				'copy',
				'libresciencetools-section-copy-menu-hint'
			).attr( 'aria-haspopup', 'true' ).attr( 'aria-expanded', 'false' );
			$copy.on( 'click', function ( e ) {
				e.preventDefault();
				var items = [
					{
						id: 'wb-section-copymention-' + anchor,
						label: mw.msg( 'libresciencetools-section-copymention' ),
						action: function () {
							copyText( linkBase + '#' + anchor + '|' );
						}
					},
					{
						id: 'wb-section-copyurl-' + anchor,
						label: mw.msg( 'libresciencetools-section-copyurl' ),
						action: function () {
							copyText( pageUrlBase + '#' + encodeURIComponent( anchor ) );
						}
					}
				];
				var llmUrl = sectionLlmUrl( number );
				if ( llmUrl !== null ) {
					items.push( {
						id: 'wb-section-copyllm-' + anchor,
						label: mw.msg( 'libresciencetools-contentpage-llmcontext' ),
						submenu: [
							{
								id: 'wb-section-llm-link-' + anchor,
								label: mw.msg( 'libresciencetools-llmcontext-link' ),
								action: function () {
									mw.libreScienceTools.llmContext.copyOption( 'link', llmUrl );
								}
							},
							{
								id: 'wb-section-llm-fulltext-' + anchor,
								label: mw.msg( 'libresciencetools-llmcontext-fulltext' ),
								action: function () {
									mw.libreScienceTools.llmContext.copyOption( 'fulltext', llmUrl );
								}
							},
							{
								id: 'wb-section-llm-snippet-' + anchor,
								label: mw.msg( 'libresciencetools-llmcontext-snippet' ),
								action: function () {
									mw.libreScienceTools.llmContext.copyOption( 'snippet', llmUrl );
								}
							}
						]
					} );
				}
				openMenu( $copy, items );
			} );
			$actions.append( $copy );

			if ( number !== null ) {
				// Add-section dropdown: above / below.
				var $add = makeIconButton(
					'wb-section-add-' + anchor,
					'add',
					'libresciencetools-section-add-menu-hint'
				).attr( 'aria-haspopup', 'true' ).attr( 'aria-expanded', 'false' );
				$add.on( 'click', function ( e ) {
					e.preventDefault();
					openMenu( $add, [
						{
							id: 'wb-section-addabove-' + anchor,
							label: mw.msg( 'libresciencetools-section-addabove' ),
							href: mw.util.getUrl( pageName, {
								action: 'appendsection',
								wbsection: number,
								wbplacement: 'above'
							} )
						},
						{
							id: 'wb-section-addbelow-' + anchor,
							label: mw.msg( 'libresciencetools-section-addbelow' ),
							href: mw.util.getUrl( pageName, {
								action: 'appendsection',
								wbsection: number
							} )
						}
					] );
				} );
				$actions.append( $add );

				$actions.append( makeIconLink(
					'wb-section-delete-' + anchor,
					'trash',
					'libresciencetools-section-delete-hint',
					mw.util.getUrl( pageName, { action: 'deletesection', section: number } )
				) );
			}

			$edit.append( $actions );
		} );
	} );
}() );
