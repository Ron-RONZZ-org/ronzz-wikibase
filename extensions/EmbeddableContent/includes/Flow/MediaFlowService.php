<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Flow;

use EmbeddableContent\Media\MediaNamespace;
use EmbeddableContent\Spec\AnimationContent;

/**
 * Pure validation of an animation record (page + facts).
 *
 * Mirrors SourceFlowService/SpecialContentFlowService: the API module, the
 * web form and the MCP tool share one validation, so the accepted fields and
 * their formats cannot drift. Statement building lives in
 * AnimationItemWriter (MediaWiki runtime).
 *
 * @license GPL-2.0-or-later
 */
class MediaFlowService {

	/**
	 * @param array<string,mixed> $record accepted field => value
	 * @param bool $creating whether the page is new
	 * @param string[] $clearFields fields the caller asked to clear (update)
	 * @return string|null an error message, or null when valid
	 */
	public function validate(
		array $record,
		bool $creating,
		array $clearFields = [],
		?MediaNamespace $namespace = null
	): ?string {
		$unknown = array_diff( array_keys( $record ), MediaFieldMap::ALL_FIELDS );
		if ( $unknown !== [] ) {
			return 'unknown field(s): ' . implode( ', ', $unknown ) . '.';
		}
		$page = trim( (string)( $record['page'] ?? '' ) );
		if ( $page === '' ) {
			return 'page is required.';
		}
		if ( $creating ) {
			foreach ( MediaFieldMap::requiredOnCreate() as $required ) {
				if ( trim( (string)( $record[$required] ?? '' ) ) === '' ) {
					return "{$required} is required when creating an animation.";
				}
			}
		}
		$content = (string)( $record['content'] ?? '' );
		if ( ( $namespace === null || $namespace->contentKind() === MediaNamespace::CONTENT_HTML )
			&& trim( $content ) !== ''
			&& !AnimationContent::looksLikeHtml( $content )
		) {
			return 'content is not a complete HTML document (an SVG must be normalized first).';
		}
		if ( mb_strlen( trim( (string)( $record['description'] ?? '' ) ) ) > 2000 ) {
			return 'description is longer than 2000 characters.';
		}
		foreach ( [ 'author', 'licenseInfo' ] as $field ) {
			if ( mb_strlen( trim( (string)( $record[$field] ?? '' ) ) ) > 250 ) {
				return "{$field} is longer than 250 characters.";
			}
		}
		foreach ( MediaFieldMap::entityListFields() as $field ) {
			$ids = $this->splitItemIds( (string)( $record[$field] ?? '' ) );
			if ( $ids === null ) {
				return "{$field} must be a comma/semicolon-separated list of item IDs.";
			}
		}
		foreach ( MediaFieldMap::singleEntityFields() as $field ) {
			$value = trim( (string)( $record[$field] ?? '' ) );
			if ( $value !== '' && preg_match( '/^Q[1-9]\d*$/i', $value ) !== 1 ) {
				return "{$field} \"{$value}\" is not an item ID.";
			}
		}
		$year = trim( (string)( $record['year'] ?? '' ) );
		if ( $year !== '' && preg_match( '/^\d{4}$/', $year ) !== 1 ) {
			return "year \"{$year}\" is not a four-digit year.";
		}
		$url = trim( (string)( $record['sourceUrl'] ?? '' ) );
		if ( $url !== '' && preg_match( '#^https?://\S+$#i', $url ) !== 1 ) {
			return "sourceUrl \"{$url}\" is not an http(s) URL.";
		}
		foreach ( $clearFields as $field ) {
			if ( !in_array( $field, MediaFieldMap::CLEARABLE_FIELDS, true ) ) {
				return "clear field \"{$field}\" is not one of: "
					. implode( ', ', MediaFieldMap::CLEARABLE_FIELDS ) . '.';
			}
			if ( trim( (string)( $record[$field] ?? '' ) ) !== '' ) {
				return "clear field \"{$field}\" was also given a value; use one or the other.";
			}
		}
		return null;
	}

	/**
	 * @return string[]|null null when any element is not an item id
	 */
	public function splitItemIds( string $value ): ?array {
		$value = trim( $value );
		if ( $value === '' ) {
			return [];
		}
		$ids = [];
		foreach ( preg_split( '/[,;]/', $value ) ?: [] as $token ) {
			$id = trim( $token );
			if ( preg_match( '/^Q[1-9]\d*$/i', $id ) !== 1 ) {
				return null;
			}
			$ids[] = strtoupper( $id );
		}
		return array_values( array_unique( $ids ) );
	}

}
