<?php

declare( strict_types = 1 );

namespace EmbeddableContent\PageEntity;

use DataValues\StringValue;
use DataValues\TimeValue;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\EntityLabelText;
use EmbeddableContent\Spec\ImageCredit;
use EmbeddableContent\Spec\ItemPageTitle;
use EmbeddableContent\Spec\LatestRevision;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\Repo\WikibaseRepo;

/**
 * Generic credit / metadata renderer for registered PageEntityKind items.
 * Used by the RawHtmlSandboxRenderer DocumentInfo hook and by media pages'
 * credit lines; no per-kind credit code.
 *
 * @license GPL-2.0-or-later
 */
final class EntityCredit {

	public static function fillDocumentInfo( Title $documentTitle, Title $infoTitle, array &$result ): void {
		$kind = self::kindForTitle( $infoTitle );
		if ( $kind === null ) {
			return;
		}
		$result['frameCredit'] = self::frameCredit( $infoTitle, $kind );
		$result['pageInfoHtml'] = self::pageInfoHtml( $infoTitle, $kind );
	}

	public static function kindForTitle( Title $title ): ?PageEntityKind {
		try {
			$services = MediaWikiServices::getInstance();
			if ( !$services->hasService( 'EmbeddableContent.PageEntityRegistry' ) ) {
				return null;
			}
			$registry = $services->get( 'EmbeddableContent.PageEntityRegistry' );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $registry instanceof PageEntityRegistry ? $registry->forTitle( $title ) : null;
	}

	public static function itemForTitle( Title $title ): ?Item {
		try {
			$id = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( 'wikibase', $title->getPrefixedText() );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( $id === null ) {
			return null;
		}
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( $id );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $entity instanceof Item ? $entity : null;
	}

	public static function config(): ?EmbeddableContentConfig {
		try {
			$config = MediaWikiServices::getInstance()->get( 'EmbeddableContent.Config' );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $config instanceof EmbeddableContentConfig ? $config : null;
	}

	/** @return array{html:string,version:string}|null */
	public static function frameCredit( Title $infoTitle, ?PageEntityKind $kind = null ): ?array {
		$kind ??= self::kindForTitle( $infoTitle );
		$item = self::itemForTitle( $infoTitle );
		if ( $kind === null || $item === null ) {
			return null;
		}
		$credit = $kind->credit();
		$authors = self::roleEntityLabels( $item, $kind, $credit['author'] ?? null );
		if ( $authors === [] && isset( $credit['authorString'] ) ) {
			$text = self::firstString( $item, self::fieldProperty( $kind, $credit['authorString'] ) );
			if ( $text !== '' ) {
				$authors[] = $text;
			}
		}
		$licenses = self::roleEntityLabels( $item, $kind, $credit['license'] ?? null );
		if ( $authors === [] || $licenses === [] ) {
			return null;
		}
		$text = implode( ', ', $authors );
		$year = self::yearOf( $item, self::fieldProperty( $kind, $credit['year'] ?? null ) );
		if ( $year !== null ) {
			$text .= ' (' . $year . ')';
		}
		$text .= ' — ' . implode( ', ', $licenses );
		$href = $infoTitle->getFullURL();
		$html = '<a href="' . htmlspecialchars( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			. '" target="_blank" rel="noopener noreferrer">'
			. htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '</a>';
		return [
			'html' => $html,
			'version' => substr( sha1( $text . '|' . $href ), 0, 16 ),
		];
	}

	public static function creditHtml( Title $infoTitle, ?Parser $parser = null ): string {
		$kind = self::kindForTitle( $infoTitle );
		$item = self::itemForTitle( $infoTitle );
		$config = self::config();
		if ( $kind === null || $item === null ) {
			return '';
		}
		$credit = $kind->credit();
		$linkRenderer = MediaWikiServices::getInstance()->getLinkRenderer();
		$authors = self::roleEntityLinks( $item, $kind, $credit['author'] ?? null, $linkRenderer );
		if ( $authors === [] && isset( $credit['authorString'] ) ) {
			$s = self::firstString( $item, self::fieldProperty( $kind, $credit['authorString'] ) );
			if ( $s !== '' ) {
				$authors[] = htmlspecialchars( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		$licenses = self::roleEntityLinks( $item, $kind, $credit['license'] ?? null, $linkRenderer );
		$sources = self::roleEntityLinks( $item, $kind, $credit['source'] ?? null, $linkRenderer );
		if ( $sources === [] && isset( $credit['sourceUrl'] ) ) {
			$url = self::firstString( $item, self::fieldProperty( $kind, $credit['sourceUrl'] ) );
			if ( $url !== '' ) {
				$sources[] = '<a class="external" rel="nofollow" href="'
					. htmlspecialchars( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '">'
					. htmlspecialchars( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '</a>';
			}
		}
		$line = ImageCredit::line( [
			implode( ', ', $authors ),
			implode( ', ', $licenses ),
			implode( ', ', $sources ),
		], $kind->creditPrefix() );
		if ( $line === '' ) {
			return '';
		}
		if ( $parser !== null ) {
			$parser->getOutput()->addModuleStyles( [ 'ext.embeddableContent.imagecredit' ] );
			self::registerCacheDependency( $parser, $item->getId() );
		}
		$type = htmlspecialchars( $kind->key(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '<span class="media-credit ' . $type . '-credit">' . $line . '</span>';
	}

	public static function pageInfoHtml( Title $infoTitle ): string {
		$kind = self::kindForTitle( $infoTitle );
		$item = self::itemForTitle( $infoTitle );
		if ( $kind === null || $item === null ) {
			return '';
		}
		$credit = $kind->credit();
		$linkRenderer = MediaWikiServices::getInstance()->getLinkRenderer();
		$rows = [];
		$add = static function ( string $label, string $value ) use ( &$rows ): void {
			if ( trim( $value ) !== '' ) {
				$rows[] = Html::rawElement( 'tr', [],
					Html::rawElement( 'th', [ 'scope' => 'row' ], htmlspecialchars( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) )
					. Html::rawElement( 'td', [], $value )
				);
			}
		};
		$desc = (string)( $item->getDescriptions()->toTextArray()['en'] ?? '' );
		$add( 'Description', htmlspecialchars( trim( $desc ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$authors = self::roleEntityLinks( $item, $kind, $credit['author'] ?? null, $linkRenderer );
		if ( $authors === [] && isset( $credit['authorString'] ) ) {
			$s = self::firstString( $item, self::fieldProperty( $kind, $credit['authorString'] ) );
			if ( $s !== '' ) {
				$authors[] = htmlspecialchars( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		$add( 'Designer / author', implode( ', ', $authors ) );
		$sources = self::roleEntityLinks( $item, $kind, $credit['source'] ?? null, $linkRenderer );
		$add( 'Source', implode( ', ', $sources ) );
		$year = self::yearOf( $item, self::fieldProperty( $kind, $credit['year'] ?? null ) );
		$add( 'Year', $year !== null ? (string)$year : '' );
		$licenses = self::roleEntityLinks( $item, $kind, $credit['license'] ?? null, $linkRenderer );
		$add( 'Licence', implode( ', ', $licenses ) );
		$licenseInfo = self::firstString( $item, self::fieldProperty( $kind, $credit['licenseInfo'] ?? null ) );
		$add( 'Additional licence information', htmlspecialchars( $licenseInfo, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( $rows === [] ) {
			return '';
		}
		return Html::rawElement( 'div', [ 'class' => 'wb-media-metadata' ],
			Html::rawElement( 'table', [ 'class' => 'wikitable' ], implode( '', $rows ) )
		);
	}

	private static function fieldProperty( PageEntityKind $kind, ?string $field ): ?string {
		if ( $field === null ) {
			return null;
		}
		$spec = $kind->fields()[$field] ?? null;
		return is_array( $spec ) ? ( $spec['property'] ?? null ) : null;
	}

	/** @param string|null $field @return string[] */
	private static function roleEntityLabels( Item $item, PageEntityKind $kind, ?string $field ): array {
		$prop = self::fieldProperty( $kind, $field );
		if ( $prop === null ) {
			return [];
		}
		$labels = [];
		foreach ( self::entityIds( $item, $prop ) as $id ) {
			$labels[] = self::label( $id );
		}
		return array_values( array_unique( $labels ) );
	}

	/** @param string|null $field @return string[] */
	private static function roleEntityLinks( Item $item, PageEntityKind $kind, ?string $field, $linkRenderer ): array {
		$prop = self::fieldProperty( $kind, $field );
		if ( $prop === null ) {
			return [];
		}
		$links = [];
		foreach ( self::entityIds( $item, $prop ) as $id ) {
			$target = ItemPageTitle::forItem( $id );
			$label = self::label( $id );
			if ( $target !== null && $target->exists() ) {
				$links[] = $linkRenderer->makeKnownLink( $target, $label );
			} else {
				$links[] = htmlspecialchars( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return array_values( array_unique( $links ) );
	}

	/** @return string[] */
	private static function entityIds( Item $item, string $propertyId ): array {
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return [];
		}
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$snak = $statement->getMainSnak();
			$value = $snak instanceof PropertyValueSnak ? $snak->getDataValue() : null;
			if ( $value instanceof EntityIdValue ) {
				$ids[] = $value->getEntityId()->getSerialization();
			}
		}
		return array_values( array_unique( $ids ) );
	}

	private static function firstString( Item $item, ?string $propertyId ): string {
		if ( $propertyId === null || $propertyId === '' ) {
			return '';
		}
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return '';
		}
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( $snak instanceof PropertyValueSnak && $snak->getDataValue() instanceof StringValue ) {
				return trim( (string)$snak->getDataValue()->getValue() );
			}
		}
		return '';
	}

	private static function yearOf( Item $item, ?string $propertyId ): ?int {
		if ( $propertyId === null || $propertyId === '' ) {
			return null;
		}
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof TimeValue ) {
				return (int)substr( $value->getTime(), 1, 4 );
			}
		}
		return null;
	}

	private static function label( string $itemId ): string {
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return $itemId;
		}
		if ( $entity instanceof Item ) {
			return EntityLabelText::of( $entity ) ?? $itemId;
		}
		return $itemId;
	}

	private static function registerCacheDependency( Parser $parser, ?\Wikibase\DataModel\Entity\EntityId $itemId ): void {
		if ( $itemId === null ) {
			return;
		}
		$services = MediaWikiServices::getInstance();
		$title = WikibaseRepo::getEntityTitleStoreLookup( $services )->getTitleForId( $itemId );
		if ( $title === null || !$title->exists() ) {
			return;
		}
		$revId = LatestRevision::id( WikibaseRepo::getEntityRevisionLookup( $services ), $itemId );
		$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revId );
	}

}
