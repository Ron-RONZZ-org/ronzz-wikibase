<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use LibreScienceTools\Content\FragmentSanitizer;
use LibreScienceTools\Content\PayloadCodec;
use LibreScienceTools\Duration;
use MediaWiki\Request\WebRequestUpload;
use Wikibase\DataModel\Entity\Item;

/**
 * Special:UpdateSource — re-edit an existing source item (book,
 * scholarlyArticle, song, film, video, youtubeChannel, youtubeVideo,
 * website, webpage, bookExcerpt) with the exact same review fields as
 * Special:AddSource, prefilled from the item's statements; submit UPDATES
 * the item instead of creating a new one.
 *
 * URL: Special:UpdateSource/Q42 — the source class key is detected from the
 * item's instance-of (the /<classKey> subpage of AddSource has no analogue
 * here: one page, any source class).
 *
 * The access section is always active (the old "I will update the resource
 * access instructions" gate was removed): the editor is prefilled from the
 * item's access statements and a submit replaces them. The legacy
 * single-access path (relaxedAccessField) is kept for API/older records.
 *
 * @license GPL-2.0-or-later
 */
class SpecialUpdateSource extends SpecialAddSource {
	/**
	 * The no-clobber managed set + replacement values come from the shared
	 * SourceFlowService (the action=addsource contract), never from a
	 * per-form copy.
	 */
	protected function updateStatementSpecs( array $record ): array {
		$classKey = \LibreScienceTools\Flow\SourceFieldMap::apiKey( $this->currentClassKey );
		$flowRecord = $this->flowRecord( $record );
		// A legal provision must run the shared normalizer (escapes the
		// payload + translations, resolves the inherited language) before
		// the statements are built — beforeCreate already validated it, so
		// an error here is a bug; throw (the update path's catch surfaces it).
		if ( $classKey === 'law' ) {
			$error = $this->sourceFlow()->prepare( $classKey, $flowRecord, false );
			if ( $error !== null ) {
				throw new \RuntimeException( $error );
			}
		}
		$specs = $this->sourceFlow()->statementSpecs( $classKey, $flowRecord );
		if ( array_key_exists( 'accessEntries', $flowRecord ) ) {
			// Empty specs mean "remove every statement on this property";
			// the actual access statements are added by
			// addExtraUpdateStatements() (they carry qualifiers).
			foreach ( \LibreScienceTools\Spec\AccessEntries::managedPropertyIds( $this->config ) as $propertyId ) {
				$specs[$propertyId] = [];
			}
		}
		$abstractProperty = $this->config->sourcePropertyIds()['abstract'] ?? null;
		if ( $abstractProperty !== null && array_key_exists( 'abstract', $flowRecord ) ) {
			// Same pattern as the access statements: the abstract is wiped
			// here and rebuilt with its provenance qualifier by
			// addExtraUpdateStatements() from the submitted language rows.
			$specs[$abstractProperty] = [];
		}
		return $specs;
	}

