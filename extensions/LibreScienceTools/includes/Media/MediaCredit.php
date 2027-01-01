<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Media;

use DataValues\StringValue;
use DataValues\TimeValue;
use DataValues\MonolingualTextValue;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\PropertyIdFactory;
use LibreScienceTools\Spec\EntityLabelText;
use LibreScienceTools\Spec\ImageCredit as ImageCreditSpec;
use LibreScienceTools\Spec\ItemPageTitle;
use LibreScienceTools\Spec\LatestRevision;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\Repo\WikibaseRepo;

/**
 * The authorship credit of a media-page item (Animation:, GeoGebra:, …).
 *
 * Two renderings:
 *  - `creditHtml` — the visible line under the embed/page frame, the same
 *    `author · licence · source` shape as the image credit (links to the
 *    sitelinked classic pages / Item pages);
 *  - `commentForTitle` — the provenance HTML comment prepended to
 *    `action=raw` output for HTML-document namespaces, carrying every fact
 *    including the year, additional licence information and topic.
 *
 * The per-namespace label/prefix comes from `MediaNamespace`; the property
 * ids are shared instance config. Both are best-effort: a page without an
 * item (or with no facts) renders no visible credit.
 *
 * @license GPL-2.0-or-later
 */
final class MediaCredit {

	private const SITE_ID = 'wikibase';

