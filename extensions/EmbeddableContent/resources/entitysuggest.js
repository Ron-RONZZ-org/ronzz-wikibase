/**
 * Entity search + autofill for the entity comboboxes
 * (issue #7: provenance blocks on AddQuotation / AddCodeSnippet / AddMath;
 * issue #26: Special:AddSoftware item-typed facts).
 *
 * The server renders the fields as OOUI ComboBoxInputWidgets
 * (HTMLForm type `combobox`, cssclass `wb-entity-combobox`); this module
 * wires them to action=entitysearch (the extension's FULLTEXT search — the
 * instance's wbsearchentities only matches exact/prefix, so "AGPL" could
 * never find "GNU AGPL-3.0" and "Einstein" never "Albert Einstein"):
 * typing suggests matching entities, picking one fills the field with its
 * item id. The submitted value remains an item id (e.g. "Q42").
 *
 * Fields with the extra cssclass `wb-entity-combobox-multi` accept SEVERAL
 * item ids, comma-separated ("Q42, Q179"). For those fields:
 *   - typing searches only the LAST comma/semicolon-separated segment, so a
 *     query runs against the freshly-typed text, not the whole list;
 *   - picking a suggestion REPLACES that trailing query segment with the
 *     picked id (previously-picked ids are kept, duplicates dropped).
 */