	/**
	 * The multi-access statements are not simple property=>value specs (they
	 * carry qualifiers), so the trait calls this after the generic managed
	 * replacement. Reconciles against the removed statements: unchanged
	 * entries keep their statement object (GUID + qualifiers, including the
	 * server-managed `extracted text` qualifier), a metadata-changed entry
	 * on the same file preserves that qualifier, and a different file gets
	 * a fresh statement.
	 *
	 * @param array<string,mixed> $record
	 * @param \Wikibase\DataModel\Statement\Statement[] $removedStatements
	 */
	protected function addExtraUpdateStatements(
		\Wikibase\DataModel\Entity\Item $item,
		array $record,
		array $removedStatements = []
	): void {
		$guidGenerator = new \Wikibase\DataModel\Services\Statement\GuidGenerator();
		if ( array_key_exists( 'accessEntries', $record ) ) {
			\LibreScienceTools\Spec\AccessEntries::applyUpdateStatements(
				$item,
				\LibreScienceTools\Spec\AccessEntries::normalize( $record['accessEntries'] ),
				$this->config,
				$removedStatements,
				$guidGenerator
			);
		}
		// The abstract: the statements were wiped by updateStatementSpecs();
		// rebuild them from the submitted language rows, preserving the
		// provenance qualifier when the text of a language is unchanged.
		$abstractProperty = $this->config->sourcePropertyIds()['abstract'] ?? null;
		if ( $abstractProperty !== null && array_key_exists( 'abstract', $record ) ) {
			$normalized = \LibreScienceTools\Spec\AbstractValue::normalize(
				$record['abstract'],
				\LibreScienceTools\Spec\AbstractValue::defaultLanguage( $record )
			);
			if ( is_array( $normalized ) ) {
				$sourceProperty = $this->config->sourcePropertyIds()['contentSource'] ?? null;
				$old = [];
				foreach ( \LibreScienceTools\Spec\AbstractValue::rowsFromStatements(
					$removedStatements,
					$abstractProperty,
					$sourceProperty
				) as $oldRow ) {
					$old[strtolower( $oldRow['language'] )] = $oldRow;
				}
				$rows = [];
				foreach ( $normalized as $row ) {
					$code = strtolower( (string)( $row['language'] ?? '' ) );
					$source = (string)( $row['source'] ?? '' );
					if ( $source === '' && isset( $old[$code] )
						&& trim( $old[$code]['text'] ) === trim( (string)( $row['text'] ?? '' ) )
					) {
						$source = $old[$code]['source'];
					}
					$row['source'] = $source;
					$rows[] = $row;
				}
				\LibreScienceTools\Spec\AbstractValue::addStatements(
					$item,
					$rows,
					$abstractProperty,
					$sourceProperty,
					$guidGenerator
				);
			}
		}
	}


	use UpdateExternalEntityFlow;

	public function __construct(
		\LibreScienceTools\LibreScienceToolsConfig $config,
		\LibreScienceTools\Fetch\ProviderClient $client
	) {
		parent::__construct( $config, $client, 'UpdateSource' );
	}

	protected function isUpdateFlow(): bool {
		return true;
	}

	protected function updateKindKey(): string {
		return 'source';
	}

	/** The Update flow has no afterCreate step — no archive checkbox. */
	protected function archivesPageText(): bool {
		return false;
	}

	/**
	 * A source update may create/change/remove the item's `part of` parent
	 * (the child-items listing's relation) — invalidate the OLD and NEW
	 * parents' classic pages so the child-items auto-link row refreshes
	 * (best-effort; the parser-cache dependency fires only when the parent
	 * item itself changes).
	 *
	 * @param \Wikibase\DataModel\Entity\Item $item the just-updated item
	 * @param array<string,mixed> $record the update record
	 * @param string[] $oldParents the item's part-of parents BEFORE the update
	 * @param array<string,string> $oldOsmPlaces unused for sources (person-only)
	 */
	protected function afterUpdate( \Wikibase\DataModel\Entity\Item $item, array $record, array $oldParents, array $oldOsmPlaces ): void {
		$parents = $oldParents;
		// NEW parents: the no-clobber contract only replaces part-of when the
		// record provides one — a blank parent keeps the existing statements.
		if ( !empty( $record['parent'] ) ) {
			foreach ( \LibreScienceTools\Spec\ItemIdList::split( (string)$record['parent'] ) as $parentId ) {
				$parents[] = $parentId;
			}
		}
		if ( $parents !== [] ) {
			\LibreScienceTools\Spec\ChildItemLookup::invalidateParentPages( $parents );
		}
		// Multi-access archives: the source page may be renamed below; target
		// the NEW label's Source: title so the subpages follow the page.
		$label = trim( (string)( $record['title'] ?? '' ) );
		$sourceTitle = $label !== ''
			? \LibreScienceTools\Spec\PageTitle::fromLabel( $label, NS_SOURCE )
			: null;
		$this->archiveAccessEntries( $item, $record, $sourceTitle );
	}