	/** The sitelinked item of a media page, or null. */
	public static function itemIdForTitle( Title $title ): ?string {
		try {
			$id = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( self::SITE_ID, $title->getPrefixedText() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $id?->getSerialization();
	}

	public static function itemForTitle( Title $title ): ?Item {
		$id = self::itemIdForTitle( $title );
		if ( $id === null ) {
			return null;
		}
		try {
			$entity = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $id ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $entity instanceof Item ? $entity : null;
	}

	public static function namespaceForTitle( Title $title ): ?MediaNamespace {
		try {
			$registry = MediaWikiServices::getInstance()->get( 'LibreScienceTools.MediaNamespaceRegistry' );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $registry instanceof MediaNamespaceRegistry ? $registry->forTitle( $title ) : null;
	}

	/**
	 * Whether the page lacks an author or a licence (the banner condition).
	 * A missing item counts as missing both.
	 */
	public static function missingAuthorship( Title $title, ?MediaNamespace $namespace = null ): bool {
		$namespace ??= self::namespaceForTitle( $title );
		if ( $namespace === null ) {
			return true;
		}
		$config = self::config();
		$item = self::itemForTitle( $title );
		if ( $config === null || $item === null ) {
			return true;
		}
		$provenance = $config->provenancePropertyIds();
		$hasAuthor = self::entityIds( $item, $provenance['attributedTo'] ?? null ) !== []
			|| self::firstString( $item, $config->authorNamePropertyId() ) !== '';
		$hasLicense = self::entityIds( $item, $config->imagePropertyIds()['license'] ?? null ) !== [];
		return !$hasAuthor || !$hasLicense;
	}

	/**
	 * The visible credit line, or '' when there is nothing to show.
	 *
	 * @param Parser|null $parser registers the item page as a cache dependency
	 *  when the credit is rendered inside a parsed page
	 */
	public static function creditHtml(
		Title $title,
		?Parser $parser = null,
		?MediaNamespace $namespace = null
	): string {
		$namespace ??= self::namespaceForTitle( $title );
		$config = self::config();
		$item = self::itemForTitle( $title );
		if ( $namespace === null || $config === null || $item === null ) {
			return '';
		}
		$provenance = $config->provenancePropertyIds();
		$imageProps = $config->imagePropertyIds();
		$linkRenderer = MediaWikiServices::getInstance()->getLinkRenderer();

		$authors = self::entityLinks( $item, $provenance['attributedTo'] ?? null, $linkRenderer );
		if ( $authors === [] ) {
			$authors = array_map(
				static fn ( string $text ): string => htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				self::stringValues( $item, $config->authorNamePropertyId() )
			);
		}
		$licenses = self::entityLinks( $item, $imageProps['license'] ?? null, $linkRenderer );
		$sources = self::entityLinks( $item, $provenance['source'] ?? null, $linkRenderer );
		if ( $sources === [] ) {
			$urls = self::stringValues( $item, $provenance['sourceUrl'] ?? null );
			if ( $urls !== [] ) {
				$sources[] = self::externalLink( $urls[0] );
			}
		}
		$prefix = $namespace->namespaceName();
		$line = ImageCreditSpec::line( [
			implode( ', ', $authors ),
			implode( ', ', $licenses ),
			implode( ', ', $sources ),
		], $prefix );
		if ( $line === '' ) {
			return '';
		}
		if ( $parser !== null ) {
			$parser->getOutput()->addModuleStyles( [ 'ext.libreScienceTools.imagecredit' ] );
			self::registerCacheDependency( $parser, $item->getId() );
		}
		$type = htmlspecialchars( $namespace->type(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '<span class="media-credit ' . $type . '-credit">' . $line . '</span>';
	}


	/**
	 * The caption wikitext for the first available language in $languages
	 * (falling back to the first claim). Null when there is no caption.
	 *
	 * @param string[] $languages preferred language codes, in order
	 * @param Parser|null $parser registers the item page as a cache dependency
	 */
	public static function captionWikitext( Title $title, array $languages, ?Parser $parser = null ): ?string {
		$config = self::config();
		$item = self::itemForTitle( $title );
		if ( $config === null || $item === null ) {
			return null;
		}
		$propertyId = $config->captionPropertyId();
		if ( $propertyId === null ) {
			return null;
		}
		$captions = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof MonolingualTextValue ) {
				$captions[$value->getLanguageCode()] = $value->getText();
			}
		}
		if ( $captions === [] ) {
			return null;
		}
		$chosen = null;
		foreach ( $languages as $lang ) {
			if ( isset( $captions[$lang] ) && trim( $captions[$lang] ) !== '' ) {
				$chosen = $captions[$lang];
				break;
			}
		}
		if ( $chosen === null ) {
			$chosen = (string)reset( $captions );
		}
		if ( $parser !== null ) {
			self::registerCacheDependency( $parser, $item->getId() );
		}
		return $chosen;
	}

	/**
	 * The item's metadata as a centred infobox (the Animation: page shows it
	 * below the frame). Every row is optional; an item with no facts returns
	 * '' so the page falls back to the credit line / the missing facts
	 * banner.
	 */
	public static function metadataHtml(
		Title $title,
		?MediaNamespace $namespace = null
	): string {
		$namespace ??= self::namespaceForTitle( $title );
		$config = self::config();
		$item = self::itemForTitle( $title );
		if ( $namespace === null || $config === null || $item === null ) {
			return '';
		}
		$provenance = $config->provenancePropertyIds();
		$imageProps = $config->imagePropertyIds();
		$linkRenderer = MediaWikiServices::getInstance()->getLinkRenderer();

		$rows = [];
		$add = static function ( string $labelKey, string $value ) use ( &$rows ): void {
			if ( trim( $value ) !== '' ) {
				$label = wfMessage( $labelKey )->inContentLanguage()->escaped();
				$rows[] = Html::rawElement(
					'tr',
					[],
					Html::rawElement( 'th', [ 'scope' => 'row' ], $label )
					. Html::rawElement( 'td', [], $value )
				);
			}
		};

		$descriptions = $item->getDescriptions()->toTextArray();
		$description = (string)( $descriptions['en'] ?? ( $descriptions !== [] ? reset( $descriptions ) : '' ) );
		$add(
			'libresciencetools-media-metadata-description',
			htmlspecialchars( trim( $description ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
		);

		$authors = self::entityLinks( $item, $provenance['attributedTo'] ?? null, $linkRenderer );
		foreach ( self::stringValues( $item, $config->authorNamePropertyId() ) as $authorName ) {
			$authors[] = htmlspecialchars( $authorName, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$add( 'libresciencetools-media-metadata-author', implode( ', ', $authors ) );

		$sources = self::entityLinks( $item, $provenance['source'] ?? null, $linkRenderer );
		if ( $sources === [] ) {
			$urls = self::stringValues( $item, $provenance['sourceUrl'] ?? null );
			if ( $urls !== [] ) {
				$sources[] = self::externalLink( $urls[0] );
			}
		}
		$add( 'libresciencetools-media-metadata-source', implode( ', ', $sources ) );

		$year = self::yearOf( $item, $provenance['date'] ?? null );
		$add(
			'libresciencetools-media-metadata-year',
			$year !== null ? htmlspecialchars( (string)$year, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : ''
		);

		$licenses = self::entityLinks( $item, $imageProps['license'] ?? null, $linkRenderer );
		$add( 'libresciencetools-media-metadata-license', implode( ', ', $licenses ) );

		$licenseInfo = self::firstString( $item, $imageProps['imageLicenseInfo'] ?? null );
		$add(
			'libresciencetools-media-metadata-licenseinfo',
			htmlspecialchars( $licenseInfo, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
		);

		$topics = self::entityLinks( $item, $config->topicPropertyId(), $linkRenderer );
		$add( 'libresciencetools-media-metadata-topic', implode( ', ', $topics ) );

		if ( $rows === [] ) {
			return '';
		}
		$caption = Html::element(
			'caption',
			[],
			wfMessage( 'libresciencetools-media-metadata-legend' )->inContentLanguage()->text()
		);
		return Html::rawElement(
			'div',
			[ 'class' => 'wb-media-metadata' ],
			Html::rawElement(
				'table',
				[ 'class' => 'wikitable' ],
				$caption . implode( '', $rows )
			)
		);
	}

	/**
	 * The self-contained in-frame authorship line served inside the
	 * `Animation:` frame (`author(s) (year) — licence`) and its cache
	 * version. The line is an `<a target="_blank">` to the media page (the
	 * frame sandbox carries `allow-popups`).
	 *
	 * Returns null when the item has no author or no licence — the frame then
	 * renders unchanged. The caller appends the version as the frame URL's
	 * `credit` query parameter, so the long immutable cache cannot go stale
	 * when the item's facts change.
	 *
	 * @param Parser|null $parser registers the item as a parser dependency,
	 *  so adding/changing its facts re-parses embedding articles
	 * @return array{html:string,version:string}|null
	 */
	public static function frameCredit( Title $title, ?Parser $parser = null ): ?array {
		$namespace = self::namespaceForTitle( $title );
		$config = self::config();
		$item = self::itemForTitle( $title );
		if ( $namespace === null || $config === null || $item === null ) {
			return null;
		}
		if ( $parser !== null ) {
			self::registerCacheDependency( $parser, $item->getId() );
		}
		$provenance = $config->provenancePropertyIds();
		$imageProps = $config->imagePropertyIds();
		$authors = self::entityPlain( $item, $provenance['attributedTo'] ?? null );
		if ( $authors === [] ) {
			$freeAuthor = self::firstString( $item, $config->authorNamePropertyId() );
			if ( $freeAuthor !== '' ) {
				$authors[] = $freeAuthor;
			}
		}
		$authors = array_values( array_unique( $authors ) );
		$licenses = self::entityPlain( $item, $imageProps['license'] ?? null );
		if ( $authors === [] || $licenses === [] ) {
			return null;
		}
		$text = implode( ', ', $authors );
		$year = self::yearOf( $item, $provenance['date'] ?? null );
		if ( $year !== null ) {
			$text .= ' (' . $year . ')';
		}
		$text .= ' — ' . implode( ', ', $licenses );
		$href = $title->getFullURL();
		$html = '<a href="' . htmlspecialchars( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			. '" target="_blank" rel="noopener noreferrer">'
			. htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '</a>';
		return [
			'html' => $html,
			'version' => substr( sha1( $text . '|' . $href ), 0, 16 ),
		];
	}

	/**
	 * The provenance comment prepended to the raw source. Always non-empty
	 * (the page URL is always known).
	 */
	public static function commentForTitle( Title $title, ?MediaNamespace $namespace = null ): string {
		$namespace ??= self::namespaceForTitle( $title );
		$config = self::config();
		$item = self::itemForTitle( $title );
		$lines = [ ( $namespace?->prefix() ?? 'Media:' ) . ' ' . $title->getSubpageText() ];
		if ( $config !== null && $item !== null ) {
			$provenance = $config->provenancePropertyIds();
			$imageProps = $config->imagePropertyIds();
			$authors = self::entityPlain( $item, $provenance['attributedTo'] ?? null );
			$freeAuthor = self::firstString( $item, $config->authorNamePropertyId() );
			if ( $freeAuthor !== '' ) {
				$authors[] = $freeAuthor;
			}
			$authors = array_values( array_unique( $authors ) );
			self::addLine( $lines, 'Author', implode( '; ', $authors ) );
			if ( $authors === [] ) {
				$lines[] = 'Author: not recorded.';
			}
			self::addLine( $lines, 'Source', implode( '; ', self::entityPlain( $item, $provenance['source'] ?? null ) ) );
			self::addLine( $lines, 'Source URL', self::firstString( $item, $provenance['sourceUrl'] ?? null ) );
			$year = self::yearOf( $item, $provenance['date'] ?? null );
			self::addLine( $lines, 'Year', $year !== null ? (string)$year : '' );
			$licenses = self::entityPlain( $item, $imageProps['license'] ?? null );
			self::addLine( $lines, 'License', implode( '; ', $licenses ) );
			if ( $licenses === [] ) {
				$lines[] = 'License: not recorded.';
			}
			self::addLine( $lines, 'Additional information', self::firstString( $item, $imageProps['imageLicenseInfo'] ?? null ) );
			self::addLine( $lines, 'Topic', implode( '; ', self::entityPlain( $item, $config->topicPropertyId() ) ) );
		} else {
			$lines[] = 'Authorship information: not recorded.';
		}
		$lines[] = 'Page: ' . $title->getFullURL();
		$body = implode( "\n", array_map( [ self::class, 'sanitizeComment' ], $lines ) );
		return "<!--\n" . $body . "\n-->\n";
	}

	/**
	 * Insert the provenance comment at the top of an HTML document. After the
	 * doctype when there is one: a comment BEFORE `<!DOCTYPE html>` triggers
	 * quirks mode in browsers.
	 */
	public static function prependComment( string $content, string $comment ): string {
		if ( $comment === '' || trim( $content ) === '' ) {
			return $content;
		}
		if ( preg_match( '/^\s*<!doctype[^>]*>/i', $content, $match, PREG_OFFSET_CAPTURE ) === 1 ) {
			$end = $match[0][1] + strlen( $match[0][0] );
			return substr( $content, 0, $end ) . "\n" . $comment . substr( $content, $end );
		}
		if ( preg_match( '/<html\b/i', $content, $match, PREG_OFFSET_CAPTURE ) === 1 ) {
			return substr( $content, 0, $match[0][1] ) . $comment . substr( $content, $match[0][1] );
		}
		return $comment . $content;
	}

	/** HTML comments cannot carry `--`; the text is informational only. */
	private static function sanitizeComment( string $line ): string {
		return str_replace( '--', '- -', str_replace( "\n", ' ', $line ) );
	}

	/** @param string[] $lines */
	private static function addLine( array &$lines, string $label, string $value ): void {
		if ( trim( $value ) !== '' ) {
			$lines[] = $label . ': ' . trim( $value );
		}
	}

	private static function config(): ?LibreScienceToolsConfig {
		try {
			$config = MediaWikiServices::getInstance()->get( 'LibreScienceTools.Config' );
		} catch ( \Throwable $e ) {
			return null;
		}
		return $config instanceof LibreScienceToolsConfig ? $config : null;
	}

	private static function registerCacheDependency( Parser $parser, ?EntityId $itemId ): void {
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

	/** @return string[] escaped HTML fragments */
	private static function entityLinks( Item $item, ?string $propertyId, $linkRenderer ): array {
		$links = [];
		foreach ( self::entityIds( $item, $propertyId ) as $id ) {
			$target = ItemPageTitle::forItem( $id );
			if ( $target === null || !$target->exists() ) {
				$target = self::itemTitle( $id );
			}
			$label = self::label( $id );
			if ( $target === null ) {
				$links[] = htmlspecialchars( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				continue;
			}
			$links[] = $linkRenderer->makeKnownLink( $target, $label );
		}
		return $links;
	}

	/** @return string[] plain labels (for the raw comment) */
	private static function entityPlain( Item $item, ?string $propertyId ): array {
		$labels = [];
		foreach ( self::entityIds( $item, $propertyId ) as $id ) {
			$labels[] = self::label( $id );
		}
		return $labels;
	}

	private static function externalLink( string $url ): string {
		$safe = htmlspecialchars( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '<a class="external" rel="nofollow" href="' . $safe . '">' . $safe . '</a>';
	}

	/** @return string[] */
	private static function entityIds( Item $item, ?string $propertyId ): array {
		if ( $propertyId === null || $propertyId === '' ) {
			return [];
		}
		$ids = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof \Wikibase\DataModel\Entity\EntityIdValue ) {
				$id = $value->getEntityId()->getSerialization();
				if ( !in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	/** @return string[] */
	private static function stringValues( Item $item, ?string $propertyId ): array {
		if ( $propertyId === null || $propertyId === '' ) {
			return [];
		}
		$values = [];
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$snak = $statement->getMainSnak();
			if ( $snak instanceof PropertyValueSnak && $snak->getDataValue() instanceof StringValue ) {
				$values[] = (string)$snak->getDataValue()->getValue();
			}
		}
		return $values;
	}

	private static function firstString( Item $item, ?string $propertyId ): string {
		return self::stringValues( $item, $propertyId )[0] ?? '';
	}

	private static function yearOf( Item $item, ?string $propertyId ): ?int {
		if ( $propertyId === null || $propertyId === '' ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof TimeValue ) {
				return (int)substr( $value->getTime(), 1, 4 );
			}
		}
		return null;
	}

	private static function itemTitle( string $itemId ): ?Title {
		try {
			return WikibaseRepo::getEntityTitleStoreLookup( MediaWikiServices::getInstance() )
				->getTitleForId( new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			return null;
		}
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

}
