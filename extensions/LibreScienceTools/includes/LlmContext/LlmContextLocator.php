<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Media\MediaUrl;
use LibreScienceTools\Pdf\PageDelimitedMarkdown;
use LibreScienceTools\Pdf\PdfTextExtractor;
use LibreScienceTools\SourceText\SourceTextResolver;
use LibreScienceTools\Spec\AccessEntries;
use LibreScienceTools\Spec\InternalFile;
use LibreScienceTools\Spec\LLMContextToken;
use LibreScienceTools\Spec\SourceSectionMarkers;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\Property;
use Wikibase\Repo\WikibaseRepo;

/**
 * Resolves *what* the LLM context of a title or Source item is: the canonical
 * URL, the delivery kind (expanded page wikitext, Source companion text, or
 * a Source access file extraction), the page/section range maxima, the
 * internal-use flag, the token resource key and the range citation.
 *
 * Single source of truth for the toolbar's "Copy LLM context" configuration,
 * the `action=raw` header composition and the API's title resolution; it
 * never serves content itself (composers do) and never mints tokens (the
 * toolbar presenter does).
 *
 * @license GPL-2.0-or-later
 */
final class LlmContextLocator {

	public function __construct(
		private readonly PermissionManager $permissionManager,
		private readonly RepoGroup $repoGroup,
		private readonly UserFactory $userFactory,
		private readonly LibreScienceToolsConfig $config
	) {
	}

