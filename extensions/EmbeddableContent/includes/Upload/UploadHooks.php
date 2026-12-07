<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Upload;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Fields\EntityCombobox;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Upload\UploadBase;

/**
 * Special:Upload enhancements (the upload-enhancements batch):
 *
 *  - semantic license combobox replacing the core MediaWiki:Licenses
 *    dropdown (UploadFormInitDescriptor) — the value is a license ITEM id,
 *    so the file page gets a wikilink reference instead of a {{template}};
 *  - "Author" (free text, or an agent item when the semantic-entity
 *    checkbox is ticked), "Source" (a source-class item by default, or
 *    plain text when its checkbox is ticked) and "Additional license
 *    information" fields;
 *  - the duplicated "Maximum file size: 1 GB (your chosen file from your
 *    device)" notes collapse to a single note on the file field
 *    (UploadFormSourceDescriptors), and the URL field gains the shared
 *    validate-button wiring span (uploadmeta.js);
 *  - the file description page text carries the human-readable attribution
 *    (UploadForm:getInitialPageText);
 *  - item-per-upload (UploadComplete, marker-gated): every Special:Upload
 *    form submission creates/reuses the sitelinked image item holding the
 *    semantic statements (ImageItemCreator) — MsUpload drag-drop and API
 *    uploads are untouched.
 *
 * Hook handler methods are static (the extension.json "upload" handler);
 * MediaWiki passes the descriptor / pageText by reference.
 *
 * @license GPL-2.0-or-later
 */
final class UploadHooks {

	/**
	 * Whether the file being processed already existed before this upload,
	 * captured by UploadVerifyUpload (the only hook that runs before the
	 * file row is written). Null when the hook did not run.
	 */
	private static ?bool $wasReupload = null;

	/**
	 * UploadFormInitDescriptor: replace the core License dropdown with the
	 * semantic entity combobox (options from the seed's license items +
	 * entity search), add the author + additional-license-info text fields,
	 * and mark the form for itemization on submit.
	 *
	 * @param array<string,mixed> $descriptor
	 */
	public static function onUploadFormInitDescriptor( array &$descriptor ): void {
		// A destination that already exists is the re-upload page (the File:
		// page's "Upload a new version" link, or core's overwrite warning).
		// Its current facts prefill the fields below so the contributor sees
		// what will be replaced instead of a blank form.
		$reuploadRecord = self::existingImageFacts();

		// The UploadForm is a php-mode HTMLForm — a plain `combobox` type
		// would render as an <input>+<datalist> with no entity autocomplete.
		// The shared Fields\EntityCombobox builder sets OOUIComboboxField
		// (forces the OOUI ComboBoxInputWidget, infusable) so the
		// entity-suggest module wires it exactly like the Add* pages', and
		// scopes the search to the license class.
		$descriptor['License'] = EntityCombobox::licenseSpec(
			'embeddablecontent-upload-license',
			'embeddablecontent-upload-license-help',
			self::config()
		) + [
			'section' => 'description',
			'id' => 'wpLicense',
		];

		// Rights basis: the legal ground for the reproduction. The options
		// come from the seeded `rights basis` items; the field is revealed
		// by uploadform.js only for "All rights reserved"/"Proprietary",
		// and inferred for the other licence choices. The data-* span lets
		// the script do the inference without hardcoded Q-ids.
		$rightsBasisItems = self::config()->rightsBasisItems();
		if ( $rightsBasisItems !== [] ) {
			$licenses = self::config()->licenseItems();
			$keys = self::config()->rightsBasisKeys();
			$attr = static function ( string $name, string $value ): string {
				return $value === '' ? ''
					: ' data-' . $name . '="' . htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ) . '"';
			};
			$descriptor['UploadRightsBasis'] = EntityCombobox::spec(
				'embeddablecontent-upload-rights-basis',
				[],
				false,
				[
					'id' => 'wpUploadRightsBasis',
					'section' => 'description',
					'options' => $rightsBasisItems,
					'cssclass' => 'wb-entity-combobox wb-upload-rights-basis',
					'help' => htmlspecialchars(
						wfMessage( 'embeddablecontent-upload-rights-basis-help' )->text()
					) . '<span class="wb-rights-basis-config"'
						. $attr( 'all-rights-reserved', $licenses['All rights reserved'] ?? '' )
						. $attr( 'proprietary', $licenses['Proprietary'] ?? '' )
						. $attr( 'public-domain-license', $licenses['Public domain'] ?? '' )
						. $attr( 'citation-exception', $keys['citationException'] ?? '' )
						. $attr( 'licensed', $keys['licensed'] ?? '' )
						. $attr( 'public-domain', $keys['publicDomain'] ?? '' )
						. $attr( 'own-work', $keys['ownWork'] ?? '' )
						. '></span>',
				]
			);
		}

