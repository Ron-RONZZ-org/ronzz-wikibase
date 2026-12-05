/**
 * Special:Upload form behaviour:
 *
 *  1. Source gating — core's mediawiki.special.upload only sets the initial
 *     disabled state for the URL field; when Url is the selected source
 *     (this instance's fresh-load default) the FILE picker must be disabled
 *     too. Core's own radio-change handler keeps both in sync afterwards.
 *  2. Empty Author / License warning — on submit, warn (cancellable) when
 *     either field is empty; the user may still upload.
 *  3. Upload submission through a SAME-ORIGIN `fetch` POST in THIS tab.
 *     The form is never submitted into a newly opened top-level window (a
 *     fresh blank tab can lose the MediaWiki session) and never into a
 *     hidden iframe (Special:Upload responses carry X-Frame-Options: DENY,
 *     so the iframe cannot load either the error page or the File: page).
 *     The fetch keeps the POST in the current page's session, so on failure
 *     the page does not navigate and the file input, author, license and
 *     every other field stay intact. On success the current tab goes to the
 *     File: page (normal "Upload") or the pre-opened destination tab does
 *     ("upload another").
 *
 *     "Submit and upload another image from same author" additionally opens a
 *     DESTINATION TAB on click (the user gesture guarantees it is not blocked).
 *     Success navigates that tab to the File: page, whose filepage.js opener
 *     hand-off resets THIS tab to a fresh prefilled form for the next image.
 *     Failure closes the destination tab and shows the server's error inline
 *     here; a stale CSRF token is refreshed so the user can retry immediately.
 *     A duplicate/exists warning SHOWS the stock warning page immediately:
 *     the response already carries the stashed file's form, which is
 *     re-submitted in this tab. There is no separate "Review" click.
 *
 *     uploadmeta.js's Wikimedia URL → browser-blob conversion calls the
 *     shared mw.embeddableContent.upload.submitConverted() hook instead of
 *     natively submitting the form, so the converted file also rides the
 *     fetch POST.
 *
 *  4. Drag-and-drop / clipboard paste is owned by the dependency-free
 *     resources/uploadpaste.js, which binds while this module's heavier
 *     dependencies (uploadmeta → oojs-ui, uploadimage) are still loading.
 *     See that file for the intake itself.
 */