	/**
	 * Reconcile the updated item's file access entries with the PDF
	 * extraction state after the whole update (rename/heal/purge) finished:
	 * attach an existing companion's `extracted text` qualifier or enqueue
	 * extraction carrying this source id. Best-effort.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function afterUpdateComplete( \Wikibase\DataModel\Entity\Item $item, array $record ): void {
		$itemId = $item->getId();
		if ( $itemId !== null ) {
			\LibreScienceTools\Pdf\PdfTextExtractor::reconcileSourceExtractions(
				$itemId->getSerialization(),
				$this->config,
				$this->getUser()
			);
		}
	}

	/**
	 * The AddSource class-disambiguation label suffix (" (Book)", …) is a
	 * CREATION-time convention: an update shows the item's existing label
	 * as-is (re-adding the suffix would rename every pre-convention item on
	 * its first update; the suffix stays when it is already part of the
	 * stored label).
	 */
	protected function applyLabelSuffix(): bool {
		return false;
	}

	protected function updateClassItemId( Item $item ): ?string {
		$classIds = $this->itemClassIds( $item );
		foreach ( $this->config->sourceClasses() as $key => $id ) {
			if ( in_array( $id, $classIds, true ) ) {
				// The per-class review field layouts switch on the class key.
				$this->currentClassKey = $key;
				return $id;
			}
		}
		return null;
	}

