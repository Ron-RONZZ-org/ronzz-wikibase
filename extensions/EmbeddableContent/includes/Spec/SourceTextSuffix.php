<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Parse a Special:SourceText subpage parameter into the file title and an
 * optional range suffix: `/page/N`, `/page/N-M`, `/section/N`,
 * `/section/N-M`. One range per URL: a page suffix and a section suffix in
 * the same parameter is the `both` error.
 *
 * Pure PHP — unit-tested by tests/Unit/Spec/SourceTextSuffixTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class SourceTextSuffix {

	/** Suffix kinds in the order they are stripped (both from the end). */
	private const RANGE_REGEX = '#^(.*)/(page|section)/(\d+)(?:-(\d+))?$#';

	/** Any `/page/…` or `/section/…` tail that did not match a numeric range. */
	private const BAD_TAIL_REGEX = '#^(.*)/(page|section)/([^/]*)$#';

	/**
	 * @return array{
	 *   file:string,
	 *   kind:?string,
	 *   from:?int,
	 *   to:?int,
	 *   error:?string,
	 *   failedKind:?string
	 * }
	 * error: null | 'both' | 'number' (bad or duplicate suffix, see failedKind)
	 */
	public static function parse( string $param ): array {
		$rest = trim( $param );
		$found = [];
		while ( true ) {
			if ( preg_match( self::RANGE_REGEX, $rest, $m ) === 1 ) {
				$from = (int)$m[3];
				$to = isset( $m[4] ) && $m[4] !== '' ? (int)$m[4] : $from;
				$found[] = [ 'kind' => (string)$m[2], 'from' => $from, 'to' => $to ];
				$rest = (string)$m[1];
				if ( count( $found ) >= 2 ) {
					break;
				}
				continue;
			}
			if ( preg_match( self::BAD_TAIL_REGEX, $rest, $m ) === 1 ) {
				return [
					'file' => (string)$m[1],
					'kind' => null,
					'from' => null,
					'to' => null,
					'error' => 'number',
					'failedKind' => (string)$m[2],
				];
			}
			break;
		}
		if ( count( $found ) > 1 ) {
			$kinds = array_unique( array_column( $found, 'kind' ) );
			if ( count( $kinds ) > 1 ) {
				return [
					'file' => $rest,
					'kind' => null,
					'from' => null,
					'to' => null,
					'error' => 'both',
					'failedKind' => null,
				];
			}
			return [
				'file' => $rest,
				'kind' => null,
				'from' => null,
				'to' => null,
				'error' => 'number',
				'failedKind' => (string)$kinds[0],
			];
		}
		if ( $found === [] ) {
			return [
				'file' => $rest,
				'kind' => null,
				'from' => null,
				'to' => null,
				'error' => null,
				'failedKind' => null,
			];
		}
		return [
			'file' => $rest,
			'kind' => $found[0]['kind'],
			'from' => $found[0]['from'],
			'to' => $found[0]['to'],
			'error' => null,
			'failedKind' => null,
		];
	}
}
