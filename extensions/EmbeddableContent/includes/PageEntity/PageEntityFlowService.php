<?php

declare( strict_types = 1 );

namespace EmbeddableContent\PageEntity;

/**
 * Generic validation for a page-entity record, driven by the kind descriptor's
 * field specs. Per-kind API modules/forms share this validator.
 *
 * @license GPL-2.0-or-later
 */
final class PageEntityFlowService {

	/**
	 * @param array<string,mixed> $record
	 * @param string[] $clearFields
	 * @return string|null error message, or null when valid
	 */
	public function validate(
		PageEntityKind $kind,
		array $record,
		bool $creating,
		array $clearFields = []
	): ?string {
		$fields = $kind->fields();
		$unknown = array_diff( array_keys( $record ), array_keys( $fields ) );
		if ( $unknown !== [] ) {
			return 'unknown field(s): ' . implode( ', ', $unknown ) . '.';
		}
		if ( isset( $fields['page'] ) && trim( (string)( $record['page'] ?? '' ) ) === '' ) {
			return 'page is required.';
		}
		if ( $creating ) {
			foreach ( $kind->requiredOnCreate() as $required ) {
				if ( $required === 'page' ) {
					continue;
				}
				if ( trim( (string)( $record[$required] ?? '' ) ) === '' ) {
					return "{$required} is required when creating this page entity.";
				}
			}
		}
		$description = trim( (string)( $record['description'] ?? '' ) );
		if ( mb_strlen( $description ) > 2000 ) {
			return 'description is longer than 2000 characters.';
		}
		foreach ( $record as $field => $value ) {
			$spec = $fields[$field] ?? null;
			if ( $spec === null ) {
				continue;
			}
			$value = is_scalar( $value ) ? trim( (string)$value ) : '';
			if ( $value === '' ) {
				continue;
			}
			$error = $this->validateValue( $field, $spec, $value );
			if ( $error !== null ) {
				return $error;
			}
		}
		$clearable = $kind->clearableFields();
		foreach ( $clearFields as $field ) {
			if ( !in_array( $field, $clearable, true ) ) {
				return "clear field \"{$field}\" is not clearable.";
			}
			if ( trim( (string)( $record[$field] ?? '' ) ) !== '' ) {
				return "clear field \"{$field}\" was also given a value; use one or the other.";
			}
		}
		return null;
	}

	/** @param array<string,mixed> $spec */
	private function validateValue( string $field, array $spec, string $value ): ?string {
		$type = (string)( $spec['type'] ?? 'string' );
		switch ( $type ) {
			case 'item':
				return preg_match( '/^Q[1-9]\d*$/i', $value ) === 1
					? null
					: "{$field} \"{$value}\" is not an item ID.";
			case 'items':
				foreach ( preg_split( '/[,;]/', $value ) ?: [] as $token ) {
					$id = trim( $token );
					if ( $id === '' ) {
						continue;
					}
					if ( preg_match( '/^Q[1-9]\d*$/i', $id ) !== 1 ) {
						return "{$field} must be a comma/semicolon-separated list of item IDs.";
					}
				}
				return null;
			case 'quantity':
				return preg_match( '/^\d+$/', $value ) === 1 && (int)$value >= 0
					? null
					: "{$field} \"{$value}\" is not a non-negative whole number.";
			case 'year':
				return preg_match( '/^\d{4}$/', $value ) === 1
					? null
					: "year \"{$value}\" is not a four-digit year.";
			case 'url':
				return preg_match( '#^https?://\S+$#i', $value ) === 1
					? null
					: "{$field} \"{$value}\" is not an http(s) URL.";
			case 'html':
				return stripos( substr( $value, 0, 16384 ), '<html' ) !== false
					? null
					: "{$field} is not a complete HTML document.";
			case 'description':
				return mb_strlen( $value ) > 2000
					? 'description is longer than 2000 characters.'
					: null;
			default:
				$limit = (int)( $spec['maxLength'] ?? 500 );
				return mb_strlen( $value ) > $limit
					? "{$field} is longer than {$limit} characters."
					: null;
		}
	}

}
