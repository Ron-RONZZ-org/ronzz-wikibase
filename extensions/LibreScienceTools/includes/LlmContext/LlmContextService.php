<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

use LibreScienceTools\Spec\InternalFile;
use LibreScienceTools\Spec\LLMContextToken;
use LibreScienceTools\Spec\SourceCitation;
use MediaWiki\Language\Language;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

/**
 * The LLM-context entry point: resolves a request (a wiki page title or a
 * Source item, with an optional range) to its LLM context content, and
 * describes the title configuration the "Copy LLM context" toolbar needs.
 *
 * Every delivery surface depends on this service (or its composers), never
 * on another surface's presentation code:
 *  - `action=raw&templates=expand` hook: `completeRawPage()` + its own header;
 *  - `Special:SourceText/raw/...`: `resolveSourceItem()` / `resolveSourceFile()`;
 *  - `action=llmcontext`: `resolve()` → `LlmContextResult::toApiPayload()`;
 *  - `Hooks::wireLLMContext`: `describeTitle()` → JS config + token minting.
 *
 * The web surfaces add their token blocks and localized plain-text errors;
 * the API returns typed JSON errors. Tokens are never minted here.
 *
 * @license GPL-2.0-or-later
 */
final class LlmContextService {

	public function __construct(
		private readonly LlmContextLocator $locator,
		private readonly PageContextComposer $pageComposer,
		private readonly SourceContextComposer $sourceComposer
	) {
	}

	/**
	 * Resolve an API request (title or item, with optional range/media).
	 *
	 * @throws LlmContextException
	 */
	public function resolve( LlmContextRequest $request, User $user, Language $language ): LlmContextResult {
		if ( $request->targetKind === LlmContextRequest::TARGET_ITEM ) {
			if ( $request->pageSection !== null ) {
				throw new LlmContextException(
					LlmContextError::RANGE_NOT_APPLICABLE,
					[ 'reason' => 'page-section-on-item' ]
				);
			}
			return $this->sourceComposer->forItem(
				$request->target,
				$request->range,
				$user,
				$language,
				$request->includeMedia
			);
		}
		if ( $request->targetKind !== LlmContextRequest::TARGET_TITLE ) {
			throw new LlmContextException(
				LlmContextError::INVALID_TARGET,
				[ 'reason' => 'unknown-target-kind' ]
			);
		}
		$rawTitle = trim( $request->target );
		if ( $rawTitle === '' ) {
			throw new LlmContextException(
				LlmContextError::INVALID_TARGET,
				[ 'reason' => 'empty-title' ]
			);
		}
		$title = Title::newFromText( $rawTitle );
		if ( $title === null ) {
			throw new LlmContextException(
				LlmContextError::INVALID_TARGET,
				[ 'reason' => 'bad-title', 'target' => $rawTitle ]
			);
		}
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
		if ( !$this->locator->canRead( $title, $user ) ) {
			throw new LlmContextException( LlmContextError::FORBIDDEN, [ 'title' => $prefixed ] );
		}
		if ( $title->getNamespace() === NS_SOURCE ) {
			$info = $this->locator->sourceRawTextInfo( $title );
			if ( $info !== null ) {
				if ( $request->pageSection !== null ) {
					throw new LlmContextException(
						LlmContextError::RANGE_NOT_APPLICABLE,
						[ 'reason' => 'page-section-on-source' ]
					);
				}
				if ( $info['kind'] === 'item' && $info['itemId'] !== null ) {
					return $this->sourceComposer->forItem(
						$info['itemId'],
						$request->range,
						$user,
						$language,
						$request->includeMedia
					);
				}
				if ( $info['fileTitle'] instanceof Title ) {
					return $this->sourceComposer->forFile(
						$info['fileTitle']->getPrefixedText(),
						$request->range,
						$user,
						$language
					);
				}
			}
		}
		if ( !$request->range->isNone() ) {
			throw new LlmContextException(
				LlmContextError::RANGE_NOT_APPLICABLE,
				[ 'reason' => 'range-on-page' ]
			);
		}
		return $this->pageComposer->compose( $title, $user, $language, $request->pageSection );
	}

