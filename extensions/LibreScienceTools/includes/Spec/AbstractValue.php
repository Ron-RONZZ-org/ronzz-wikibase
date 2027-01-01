<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use LibreScienceTools\Content\PayloadCodec;
use LibreScienceTools\PropertyIdFactory;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Services\Statement\GuidGenerator;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\DataModel\Snak\SnakList;
use Wikibase\DataModel\Statement\Statement;

/**
 * The source-abstract vocabulary: one monolingual-text statement per language
 * on the `abstract` property, with an optional `content source` qualifier
 * recording the PROVENANCE an abstract came from (a known provider key, a
 * URL, or a short free text — see Spec\ContentProvenance).
 *
 * A record's `abstract` value is a list of `{language, text, provenance}` rows (the
 * update contract: a listed language is replaced — a blank text clears it —
 * and an unlisted language is kept). A flat string is shorthand for one row
 * in the source language: the primary `language` field when it is a single
 * BCP-47 code, else the labelLanguage (default `en`). Text is stored
 * escape-at-rest (PayloadCodec: monolingual-text values reject vertical
 * whitespace) and decoded when read back.
 *
 * Pure PHP (data-model only), shared by the flow service, the AddSource /
 * UpdateSource forms, the `{{#source-abstract:}}` renderer and the backfill
 * script so the validation can never drift.
 *
 * @license GPL-2.0-or-later
 */
final class AbstractValue {

	/** A BCP-47-ish language code. */
	private const LANGUAGE_PATTERN = '/^[a-z]{2,8}(?:-[a-z0-9]{2,8})*$/i';

	/**
	 * Normalize a submitted abstract value into rows.
	 *
	 * @param mixed $raw a flat string (shorthand), a JSON array string, or a
	 *   list of rows (the HTMLForm cloner submits an array)
	 * @param string $defaultLanguage the language a flat string is stored under
	 * @return array<int,array{language:string,text:string,provenance:string}>|string
	 *   rows (raw text, not yet escaped), or an error string
	 */
	public static function normalize( $raw, string $defaultLanguage ) {
		if ( $raw === null ) {
			return [];
		}
		if ( is_string( $raw ) ) {
			$value = trim( $raw );
			if ( $value === '' ) {
				return [];
			}
			// The API forwards typed values as JSON strings; decode a list
			// of rows when that is what arrived, else treat the string as
			// the shorthand abstract text.
			if ( $value[0] === '[' ) {
				$decoded = json_decode( $value, true );
				if ( is_array( $decoded ) && self::looksLikeRows( $decoded ) ) {
					$raw = $decoded;
				} else {
					return [ [
						'language' => $defaultLanguage,
						'text' => $value,
						'provenance' => '',
					] ];
				}
			} else {
				return [ [
					'language' => $defaultLanguage,
					'text' => $value,
					'provenance' => '',
				] ];
			}
		}
		if ( !is_array( $raw ) ) {
			return 'abstract must be a string or a list of {language, text} rows.';
		}
		$out = [];
		$seen = [];
		foreach ( $raw as $row ) {
			if ( !is_array( $row ) ) {
				return 'abstract must be a string or a list of {language, text} rows.';
			}
			$language = trim( (string)( $row['language'] ?? '' ) );
			$text = trim( (string)( $row['text'] ?? '' ) );
			if ( $language === '' && $text === '' ) {
				continue; // an untouched cloner row
			}
			if ( $language === '' ) {
				return 'an abstract row has text but no language.';
			}
			if ( preg_match( self::LANGUAGE_PATTERN, $language ) !== 1 ) {
				return "abstract language \"{$language}\" is not a valid language code.";
			}
			$key = strtolower( $language );
			if ( isset( $seen[$key] ) ) {
				return "duplicate abstract language \"{$language}\".";
			}
			$seen[$key] = true;
			// The provenance: the HTMLForm cloner submits provenanceKind /
			// provenanceDetail per row; API callers pass the composed
			// `provenance` value directly.
			if ( array_key_exists( 'provenanceKind', $row ) || array_key_exists( 'provenanceDetail', $row ) ) {
				[ $provenance, $provError ] = ContentProvenance::compose(
					(string)( $row['provenanceKind'] ?? '' ),
					(string)( $row['provenanceDetail'] ?? '' )
				);
				if ( $provError !== null ) {
					return "abstract provenance: {$provError}";
				}
			} else {
				$provenance = trim( (string)( $row['provenance'] ?? '' ) );
				if ( !ContentProvenance::isValid( $provenance ) ) {
					return "abstract provenance \"{$provenance}\" is not valid.";
				}
			}
			$out[] = [
				'language' => $language,
				'text' => $text,
				'provenance' => $provenance,
			];
		}
		return $out;
	}