	/** True for Wikibase entity pages (Item:/Property:), whose raw model is not wikitext. */
	public function isEntityPage( Title $title ): bool {
		try {
			$lookup = WikibaseRepo::getEntityNamespaceLookup();
			$namespace = $title->getNamespace();
			foreach ( [ Item::ENTITY_TYPE, Property::ENTITY_TYPE ] as $entityType ) {
				$entityNamespace = $lookup->getEntityNamespace( $entityType );
				if ( $entityNamespace !== false && $namespace === $entityNamespace ) {
					return true;
				}
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
	}

	/** Whether the title is in a classic per-kind entity namespace (Person:, Source:, …). */
	public function isClassicEntityNamespace( int $namespace ): bool {
		foreach ( [ 'NS_FOSS', 'NS_PERSON', 'NS_SOURCE', 'NS_COLLECTIVE', 'NS_SOFTWARE' ] as $constant ) {
			if ( defined( $constant ) && $namespace === constant( $constant ) ) {
				return true;
			}
		}
		return false;
	}

	/** The toolbar surface key (`file`, `embed`, `content`) for a title. */
	public function surfaceFor( Title $title ): string {
		$namespace = $title->getNamespace();
		if ( $namespace === NS_FILE ) {
			return 'file';
		}
		if ( $this->isEntityPage( $title ) || $this->isClassicEntityNamespace( $namespace ) ) {
			return 'embed';
		}
		return 'content';
	}

	/** The `?action=raw&templates=expand` URL of a page. */
	public function pageUrl( Title $title ): string {
		return $title->getFullURL( [ 'action' => 'raw', 'templates' => 'expand' ] );
	}

	/** The Special:EntityData JSON URL of an entity page. */
	public function entityDataUrl( Title $title ): string {
		return SpecialPage::getTitleFor(
			'EntityData',
			$title->getDBkey() . '.json'
		)->getFullURL();
	}

	/**
	 * The Source raw-text resolution for a Source: page, or null when the
	 * page is not a Source: page or its item has neither a canonical LLM
	 * context companion nor an access file with extracted text.
	 *
	 * @return array{
	 *   kind:string,
	 *   url:string,
	 *   pageMax:int,
	 *   sectionMax:int,
	 *   internal:bool,
	 *   resource:string,
	 *   itemId:?string,
	 *   fileTitle:?Title
	 * }|null
	 */
	public function sourceRawTextInfo( Title $title ): ?array {
		try {
			$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( 'wikibase', $title->getPrefixedText() );
			if ( $itemId === null ) {
				return null;
			}
			$entity = WikibaseRepo::getEntityLookup()->getEntity( $itemId );
			if ( !$entity instanceof Item ) {
				return null;
			}
			$companion = SourceTextResolver::forItem( $entity );
			if ( $companion !== null ) {
				$text = $companion['text'];
				return [
					'kind' => 'item',
					'url' => SpecialPage::getTitleFor(
						'SourceText',
						'raw/item/' . $itemId->getSerialization()
					)->getFullURL(),
					'pageMax' => PageDelimitedMarkdown::pageCount( $text ),
					'sectionMax' => SourceSectionMarkers::max(
						SourceSectionMarkers::parse( $text )
					),
					'internal' => !empty( $companion['internal'] ),
					'resource' => LLMContextToken::itemResource( $itemId->getSerialization() ),
					'itemId' => $itemId->getSerialization(),
					'fileTitle' => null,
				];
			}
			foreach ( AccessEntries::fromItem( $entity, $this->config ) as $entry ) {
				if ( ( $entry['type'] ?? '' ) !== AccessEntries::TYPE_FILE ) {
					continue;
				}
				$fileTitle = Title::newFromText( (string)( $entry['fileTitle'] ?? '' ), NS_FILE );
				if ( $fileTitle === null || $fileTitle->getNamespace() !== NS_FILE ) {
					continue;
				}
				if ( !PdfTextExtractor::isPdf( $fileTitle )
					|| !PdfTextExtractor::hasExtraction( $fileTitle )
				) {
					continue;
				}
				$url = SpecialPage::getTitleFor(
					'SourceText',
					'raw/File:' . $fileTitle->getText()
				)->getFullURL();
				$info = [
					'kind' => 'file',
					'url' => $url,
					'pageMax' => 0,
					'sectionMax' => 0,
					'internal' => InternalFile::isInternal( $fileTitle ),
					'resource' => LLMContextToken::pageResource( $fileTitle->getPrefixedText() ),
					'itemId' => $itemId->getSerialization(),
					'fileTitle' => $fileTitle,
				];
				$extracted = PdfTextExtractor::read( $fileTitle );
				if ( $extracted !== null ) {
					$text = (string)$extracted['text'];
					$info['pageMax'] = PageDelimitedMarkdown::pageCount( $text );
					$info['sectionMax'] = SourceSectionMarkers::max(
						SourceSectionMarkers::parse( $text )
					);
				}
				return $info;
			}
		} catch ( \Throwable $e ) {
			wfLogWarning( 'LLM context: source raw-text URL resolution failed: ' . $e->getMessage() );
		}
		return null;
	}

	/** Whether the user may read the page (core read + Lockdown). */
	public function canRead( Title $title, User $user ): bool {
		return $this->permissionManager->userCan( 'read', $user, $title );
	}

	/** Whether anonymous readers cannot read the page (Lockdown-gated). */
	public function isReadRestrictedForAnon( Title $title ): bool {
		try {
			$anon = $this->userFactory->newAnonymous();
			return !$this->permissionManager->userCan( 'read', $anon, $title );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The link to a File: page's raw media content: the canonical original
	 * file URL for a public file; for an internal-use file the token-gated
	 * `Special:SourceText/raw/File:<name>/media` route (carrying the token
	 * when one is in play).
	 *
	 * @return array{url:string,internal:bool}
	 */
	public function fileMedia( Title $title, ?string $token = null ): array {
		if ( InternalFile::isInternal( $title ) ) {
			$url = SpecialPage::getTitleFor(
				'SourceText',
				'raw/File:' . $title->getText() . '/media'
			)->getFullURL();
			if ( $token !== null && $token !== '' ) {
				$url = LLMContextToken::appendToUrl( $url, $token );
			}
			return [ 'url' => $url, 'internal' => true ];
		}
		try {
			$file = $this->repoGroup->getLocalRepo()->findFile( $title );
			if ( $file === false || !$file->exists() ) {
				return [ 'url' => '', 'internal' => false ];
			}
			return [
				'url' => MediaUrl::version( $file, $file->getFullUrl() ),
				'internal' => false,
			];
		} catch ( \Throwable $e ) {
			return [ 'url' => '', 'internal' => false ];
		}
	}
}