( function () {
	'use strict';

	var DESTINATION_WINDOW_NAME = 'wbuploadanother';

	/** The form being enhanced, resolved once on DOM ready. */
	var $form = null;
	var $error = null;
	var $status = null;
	var formAction = '';

	/** State of the fetch submission. */
	var uploadInProgress = false;
	var conversionInProgress = false;
	var uploadmetaFailed = false;
	var fetchInProgress = false;
	var pendingDestinationWindow = null;
	var lastSubmitter = null;
	/** Whether the one automatic retry after a CSRF refresh has been used. */
	var tokenRetryUsed = false;

	/** Delayed loading overlay state (URL-mode uploads). */
	var loadingTimer = null;
	var $loading = null;
	var LOADING_DELAY_MS = 1000;

	/**
	 * Resolve an HTMLForm field NAME to its real <input> (php-mode id, an
	 * OOUI widget wrapper's inner input, or a name lookup) — the
	 * uploadmeta.js findInput contract.
	 */
	function findInput( name ) {
		var el = document.getElementById( name );
		if ( el && el.tagName === 'INPUT' ) {
			return el;
		}
		if ( el ) {
			var inner = el.querySelector( 'input' );
			if ( inner ) {
				return inner;
			}
		}
		return document.querySelector( 'input[name="' + name + '"]' ) || null;
	}

	function fieldValue( name ) {
		var el = findInput( name );
		return el ? String( el.value || '' ) : '';
	}

	/** The current Source-filename <input type=file>, or null. */
	function fileInput() {
		var input = findInput( 'wpUploadFile' );
		return input && input.type === 'file' ? input : null;
	}

	/** A Codex error message box (same markup Html::errorBox() uses). */
	function makeMessageBox( text ) {
		return $( '<div>' )
			.addClass( 'cdx-message cdx-message--error' )
			.append(
				$( '<div>' )
					.addClass( 'cdx-message__content' )
					.text( text )
			);
	}

	function showError( content ) {
		$error.empty().append( content ).show();
		$error.attr( 'tabindex', '-1' ).trigger( 'focus' );
	}

	function clearError() {
		$error.empty().hide();
	}

	function setStatus( text ) {
		if ( text ) {
			$status.text( text ).show();
		} else {
			$status.text( '' ).hide();
		}
	}

	/** @return {boolean} whether the URL source is selected. */
	function isUrlMode() {
		var radio = document.getElementById( 'wpSourceTypeUrl' ) ||
			document.getElementById( 'wpSourceTypeurl' );
		if ( radio ) {
			return radio.checked;
		}
		// No radio (a stripped-down form): fall back to a filled URL field.
		var url = findInput( 'wpUploadFileURL' );
		return !!( url && String( url.value || '' ).trim() );
	}

	/**
	 * The URL-fetch loading overlay: shown only when an upload is still
	 * running after LOADING_DELAY_MS, so a fast fetch never flashes a modal.
	 * It blocks pointer events, which also prevents repeated Upload clicks.
	 */
	function showLoading() {
		if ( $loading || !$form ) {
			return;
		}
		var $bar = $( '<div class="wb-upload-loading-bar" role="progressbar" aria-valuetext="' +
			mw.msg( 'embeddablecontent-upload-url-wait' ) + '"></div>' );
		$loading = $( '<div class="wb-upload-loading" role="alertdialog" aria-modal="true"></div>' )
			.append(
				$( '<div class="wb-upload-loading-box"></div>' )
					.append( $bar )
					.append(
						$( '<p class="wb-upload-loading-text"></p>' )
							.text( mw.msg( 'embeddablecontent-upload-url-wait' ) )
					)
			);
		$( document.body ).append( $loading );
	}

	function hideLoading() {
		if ( loadingTimer !== null ) {
			clearTimeout( loadingTimer );
			loadingTimer = null;
		}
		if ( $loading ) {
			$loading.remove();
			$loading = null;
		}
	}

	function armLoadingTimer() {
		if ( loadingTimer !== null || $loading ) {
			return;
		}
		loadingTimer = setTimeout( function () {
			loadingTimer = null;
			showLoading();
		}, LOADING_DELAY_MS );
	}

	/** @return {boolean} whether `url` has the Special:Upload path. */
	function isUploadUrl( url ) {
		try {
			return new URL( url, window.location.href ).pathname ===
				new URL( formAction, window.location.href ).pathname;
		} catch ( e ) {
			return false;
		}
	}

	function isLoginUrl( url ) {
		try {
			var u = new URL( url, window.location.href );
			return /Special:UserLogin/.test( u.pathname ) ||
				/[?&]title=Special:UserLogin/.test( u.search );
		} catch ( e ) {
			return false;
		}
	}

	/** Refresh the form's CSRF token from the current session. */
	function refreshToken() {
		return new mw.Api().get( {
			action: 'query',
			meta: 'tokens',
			type: 'csrf'
		} ).then( function ( data ) {
			var token = data && data.query && data.query.tokens &&
				data.query.tokens.csrftoken;
			if ( !token ) {
				throw new Error( 'no csrf token' );
			}
			$( findInput( 'wpEditToken' ) ).val( token );
			return token;
		} );
	}

	/**
	 * The pre-opened destination tab, with a small placeholder so the user
	 * does not see a blank page while the upload runs.
	 */
	function openDestination() {
		var w;
		try {
			w = window.open( '', DESTINATION_WINDOW_NAME );
		} catch ( e ) {
			return null;
		}
		if ( !w ) {
			return null;
		}
		try {
			var message = mw.msg( 'embeddablecontent-upload-uploading' );
			w.document.title = message;
			w.document.body.textContent = message;
			w.document.body.style.fontFamily = 'sans-serif';
			w.document.body.style.padding = '2em';
			w.document.body.style.color = '#202122';
		} catch ( e ) {
			// The tab is still usable even if the placeholder could not be written.
		}
		return w;
	}

	/** Close the destination tab, or leave a readable message if the browser refuses. */
	function closeDestination() {
		var w = pendingDestinationWindow;
		pendingDestinationWindow = null;
		if ( !w || w.closed ) {
			return;
		}
		try {
			w.close();
		} catch ( e ) {
			// Fall through to the message below.
		}
		if ( !w.closed ) {
			try {
				w.document.body.textContent = mw.msg( 'embeddablecontent-upload-close-tab' );
			} catch ( e ) {
				// Cross-origin or already gone — nothing more to do.
			}
		}
	}

	/** Reset everything after an aborted conversion or a failure. */
	function cancelPendingUpload() {
		uploadInProgress = false;
		conversionInProgress = false;
		fetchInProgress = false;
		hideLoading();
		setStatus( '' );
		closeDestination();
	}

	function finishSuccess( url ) {
		var destination = pendingDestinationWindow;
		pendingDestinationWindow = null;
		uploadInProgress = false;
		conversionInProgress = false;
		fetchInProgress = false;
		hideLoading();
		setStatus( '' );
		if ( destination && !destination.closed ) {
			try {
				destination.location.href = url;
				return;
			} catch ( e ) {
				// Cross-origin destination — navigate this tab instead.
			}
		}
		window.location.href = url;
	}

	function finishFailure( content ) {
		uploadInProgress = false;
		conversionInProgress = false;
		fetchInProgress = false;
		hideLoading();
		setStatus( '' );
		closeDestination();
		showError( content );
		// A retry must go back through the fetch handler.
		$form.attr( 'target', '_self' );
	}

	/** @return {boolean} whether the response document is a duplicate/exists warning. */
	function isWarningPage( doc ) {
		return !!doc.querySelector(
			'input[name="wpUploadIgnoreWarning"], .mw-destfile-warning'
		);
	}

	/** @return {string} the first server-rendered error box, or ''. */
	function errorHtmlFrom( doc ) {
		var selectors = [
			'#mw-content-text .cdx-message--error',
			'#mw-content-text .mw-message-box-error',
			'#mw-content-text .errorbox',
			'#mw-content-text .mw-message-box'
		];
		for ( var i = 0; i < selectors.length; i++ ) {
			var el = doc.querySelector( selectors[ i ] );
			if ( el ) {
				return el.outerHTML;
			}
		}
		return '';
	}

	/**
	 * Add a hidden control unless one already exists, replacing its value.
	 * Native form.submit() does NOT include submit buttons, so the core
	 * `wpUpload` / `wpUploadIgnoreWarning` marker must be a hidden field.
	 */
	function addHidden( form, name, value ) {
		if ( !form || !name ) {
			return null;
		}
		var existing = form.querySelector( 'input[type="hidden"][name="' + name + '"]' );
		if ( existing ) {
			existing.value = value;
			return existing;
		}
		var input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = name;
		input.value = value;
		form.appendChild( input );
		return input;
	}

	/**
	 * A recoverable warning (duplicate/exists): SHOW the stock warning page
	 * immediately. The server has already stashed the file and returned that
	 * page; there is nothing to confirm in an interstitial. Re-submitting the
	 * response's own form carries the stash key, so the warning page renders
	 * in this tab without re-uploading the file. (The old "Review" button
	 * re-submitted the ORIGINAL form instead: a native submit omits submit
	 * buttons, so it sent no `wpUpload` and the server treated it as a fresh
	 * GET — the upload was silently cancelled.)
	 */
	function showWarningPage( doc ) {
		uploadInProgress = false;
		conversionInProgress = false;
		fetchInProgress = false;
		hideLoading();
		setStatus( '' );
		closeDestination();

		var warningForm = doc ? doc.querySelector( '#mw-upload-form' ) : null;
		var stashKey = warningForm ?
			warningForm.querySelector( 'input[name="wpSessionKey"]' ) : null;

		if ( warningForm && stashKey && String( stashKey.value || '' ) !== '' ) {
			addHidden( warningForm, 'wpUpload', '1' );
			warningForm.style.display = 'none';
			document.body.appendChild( warningForm );
			warningForm.submit();
			return;
		}

		// No stash key (the stash itself failed): re-process the original
		// form so the server produces the warning page, keeping the file.
		$form.attr( 'target', '_self' );
		addHidden( $form[ 0 ], 'wpUpload', '1' );
		$form[ 0 ].submit();
	}

	/** Handle the parsed response document of a failed fetch POST. */
	function handleResponseDoc( doc ) {
		if ( !doc || !doc.body ) {
			finishFailure( makeMessageBox(
				mw.msg( 'embeddablecontent-upload-failed-generic' )
			) );
			return;
		}
		if ( doc.body.classList.contains( 'wb-upload-token-failed' ) ) {
			if ( mw.user.isAnon() ) {
				finishFailure( makeMessageBox( mw.msg( 'embeddablecontent-upload-logged-out' ) ) );
				return;
			}
			if ( tokenRetryUsed ) {
				// The automatic retry also hit a stale token (the session
				// changed again): refresh once more and keep the file, but do
				// not loop.
				refreshToken().then( function () {
					finishFailure( makeMessageBox(
						mw.msg( 'embeddablecontent-upload-session-refreshed' )
					) );
				}, function () {
					finishFailure( makeMessageBox(
						mw.msg( 'embeddablecontent-upload-failed-generic' )
					) );
				} );
				return;
			}
			// The token can be stale after a long-idle form. Refresh it and
			// retry the SAME fetch automatically once — the file input and
			// the destination tab are still alive, so the user does not have
			// to click again.
			tokenRetryUsed = true;
			refreshToken().then( function () {
				fetchInProgress = false;
				uploadInProgress = false;
				startFetchSubmit( true );
			}, function () {
				finishFailure( makeMessageBox(
					mw.msg( 'embeddablecontent-upload-failed-generic' )
				) );
			} );
			return;
		}
		if ( isWarningPage( doc ) ) {
			showWarningPage( doc );
			return;
		}
		var errorHtml = errorHtmlFrom( doc );
		finishFailure(
			errorHtml || makeMessageBox( mw.msg( 'embeddablecontent-upload-failed-generic' ) )
		);
	}

	/** POST the form with fetch, keeping the page (and file) in place on failure. */
	function startFetchSubmit( isTokenRetry ) {
		if ( fetchInProgress ) {
			return;
		}
		if ( !isTokenRetry ) {
			// A fresh user-initiated submission gets its own one auto-retry.
			tokenRetryUsed = false;
		}
		fetchInProgress = true;
		uploadInProgress = true;
		if ( isUrlMode() ) {
			armLoadingTimer();
		}
		setStatus( mw.msg( 'embeddablecontent-upload-uploading' ) );
		$form.attr( 'target', '_self' );

		var form = $form[ 0 ];
		var data;
		try {
			data = new FormData( form );
		} catch ( e ) {
			finishFailure( makeMessageBox( mw.msg( 'embeddablecontent-upload-failed-generic' ) ) );
			return;
		}

		// FormData omits submit buttons. Add the clicked one (the only way
		// core processes an upload) unless uploadmeta replicated it already.
		var submitter = lastSubmitter ||
			form.querySelector( 'input[type="submit"][name="wpUpload"], button[type="submit"][name="wpUpload"]' );
		if ( submitter && submitter.name ) {
			data.delete( submitter.name );
			data.append( submitter.name, submitter.value || '1' );
		}

		fetch( formAction, {
			method: 'POST',
			body: data,
			credentials: 'same-origin',
			redirect: 'follow'
		} ).then( function ( response ) {
			var url = response.url;
			if ( isLoginUrl( url ) ) {
				finishFailure( makeMessageBox( mw.msg( 'embeddablecontent-upload-logged-out' ) ) );
				return;
			}
			if ( !isUploadUrl( url ) ) {
				// The upload redirects to the File: page on success.
				finishSuccess( url );
				return;
			}
			return response.text().then( function ( html ) {
				var doc = new DOMParser().parseFromString( html, 'text/html' );
				handleResponseDoc( doc );
			} );
		} ).catch( function () {
			finishFailure( makeMessageBox( mw.msg( 'embeddablecontent-upload-failed-generic' ) ) );
		} );
	}

	mw.loader.using( 'mediawiki.notification' ).then( function init() {
		$form = $( '#mw-upload-form' );
		if ( $form.length === 0 ) {
			// The module can execute before the body is parsed on a warm
			// ResourceLoader cache with a fast network: retry at DOM ready
			// instead of silently leaving the form unenhanced.
			if ( document.readyState === 'loading' ) {
				document.addEventListener( 'DOMContentLoaded', init, { once: true } );
			}
			return;
		}
		formAction = $form.attr( 'action' ) || window.location.href;
		$form.attr( 'target', '_self' );

		$error = $( '<div>' )
			.attr( { id: 'wb-upload-error', role: 'alert', 'aria-live': 'assertive' } )
			.addClass( 'wb-upload-error' )
			.hide()
			.prependTo( $form );
		$status = $( '<div>' )
			.attr( { id: 'wb-upload-status', role: 'status', 'aria-live': 'polite' } )
			.addClass( 'wb-upload-status' )
			.hide()
			.insertAfter( $error );

		// uploadmeta.js's async Wikimedia blob conversion must hand the
		// completed form to the fetch path instead of natively submitting it.
		mw.embeddableContent = mw.embeddableContent || {};
		mw.embeddableContent.upload = mw.embeddableContent.upload || {};
		mw.embeddableContent.upload.submitConverted = function () {
			startFetchSubmit();
		};

		// 1. Source-field gating (initial state; core keeps it in sync after
		// a radio change).
		var $file = $( '#wpUploadFile' );
		var $fileRadio = $( '#wpSourceTypeFile' );
		if ( $file.length && $fileRadio.length ) {
			$file.prop( 'disabled', !$fileRadio.prop( 'checked' ) );
		}

		// The form may have been open for a long time; start from a token
		// that is valid for the current session. Failure recovery refreshes
		// it again if the session changes later.
		if ( !mw.user.isAnon() ) {
			refreshToken().catch( function () {} );
		}

		// 2 + 3. Submit-button click: warn first, then open the destination
		// tab for "upload another". The POST itself is the fetch in THIS tab.
		$form.on( 'click', 'input[type="submit"], button[type="submit"]', function ( e ) {
			// The warning-recovery form's Cancel/Re-upload button must never
			// be blocked by the empty-field warning.
			var buttonName = this.name || '';
			if ( buttonName === 'wpCancelUpload' || buttonName === 'wpReUpload' ) {
				// The warning/error form's Cancel/Re-upload buttons restore the
				// form server-side; let that response replace this page normally.
				$form.attr( 'target', '_self' );
				return;
			}
			var missing = [];
			// The active author mode decides which field is "the author" —
			// the entity combobox when the semantic-entity checkbox is on.
			var authorEntityMode = document.getElementById( 'wpUploadAuthorIsEntity' );
			var authorEmpty = authorEntityMode && authorEntityMode.checked
				? !fieldValue( 'wpUploadAuthorEntity' ).trim()
				: !fieldValue( 'wpUploadAuthor' ).trim();
			// The source supplies the author when the author is blank (the
			// semantic item inherits its `attributed to` statements), so the
			// empty-author warning only fires when BOTH are empty.
			var sourceTextMode = document.getElementById( 'wpUploadSourceIsText' );
			var sourceValue = sourceTextMode && sourceTextMode.checked
				? fieldValue( 'wpUploadSourceText' )
				: fieldValue( 'wpUploadSource' );
			var sourceEmpty = !sourceValue.trim();
			if ( authorEmpty && sourceEmpty ) {
				missing.push( mw.msg( 'embeddablecontent-upload-author-source' ) );
			}
			if ( !fieldValue( 'wpLicense' ).trim() ) {
				missing.push( mw.msg( 'embeddablecontent-upload-license' ) );
			}
			if ( missing.length > 0 &&
				!window.confirm( mw.msg( 'embeddablecontent-upload-missing-confirm', missing.join( ', ' ) ) )
			) {
				e.preventDefault();
				return;
			}
			if ( uploadInProgress || conversionInProgress ) {
				e.preventDefault();
				return;
			}
			clearError();
			if ( isUrlMode() ) {
				armLoadingTimer();
			}
			lastSubmitter = this;
			$form.attr( 'target', '_self' );
			uploadmetaFailed = false;
			pendingDestinationWindow = this.id === 'wpUploadAnother' ?
				openDestination() :
				null;
		} );

		// e.preventDefault() stops the native navigation; the fetch above
		// owns the submission. uploadmeta.js may prevent the first submit to
		// convert a Wikimedia URL into a browser-supplied blob; its
		// submitConverted() hook resumes the fetch afterwards.
		$form.on( 'submit', function ( e ) {
			if ( e.isDefaultPrevented() ) {
				conversionInProgress = true;
				if ( isUrlMode() ) {
					armLoadingTimer();
				}
				return;
			}
			e.preventDefault();
			conversionInProgress = false;
			startFetchSubmit();
		} );

		// 2b. Source toggle: clear the DESELECTED source's preview so the
		// form never shows a file preview and a URL preview at the same
		// time. Switching back to the file picker re-renders its preview.
		$form.on( 'change', 'input[name="wpSourceType"]', function () {
			var fileEl = fileInput();
			if ( $( '#wpSourceTypeFile' ).prop( 'checked' ) ) {
				$form.find( '.wb-uploadmeta-preview, .wb-uploadmeta-status' ).empty().hide();
				if ( fileEl && fileEl.files && fileEl.files.length > 0 &&
					mw.embeddableContent.uploadImage
				) {
					mw.embeddableContent.uploadImage.refresh( fileEl );
				}
			} else if ( fileEl && mw.embeddableContent.uploadImage ) {
				mw.embeddableContent.uploadImage.clearPreview( fileEl );
			}
		} );

		// 2c. Author / source mode toggles. The entity and plain-text
		// variants are both in the form; the checkbox selects the active
		// one and the server reads only that mode. JS-off shows both rows —
		// the server still honours the checkbox, so no value is lost.
		function rowFor( id ) {
			var el = document.getElementById( id ) ||
				document.querySelector( '[name="' + id + '"]' );
			if ( !el ) {
				return null;
			}
			return el.closest( 'tr' ) ||
				el.closest( '[class*="mw-htmlform-field"]' ) ||
				null;
		}

		/**
		 * HTMLForm renders a field's help as a SEPARATE `<tr>` after the
		 * field row (`<td class="htmlform-tip">…`), so hiding the field row
		 * alone leaves its help text visible (the Special:Upload author-list
		 * help did exactly that). Hide/show the adjacent help row together
		 * with the field.
		 */
		function isHelpRow( row ) {
			return !!( row && row.tagName === 'TR' && row.cells &&
				row.cells.length === 1 && row.cells[ 0 ].classList.contains( 'htmlform-tip' ) );
		}

		function setRowVisible( row, visible ) {
			if ( !row ) {
				return;
			}
			row.style.display = visible ? '' : 'none';
			if ( row.tagName !== 'TR' ) {
				return;
			}
			var next = row.nextElementSibling;
			while ( isHelpRow( next ) ) {
				next.style.display = visible ? '' : 'none';
				next = next.nextElementSibling;
			}
		}

		function syncAuthorMode() {
			var checkbox = document.getElementById( 'wpUploadAuthorIsEntity' );
			var entity = !!( checkbox && checkbox.checked );
			setRowVisible( rowFor( 'wpUploadAuthor' ), !entity );
			setRowVisible( rowFor( 'wpUploadAuthorEntity' ), entity );
			// The name→match→confirm panel belongs to the semantic-entity
			// mode only (resources/authorsearch.js).
			[
				rowFor( 'wpUploadAuthorNames' ),
				rowFor( 'wb-UploadAuthor-search' ),
				rowFor( 'wpUploadAuthorChoices' )
			].forEach( function ( row ) {
				setRowVisible( row, entity );
			} );
		}

		function syncSourceMode() {
			var checkbox = document.getElementById( 'wpUploadSourceIsText' );
			var text = !!( checkbox && checkbox.checked );
			setRowVisible( rowFor( 'wpUploadSource' ), !text );
			setRowVisible( rowFor( 'wpUploadSourceText' ), text );
		}

		$form.on( 'change', '#wpUploadAuthorIsEntity', syncAuthorMode );
		$form.on( 'change', '#wpUploadSourceIsText', syncSourceMode );
		syncAuthorMode();
		syncSourceMode();

		// 2d. Rights basis: shown for the two "all rights reserved" licence
		// choices (Proprietary / All rights reserved), which are the cases
		// where the legal ground is not implied by the licence. The dropdown
		// still offers "own work" (and the other bases) as an override. The
		// Q-ids ride the help span (data-*), never the script.
		function syncRightsBasis() {
			var config = document.querySelector( '.wb-rights-basis-config' );
			var input = document.getElementById( 'wpUploadRightsBasis' );
			if ( !config || !input ) {
				return;
			}
			var license = fieldValue( 'wpLicense' ).trim();
			var allRights = config.getAttribute( 'data-all-rights-reserved' ) || '';
			var proprietary = config.getAttribute( 'data-proprietary' ) || '';
			var publicDomainLicense = config.getAttribute( 'data-public-domain-license' ) || '';
			var citation = config.getAttribute( 'data-citation-exception' ) || '';
			var licensed = config.getAttribute( 'data-licensed' ) || '';
			var publicDomain = config.getAttribute( 'data-public-domain' ) || '';
			var inferred = '';
			if ( license === allRights || license === proprietary ) {
				inferred = citation;
			} else if ( license === publicDomainLicense ) {
				inferred = publicDomain;
			} else if ( license !== '' ) {
				inferred = licensed;
			}
			setRowVisible(
				rowFor( 'wpUploadRightsBasis' ),
				license === allRights || license === proprietary
			);
			if ( inferred && input.value.trim() === '' ) {
				input.value = inferred;
				input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}
		$form.on( 'change', '#wpLicense', syncRightsBasis );
		$form.on( 'input', '#wpLicense', syncRightsBasis );
		syncRightsBasis();

		// uploadmeta.js reports its own conversion errors; close the empty
		// destination tab and free the form so the user can retry.
		mw.hook( 'embeddableContent.uploadmeta.failed' ).add( function () {
			uploadmetaFailed = true;
			cancelPendingUpload();
		} );

		// 4. Drag-and-drop / clipboard paste is handled by
		// resources/uploadpaste.js (dependency-free, bound before this
		// module's heavier dependencies finish loading).
	} );
}() );