	/**
	 * The language a shorthand abstract string is stored under: the record's
	 * primary `language` field when it is a single BCP-47 code (never the
	 * "Other" sentinel), else the labelLanguage, else `en`.
	 *
	 * @param array<string,mixed> $record
	 */
	public static function defaultLanguage( array $record ): string {
		$language = trim( (string)( $record['language'] ?? '' ) );
		// "Other" is the free-text sentinel of the source `language` field,
		// not a language code (and it matches the BCP-47 shape).
		if ( $language !== '' && strcasecmp( $language, 'Other' ) !== 0
			&& preg_match( self::LANGUAGE_PATTERN, $language ) === 1
		) {
			return $language;
		}
		$label = trim( (string)( $record['labelLanguage'] ?? '' ) );
		if ( $label !== '' && preg_match( self::LANGUAGE_PATTERN, $label ) === 1 ) {
			return $label;
		}
		return 'en';
	}

	/**
	 * The abstract rows stored on an item, in statement order, text decoded.
	 *
	 * @return array<int,array{language:string,text:string,provenance:string}>
	 */
	public static function rowsFromItem(
		Item $item,
		string $propertyId,
		?string $sourcePropertyId = null
	): array {
		return self::rowsFromStatements( $item->getStatements(), $propertyId, $sourcePropertyId );
	}

	/**
	 * @param iterable<Statement> $statements
	 * @return array<int,array{language:string,text:string,provenance:string}>
	 */
	public static function rowsFromStatements(
		iterable $statements,
		string $propertyId,
		?string $sourcePropertyId = null
	): array {
		$abstractId = PropertyIdFactory::create( $propertyId );
		$rows = [];
		foreach ( $statements as $statement ) {
			if ( !$statement instanceof Statement ) {
				continue;
			}
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $abstractId->getSerialization()
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( !$value instanceof MonolingualTextValue ) {
				continue;
			}
			$provenance = '';
			if ( $sourcePropertyId !== null ) {
				$sourceId = PropertyIdFactory::create( $sourcePropertyId )->getSerialization();
				foreach ( $statement->getQualifiers() as $qualifier ) {
					if ( !$qualifier instanceof PropertyValueSnak ) {
						continue;
					}
					if ( $qualifier->getPropertyId()->getSerialization() !== $sourceId ) {
						continue;
					}
					$qualifierValue = $qualifier->getDataValue();
					if ( $qualifierValue instanceof StringValue ) {
						$provenance = (string)$qualifierValue->getValue();
					}
				}
			}
			$rows[] = [
				'language' => (string)$value->getLanguageCode(),
				'text' => PayloadCodec::decode( (string)$value->getText() ),
				'provenance' => $provenance,
			];
		}
		return $rows;
	}

	/**
	 * Append statements for the non-empty rows (replace-by-language callers
	 * remove the target languages first).
	 *
	 * @param array<int,array{language:string,text:string,provenance?:string}> $rows
	 * @param GuidGenerator|null $guidGenerator when given (and the item has an
	 *   id), statements carry a freshly generated GUID
	 */
	public static function addStatements(
		Item $item,
		array $rows,
		string $propertyId,
		?string $sourcePropertyId = null,
		?GuidGenerator $guidGenerator = null
	): void {
		$property = PropertyIdFactory::create( $propertyId );
		$sourceProperty = $sourcePropertyId !== null ? PropertyIdFactory::create( $sourcePropertyId ) : null;
		foreach ( $rows as $row ) {
			$language = trim( (string)( $row['language'] ?? '' ) );
			$text = trim( (string)( $row['text'] ?? '' ) );
			if ( $language === '' || $text === '' ) {
				continue;
			}
			$statement = new Statement(
				new PropertyValueSnak(
					$property,
					new MonolingualTextValue( $language, PayloadCodec::escape( $text ) )
				),
				null,
				null,
				$guidGenerator !== null && $item->getId() !== null
					? $guidGenerator->newGuid( $item->getId() )
					: null
			);
			$provenance = trim( (string)( $row['provenance'] ?? '' ) );
			if ( $provenance !== '' && $sourceProperty !== null ) {
				$statement->setQualifiers( new SnakList( [
					new PropertyValueSnak( $sourceProperty, new StringValue( $provenance ) ),
				] ) );
			}
			$item->getStatements()->addStatement( $statement );
		}
	}

	/**
	 * The languages an item currently carries abstract statements for.
	 *
	 * @return string[] lower-cased language codes
	 */
	public static function languagesFor( array $rows ): array {
		return array_map( static fn ( array $row ): string => strtolower( $row['language'] ), $rows );
	}

	/**
	 * Whether a decoded JSON value is a list of abstract rows (as opposed to
	 * plain abstract text that happens to start with `[`).
	 *
	 * @param array<mixed> $decoded
	 */
	private static function looksLikeRows( array $decoded ): bool {
		if ( $decoded === [] ) {
			return true;
		}
		foreach ( $decoded as $row ) {
			if ( !is_array( $row ) || !array_key_exists( 'language', $row ) ) {
				return false;
			}
		}
		return true;
	}
}
