<?php

declare( strict_types = 1 );

namespace LibreScienceTools\ParserFunctions;

use DataValues\StringValue;
use LibreScienceTools\Content\PayloadCodec;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\PropertyIdFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\Repo\WikibaseRepo;

/**
 * `{{#source-toc:}}` parser function — the collapsible "Table of contents"
 * section on a Source: page.
 *
 * Reads the page's sitelinked item's `table of contents` string statement
 * (one entry per line) and renders a `<details>` block with the text
 * preserved (white-space: pre-wrap, HTML-escaped). Emits nothing when the
 * statement is missing or empty, so the block appears only on sources that
 * record a table of contents.
 *
 * The item is registered as a parser-cache dependency (the
 * `{{#source-access:}}` pattern), so editing the item re-renders the page.
 *
 * @license GPL-2.0-or-later
 */
final class SourceTableOfContents {

	/** Site id of the local sitelink group (also hardcoded in Hooks.php). */
	private const SITE_ID = 'wikibase';

	/**
	 * @param LibreScienceToolsConfig $config injected via the hook closure
	 * @param Parser $parser
	 * @return array{text:string,noparse:bool,isHTML:bool}
	 */
	public static function onSourceTableOfContents( LibreScienceToolsConfig $config, Parser $parser ): array {
		$empty = [ 'text' => '', 'noparse' => true, 'isHTML' => true ];

		$title = $parser->getTitle();
		if ( $title === null
			|| !defined( 'NS_SOURCE' )
			|| $title->getNamespace() !== NS_SOURCE
			|| $title->isSubpage()
		) {
			return $empty;
		}

		$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
			->getItemIdForLink( self::SITE_ID, $title->getPrefixedText() );
		if ( $itemId === null ) {
			return $empty;
		}
		self::registerCacheDependency( $parser, $itemId );

		$propertyId = $config->sourcePropertyIds()['tableOfContents'] ?? null;
		if ( $propertyId === null ) {
			return $empty;
		}
		$entity = WikibaseRepo::getEntityLookup()->getEntity( $itemId );
		if ( !$entity instanceof Item ) {
			return $empty;
		}

		$text = '';
		try {
			$numericPropertyId = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return $empty;
		}
		foreach ( $entity->getStatements()->getByPropertyId( $numericPropertyId ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( $snak instanceof PropertyValueSnak && $snak->getDataValue() instanceof StringValue ) {
				$text = trim( PayloadCodec::decode( (string)$snak->getDataValue()->getValue() ) );
				break;
			}
		}
		if ( $text === '' ) {
			return $empty;
		}

		$parser->getOutput()->addModuleStyles( [ 'ext.libreScienceTools.sourcetoc' ] );
		$summary = wfMessage( 'libresciencetools-source-toc-summary' )
			->inLanguage( $parser->getTargetLanguage() )->text();
		$html = '<details class="wb-source-toc">'
			. '<summary>' . htmlspecialchars( $summary, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '</summary>'
			. '<div class="wb-source-toc-text">'
			. htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			. '</div></details>';

		return [
			'text' => $html,
			'noparse' => true,
			'isHTML' => true,
		];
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
