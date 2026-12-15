<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Content;

use DataValues\StringValue;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\EntityLabelText;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Services\Lookup\EntityLookup;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Statement\Statement;

/**
 * The shared attribution assembly for content items.
 *
 * Quotations resolve their `attributed to` / `source` provenance into the
 * `-author, ''source''` wikitext line here (one helper shared by the
 * `{{#content:}}` parser function and the embed preview renderer). A legal
 * provision uses the same join for its `article + parent law` context:
 * `-Article 4, ''[[Special:Law/<law_key>/<ref>|General Data Protection
 * Regulation (GDPR)]]''`.
 *
 * @license GPL-2.0-or-later
 */
final class Attribution {

	/**
	 * The quotation attribution wikitext line (`-author, ''source''`), or ''
	 * when the item carries neither provenance statement.
	 */
	public static function quotationWikitext(
		Item $item,
		EmbeddableContentConfig $config,
		EntityLookup $lookup
	): string {
		$provenance = $config->provenancePropertyIds();
		$authors = ProvenanceWikitext::authorLabels(
			$item,
			$provenance['attributedTo'] ?? null,
			$lookup
		);
		$sources = ProvenanceWikitext::sourceWikitexts(
			$item,
			$provenance['source'] ?? null,
			$lookup
		);
		return ContentWikitext::quotationAttribution( $authors, $sources );
	}

	/**
	 * The entity ids a quotation attribution depends on (parser-cache
	 * dependencies).
	 *
	 * @return string[]
	 */
	public static function quotationDependencyIds( Item $item, EmbeddableContentConfig $config ): array {
		$provenance = $config->provenancePropertyIds();
		$ids = array_merge(
			ProvenanceWikitext::entityIds( $item, $provenance['attributedTo'] ?? null ),
			ProvenanceWikitext::entityIds( $item, $provenance['source'] ?? null )
		);
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Resolve a legal provision's article + parent-law attribution.
	 *
	 * @param callable(string, mixed...):string $message localized message resolver
	 * @return array{article:string,law:string,lawKey:?string,reference:string,parentId:?string}
	 */
	public static function law(
		Item $item,
		EmbeddableContentConfig $config,
		EntityLookup $lookup,
		callable $message
	): array {
		$properties = $config->sourcePropertyIds();
		$reference = self::stringProperty( $item, $properties['referenceCode'] ?? null );
		$parent = self::partOfItem( $item, $properties['partOf'] ?? null, $lookup );
		$lawLabel = '';
		$lawKey = null;
		$parentId = null;
		if ( $parent !== null ) {
			$parentId = $parent->getId()?->getSerialization();
			$lawLabel = trim( (string)( EntityLabelText::of( $parent ) ?? '' ) );
			$lawKey = self::stringProperty( $parent, $properties['legalIdentifier'] ?? null );
			if ( $lawKey === '' ) {
				$lawKey = self::stringProperty( $parent, $properties['legislationNumber'] ?? null );
			}
			if ( $lawKey === '' ) {
				$lawKey = null;
			}
		}
		return [
			'article' => self::articleLabel( $reference, $message ),
			'law' => $lawLabel,
			'lawKey' => $lawKey,
			'reference' => $reference,
			'parentId' => $parentId,
		];
	}

	/**
	 * The `-Article N, ''[[Special:Law/...|Law label]]''` wikitext line.
	 *
	 * @param array{article:string,law:string,lawKey:?string,reference:string,parentId:?string} $law
	 */
	public static function lawWikitext( array $law ): string {
		$article = trim( (string)( $law['article'] ?? '' ) );
		$lawLabel = trim( (string)( $law['law'] ?? '' ) );
		$sources = [];
		if ( $lawLabel !== '' ) {
			$target = self::lawTarget( $law );
			$sources[] = $target !== null
				? "''[[" . $target . '|' . $lawLabel . "]]''"
				: "''" . $lawLabel . "''";
		}
		return ContentWikitext::quotationAttribution(
			$article !== '' ? [ $article ] : [],
			$sources
		);
	}

	/**
	 * The Special:Law subpage (`<law_key>[/<normalized reference>]`), or null
	 * when the provision has no parent law key.
	 *
	 * @param array{article:string,law:string,lawKey:?string,reference:string,parentId:?string} $law
	 */
	public static function lawSubpage( array $law ): ?string {
		$lawKey = trim( (string)( $law['lawKey'] ?? '' ) );
		if ( $lawKey === '' ) {
			return null;
		}
		$reference = trim( (string)( $law['reference'] ?? '' ) );
		if ( $reference === '' ) {
			return $lawKey;
		}
		$normalized = self::normalizeReference( $reference );
		return $normalized !== '' ? $lawKey . '/' . $normalized : $lawKey;
	}

	/**
	 * The internal wikitext link target for a provision, or null.
	 *
	 * @param array{article:string,law:string,lawKey:?string,reference:string,parentId:?string} $law
	 */
	public static function lawTarget( array $law ): ?string {
		$subpage = self::lawSubpage( $law );
		return $subpage !== null ? 'Special:Law/' . $subpage : null;
	}

	/**
	 * The human article label for a reference code ("Article 4", "Preamble",
	 * "Annex III"). A reference code that already starts with "Article" /
	 * "Art." is kept verbatim (the manual AddSource form accepts that form).
	 *
	 * @param callable(string, mixed...):string $message
	 */
	private static function articleLabel( string $reference, callable $message ): string {
		$reference = trim( $reference );
		if ( $reference === '' ) {
			return '';
		}
		if ( preg_match( '/^(Article|Art\.)\b/iu', $reference ) === 1 ) {
			return $reference;
		}
		if ( strcasecmp( $reference, 'preamble' ) === 0 ) {
			return (string)$message( 'embeddablecontent-law-preamble' );
		}
		if ( preg_match( '/^annex\s*(.*)$/iu', $reference, $matches ) === 1 ) {
			return (string)$message( 'embeddablecontent-law-annex-label', $matches[1] );
		}
		return (string)$message( 'embeddablecontent-law-article-label', $reference );
	}

	/** normalizes a reference code to the Special:Law path segment. */
	private static function normalizeReference( string $reference ): string {
		$stripped = preg_replace( '/^\s*(?:Article|Art\.)\s*/iu', '', $reference ) ?? $reference;
		return preg_replace( '/[\s_]+/u', '', trim( $stripped ) ) ?? trim( $stripped );
	}

	/** The first non-deprecated string claim of a property, or ''. */
	private static function stringProperty( Item $item, ?string $propertyId ): string {
		if ( $propertyId === null || $propertyId === '' ) {
			return '';
		}
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			if ( $statement->getRank() === Statement::RANK_DEPRECATED ) {
				continue;
			}
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof StringValue ) {
				$text = trim( $value->getValue() );
				if ( $text !== '' ) {
					return $text;
				}
			}
		}
		return '';
	}

	/** The first existing item target of a property, or null. */
	private static function partOfItem( Item $item, ?string $propertyId, EntityLookup $lookup ): ?Item {
		if ( $propertyId === null || $propertyId === '' ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( PropertyIdFactory::create( $propertyId ) ) as $statement ) {
			if ( $statement->getRank() === Statement::RANK_DEPRECATED ) {
				continue;
			}
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak ) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( !$value instanceof EntityIdValue ) {
				continue;
			}
			$targetId = $value->getEntityId();
			if ( !$targetId instanceof ItemId ) {
				continue;
			}
			try {
				$target = $lookup->getEntity( $targetId );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( $target instanceof Item ) {
				return $target;
			}
		}
		return null;
	}

}