	/**
	 * The Source-item raw route (Special:SourceText/raw/item/<Qid>).
	 *
	 * @param callable(string,string[]):?string|null $accessBlockProvider
	 * @throws LlmContextException
	 */
	public function resolveSourceItem(
		string $itemParam,
		LlmContextRange $range,
		User $user,
		Language $language,
		?callable $accessBlockProvider = null
	): LlmContextResult {
		return $this->sourceComposer->forItem(
			$itemParam,
			$range,
			$user,
			$language,
			false,
			$accessBlockProvider
		);
	}

	/**
	 * The Source-file raw route (Special:SourceText/raw/File:<name>).
	 *
	 * @param callable(string,string[]):?string|null $accessBlockProvider
	 * @throws LlmContextException
	 */
	public function resolveSourceFile(
		string $fileParam,
		LlmContextRange $range,
		User $user,
		Language $language,
		?callable $accessBlockProvider = null
	): LlmContextResult {
		return $this->sourceComposer->forFile(
			$fileParam,
			$range,
			$user,
			$language,
			$accessBlockProvider
		);
	}

	/**
	 * Complete a raw page's `action=raw&templates=expand` text (nested refs +
	 * Source citation) for the RawPageViewBeforeOutput hook.
	 */
	public function completeRawPage( string $text, Title $title, ParserOptions $options ): string {
		return $this->pageComposer->completeRawText( $text, $title, $options );
	}

	/**
	 * Describe a title for the "Copy LLM context" toolbar: the canonical URL,
	 * surface, range maxima, citation, token resource and whether an access
	 * token is needed. Null for non-existing or Special pages.
	 *
	 * @return array{
	 *   url:string,
	 *   surface:string,
	 *   sourceRaw:bool,
	 *   pageMax:int,
	 *   sectionMax:int,
	 *   citation:?string,
	 *   resource:?string,
	 *   needsToken:bool
	 * }|null
	 */
	public function describeTitle( Title $title, User $user, Language $language ): ?array {
		if ( !$title->exists() || $title->isSpecialPage() ) {
			return null;
		}
		$namespace = $title->getNamespace();
		$isEntityPage = $this->locator->isEntityPage( $title );
		$sourceRaw = false;
		$sourceInfo = null;
		$url = null;
		if ( !$isEntityPage && $namespace === NS_SOURCE ) {
			$sourceInfo = $this->locator->sourceRawTextInfo( $title );
			if ( $sourceInfo !== null ) {
				$url = $sourceInfo['url'];
				$sourceRaw = true;
			}
		}
		if ( $url === null ) {
			$url = $isEntityPage
				? $this->locator->entityDataUrl( $title )
				: $this->locator->pageUrl( $title );
		}
		$resource = null;
		$needsToken = false;
		if ( $sourceRaw && $sourceInfo !== null ) {
			$resource = $sourceInfo['resource'] ?? null;
			$needsToken = !empty( $sourceInfo['internal'] );
		} elseif ( $isEntityPage ) {
			// Entity pages point at Special:EntityData/<id>.json (not a token endpoint).
		} else {
			$resource = LLMContextToken::pageResource( $title->getPrefixedText() );
			$needsToken = $this->locator->isReadRestrictedForAnon( $title )
				|| ( $namespace === NS_FILE && InternalFile::isInternal( $title ) );
		}
		$citation = null;
		if ( $namespace === NS_SOURCE ) {
			$citation = SourceCitation::apaForSourcePage( $title, $language->getCode() );
		}
		return [
			'url' => $url,
			'surface' => $this->locator->surfaceFor( $title ),
			'sourceRaw' => $sourceRaw,
			'pageMax' => (int)( $sourceInfo['pageMax'] ?? 0 ),
			'sectionMax' => (int)( $sourceInfo['sectionMax'] ?? 0 ),
			'citation' => $citation,
			'resource' => $resource,
			'needsToken' => $needsToken,
		];
	}
}