	/**
	 * Reverse-maps a source item onto the AddSource review-record shape.
	 * The page-content fields (abstract/keywords/intro/…) live in the
	 * classic page, not the item — they are out of scope for "basic
	 * information".
	 */
	protected function recordFromItem( Item $item ): array {
		$record = [
			'title' => $this->itemLabel( $item ),
			'description' => $this->itemDescription( $item ),
			// The term language (label/description) is its OWN field now; the
			// source `language` field (below) is citable metadata.
			'labelLanguage' => $this->itemTermLanguage( $item ),
			'authors' => implode( ', ', $this->entityIdsForProperty(
				$item,
				$this->config->provenancePropertyIds()['attributedTo'] ?? null
			) ),
			'editors' => implode( ', ', $this->entityIdsForProperty(
				$item,
				$this->config->sourcePropertyIds()['editors'] ?? null
			) ),
		];

		$citation = $this->config->citationMetadataPropertyIds();
		$record['publisher'] = $this->firstEntityForProperty( $item, $citation['publisher'] ?? null );
		$record['journal'] = $this->firstEntityForProperty( $item, $citation['journal'] ?? null );
		$record['pages'] = $this->firstStringForProperty( $item, $citation['pages'] ?? null );
		$record['volume'] = $this->firstStringForProperty( $item, $citation['volume'] ?? null );
		$record['issue'] = $this->firstStringForProperty( $item, $citation['issue'] ?? null );

		$source = $this->config->sourcePropertyIds();
		$record['url'] = $this->firstStringForProperty( $item, $source['url'] ?? null );
		$record['youtubeChannelId'] = $this->firstStringForProperty( $item, $source['youtubeChannelId'] ?? null );
		$record['youtubeVideoId'] = $this->firstStringForProperty( $item, $source['youtubeVideoId'] ?? null );
		$record['chapters'] = $this->firstStringForProperty( $item, $source['chapters'] ?? null );
		$record['tableOfContents'] = PayloadCodec::decode(
			$this->firstStringForProperty( $item, $source['tableOfContents'] ?? null )
		);
		// The abstract: one row per stored language (decoded), prefilling the
		// language-text cloner of the review form.
		if ( ( $source['abstract'] ?? null ) !== null ) {
			if ( $this->classExposesAbstract() ) {
				// The language-text cloner's delete-confirmation dialog.
				$this->getOutput()->addModules( 'ext.libreScienceTools.translations' );
			}
			$record['abstract'] = array_map(
				static fn ( array $row ): array => [
					'language' => $row['language'],
					'text' => $row['text'],
				],
				\LibreScienceTools\Spec\AbstractValue::rowsFromItem(
					$item,
					(string)$source['abstract'],
					$source['contentSource'] ?? null
				)
			);
		}
		// The source language(s): the first stored `language` statement is
		// the primary, the rest join `additionalLanguages`.
		$languageValues = $this->stringValuesForProperty( $item, $source['language'] ?? null );
		$record['language'] = $languageValues[0] ?? '';
		$record['additionalLanguages'] = implode( ', ', array_slice( $languageValues, 1 ) );
		$record['accessUrl'] = $this->firstStringForProperty( $item, $source['accessUrl'] ?? null );
		// Multi-access editor prefill: every access statement + qualifier.
		// The first file entry also feeds the legacy single-access fields
		// (mode derivation, internal-use marker).
		$record['accessEntries'] = \LibreScienceTools\Spec\AccessEntries::fromItem( $item, $this->config );
		$firstFile = null;
		foreach ( $record['accessEntries'] as $entry ) {
			if ( $entry['type'] === \LibreScienceTools\Spec\AccessEntries::TYPE_FILE ) {
				$firstFile = $entry;
				break;
			}
		}
		$record['fileTitle'] = $firstFile['fileTitle']
			?? $this->accessFileTitle( $item, $source['file'] ?? null );
		$accessFileTitle = $record['fileTitle'] !== ''
			? \MediaWiki\Title\Title::newFromText( $record['fileTitle'] )
			: null;
		$record['internalUse'] = $accessFileTitle !== null
			&& InternalFile::isInternal( $accessFileTitle )
			? '1'
			: '';
		$record['license'] = $firstFile['license']
			?? $this->firstEntityForProperty( $item, $source['license'] ?? null );
		// accessMode derivation: an uploaded file → file; else a bare
		// license (no access URL) → download; else the access URL → url;
		// else not applicable. A stored download is indistinguishable from
		// a stored file (both write the file statement) — the mode only
		// matters when the user provides a NEW file/URL.
		$record['accessMode'] = $record['fileTitle'] !== ''
			? 'file'
			: ( $record['accessUrl'] !== '' ? 'url' : ( $record['license'] !== '' ? 'download' : 'na' ) );
		$record['downloadUrl'] = '';

		$year = $this->yearForProperty( $item, $this->config->provenancePropertyIds()['date'] ?? null );
		if ( $year !== null ) {
			$record['issuedYear'] = $year;
		}

		$durationSeconds = $this->quantityForProperty( $item, $source['duration'] ?? null );
		if ( $durationSeconds !== null && $durationSeconds > 0 ) {
			$record['duration'] = Duration::formatSeconds( $durationSeconds );
		}

		$record['parent'] = implode(
			', ',
			$this->entityIdsForProperty( $item, $source['partOf'] ?? null )
		);

		// A legal provision: the reference code + the clause payload
		// (decoded) + the added translation rows (decoded for the form).
		if ( $this->currentClassKey === 'law' ) {
			$record['referenceCode'] = $this->firstStringForProperty( $item, $source['referenceCode'] ?? null );
			$record['content'] = $this->firstMonolingualForProperty(
				$item,
				$this->config->payloadPropertyIds()['quotation'] ?? null
			);
			$record['translations'] = $this->translationRowsFor(
				$item,
				$this->config->translationPropertyId()
			);
		}

		// Zotero-aligned batch: legal/official-document facts. The
		// territorial jurisdiction is MULTI-value: all ids join into the
		// comma-separated field, the stored JSON label map (or the legacy
		// plain label) prefills unchanged, and the international marker
		// prefills the checkbox.
		$record['court'] = $this->firstEntityForProperty( $item, $source['court'] ?? null );
		$record['territorialJurisdiction'] = implode(
			', ',
			$this->stringValuesForProperty( $item, $source['territorialJurisdictionOsm'] ?? null )
		);
		$record['territorialJurisdictionLabel'] = $this->firstStringForProperty( $item, $source['territorialJurisdictionLabel'] ?? null );
		// The international marker is a string statement (value "yes");
		// its PRESENCE prefills the checkbox.
		$record['international'] = $this->firstStringForProperty( $item, $source['international'] ?? null ) !== '';
		$record['caseNumber'] = $this->firstStringForProperty( $item, $source['caseNumber'] ?? null );
		$record['patentNumber'] = $this->firstStringForProperty( $item, $source['patentNumber'] ?? null );
		$record['reportNumber'] = $this->firstStringForProperty( $item, $source['reportNumber'] ?? null );
		$record['legislationNumber'] = $this->firstStringForProperty( $item, $source['legislationNumber'] ?? null );

		foreach ( $this->externalIdRecordMap() as $key => $field ) {
			$record[$field] = $this->firstStringForProperty(
				$item,
				$this->config->externalIdPropertyIds()[$key] ?? null
			);
		}
		return $record;
	}

