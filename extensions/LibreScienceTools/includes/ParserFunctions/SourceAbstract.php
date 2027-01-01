<?php

declare( strict_types = 1 );

namespace LibreScienceTools\ParserFunctions;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Spec\AbstractValue;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\Item;
use Wikibase\Repo\WikibaseRepo;

/**
 * `{{#source-abstract:}}` parser function — the "Abstract" section of a
 * Source: page, rendered from the item's monolingual-text `abstract`
 * statements (one claim per language).
 *
 * The page's sitelinked item is resolved (an explicit Q-id argument overrides
 * it), each language block is parsed as wikitext (the abstract used to be
 * page prose, so inline markup keeps working), and the `content source`
 * qualifier renders the attribution line ("from OpenAlex") the fetched
 * abstract used to carry in prose. Nothing is emitted when there is no
 * abstract statement, and the item is registered as a parser-cache dependency
 * (the `{{#source-access:}}` pattern), so editing the item re-renders the
 * page.
 *
 * @license GPL-2.0-or-later
 */
final class SourceAbstract {

	/** Site id of the local sitelink group (also hardcoded in Hooks.php). */
	private const SITE_ID = 'wikibase';

	/** Provider keys whose attribution message exists (the fetch layer's). */
	private const KNOWN_SOURCES = [ 'openalex', 'crossref', 'wikipedia', 'site' ];

	/**
	 * @param LibreScienceToolsConfig $config injected via the hook closure
	 * @param Parser $parser
	 * @param array<int,mixed> $args parser-function arguments (an optional Q-id)
	 * @return array{text:string,noparse:bool,isHTML:bool}
	 */
	public static function onSourceAbstract(
		LibreScienceToolsConfig $config,
		Parser $parser,
		array $args = []
	): array {
		$empty = [ 'text' => '', 'noparse' => true, 'isHTML' => true ];

		$itemId = self::resolveItemId( $parser, $args );
		if ( $itemId === null ) {
			return $empty;
		}
		self::registerCacheDependency( $parser, $itemId );

		$propertyId = $config->sourcePropertyIds()['abstract'] ?? null;
		if ( $propertyId === null ) {
			return $empty;
		}
		$entity = WikibaseRepo::getEntityLookup()->getEntity( $itemId );
		if ( !$entity instanceof Item ) {
			return $empty;
		}
		$rows = AbstractValue::rowsFromItem(
			$entity,
			$propertyId,
			$config->sourcePropertyIds()['contentSource'] ?? null
		);
		$rows = array_values( array_filter(
			$rows,
			static fn ( array $row ): bool => trim( $row['text'] ) !== ''
		) );
		if ( $rows === [] ) {
			return $empty;
		}

		$many = count( $rows ) > 1;
		$languageNames = $many ? MediaWikiServices::getInstance()->getLanguageNameUtils() : null;
		$blocks = [];
		foreach ( $rows as $row ) {
			$language = (string)$row['language'];
			$text = trim( (string)$row['text'] );
			$html = '';
			if ( $many ) {
				$label = $languageNames !== null
					? (string)$languageNames->getLanguageName( $language, 'autonym' )
					: '';
				if ( $label === '' ) {
					$label = $language;
				}
				$html .= '<div class="wb-source-abstract-language">'
					. htmlspecialchars( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
					. '</div>';
			}
			$source = trim( (string)( $row['source'] ?? '' ) );
			if ( $source !== '' && in_array( $source, self::KNOWN_SOURCES, true ) ) {
				$html .= '<div class="wb-source-abstract-source"><i>'
					. htmlspecialchars(
						wfMessage( 'libresciencetools-content-from-' . $source )
							->inLanguage( $parser->getTargetLanguage() )->text(),
						ENT_QUOTES | ENT_HTML5,
						'UTF-8'
					)
					. '</i></div>';
			}
			$html .= '<div class="wb-source-abstract-text">'
				. $parser->recursiveTagParse( $text )
				. '</div>';
			$blocks[] = '<div class="wb-source-abstract-block" lang="'
				. htmlspecialchars( $language, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '">'
				. $html
				. '</div>';
		}
		if ( $blocks === [] ) {
			return $empty;
		}

		return [
			'text' => '<div class="wb-source-abstract" data-wb-abstract="' . $itemId->getSerialization() . '">'
				. implode( '', $blocks )
				. '</div>',
			'noparse' => true,
			'isHTML' => true,
		];
	}

	/**
	 * The explicitly requested item (first argument, a Q-id), else the
	 * page's sitelinked item for a Source: page.
	 *
	 * @param array<int,mixed> $args
	 */
	private static function resolveItemId( Parser $parser, array $args ): ?EntityId {
		$arg = trim( (string)( $args[0] ?? '' ) );
		if ( $arg !== '' ) {
			try {
				$id = WikibaseRepo::getEntityIdParser()->parse( $arg );
				return $id instanceof \Wikibase\DataModel\Entity\ItemId ? $id : null;
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		$title = $parser->getTitle();
		if ( $title === null
			|| !defined( 'NS_SOURCE' )
			|| $title->getNamespace() !== NS_SOURCE
			|| $title->isSubpage()
		) {
			return null;
		}
		return WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( self::SITE_ID, $title->getPrefixedText() );
	}

	private static function registerCacheDependency( Parser $parser, EntityId $itemId ): void {
		$services = MediaWikiServices::getInstance();
		$title = WikibaseRepo::getEntityTitleStoreLookup( $services )->getTitleForId( $itemId );
		if ( $title === null || !$title->exists() ) {
			return;
		}
		$revId = \LibreScienceTools\Spec\LatestRevision::id(
			WikibaseRepo::getEntityRevisionLookup( $services ),
			$itemId
		);
		$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revId );
	}
}
