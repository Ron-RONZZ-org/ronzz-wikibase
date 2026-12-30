<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

use LibreScienceTools\Spec\SourceCitation;
use MediaWiki\Content\TextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Language\Language;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

/**
 * Composes the LLM context of a wiki page: the latest revision's wikitext,
 * preprocessed exactly like `action=raw&templates=expand` (templates and
 * parser functions expanded, `<ref>` bodies recursively preprocessed), with
 * the Source citation on Source: pages and the media link on File: pages.
 *
 * Used by `action=llmcontext` and (for the post-preprocess transform) by the
 * RawPageViewBeforeOutput hook, which receives the text core already
 * preprocessed. No HTTP, no token header.
 *
 * @license GPL-2.0-or-later
 */
final class PageContextComposer {

	public function __construct(
		private readonly PermissionManager $permissionManager,
		private readonly ParserFactory $parserFactory,
		private readonly RevisionLookup $revisionLookup,
		private readonly LlmContextLocator $locator
	) {
	}

	/**
	 * Compose the expanded wikitext of one page.
	 *
	 * @param int|null $pageSection a `TextContent::getSection()` section number, or null for the whole page
	 * @throws LlmContextException on missing page, read denial, or non-wikitext content
	 */
	public function compose(
		Title $title,
		User $user,
		Language $language,
		?int $pageSection = null
	): LlmContextResult {
		$prefixed = $title->getPrefixedText();
		if ( !$title->exists() ) {
			throw new LlmContextException( LlmContextError::NOT_FOUND, [ 'title' => $prefixed ] );
		}
		if ( $this->locator->isEntityPage( $title ) ) {
			throw new LlmContextException(
				LlmContextError::UNSUPPORTED,
				[
					'title' => $prefixed,
					'reason' => 'entity-page',
					'entityDataUrl' => $this->locator->entityDataUrl( $title ),
				]
			);
		}
		if ( !$this->permissionManager->userCan( 'read', $user, $title ) ) {
			throw new LlmContextException( LlmContextError::FORBIDDEN, [ 'title' => $prefixed ] );
		}
		$revision = $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null ) {
			throw new LlmContextException( LlmContextError::NOT_FOUND, [ 'title' => $prefixed ] );
		}
		$content = $revision->getContent( SlotRecord::MAIN );
		if ( !$content instanceof TextContent ) {
			throw new LlmContextException(
				LlmContextError::UNSUPPORTED,
				[
					'title' => $prefixed,
					'reason' => 'content-model',
					'model' => $content !== null ? $content->getModel() : 'unknown',
				]
			);
		}
		$text = $content->getText();
		if ( $pageSection !== null ) {
			$sectionContent = $content->getSection( $pageSection );
			if ( !$sectionContent instanceof TextContent ) {
				throw new LlmContextException(
					LlmContextError::NOT_FOUND,
					[ 'title' => $prefixed, 'section' => $pageSection ]
				);
			}
			$text = $sectionContent->getText();
		}
		$parser = $this->parserFactory->getInstance();
		$options = ParserOptions::newFromUserAndLang( $user, $language );
		$preprocessed = $parser->preprocess( (string)$text, $title, $options );
		$preprocessed = is_string( $preprocessed ) ? $preprocessed : (string)$text;
		$isSource = $title->getNamespace() === NS_SOURCE;
		$citation = $isSource
			? SourceCitation::apaForSourcePage( $title, $language->getCode() )
			: null;
		$expanded = PageExpansion::complete(
			$preprocessed,
			$isSource,
			$citation,
			static fn ( string $inner ): string => (string)$parser->preprocess( $inner, $title, $options ),
			$this->warningLogger( $title )
		);
		$media = null;
		if ( $title->getNamespace() === NS_FILE ) {
			$fileMedia = $this->locator->fileMedia( $title );
			if ( $fileMedia['url'] !== '' ) {
				$media = $fileMedia;
			}
		}
		return new LlmContextResult(
			$title->getNamespace() === NS_FILE
				? LlmContextResult::KIND_FILE
				: LlmContextResult::KIND_PAGE,
			$prefixed,
			$expanded,
			'text/x-wiki',
			$this->locator->pageUrl( $title ),
			$citation,
			null,
			null,
			$media
		);
	}

	/**
	 * Complete an `action=raw&templates=expand` page body whose outer
	 * preprocessing MediaWiki's RawAction already performed: expand nested
	 * `<ref>` bodies and prepend the Source citation on Source: pages.
	 */
	public function completeRawText( string $text, Title $title, ParserOptions $options ): string {
		$parser = $this->parserFactory->getInstance();
		$isSource = $title->getNamespace() === NS_SOURCE;
		$citation = $isSource
			? SourceCitation::apaForSourcePage(
				$title,
				RequestContext::getMain()->getLanguage()->getCode()
			)
			: null;
		return PageExpansion::complete(
			$text,
			$isSource,
			$citation,
			static fn ( string $inner ): string => (string)$parser->preprocess( $inner, $title, $options ),
			$this->warningLogger( $title )
		);
	}

	/** @return callable(string):void */
	private function warningLogger( Title $title ): callable {
		$logger = LoggerFactory::getInstance( 'LibreScienceTools' );
		return static function ( string $error ) use ( $logger, $title ): void {
			$logger->warning(
				'LLM context: ref expansion failed for {title}: {error}',
				[ 'title' => $title->getPrefixedText(), 'error' => $error ]
			);
		};
	}
}
