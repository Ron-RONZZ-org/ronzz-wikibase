<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Pure resolver for the dual-track math renderer preference.
 *
 * Logged-in readers persist the choice in the MediaWiki user option
 * `wb-math-renderer`; anonymous readers use a first-party cookie (only
 * written after the preference-cookie consent is granted). The default for
 * anonymous and new users is KaTeX. The `wbmath` query parameter is a
 * temporary, consent-free way for an anonymous reader to switch the renderer
 * for one page only (never persisted).
 *
 * @license GPL-2.0-or-later
 */
final class MathRendererPreference {

	public const KATEX = 'katex';
	public const MATHJAX = 'mathjax';

	public const DEFAULT_RENDERER = self::KATEX;

	/** MediaWiki user option / client cookie / query parameter names. */
	public const USER_OPTION = 'wb-math-renderer';
	public const COOKIE_NAME = 'wb-math-renderer';
	public const QUERY_PARAM = 'wbmath';

	/** Preference-cookie lifetime: 180 days (CNIL ~6 months). */
	public const COOKIE_TTL = 15552000;

	/**
	 * @param mixed $value
	 */
	public static function isValid( $value ): bool {
		return $value === self::KATEX || $value === self::MATHJAX;
	}

	/**
	 * Resolve the effective renderer for this request.
	 *
	 * @param string $userOption the `wb-math-renderer` user option value
	 * @param string|null $cookie the anonymous preference cookie value
	 * @param string|null $query the `wbmath` query parameter value
	 * @param bool $isNamed whether the reader is a registered user
	 * @return string `katex` or `mathjax`
	 */
	public static function resolve(
		string $userOption,
		?string $cookie,
		?string $query,
		bool $isNamed
	): string {
		if ( $isNamed ) {
			$value = strtolower( trim( $userOption ) );
			return self::isValid( $value ) ? $value : self::DEFAULT_RENDERER;
		}

		$queryValue = $query !== null ? strtolower( trim( $query ) ) : '';
		if ( self::isValid( $queryValue ) ) {
			return $queryValue;
		}
		$cookieValue = $cookie !== null ? strtolower( trim( $cookie ) ) : '';
		if ( self::isValid( $cookieValue ) ) {
			return $cookieValue;
		}
		return self::DEFAULT_RENDERER;
	}
}