		// Author: a free-text name by default, or a semantic ENTITY (an agent
		// item — the same model as the AddSource author field) when the
		// checkbox is ticked. Both fields stay in the form; the checkbox
		// selects which one the server reads, and resources/uploadform.js
		// hides the inactive one (JS-off still submits a coherent value).
		// The field group comes from the shared ImageUploadHelper (the same
		// builder the Add* portrait/logo sections use).
		$authorFields = ImageUploadHelper::authorFields(
			'Upload',
			'embeddablecontent-upload-author',
			self::config(),
			[ 'section' => 'description' ],
			false
		);
		// The author-NAME panel (the AddSource logic): in semantic-entity mode
		// the contributor pastes names, runs action=authorresolve and confirms
		// every match; the confirmed ids land in the multi-value
		// UploadAuthorEntity field below. resources/uploadform.js shows the
		// panel only while the checkbox is ticked.
		$authorPanel = \EmbeddableContent\Fields\PersonPanelFields::spec(
			'UploadAuthor',
			'UploadAuthor',
			'wpUploadAuthorEntity',
			[
				'names' => 'embeddablecontent-source-field-authornames',
				'namesHelp' => 'embeddablecontent-source-field-authornames-help',
				'search' => 'embeddablecontent-source-field-authorsearch',
			],
			RequestContext::getMain(),
			[],
			[ 'section' => 'description' ]
		);
		$descriptor += [
			'UploadAuthor' => $authorFields['UploadAuthor'],
			'UploadAuthorIsEntity' => $authorFields['UploadAuthorIsEntity'],
		] + $authorPanel + [
			'UploadAuthorEntity' => $authorFields['UploadAuthorEntity'],
		];
		// Source: an optional entity (a Source:/work item) by default, or a
		// plain-text provenance string when the checkbox is ticked. When a
		// source entity is given and no entity author is, the upload item
		// inherits the source's `attributed to` statements.
		$descriptor['UploadSource'] = EntityCombobox::spec(
			'embeddablecontent-upload-source',
			array_values( self::config()->sourceClasses() ),
			false,
			[
				'id' => 'wpUploadSource',
				'section' => 'description',
				'cssclass' => 'wb-entity-combobox wb-upload-source-entity',
			]
		);
		$descriptor['UploadSourceIsText'] = [
			'type' => 'check',
			'section' => 'description',
			'id' => 'wpUploadSourceIsText',
			'label-message' => 'embeddablecontent-upload-source-text-check',
		];
		$descriptor['UploadSourceText'] = [
			'type' => 'text',
			'section' => 'description',
			'id' => 'wpUploadSourceText',
			'cssclass' => 'wb-upload-source-text',
			'label-message' => 'embeddablecontent-upload-source-text',
			'maxlength' => 500,
		];
		// Describes: the semantic entity/entities the file depicts
		// (`describes`, the same P921-aligned property the math/works use).
		// Multi-value: one statement per selected item.
		if ( self::config()->describesPropertyId() !== null ) {
			$descriptor['UploadDescribes'] = EntityCombobox::spec(
				'embeddablecontent-upload-describes',
				[],
				true,
				[
					'id' => 'wpUploadDescribes',
					'section' => 'description',
					'cssclass' => 'wb-entity-combobox wb-entity-combobox-multi wb-upload-describes',
					'help-message' => 'embeddablecontent-upload-describes-help',
					'wbExcludeFileItems' => true,
				]
			);
		}
		$descriptor['UploadLicenseInfo'] = [
			'type' => 'text',
			'section' => 'description',
			'id' => 'wpUploadLicenseInfo',
			'label-message' => 'embeddablecontent-upload-licenseinfo',
			'maxlength' => 250,
		];
		// Marker: only Special:Upload FORM submissions get the image item
		// (MsUpload drag-drop and API uploads carry no wpUploadmetaItemize).
		$descriptor['UploadmetaItemize'] = [
			'type' => 'hidden',
			'id' => 'wpUploadmetaItemize',
			'default' => '1',
		];
		// Image-processing options (resources/uploadimage.js): resize large
		// images before upload, and auto-correct the file extension from the
		// file's detected MIME type. Both default ON. The field NAMES match
		// the module's discovery contract (`wpUploadResize` /
		// `wpUploadAutoExt`, derived from the file field `wpUploadFile`).
		$descriptor['UploadResize'] = [
			'type' => 'check',
			'section' => 'options',
			'id' => 'wpUploadResize',
			'label-message' => 'embeddablecontent-upload-resize',
			'default' => true,
		];
		$descriptor['UploadAutoExt'] = [
			'type' => 'check',
			'section' => 'options',
			'id' => 'wpUploadAutoExt',
			'label-message' => 'embeddablecontent-upload-autoext',
			'default' => true,
		];
		// "Copy internal embed code" (2026-09 UX batch): checked by default;
		// on a successful upload the destination File: page copies
		// [[File:xxx]] to the clipboard (BeforePageRedirect appends
		// ?wbuploadcopy=1; resources/filepage.js performs the copy with the
		// FINAL file name).
		$descriptor['UploadCopyEmbed'] = [
			'type' => 'check',
			'section' => 'options',
			'id' => 'wpUploadCopyEmbed',
			'label-message' => 'embeddablecontent-upload-copyembed',
			'default' => true,
		];
		// "Submit and upload another image from same author": a SECOND submit
		// button. Core only processes an upload when wpUpload is checked
		// (SpecialUpload::loadRequest), so it must carry name=wpUpload; the
		// value 'another' distinguishes the click. BeforePageRedirect reads
		// it and appends ?wbanother=1 + the preserved fields; the
		// destination-tab + same-origin fetch POST + prefilled-reload behaviour
		// is wired by resources/uploadform.js and resources/filepage.js.
		$descriptor['UploadAnother'] = [
			'type' => 'submit',
			'name' => 'wpUpload',
			'default' => 'another',
			'buttonlabel-message' => 'embeddablecontent-upload-another',
			'id' => 'wpUploadAnother',
			'flags' => [],
		];

