<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

use LibreScienceTools\Pdf\PageDelimitedMarkdown;
use LibreScienceTools\Pdf\PdfTextExtractor;
use LibreScienceTools\Pdf\SourceRawTextView;
use LibreScienceTools\SourceText\MediaStore;
use LibreScienceTools\SourceText\SourceTextResolver;
use LibreScienceTools\Spec\SourceCitation;
use LibreScienceTools\Spec\SourceMedia;
use LibreScienceTools\Spec\SourceSectionMarkers;
use MediaWiki\Language\Language;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Composes the LLM context of a Source: the canonical companion text of a
 * Source item (`Special:SourceText/raw/item/<Qid>`), or the extracted text of
 * one access PDF (`Special:SourceText/raw/File:<name>`). Applies the same
 * permission gate, page/section range validation, citation, table of contents
 * and section outline as the web raw routes; the HTTP adapter adds the
 * token block and chooses the response code.
 *
 * @license GPL-2.0-or-later
 */
final class SourceContextComposer {

	/** @param int $tocThreshold page count above which an unsuffixed response is the outline/TOC */
	public function __construct(
		private readonly PermissionManager $permissionManager,
		private readonly int $tocThreshold
	) {
	}

	/**
	 * @param callable(string,string[]):?string|null $accessBlockProvider token
	 *   block for a token-authenticated web request (receives base URL and the
	 *   range suffixes the document supports); null for API/MCP requests
	 * @throws LlmContextException on invalid item, missing companion, gate failure, or bad range
	 */
	public function forItem(
		string $itemParam,
		LlmContextRange $range,
		User $user,
		Language $language,
		bool $includeMedia = false,
		?callable $accessBlockProvider = null
	): LlmContextResult {
		$qid = strtoupper( trim( $itemParam ) );
		if ( preg_match( '/^Q[1-9]\d*$/', $qid ) !== 1 ) {
			throw new LlmContextException(
				LlmContextError::INVALID_ITEM,
				[ 'target' => $itemParam !== '' ? $itemParam : '?' ]
			);
		}
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $qid ) );
		} catch ( \Throwable $e ) {
			$item = null;
		}
		if ( !$item instanceof Item ) {
			throw new LlmContextException( LlmContextError::INVALID_ITEM, [ 'target' => $qid ] );
		}
		$resolved = SourceTextResolver::forItem( $item );
		if ( $resolved === null ) {
			throw new LlmContextException( LlmContextError::NO_COMPANION, [ 'target' => $qid ] );
		}
		if ( $resolved['internal'] && !$user->isRegistered() ) {
			throw new LlmContextException( LlmContextError::LOGIN_REQUIRED );
		}
		if ( !$this->permissionManager->userCan( 'read', $user, $resolved['title'] ) ) {
			throw new LlmContextException( LlmContextError::FORBIDDEN );
		}
		$text = (string)$resolved['text'];
		if ( PageDelimitedMarkdown::pageCount( $text ) === 0 ) {
			throw new LlmContextException( LlmContextError::NO_COMPANION, [ 'target' => $qid ] );
		}
		$mediaProvider = null;
		if ( $includeMedia ) {
			$mediaProvider = function () use ( $item ): ?array {
				try {
					$decoded = json_decode( SourceMedia::manifestJson( MediaStore::manifest( $item ) ), true );
					return is_array( $decoded ) ? $decoded : null;
				} catch ( \Throwable $e ) {
					wfLogWarning( 'LLM context: media manifest failed: ' . $e->getMessage() );
					return null;
				}
			};
		}
		return $this->compose(
			LlmContextResult::KIND_SOURCE,
			$qid,
			$text,
			$range,
			SourceCitation::apaForItem( $qid, $language->getCode() ),
			static fn (): ?string => SourceTextResolver::tableOfContents( $item ),
			SpecialPage::getTitleFor( 'SourceText', 'raw/item/' . $qid )->getFullURL(),
			$accessBlockProvider,
			$mediaProvider
		);
	}

	/**
	 * Compose one access PDF's extracted text (`raw/File:<name>`).
	 *
	 * @throws LlmContextException on invalid/non-PDF file, gate failure, missing extraction, or bad range
	 */
	public function forFile(
		string $fileParam,
		LlmContextRange $range,
		User $user,
		Language $language,
		?callable $accessBlockProvider = null
	): LlmContextResult {
		$title = Title::newFromText( $fileParam, NS_FILE );
		if ( $title === null || $title->getNamespace() !== NS_FILE || !$title->exists() ) {
			throw new LlmContextException(
				LlmContextError::INVALID_FILE,
				[
					'target' => $fileParam !== '' ? $fileParam : '?',
					'status' => 404,
				]
			);
		}
		if ( \LibreScienceTools\Spec\InternalFile::isInternal( $title ) && !$user->isRegistered() ) {
			throw new LlmContextException( LlmContextError::LOGIN_REQUIRED );
		}
		if ( !$this->permissionManager->userCan( 'read', $user, $title ) ) {
			throw new LlmContextException( LlmContextError::FORBIDDEN );
		}
		if ( !PdfTextExtractor::isPdf( $title ) ) {
			throw new LlmContextException(
				LlmContextError::INVALID_FILE,
				[
					'target' => $title->getPrefixedText(),
					'status' => 400,
				]
			);
		}
		$extracted = PdfTextExtractor::read( $title );
		if ( $extracted === null ) {
			throw new LlmContextException(
				LlmContextError::MISSING_TEXT,
				[ 'target' => $title->getPrefixedText() ]
			);
		}
		$text = (string)$extracted['text'];
		if ( PageDelimitedMarkdown::pageCount( $text ) === 0 ) {
			throw new LlmContextException(
				LlmContextError::MISSING_TEXT,
				[ 'target' => $title->getPrefixedText() ]
			);
		}
		return $this->compose(
			LlmContextResult::KIND_SOURCE_FILE,
			$title->getPrefixedText(),
			$text,
			$range,
			SourceCitation::apaForPdf( $title, $language->getCode() ),
			static fn (): ?string => PdfTextExtractor::tableOfContentsForPdf( $title ),
			SpecialPage::getTitleFor( 'SourceText', 'raw/File:' . $title->getText() )->getFullURL(),
			$accessBlockProvider,
			null
		);
	}

	/**
	 * @param callable():?string $tocProvider
	 * @param callable(string,string[]):?string|null $accessBlockProvider
	 * @param callable():?array|null $mediaProvider
	 */
	private function compose(
		string $kind,
		string $title,
		string $text,
		LlmContextRange $range,
		?string $citation,
		callable $tocProvider,
		string $baseUrl,
		?callable $accessBlockProvider,
		?callable $mediaProvider
	): LlmContextResult {
		$pages = PageDelimitedMarkdown::splitPages( $text );
		$pageCount = count( $pages );
		$sections = SourceSectionMarkers::parse( $text );
		$sectionMax = SourceSectionMarkers::max( $sections );
		$this->validateRange( $range, $pageCount, $sectionMax );
		$isSection = $range->kind === 'section';
		$from = $isSection ? null : $range->from;
		$to = $isSection ? null : $range->to;
		$sectionFrom = $isSection ? $range->from : null;
		$sectionTo = $isSection ? $range->to : null;
		$toc = null;
		if ( $from === null && $sectionFrom === null && $pageCount > $this->tocThreshold ) {
			$toc = $tocProvider();
		}
		$suffixes = [];
		if ( $pageCount > 0 ) {
			$suffixes[] = '/page/1-' . min( 2, $pageCount );
		}
		if ( $sectionMax > 0 ) {
			$suffixes[] = '/section/1-' . min( 2, $sectionMax );
		}
		$accessBlock = $accessBlockProvider !== null
			? $accessBlockProvider( $baseUrl, $suffixes )
			: null;
		$view = SourceRawTextView::build(
			$text,
			$from,
			$to,
			$toc,
			$this->tocThreshold,
			static function ( string $key, ...$args ): string {
				return wfMessage( $key, ...array_map( 'strval', $args ) )
					->inContentLanguage()->text();
			},
			$citation,
			$sectionFrom,
			$sectionTo,
			$accessBlock
		);
		if ( $view['status'] !== 200 ) {
			throw new LlmContextException(
				LlmContextError::MISSING_TEXT,
				[ 'target' => $title ]
			);
		}
		$media = null;
		if ( $mediaProvider !== null ) {
			$media = $mediaProvider();
		}
		return new LlmContextResult(
			$kind,
			$title,
			$view['body'],
			'text/plain',
			$baseUrl,
			$citation,
			$pageCount,
			$sectionMax,
			$media
		);
	}

	/** @throws LlmContextException when the range is malformed, out of range, or reversed */
	private function validateRange( LlmContextRange $range, int $pageCount, int $sectionMax ): void {
		if ( $range->error === 'both' ) {
			throw new LlmContextException( LlmContextError::BOTH_RANGES );
		}
		if ( $range->error === 'number' ) {
			if ( $range->failedKind === 'section' ) {
				throw new LlmContextException(
					LlmContextError::SECTION_OUT_OF_RANGE,
					[ 'max' => $sectionMax ]
				);
			}
			throw new LlmContextException(
				LlmContextError::PAGE_OUT_OF_RANGE,
				[ 'max' => $pageCount ]
			);
		}
		if ( $range->kind === 'section' ) {
			$from = $range->from ?? 0;
			$to = $range->to ?? $from;
			if ( $from < 1 || $from > $sectionMax ) {
				throw new LlmContextException(
					LlmContextError::SECTION_OUT_OF_RANGE,
					[ 'max' => $sectionMax ]
				);
			}
			if ( $to < $from ) {
				throw new LlmContextException( LlmContextError::SECTION_ORDER );
			}
			return;
		}
		if ( $range->kind === 'page' ) {
			$from = $range->from ?? 0;
			$to = $range->to ?? $from;
			if ( $from < 1 || $from > $pageCount ) {
				throw new LlmContextException(
					LlmContextError::PAGE_OUT_OF_RANGE,
					[ 'max' => $pageCount ]
				);
			}
			if ( $to < $from ) {
				throw new LlmContextException( LlmContextError::PAGE_ORDER );
			}
		}
	}
}