( function () {
	'use strict';

	/**
	 * Wire ONE entity combobox widget. Exposed as
	 * mw.embeddableContent.entitysuggest.wire($el) so dynamically added
	 * widgets (the additional-statements cloner rows) can be wired too.
	 *
	 * MW 1.46's OOUI HTMLForm renders TWO elements per combobox field
	 * carrying the `wb-entity-combobox` cssclass AND a data-ooui:
	 *   - the outer mw.htmlform.FieldLayout wrapper (data-ooui type
	 *     "mw.htmlform.FieldLayout"), and
	 *   - the actual OO.ui.ComboBoxInputWidget (data-ooui type
	 *     "OO.ui.ComboBoxInputWidget").
	 * Selecting `.wb-entity-combobox[data-ooui]` matches the wrapper
	 * FIRST; infusing a FieldLayout as a ComboBoxInputWidget throws, and
	 * the exception aborts the loop — leaving EVERY combobox on the page
	 * unwired. Target the widget element itself via its OOUI class.
	 */
	function wireWidget( combo, multi ) {
		if ( !combo ) {
			return;
		}
		var $el = combo.$element;
		if ( $el.data( 'wbEntityWired' ) ) {
			return;
		}
		$el.data( 'wbEntityWired', true );
		{
			// Infuse FIRST: the OOUI HTMLForm auto-infusion re-creates the
			// widget from its `data-ooui` JSON and DROPS server-rendered DOM
			// attributes, so the old `data-wb-classes` attribute read here
			// was always '' at runtime (every scoped combobox searched the
			// whole instance). The scope now rides the widget DATA
			// (OOUIComboboxField::getInputOOUI -> setData), which is part of
			// the serialized config and survives infusion; the attribute is
			// kept only as a fallback for non-infused rendering.
			var comboData = combo.getData() || {};
			var scope = String( comboData.wbClasses || $el.attr( 'data-wb-classes' ) || '' );
			// A field may exclude File: page items (image/access-file
			// entities): AddMath's `describes` — a file is never the concept
			// an expression is about. The flag rides the widget data for the
			// same auto-infusion reason as wbClasses.
			var excludeFile = comboData.wbExcludeFileItems === true
				|| $el.attr( 'data-wb-exclude-file' ) === '1';
			// A field may restrict the suggestions to entities whose sitelink
			// is a page in given namespaces (the content forms' `source`
			// field: Source:/Person:/Agent:). Same widget-data reason.
			var namespaces = String(
				comboData.wbNamespaces || $el.attr( 'data-wb-namespaces' ) || ''
			);
			var api = new mw.Api();
			var pending = null;

			// The search query: for multi-value fields only the last
			// comma/semicolon-separated segment (what the user is typing).
			var querySegment = function ( value ) {
				var q = String( value || '' );
				if ( multi ) {
					q = q.split( /[,;]\s*/ ).pop();
				}
				return String( q || '' ).trim();
			};

			combo.on( 'change', OO.ui.debounce( function ( value ) {
				var q = querySegment( value );
				if ( q.length < 2 || /^[QP]\d+$/i.test( q ) ) {
					// Emptied input or a typed entity id: clear stale
					// suggestions so a later retype starts fresh.
					if ( q === '' || /^[QP]\d+$/i.test( q ) ) {
						combo.setOptions( [] );
						combo.getMenu().toggle( false );
					}
					return;
				}
				// Keep the RAW api.get() requests as `pending`: a .then()
				// derivative is a plain promise without .abort(), so the
				// second search used to throw "pending.abort is not a
				// function" and never update the suggestions.
				if ( pending ) {
					Array.isArray( pending ) ? pending.forEach( function ( r ) { r.abort(); } ) : pending.abort();
				}
				// One FULLTEXT query: the server module matches labels and
				// aliases case-insensitively and anywhere in the term (the
				// term store is a case-sensitive VARBINARY, upstream
				// T242644; the module CONVERTs to utf8mb4 for the LIKE).
				var params = {
					action: 'entitysearch',
					search: q,
					language: mw.config.get( 'wgUserLanguage' ) || 'en',
					limit: 10,
					classes: scope,
					format: 'json'
				};
				if ( excludeFile ) {
					params.exclude = 'file';
				}
				if ( namespaces ) {
					params.namespaces = namespaces;
				}
				pending = api.get( params );
				Promise.resolve( pending ).then( function ( data ) {
					var seen = {};
					var options = [];
					( data.search || [] ).forEach( function ( row ) {
						if ( seen[ row.id ] ) {
							return;
						}
						seen[ row.id ] = true;
						var label = row.id;
						if ( row.label ) {
							label = row.id + ' — ' + row.label;
						}
						if ( row.description ) {
							label += ' (' + row.description + ')';
						}
						options.push( { data: row.id, label: label } );
					} );
					combo.setOptions( options );
					// setOptions does not open the menu on its own.
					combo.getMenu().toggle( options.length > 0 );
				} ).catch( function () {
					// Non-fatal: the combobox still accepts a typed item id,
					// which the server-side parse validates.
				} );
			}, 250 ) );

			if ( multi ) {
				// The widget's own menu-choose handler REPLACES the whole
				// value with the picked id — which would drop every
				// previously-picked id. To rebuild the list we need the value
				// as it was BEFORE the pick. A native DOM 'input' listener
				// captures exactly that: it fires on user typing/paste, but
				// NOT on programmatic setValue(), so it never sees the
				// widget's own post-pick overwrite.
				// NOTE: `combo.$input` IS the text-input element — this
				// OOUI's ComboBoxInputWidget has no `.input` sub-widget
				// (the old `combo.input.$input` crashed here, unwiring every
				// combobox on the page).
				var inputEl = combo.$input[ 0 ];
				var lastUserValue = String( inputEl ? inputEl.value : '' );
				if ( inputEl ) {
					inputEl.addEventListener( 'input', function () {
						lastUserValue = inputEl.value;
					} );
				}
				// 'choose' fires on suggestion activation (click/enter) —
				// AFTER the widget's own fill. Rebuild the full list from
				// lastUserValue, replacing its trailing query segment with
				// the picked id (duplicates dropped).
				combo.getMenu().on( 'choose', function ( item ) {
					if ( !item ) {
						return;
					}
					var id = String( item.getData() );
					var picked = [];
					( String( lastUserValue || '' ).split( /[,;]\s*/ ) ).forEach( function ( seg ) {
						seg = String( seg || '' ).trim().toUpperCase();
						if ( /^[QP]\d+$/.test( seg ) && picked.indexOf( seg ) === -1 ) {
							picked.push( seg );
						}
					} );
					if ( picked.indexOf( id ) === -1 ) {
						picked.push( id );
					}
					combo.setValue( picked.join( ', ' ) );
					combo.setOptions( [] );
					combo.getMenu().toggle( false );
					// A group-of-humans author is expanded to its members so
					// the contributor sees the actual authors and can remove
					// one before saving (the server repeats the expansion).
					if ( combo.$element.hasClass( 'wb-entity-combobox-expand-groups' ) ) {
						api.get( { action: 'groupmembers', qid: id } ).then( function ( data ) {
							var members = data && data.groupmembers && data.groupmembers.members || [];
							if ( !members.length ) {
								return;
							}
							var expanded = [];
							picked.forEach( function ( q ) {
								if ( q === id ) {
									members.forEach( function ( member ) {
										var memberId = String( member.qid || '' );
										if ( memberId && expanded.indexOf( memberId ) === -1 ) {
											expanded.push( memberId );
										}
									} );
								} else if ( expanded.indexOf( q ) === -1 ) {
									expanded.push( q );
								}
							} );
							combo.setValue( expanded.join( ', ' ) );
						} );
					}
				} );
			}
		}
	}

	/**
	 * Infuse a server-rendered combobox element and wire it.
	 */
	function wireCombo( $el ) {
		wireWidget(
			OO.ui.ComboBoxInputWidget.static.infuse( $el ),
			$el.hasClass( 'wb-entity-combobox-multi' )
		);
	}

	/**
	 * Programmatic value helpers for the multi-value entity comboboxes
	 * (the author panel injects a confirmed Q-id, the parent dialog fills
	 * the parent field). They keep the OOUI widget in sync when it is
	 * infused; a plain input fallback covers non-OOUI renderings.
	 */
	function inputForCombo( name ) {
		return document.querySelector( 'input[name="' + name + '"]' );
	}

	function comboValues( name ) {
		var input = inputForCombo( name );
		if ( !input ) {
			return [];
		}
		var seen = {};
		var out = [];
		String( input.value || '' ).split( /[,;]\s*/ ).forEach( function ( segment ) {
			var id = String( segment || '' ).trim().toUpperCase();
			if ( /^Q[1-9]\d*$/.test( id ) && !seen[ id ] ) {
				seen[ id ] = true;
				out.push( id );
			}
		} );
		return out;
	}

	function setComboValues( name, values ) {
		var input = inputForCombo( name );
		if ( !input ) {
			return false;
		}
		var joined = values.join( ', ' );
		var $widget = $( input ).closest( '.oo-ui-comboBoxInputWidget' );
		if ( $widget.length ) {
			try {
				var combo = OO.ui.ComboBoxInputWidget.static.infuse( $widget );
				combo.setValue( joined );
				return true;
			} catch ( e ) {
				// Fall through to the native input.
			}
		}
		input.value = joined;
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		return true;
	}

	function addComboValue( name, value ) {
		var id = String( value || '' ).trim().toUpperCase();
		if ( !/^Q[1-9]\d*$/.test( id ) ) {
			return false;
		}
		var values = comboValues( name );
		if ( values.indexOf( id ) === -1 ) {
			values.push( id );
		}
		return setComboValues( name, values );
	}

	function removeComboValue( name, value ) {
		var id = String( value || '' ).trim().toUpperCase();
		var values = comboValues( name ).filter( function ( existing ) {
			return existing !== id;
		} );
		return setComboValues( name, values );
	}

	mw.embeddableContent = mw.embeddableContent || {};
	mw.embeddableContent.entitysuggest = {
		wire: wireCombo,
		wireWidget: wireWidget,
		values: comboValues,
		setValues: setComboValues,
		addValue: addComboValue,
		removeValue: removeComboValue
	};

	mw.loader.using( 'oojs-ui' ).then( function () {
		$( '.wb-entity-combobox.oo-ui-comboBoxInputWidget' ).each( function () {
			wireCombo( $( this ) );
		} );
	} );
}() );
