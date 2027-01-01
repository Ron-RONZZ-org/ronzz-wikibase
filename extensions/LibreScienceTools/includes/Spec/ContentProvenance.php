<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * The content-provenance rule — ONE implementation shared by the source
 * abstract's `content source` qualifier (the item statement) and the
 * page-prose attribution lines (summary, keywords, intro, lyrics, plot,
 * biography).
 *
 * A provenance value is ONE of:
 *  - a known provider key: `openalex`, `crossref`, `wikipedia`
 *    (the legacy `site` key stays recognised on read);
 *  - an http(s) URL — the page an editor took the text from;
 *  - a short single-line free text ("other").
 * The empty string means no provenance.
 *
 * Forms collect a KIND (`openalex`/`crossref`/`wikipedia`/`url`/`other`,
 * blank = none) plus a DETAIL (the URL, or the free text). compose()
 * validates and turns the pair into the stored value; split() reverses it
 * for prefilling.
 *
 * Pure PHP — no MediaWiki runtime.
 *
 * @license GPL-2.0-or-later
 */
final class ContentProvenance {

	public const KIND_NONE = '';
	public const KIND_URL = 'url';
	public const KIND_OTHER = 'other';

	/** Provider keys whose attribution message exists (the fetch layer's). */
	public const KNOWN = [ 'openalex', 'crossref', 'wikipedia' ];

	/** Legacy provider keys accepted on read (older fetched records). */
	public const LEGACY_KNOWN = [ 'site' ];

	/** Free-text provenance cap (one line). */
	public const TEXT_MAX = 200;

	/** URL provenance cap. */
	public const URL_MAX = 500;

	/** @return string[] all recognised provider keys */
	public static function knownKeys(): array {
		return array_merge( self::KNOWN, self::LEGACY_KNOWN );
	}

	/**
	 * Compose a form's kind + detail into a stored provenance value.
	 *
	 * @return array{0:string,1:?string} [value, error]
	 */
	public static function compose( string $kind, string $detail ): array {
		$kind = strtolower( trim( $kind ) );
		$detail = trim( $detail );
		if ( $kind === '' ) {
			if ( $detail !== '' ) {
				return [ '', 'choose a provenance kind for the detail text.' ];
			}
			return [ '', null ];
		}
		if ( in_array( $kind, self::KNOWN, true ) ) {
			if ( $detail !== '' ) {
				return [ '', "provenance detail is only used with the url or other kind (got \"{$kind}\")." ];
			}
			return [ $kind, null ];
		}
		if ( $kind === self::KIND_URL ) {
			if ( !self::isValidUrl( $detail ) ) {
				return [ '', 'provenance URL must be a valid http(s) URL.' ];
			}
			return [ $detail, null ];
		}
		if ( $kind === self::KIND_OTHER ) {
			if ( self::isValidUrl( $detail ) ) {
				return [ '', 'use the url kind for a URL provenance.' ];
			}
			if ( !self::isValidText( $detail ) ) {
				return [ '', 'provenance text must be one non-empty line of at most '
					. self::TEXT_MAX . ' characters.' ];
			}
			return [ $detail, null ];
		}
		return [ '', "unknown provenance kind \"{$kind}\"." ];
	}

	/**
	 * Split a stored provenance value back into the form's kind + detail.
	 *
	 * @return array{kind:string, detail:string}
	 */
	public static function split( string $value ): array {
		$value = trim( $value );
		if ( $value === '' ) {
			return [ 'kind' => '', 'detail' => '' ];
		}
		if ( in_array( strtolower( $value ), self::knownKeys(), true ) ) {
			return [ 'kind' => strtolower( $value ), 'detail' => '' ];
		}
		if ( self::isValidUrl( $value ) ) {
			return [ 'kind' => self::KIND_URL, 'detail' => $value ];
		}
		return [ 'kind' => self::KIND_OTHER, 'detail' => $value ];
	}

	/** Whether a stored provenance value is valid (blank allowed). */
	public static function isValid( string $value ): bool {
		$value = trim( $value );
		if ( $value === '' ) {
			return true;
		}
		if ( in_array( strtolower( $value ), self::knownKeys(), true ) ) {
			return true;
		}
		return self::isValidUrl( $value ) || self::isValidText( $value );
	}

	/**
	 * Describe a stored provenance value for rendering.
	 *
	 * @return array{type:string, value:string}|null type = known|url|text
	 */
	public static function describe( string $value ): ?array {
		$value = trim( $value );
		if ( $value === '' ) {
			return null;
		}
		if ( in_array( strtolower( $value ), self::knownKeys(), true ) ) {
			return [ 'type' => 'known', 'value' => strtolower( $value ) ];
		}
		if ( self::isValidUrl( $value ) ) {
			return [ 'type' => 'url', 'value' => $value ];
		}
		return [ 'type' => 'text', 'value' => $value ];
	}

	/**
	 * Whether a string is an http(s) URL (syntax only — provenance is a
	 * label and is never fetched).
	 */
	public static function isValidUrl( string $value ): bool {
		if ( $value === '' || strlen( $value ) > self::URL_MAX ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x20\x7F]/', $value ) === 1 ) {
			return false;
		}
		if ( preg_match( '#^https?://#i', $value ) !== 1 ) {
			return false;
		}
		return filter_var( $value, FILTER_VALIDATE_URL ) !== false
			&& (string)parse_url( $value, PHP_URL_HOST ) !== '';
	}

	/** Whether a string is a valid single-line free-text provenance. */
	public static function isValidText( string $value ): bool {
		if ( $value === '' ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $value ) === 1 ) {
			return false;
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
		return $length <= self::TEXT_MAX;
	}

	/**
	 * Apply submitted `<key>ProvenanceKind` / `<key>ProvenanceDetail` form
	 * fields onto record['contentSources'][key]. Content keys without those
	 * form fields (API callers, flows that do not render them) leave the
	 * existing contentSources value untouched; a blank kind sets no
	 * provenance (removes the attribution line).
	 *
	 * @param array<string,mixed> $record
	 * @param string[] $keys content field keys
	 * @return string|null error message, or null on success
	 */
	public static function applyFormFields( array &$record, array $keys ): ?string {
		foreach ( $keys as $key ) {
			$kindKey = $key . 'ProvenanceKind';
			$detailKey = $key . 'ProvenanceDetail';
			if ( !array_key_exists( $kindKey, $record ) && !array_key_exists( $detailKey, $record ) ) {
				continue;
			}
			[ $value, $error ] = self::compose(
				(string)( $record[$kindKey] ?? '' ),
				(string)( $record[$detailKey] ?? '' )
			);
			if ( $error !== null ) {
				return "{$key} provenance: {$error}";
			}
			unset( $record[$kindKey], $record[$detailKey] );
			if ( $value === '' ) {
				unset( $record['contentSources'][$key] );
			} else {
				$record['contentSources'][$key] = $value;
			}
		}
		return null;
	}
}