		if ( $reuploadRecord !== null ) {
			$descriptor = self::applyReuploadPrefill( $descriptor, $reuploadRecord );
		}
	}

	/**
	 * The current image facts when the submitted destination already exists,
	 * or null on a fresh upload. The re-upload page is identified by the
	 * destination title (`?wpDestFile=` is set by the File: page's "Upload a
	 * new version" link and by core's overwrite warning).
	 *
	 * @return array<string,string>|null
	 */
	private static function existingImageFacts(): ?array {
		$request = RequestContext::getMain()->getRequest();
		$dest = trim( (string)$request->getVal( 'wpDestFile', '' ) );
		if ( $dest === '' ) {
			return null;
		}
		$title = Title::newFromText( $dest, NS_FILE );
		if ( $title === null || $title->getNamespace() !== NS_FILE || !$title->exists() ) {
			return null;
		}
		return ImageFactsRecord::forFileTitle( self::config(), $title );
	}

	/**
	 * Prefill the form fields with an existing image record and add the
	 * explanation notice. Posted values still win: HTMLForm uses a field's
	 * default only when the request does not carry that field.
	 *
	 * @param array<string,mixed> $descriptor
	 * @param array<string,string> $record
	 * @return array<string,mixed>
	 */
	private static function applyReuploadPrefill( array $descriptor, array $record ): array {
		$set = static function ( array $spec, $value ): array {
			$spec['default'] = $value;
			return $spec;
		};

		$descriptor['License'] = $set( $descriptor['License'], $record['license'] );
		if ( isset( $descriptor['UploadRightsBasis'] ) ) {
			$descriptor['UploadRightsBasis'] = $set(
				$descriptor['UploadRightsBasis'],
				$record['rightsBasis']
			);
		}
		$descriptor['UploadAuthor'] = $set( $descriptor['UploadAuthor'], $record['author'] );
		$descriptor['UploadAuthorIsEntity'] = $set(
			$descriptor['UploadAuthorIsEntity'],
			$record['authorEntity'] !== ''
		);
		$descriptor['UploadAuthorEntity'] = $set(
			$descriptor['UploadAuthorEntity'],
			$record['authorEntity']
		);
		$descriptor['UploadSource'] = $set( $descriptor['UploadSource'], $record['sourceEntity'] );
		$descriptor['UploadSourceIsText'] = $set(
			$descriptor['UploadSourceIsText'],
			$record['sourceEntity'] === '' && $record['sourceText'] !== ''
		);
		$descriptor['UploadSourceText'] = $set(
			$descriptor['UploadSourceText'],
			$record['sourceText']
		);
		$descriptor['UploadLicenseInfo'] = $set(
			$descriptor['UploadLicenseInfo'],
			$record['licenseInfo']
		);
		if ( isset( $descriptor['UploadDescribes'] ) ) {
			$descriptor['UploadDescribes'] = $set(
				$descriptor['UploadDescribes'],
				$record['describes'] ?? ''
			);
		}

		$notice = [
			'ReuploadPrefill' => [
				'type' => 'info',
				'section' => 'description',
				'default' => wfMessage( 'embeddablecontent-upload-reupload-prefill' )->parse(),
				'raw' => true,
			],
		];
		return $notice + $descriptor;
	}

	/**
	 * UploadVerifyUpload: record whether the file existed BEFORE
	 * LocalFile::upload() writes the new version. UploadComplete runs after
	 * the write, where exists() is always true, so this is the only reliable
	 * re-upload signal.
	 */
	public static function onUploadVerifyUpload(
		$upload,
		$user,
		$props,
		$comment,
		$pageText,
		&$error
	): bool {
		self::$wasReupload = null;
		if ( $upload instanceof UploadBase ) {
			try {
				$file = $upload->getLocalFile();
				if ( $file !== null ) {
					self::$wasReupload = $file->exists();
				}
			} catch ( \Throwable $e ) {
				wfLogWarning( 'EmbeddableContent: re-upload detection failed: ' . $e->getMessage() );
			}
		}
		return true;
	}

	/**
	 * UploadFormSourceDescriptors: single "Maximum file size: 1 GB" note on
	 * the file field (the duplicated parentheticals are gone); the URL
	 * field's note slot carries the validate-button wiring span instead.
	 * Also defaults the source radio to Url on a FRESH form load — URL
	 * uploads are the common case in user testing (a posted/resubmitted
	 * form keeps its own wpSourceType).
	 *
	 * @param array<string,mixed> $descriptor
	 */
	public static function onUploadFormSourceDescriptors( array &$descriptor, &$radio, $selectedSourceType ): void {
		$request = RequestContext::getMain()->getRequest();
		// The browser blob fallback converts a Wikimedia URL upload into a
		// file upload (mode switched to 'File') for the internal resubmit and
		// records the user's ORIGINAL source selection in
		// wbUploadmetaSourceType. An error re-render must show that selection,
		// not the internal conversion — otherwise the MIME-mismatch error
		// resets the radio to "Source filename".
		$convertedFrom = trim( (string)$request->getVal( 'wbUploadmetaSourceType', '' ) );
		if ( $convertedFrom !== '' ) {
			$isUrl = strtolower( $convertedFrom ) === 'url';
			$descriptor['UploadFile']['checked'] = !$isUrl;
			if ( isset( $descriptor['UploadFileURL'] ) ) {
				$descriptor['UploadFileURL']['checked'] = $isUrl;
			}
		} elseif ( ( $remembered = strtolower( trim( (string)$request->getVal( 'wbsourcetype', '' ) ) ) ) !== '' ) {
			// "Upload another image from same author" hand-off: the source
			// radio the user picked on the previous upload is restored
			// (BeforePageRedirect appends wbsourcetype; filepage.js carries
			// it onto the reloaded form).
			$isUrl = $remembered === 'url';
			$descriptor['UploadFile']['checked'] = !$isUrl;
			if ( isset( $descriptor['UploadFileURL'] ) ) {
				$descriptor['UploadFileURL']['checked'] = $isUrl;
			}
		} elseif ( !$request->getCheck( 'wpSourceType' ) ) {
			// The core builds the radios with 'checked' from the posted (or
			// default 'File') source type BEFORE this hook runs. A fresh GET
			// carries no wpSourceType — flip the default to Url then; a POST
			// (including a warning-recovery re-render) is honored as-is.
			$descriptor['UploadFile']['checked'] = false;
			if ( isset( $descriptor['UploadFileURL'] ) ) {
				$descriptor['UploadFileURL']['checked'] = true;
			}
		}
		if ( isset( $descriptor['UploadFile'] ) ) {
			$descriptor['UploadFile']['help-raw'] = wfMessage( 'upload-maxfilesize' )
				->sizeParams( UploadBase::getMaxUploadSize( 'file' ) )
				->parse()
				// resources/uploadform.js makes this field a drop target and
				// accepts a clipboard image (the "drag an image here or
				// paste it" hint).
				. '<div class="wb-upload-drop-hint">'
				. wfMessage( 'embeddablecontent-upload-drop-hint' )->parse()
				. '</div>'
				// resources/uploadimage.js fills this with the selected
				// local file's preview (thumbnail + pixel/byte size).
				. '<div class="wb-image-preview wb-uploadmeta-preview"></div>';
		}
		if ( isset( $descriptor['UploadFileURL'] ) ) {
			// The size limit is identical for both source types and is shown
			// once on the file field — the URL field gets the validate button
			// + preview area, plus its own URL cap note (the browser-blob
			// path and UploadFromUrl both honour $wgMaxUploadSize['url']).
			$descriptor['UploadFileURL']['help-raw'] = self::uploadmetaSpan()
				. '<div class="wb-uploadmeta-size-note">'
				. wfMessage( 'embeddablecontent-upload-url-maxsize' )
					->sizeParams( UploadBase::getMaxUploadSize( 'url' ) )
					->parse()
				. '</div>';
		}
	}

	/**
	 * UploadForm:BeforeProcessing: the server-side half of the
	 * "auto-correct the file extension" option. `wpDestFile` may carry a
	 * missing or wrong extension (typed by the user, or derived from the
	 * source filename); when `wpUploadAutoExt` is set, relabel the
	 * destination to the extension of the file's DETECTED MIME type before
	 * verification — a PNG saved as ".jpg" then stores as ".png" instead of
	 * drawing a `filetype-mime-mismatch` error. resources/uploadimage.js
	 * does the same eagerly in the browser; this net also covers JS-off and
	 * non-interactive resubmits.
	 *
	 * Hook handler name: `UploadForm:BeforeProcessing` →
	 * onUploadForm_BeforeProcessing (the colon is kept, like the sibling
	 * getInitialPageText handler).
	 *
	 * @param object $specialUpload the SpecialUpload instance (public
	 *  mUpload / mDesiredDestName are read and the destination is renamed)
	 */
	public static function onUploadForm_BeforeProcessing( $specialUpload ): bool {
		$request = RequestContext::getMain()->getRequest();
		if ( !$request->getCheck( 'wpUploadAutoExt' ) ) {
			return true;
		}
		if ( !is_object( $specialUpload )
			|| !isset( $specialUpload->mUpload )
			|| !$specialUpload->mUpload instanceof UploadBase
		) {
			return true;
		}
		$upload = $specialUpload->mUpload;
		$tempPath = (string)$upload->getTempPath();
		$destName = (string)$upload->getDesiredDestName();
		if ( $tempPath === '' || $destName === '' || !is_file( $tempPath ) ) {
			return true;
		}
		try {
			$mime = MediaWikiServices::getInstance()->getMimeAnalyzer()->guessMimeType( $tempPath, false );
			$ext = \EmbeddableContent\Fetch\CommonsMetadataParser::extensionForMime( (string)$mime );
		} catch ( \Throwable $e ) {
			// Non-fatal: keep the submitted name, verification decides.
			wfLogWarning( 'EmbeddableContent: auto-correct extension probe failed: ' . $e->getMessage() );
			return true;
		}
		if ( $ext === '' ) {
			return true;
		}
		if ( strtolower( (string)pathinfo( $destName, PATHINFO_EXTENSION ) ) === $ext ) {
			return true;
		}
		$dot = strrpos( $destName, '.' );
		$base = ( $dot !== false && $dot > 0 ) ? substr( $destName, 0, $dot ) : $destName;
		$newName = $base . '.' . $ext;
		try {
			$upload->initializePathInfo( $newName, $tempPath, $upload->getFileSize() );
			$specialUpload->mDesiredDestName = $newName;
		} catch ( \Throwable $e ) {
			wfLogWarning( 'EmbeddableContent: auto-correct extension rename failed: ' . $e->getMessage() );
		}
		return true;
	}

	/**
	 * UploadForm:getInitialPageText: the license combobox value is an ITEM
	 * id — the core would have rendered it as a {{Q42}} template call.
	 * Replace the license section with a semantic reference (wikilink +
	 * label) and append the attribution block (author / license info /
	 * source) when provided.
	 *
	 * Hook handler name: MediaWiki maps `UploadForm:getInitialPageText` to
	 * onUploadForm_getInitialPageText (colons become underscores).
	 *
	 * @param string $pageText
	 * @param array<string,string> $msg content-language header messages
	 * @param \MediaWiki\Config\Config $config
	 */
	public static function onUploadForm_getInitialPageText( &$pageText, $msg, $config ): void {
		$request = RequestContext::getMain()->getRequest();
		$license = trim( (string)$request->getVal( 'wpLicense', '' ) );
		$author = self::authorFieldValues();
		$source = self::sourceFieldValues();
		$licenseInfo = trim( (string)$request->getVal( 'wpUploadLicenseInfo', '' ) );
		$sourceUrl = trim( (string)$request->getVal( 'wbUploadmetaSourceUrl', '' ) );
		if ( $sourceUrl === '' ) {
			$sourceUrl = trim( (string)$request->getVal( 'wpUploadFileURL', '' ) );
		}

		$licenseHeader = (string)( $msg['license-header'] ?? 'License' );

		// Strip the core's "== License ==\n{{Q42}}" block (the combobox
		// value must never render as a template call), then re-add it as a
		// semantic reference when the value is a valid item id.
		$pageText = (string)preg_replace(
			'/==\s*' . preg_quote( $licenseHeader, '/' ) . '\s*==\s*\{\{[^}]*\}\}\s*/iu',
			'',
			$pageText
		);
		// Semantic-first: the form submission itemizes the upload
		// (UploadComplete), so the File page derives Licensing/Attribution
		// from the item's statements instead of freezing the form values as
		// static text. Editing the item (Special:UpdateFile, action=imagefacts,
		// wbeditentity) then updates the page automatically.
		if ( RequestContext::getMain()->getRequest()->getVal( 'wpUploadmetaItemize' ) === '1' ) {
			$pageText = rtrim( $pageText ) . "\n\n{{#image-facts:}}\n";
			return;
		}
		if ( preg_match( '/^Q[1-9]\d*$/i', $license ) === 1 ) {
			$label = self::licenseLabel( $license );
			$pageText .= '== ' . $licenseHeader . " ==\n"
				. '[[' . $license . '|' . htmlspecialchars( $label ) . "]]\n";
		}

		$hasAuthor = $author['text'] !== '' || $author['entity'] !== '';
		$hasSource = $source['text'] !== '' || $source['entity'] !== '';
		if ( $hasAuthor || $licenseInfo !== '' || $hasSource || $sourceUrl !== '' ) {
			$lines = [];
			if ( $hasAuthor ) {
				$lines[] = wfMessage( 'embeddablecontent-upload-attribution-author' )->inContentLanguage()->text()
					. ': ' . self::attributionValue( $author['entity'], $author['text'] );
			}
			if ( $licenseInfo !== '' ) {
				$lines[] = wfMessage( 'embeddablecontent-upload-attribution-licenseinfo' )->inContentLanguage()->text()
					. ': ' . htmlspecialchars( $licenseInfo );
			}
			if ( $hasSource ) {
				$lines[] = wfMessage( 'embeddablecontent-upload-attribution-source' )->inContentLanguage()->text()
					. ': ' . self::attributionValue( $source['entity'], $source['text'] );
			}
			if ( $sourceUrl !== '' ) {
				$lines[] = wfMessage( 'embeddablecontent-upload-attribution-sourceurl' )->inContentLanguage()->text()
					. ': ' . htmlspecialchars( $sourceUrl );
			}
			if ( $lines !== [] ) {
				$pageText .= '== '
					. wfMessage( 'embeddablecontent-upload-attribution-header' )->inContentLanguage()->text()
					. " ==\n" . implode( "\n", $lines ) . "\n";
			}
		}
	}

	/**
	 * The ACTIVE author mode's values: the entity field when the "specify as
	 * a semantic entity" checkbox is ticked, otherwise the free-text field.
	 * Both fields are submitted, so the checkbox decides which one counts.
	 *
	 * @return array{text:string,entity:string}
	 */
	private static function authorFieldValues(): array {
		return ImageUploadHelper::authorFieldValues( RequestContext::getMain(), 'Upload' );
	}

	/**
	 * The ACTIVE source mode's values: the plain-text field when the
	 * "specify source as plain text" checkbox is ticked, otherwise the
	 * entity field (the default).
	 *
	 * @return array{entity:string,text:string}
	 */
	private static function sourceFieldValues(): array {
		$request = RequestContext::getMain()->getRequest();
		if ( $request->getCheck( 'wpUploadSourceIsText' ) ) {
			return [
				'entity' => '',
				'text' => trim( (string)$request->getVal( 'wpUploadSourceText', '' ) ),
			];
		}
		return [
			'entity' => trim( (string)$request->getVal( 'wpUploadSource', '' ) ),
			'text' => '',
		];
	}

	/**
	 * The File: page attribution value for an author/source: an item link
	 * when the entity mode is active and the value is a Q-id, else the
	 * HTML-escaped plain text (never raw markup from the form).
	 */
	private static function attributionValue( string $entity, string $plainText ): string {
		$entity = trim( $entity );
		if ( $entity !== '' ) {
			$links = [];
			foreach ( preg_split( '/[,;]/', $entity ) ?: [] as $token ) {
				$token = strtoupper( trim( $token ) );
				if ( preg_match( '/^Q[1-9]\d*$/', $token ) === 1 ) {
					$links[] = '[[:Item:' . $token . '|'
						. htmlspecialchars( self::licenseLabel( $token ) ) . ']]';
				}
			}
			if ( $links !== [] ) {
				return implode( ', ', $links );
			}
		}
		return htmlspecialchars( $plainText );
	}

	/**
	 * UploadComplete: item-per-upload for Special:Upload form submissions
	 * (marker-gated — MsUpload/API uploads are untouched). Creates/reuses
	 * the sitelinked image item with the semantic statements.
	 */
	public static function onUploadComplete( UploadBase $uploadBase ): void {
		// Queue the PDF → Markdown extraction for the normal upload paths
		// (Special:Upload and action=upload). An access file is uploaded inside
		// the AddSource/UpdateSource FORM POST, where a deferred DB write can
		// abort the form; the extraction backfill
		// (maintenance/enqueuePdfExtractions.php) covers those files.
		$request = RequestContext::getMain()->getRequest();
		$formTitle = (string)$request->getVal( 'title', '' );
		$inSourceForm = $request->getVal( 'action' ) === 'accessupload'
			|| str_starts_with( $formTitle, 'Special:AddSource' )
			|| str_starts_with( $formTitle, 'Special:UpdateSource' );
		if ( !$inSourceForm ) {
			$uploadedTitle = $uploadBase->getTitle();
			if ( $uploadedTitle !== null ) {
				\EmbeddableContent\Hooks::enqueuePdfExtractionForTitle( $uploadedTitle );
			}
		}
		if ( $request->getVal( 'wpUploadmetaItemize' ) !== '1' ) {
			self::$wasReupload = null;
			return;
		}
		// Read and clear the pre-write signal. A re-upload must REPLACE the
		// existing item's facts: passing false here was the "new author not
		// registered" bug — createOrReuse only applied facts on a create.
		$isReupload = self::$wasReupload;
		self::$wasReupload = null;
		if ( $isReupload === null ) {
			try {
				$local = $uploadBase->getLocalFile();
				$isReupload = $local !== null && $local->getHistory() !== [];
			} catch ( \Throwable $e ) {
				wfLogWarning( 'EmbeddableContent: re-upload fallback failed: ' . $e->getMessage() );
				$isReupload = false;
			}
		}
		// The uploader is the request user (UploadFromFile has no getUser()).
		$user = RequestContext::getMain()->getUser();
		if ( !$user instanceof \MediaWiki\User\User || !$user->isRegistered() ) {
			return;
		}
		$title = $uploadBase->getTitle();
		// NOTE: no Title::exists() check here — at UploadComplete time the
		// file row is being written in the same transaction and the title's
		// existence cache still holds the pre-upload negative; the sitelink
		// and the image statement work on the page NAME regardless.
		if ( $title === null || $title->getNamespace() !== NS_FILE ) {
			return;
		}
		$request = RequestContext::getMain()->getRequest();
		$author = self::authorFieldValues();
		$source = self::sourceFieldValues();
		$license = trim( (string)$request->getVal( 'wpLicense', '' ) ) ?: null;
		$rightsBasis = trim( (string)$request->getVal( 'wpUploadRightsBasis', '' ) );
		if ( $rightsBasis === '' ) {
			// JS-off / no selection: infer from the licence. "All rights
			// reserved" and "Proprietary" default to the citation exception
			// (the user can change it); a real licence is `licensed`, and
			// the public-domain licence is `public domain`.
			$licenses = self::config()->licenseItems();
			$keys = self::config()->rightsBasisKeys();
			if ( $license !== null && in_array(
				$license,
				[ $licenses['All rights reserved'] ?? '', $licenses['Proprietary'] ?? '' ],
				true
			) ) {
				$rightsBasis = $keys['citationException'] ?? '';
			} elseif ( $license !== null && $license === ( $licenses['Public domain'] ?? '' ) ) {
				$rightsBasis = $keys['publicDomain'] ?? '';
			} elseif ( $license !== null ) {
				$rightsBasis = $keys['licensed'] ?? '';
			}
		}
		$label = (string)preg_replace( '/\.[^.]+$/', '', $title->getText() );
		ImageItemCreator::createOrReuse(
			self::config(),
			$user,
			$label,
			trim( (string)$request->getVal( 'wpUploadDescription', '' ) ),
			$title->getPrefixedText(),
			$license,
			$author['text'],
			trim( (string)$request->getVal( 'wpUploadLicenseInfo', '' ) ),
			trim( (string)$request->getVal( 'wbUploadmetaSourceUrl', '' ) ),
			wfMessage( 'embeddablecontent-upload-item-edit-summary', $label )->inContentLanguage()->text(),
			$isReupload,
			[],
			$author['entity'] !== '' ? $author['entity'] : null,
			$source['entity'] !== '' ? $source['entity'] : null,
			$source['text'],
			$rightsBasis,
			trim( (string)$request->getVal( 'wpUploadDescribes', '' ) )
		);
		if ( $rightsBasis !== '' ) {
			RightsBasisNotice::apply( self::config(), $title, $rightsBasis, $user );
		}
	}

	/** The validate-button wiring span (uploadmeta.js data-config). */
	private static function uploadmetaSpan(): string {
		$config = [
			'urlField' => 'wpUploadFileURL',
			'fileField' => 'wpUploadFile',
			'modeField' => 'wpSourceType',
			'fileMode' => 'File',
			'licenseLabel' => wfMessage( 'embeddablecontent-upload-license' )->text(),
			'targets' => [
				'name' => 'wpDestFile',
				'description' => 'wpUploadDescription',
				'author' => 'wpUploadAuthor',
				'license' => 'wpLicense',
				'licenseInfo' => 'wpUploadLicenseInfo',
			],
		];
		return '<span class="wb-uploadmeta" data-config="'
			. htmlspecialchars( (string)json_encode( $config ), ENT_QUOTES, 'UTF-8' )
			. '"></span>';
	}

	/** English label of a license item (best-effort). */
	private static function licenseLabel( string $itemId ): string {
		return ImageUploadHelper::licenseLabel( $itemId );
	}

	private static function config(): EmbeddableContentConfig {
		return MediaWikiServices::getInstance()->get( 'EmbeddableContent.Config' );
	}
}
