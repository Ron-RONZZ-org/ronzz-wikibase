<?php

declare( strict_types = 1 );

namespace LibreScienceTools\LlmContext;

use LibreScienceTools\Spec\NestedRefExpansion;

/**
 * The page-wikitext transform shared by the `action=raw&templates=expand`
 * hook and the `action=llmcontext` API: recursively preprocess `<ref>` bodies
 * (so `{{#cite:Q…}}` references expand), then prepend the Source APA
 * citation on `Source:` pages.
 *
 * The caller owns the Parser and its options (the hook receives text core's
 * RawAction already preprocessed; the API preprocesses the revision text
 * first), so this transform is identical on both paths.
 *
 * Pure PHP apart from the injected callables (unit-testable).
 *
 * @license GPL-2.0-or-later
 */
final class PageExpansion {

	/**
	 * @param callable(string):string $preprocess preprocess one `<ref>` body
	 * @param callable(string):void $logWarning warn about a failed ref expansion
	 */
	public static function expandNestedRefs(
		string $text,
		callable $preprocess,
		callable $logWarning
	): string {
		if ( stripos( $text, '<ref' ) === false ) {
			return $text;
		}
		return NestedRefExpansion::expand(
			$text,
			static function ( string $inner ) use ( $preprocess, $logWarning ): string {
				if ( trim( $inner ) === '' ) {
					return $inner;
				}
				try {
					return $preprocess( $inner );
				} catch ( \Throwable $e ) {
					$logWarning( $e->getMessage() );
					return $inner;
				}
			}
		);
	}

	/**
	 * Complete an already-preprocessed `action=raw&templates=expand` page
	 * body: expand nested refs and prepend the Source citation on Source:
	 * pages.
	 *
	 * @param callable(string):string $preprocess preprocess one `<ref>` body
	 * @param callable(string):void $logWarning warn about a failed ref expansion
	 */
	public static function complete(
		string $text,
		bool $isSourcePage,
		?string $citation,
		callable $preprocess,
		callable $logWarning
	): string {
		$text = self::expandNestedRefs( $text, $preprocess, $logWarning );
		if ( $isSourcePage && $citation !== null && trim( $citation ) !== '' ) {
			$text = trim( $citation ) . "\n\n" . $text;
		}
		return $text;
	}
}