	/**
	 * The file statement value is the File: page URL (sourceProperties.file)
	 * — the record's fileTitle is the DB key, so strip the URL prefix.
	 */
	private function accessFileTitle( Item $item, ?string $propertyId ): string {
		$url = $this->firstStringForProperty( $item, $propertyId );
		if ( $url === '' ) {
			return '';
		}
		$path = (string)parse_url( $url, PHP_URL_PATH );
		$name = basename( $path );
		// "File:<name>.<ext>" (URL-encoded names decoded).
		return $name !== '' && $name !== '/'
			? 'File:' . rawurldecode( $name )
			: '';
	}

	/**
	 * Relaxed access validation for the update path: an existing uploaded
	 * file is KEPT when the mode stays file/download and no new file or
	 * download URL is provided (the Add* flow requires the upload because
	 * it creates the file — an update only re-declares the fact). A
	 * mode change to download with no URL, or to file with no file and no
	 * existing file, still errors.
	 *
	 * @param array<string,mixed> $record
	 */
	private function relaxedAccessField( array &$record ): ?string {
		$mode = (string)( $record['accessMode'] ?? 'url' );
		if ( !in_array( $mode, [ 'url', 'download', 'file', 'na' ], true ) ) {
			$mode = 'url';
		}
		$record['accessMode'] = $mode;
		if ( $mode === 'url' || $mode === 'na' ) {
			// A file that is no longer the access resource is left exactly as
			// it is — the section was not about the media in this submit.
			return null;
		}

		$internal = !empty( $record['internalUse'] );
		$record['internalUse'] = $internal ? '1' : '';
		if ( $internal ) {
			$allRights = InternalFile::allRightsReservedLicenseId( $this->config );
			if ( $allRights === null ) {
				return $this->msg( 'libresciencetools-source-error-internal-license' )->text();
			}
			$record['license'] = $allRights;
		} else {
			$licenseId = trim( (string)( $record['license'] ?? '' ) );
			$licenseItem = $this->parseItemId( $licenseId );
			if ( $licenseItem === null ) {
				return $this->msg( 'libresciencetools-source-error-license' )->text();
			}
			$record['license'] = $licenseItem->getSerialization();
		}

		try {
			if ( $mode === 'file' ) {
				$upload = $this->getRequest()->getUpload( 'wpaccessFile' );
				if ( $upload instanceof WebRequestUpload && $upload->getSize() > 0 ) {
					$title = $this->uploadAccessFileFromRequest( $record );
					if ( $title === null ) {
						return $this->msg( 'libresciencetools-source-error-access-upload', 'unsupported file type' )->text();
					}
					$record['fileTitle'] = $title->getDBkey();
				} elseif ( empty( $record['fileTitle'] ) ) {
					// Neither a new file nor an existing one to keep.
					return $this->msg( 'libresciencetools-source-error-access-file-required' )->text();
				}
			} else {
				$url = ( new FragmentSanitizer() )->validateUrl( (string)( $record['downloadUrl'] ?? '' ) );
				if ( $url === null ) {
					if ( !empty( $record['fileTitle'] ) ) {
						// Keep the existing download.
						return $this->applyInternalFlag( $record, $internal );
					}
					return $this->msg( 'libresciencetools-source-error-access-upload', 'invalid or unreachable URL' )->text();
				}
				$title = $this->uploadAccessFileFromUrl( $url, $record );
				if ( $title === null ) {
					return $this->msg( 'libresciencetools-source-error-access-upload', 'unreachable or unsupported URL' )->text();
				}
				$record['fileTitle'] = $title->getDBkey();
			}
		} catch ( \Throwable $e ) {
			return $this->msg( 'libresciencetools-source-error-access-upload', $e->getMessage() )->text();
		}
		return $this->applyInternalFlag( $record, $internal );
	}

