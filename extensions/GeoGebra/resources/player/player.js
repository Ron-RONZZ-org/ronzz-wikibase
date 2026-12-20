/**
 * GeoGebra sandboxed player.
 *
 * Served from a cookie-less origin (e.g. https://ggb.librescience.org/player.html),
 * embedded by the wiki in a sandboxed <iframe>. It loads the self-hosted
 * GeoGebra app (GeoGebra/deployggb.js + GeoGebra/HTML5/5.0/web3d/) and
 * builds the applet from one of:
 *   - the `file` query parameter — a `.ggb` fetched cross-origin (CORS) from
 *     the wiki (the `[[File:x.ggb]]` media handler);
 *   - the `commandsUrl` query parameter — a `GeoGebra:` page's raw commands
 *     served by Special:GeoGebraCommands (cross-origin, CORS); the `commands`
 *     parameter, if present, carries per-embed extra commands evaluated after
 *     the page commands;
 *   - the `commands` query parameter — raw GeoGebra commands, one per line
 *     (the `<geogebra>` parser tag, no page needed).
 *
 * The applet language is pinned to English so the command syntax is stable
 * regardless of the reader's browser locale.
 *
 * Hardening (Layer 1 — see docs/decisions/geogebra.md):
 *   disableJavaScript: true  — GeoGebra does not run JavaScript from material files
 *   useBrowserForJS: true    — ignores ggbOnInit / object JS update scripts from the file
 * Combined with the iframe origin isolation, a malicious .ggb (or a malicious
 * command set) cannot reach the wiki's DOM, cookies or session.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	var params = new URLSearchParams( window.location.search );
	var file = params.get( 'file' ) || '';
	var commands = params.get( 'commands' ) || '';
	var commandsUrl = params.get( 'commandsUrl' ) || '';
	var full = params.get( 'full' ) === '1';
	var width = full ? window.innerWidth : ( parseInt( params.get( 'w' ), 10 ) || 800 );
	var height = full ? window.innerHeight : ( parseInt( params.get( 'h' ), 10 ) || 600 );
	var app = params.get( 'app' ) || 'classic';
	var view = params.get( 'view' ) || '';

	function fail( message ) {
		var box = document.getElementById( 'ggb-error' );
		box.hidden = false;
		box.textContent = message;
	}

	function applyView( api ) {
		if ( !view ) {
			return;
		}
		var coords = view.split( /[,:]/ ).map( Number );
		if ( coords.length !== 4 || coords.some( isNaN ) ) {
			return;
		}
		try {
			api.setCoordSystem( coords[0], coords[1], coords[2], coords[3] );
		} catch ( e ) {
			// A view hint is cosmetic; never fail the applet for it.
		}
	}

	function runCommands( api, text ) {
		// One raw GeoGebra command per line; `evalCommand` executes them in
		// the applet (the GeoGebra DSL, never page JavaScript).
		text.split( '\n' ).forEach( function ( line ) {
			var command = line.trim();
			if ( !command ) {
				return;
			}
			try {
				api.evalCommand( command );
			} catch ( e ) {
				fail( 'GeoGebra command failed: ' + command );
			}
		} );
	}

	var hasFile = /^https?:\/\//i.test( file );
	var hasCommands = commands.trim() !== '';
	var hasCommandsUrl = /^https?:\/\//i.test( commandsUrl );
	if ( !hasFile && !hasCommands && !hasCommandsUrl ) {
		fail( 'No GeoGebra file or commands were provided.' );
		return;
	}

	var script = document.createElement( 'script' );
	script.src = 'GeoGebra/deployggb.js';
	script.onload = function () {
		/* global GGBApplet */
		var config = {
			appName: app,
			width: width,
			height: height,
			language: 'en',
			showMenuBar: false,
			showToolBar: true,
			showAlgebraInput: true,
			enableRightClick: false,
			enableFileFeatures: false,
			useBrowserForJS: true,
			disableJavaScript: true
		};
		if ( hasFile ) {
			config.filename = file;
		}
		config.appletOnLoad = function ( api ) {
			if ( full ) {
				// Fill the whole tab and follow later resizes (the applet is
				// created at a fixed pixel size).
				window.addEventListener( 'resize', function () {
					if ( typeof api.setSize === 'function' ) {
						api.setSize( window.innerWidth, window.innerHeight );
					}
				} );
			}
			if ( hasCommandsUrl ) {
				fetch( commandsUrl, { credentials: 'omit' } ).then( function ( response ) {
					if ( !response.ok ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return response.text();
				} ).then( function ( text ) {
					runCommands( api, text );
					if ( hasCommands ) {
						runCommands( api, commands );
					}
					applyView( api );
				} ).catch( function () {
					fail( 'GeoGebra commands could not be loaded.' );
				} );
				return;
			}
			if ( hasCommands ) {
				runCommands( api, commands );
			}
			applyView( api );
		};
		var applet = new GGBApplet( config, true );
		// Load the app from the SELF-HOSTED bundle, never the geogebra.org CDN
		// (deployggb.js defaults its codebase to the CDN; the CSP blocks it).
		applet.setHTML5Codebase( 'GeoGebra/HTML5/5.0/web3d/' );
		applet.inject( 'ggb-element' );
	};
	script.onerror = function () {
		fail( 'GeoGebra assets are not installed on this server.' );
	};
	document.head.appendChild( script );
}() );
