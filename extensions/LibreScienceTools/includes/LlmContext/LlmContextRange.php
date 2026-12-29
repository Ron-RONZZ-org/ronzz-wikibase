<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

use LibreScienceTools\Spec\SourceTextSuffix;

/**
 * The optional page or section range of a Source LLM context request,
 * normalized to the same shape `Spec\SourceTextSuffix` produces for the
 * `Special:SourceText/raw/.../page/N-M` routes.
 *
 * Pure PHP (no MediaWiki runtime), unit-testable.
 *
 * @license GPL-2.0-or-later
 */
final class LlmContextRange {

	private function __construct(
		public readonly ?string $kind,
		public readonly ?int $from,
		public readonly ?int $to,
		public readonly ?string $error,
		public readonly ?string $failedKind
	) {
	}

	/** No range: the whole document (or its outline when large). */
	public static function none(): self {
		return new self( null, null, null, null, null );
	}

	/**
	 * Wrap the range fields of a `SourceTextSuffix::parse()` result.
	 *
	 * @param array{kind:?string,from:?int,to:?int,error:?string,failedKind:?string} $parsed
	 */
	public static function fromParsed( array $parsed ): self {
		return new self(
			$parsed['kind'] ?? null,
			$parsed['from'] ?? null,
			$parsed['to'] ?? null,
			$parsed['error'] ?? null,
			$parsed['failedKind'] ?? null
		);
	}

	/**
	 * Parse the API's `pagefrom` / `pageto` / `sectionfrom` / `sectionto`
	 * string parameters into the normalized range. Non-numeric bounds are the
	 * `number` error (failedKind names the range kind), a page and a section
	 * bound together are the `both` error — the same reasons the URL suffix
	 * parser reports.
	 */
	public static function fromParams(
		?string $pageFrom,
		?string $pageTo,
		?string $sectionFrom,
		?string $sectionTo
	): self {
		$pageFrom = self::clean( $pageFrom );
		$pageTo = self::clean( $pageTo );
		$sectionFrom = self::clean( $sectionFrom );
		$sectionTo = self::clean( $sectionTo );

		$pageGiven = $pageFrom !== null || $pageTo !== null;
		$sectionGiven = $sectionFrom !== null || $sectionTo !== null;
		if ( $pageGiven && $sectionGiven ) {
			return new self( null, null, null, 'both', null );
		}
		if ( $pageGiven ) {
			if ( $pageFrom === null || !self::isUnsignedInt( $pageFrom )
				|| ( $pageTo !== null && !self::isUnsignedInt( $pageTo ) )
			) {
				return new self( null, null, null, 'number', 'page' );
			}
			$from = (int)$pageFrom;
			return new self(
				'page',
				$from,
				$pageTo !== null ? (int)$pageTo : $from,
				null,
				null
			);
		}
		if ( $sectionGiven ) {
			if ( $sectionFrom === null || !self::isUnsignedInt( $sectionFrom )
				|| ( $sectionTo !== null && !self::isUnsignedInt( $sectionTo ) )
			) {
				return new self( null, null, null, 'number', 'section' );
			}
			$from = (int)$sectionFrom;
			return new self(
				'section',
				$from,
				$sectionTo !== null ? (int)$sectionTo : $from,
				null,
				null
			);
		}
		return self::none();
	}

	/** Parse a URL-style range suffix (the `Special:SourceText/raw` routes). */
	public static function fromSuffixParam( string $suffix ): self {
		return self::fromParsed( SourceTextSuffix::parse( $suffix ) );
	}

	/** @return array{kind:?string,from:?int,to:?int,error:?string,failedKind:?string} */
	public function toParsedArray(): array {
		return [
			'kind' => $this->kind,
			'from' => $this->from,
			'to' => $this->to,
			'error' => $this->error,
			'failedKind' => $this->failedKind,
		];
	}

	/** True when no range or range error was supplied. */
	public function isNone(): bool {
		return $this->kind === null && $this->error === null;
	}

	private static function clean( ?string $value ): ?string {
		if ( $value === null ) {
			return null;
		}
		$trimmed = trim( $value );
		return $trimmed === '' ? null : $trimmed;
	}

	private static function isUnsignedInt( string $value ): bool {
		return preg_match( '/^\d+$/', $value ) === 1;
	}
}