	/**
	 * Applies the internal-use flag to the record's (existing) file. The
	 * upload path already applies it; this covers "keep the existing file"
	 * and is idempotent otherwise.
	 *
	 * @param array<string,mixed> $record
	 * @return string|null form error, or null
	 */
	private function applyInternalFlag( array $record, bool $internal ): ?string {
		$fileTitle = trim( (string)( $record['fileTitle'] ?? '' ) );
		if ( $fileTitle === '' ) {
			return null;
		}
		// The record carries the DB key ("Foo.pdf") for a fresh upload and
		// the prefixed title ("File:Foo.pdf") for a kept file — normalize to
		// a File: title either way.
		$title = \MediaWiki\Title\Title::newFromText( $fileTitle );
		if ( $title === null || !$title->inNamespace( NS_FILE ) ) {
			try {
				$title = \MediaWiki\Title\Title::makeTitle( NS_FILE, $fileTitle );
			} catch ( \Throwable $e ) {
				$title = null;
			}
		}
		if ( $title === null ) {
			return $this->msg( 'libresciencetools-source-error-access-file-required' )->text();
		}
		try {
			InternalFile::setInternal( $title, $internal, $this->getUser() );
		} catch ( \Throwable $e ) {
			return $this->msg( 'libresciencetools-source-error-internal-marker', $e->getMessage() )->text();
		}
		return null;
	}

	/**
	 * Update-path validation: the Add* cross-field checks minus the
	 * create-time access-upload requirement (see relaxedAccessField), plus
	 * the collapsed-access neutralization (an unchecked accessInclude keeps
	 * the item's access statements exactly as they are — nothing is
	 * replaced, nothing is required).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function beforeCreate( array &$record ): ?string {
		if ( $this->currentClassKey === 'law' ) {
			$error = $this->validateLawField( $record );
			if ( $error !== null ) {
				return $error;
			}
		}
		$rawDuration = trim( (string)( $record['duration'] ?? '' ) );
		if ( $rawDuration !== '' ) {
			$seconds = Duration::parseSeconds( $rawDuration );
			if ( $seconds === null ) {
				return $this->msg( 'libresciencetools-source-error-duration' )->text();
			}
			$record['durationSeconds'] = $seconds;
		}

		if ( array_key_exists( 'accessEntries', $record ) ) {
			$entries = \LibreScienceTools\Spec\AccessEntries::normalize( $record['accessEntries'] );
			$record['accessEntries'] = $entries;
			$error = \LibreScienceTools\Spec\AccessEntries::validate( $entries, $this->config );
			if ( $error !== null ) {
				return $error;
			}
			$error = \LibreScienceTools\Spec\AccessEntries::applyFileMarkers( $entries, $this->getUser() );
			if ( $error !== null ) {
				return $error;
			}
			foreach ( [ 'accessMode', 'accessUrl', 'downloadUrl', 'fileTitle', 'license', 'internalUse' ] as $legacyKey ) {
				$record[$legacyKey] = '';
			}
		} else {
			$error = $this->relaxedAccessField( $record );
			if ( $error !== null ) {
				return $error;
			}
		}

		if ( $this->currentClassKey === 'bookExcerpt' ) {
			$error = $this->fillBookExcerptFromParent( $record );
			if ( $error !== null ) {
				return $error;
			}
		}

		$error = $this->validateAuthors( $record );
		if ( $error !== null ) {
			return $error;
		}

		if ( $this->currentClassKey === 'youtubeChannel' && empty( $record['youtubeChannelId'] ) ) {
			$record['youtubeChannelId'] = \LibreScienceTools\Fetch\YouTubeProvider::extractChannelId(
				(string)( $record['url'] ?? '' )
			) ?? '';
		}
		if ( $this->currentClassKey === 'youtubeVideo' && empty( $record['youtubeVideoId'] ) ) {
			$record['youtubeVideoId'] = \LibreScienceTools\Fetch\YouTubeProvider::extractVideoId(
				(string)( $record['url'] ?? '' )
			) ?? '';
		}

		return $this->validateParent( $record );
	}
}
