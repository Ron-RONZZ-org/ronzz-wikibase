<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

/**
 * The Content-Security-Policy of the animation document.
 *
 * The sandbox attribute is the actual isolation boundary (opaque origin: no
 * cookies, no parent DOM, no credentials). The CSP's job is the remaining
 * half — no network egress and no form submission, so an animation cannot
 * exfiltrate what a reader types into it or phish with a fake login form.
 *
 * Two deliberate choices:
 *  - `'unsafe-eval'` is allowed. The animation author already controls the
 *    entire document, so eval is not a privilege boundary here; blocking it
 *    would only break ordinary libraries and the legacy DoITPoMS code.
 *  - No `'self'`. Inside a sandboxed frame the document origin is opaque, so
 *    `'self'` does not reliably match the wiki. Origins are listed explicitly.
 *
 * No MediaWiki runtime dependencies — unit-tested by
 * tests/Unit/AnimationCspTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationCsp {

	/**
	 * @param string[] $scriptSources extra origins (CDN allowlist); the wiki
	 *  origin is passed by the caller and always applies
	 * @param string[] $styleSources extra origins
	 * @param string[] $frameAncestors origins allowed to frame the document
	 */
	public static function build( array $scriptSources, array $styleSources, array $frameAncestors ): string {
		return implode( '; ', [
			"default-src 'none'",
			"base-uri 'none'",
			"form-action 'none'",
			"connect-src 'none'",
			'img-src data:',
			'font-src data:',
			'media-src data:',
			'script-src ' . self::join( [ "'unsafe-inline'", "'unsafe-eval'" ], $scriptSources ),
			'style-src ' . self::join( [ "'unsafe-inline'" ], $styleSources ),
			'frame-ancestors ' . self::join( [], $frameAncestors ),
		] );
	}

	/**
	 * The policy for the wiki's own config values: `Server` plus the two
	 * allowlists. Shared by Special:AnimationFrame (response header) and the
	 * edit-page preview (meta tag), so the two can never drift.
	 *
	 * @param string[] $scriptSources
	 * @param string[] $styleSources
	 */
	public static function forConfigValues(
		string $server,
		array $scriptSources,
		array $styleSources
	): string {
		$wikiOrigin = self::sanitizeOrigin( $server );
		$own = $wikiOrigin === null ? [] : [ $wikiOrigin ];
		return self::build(
			array_merge( $own, $scriptSources ),
			array_merge( $own, $styleSources ),
			$own
		);
	}

	/**
	 * Normalise a configured origin to scheme://host[:port]. Anything carrying
	 * a path, query, fragment, credentials or a non-HTTP scheme is rejected
	 * rather than silently mangled — a typo must not widen the policy.
	 */
	public static function sanitizeOrigin( string $origin ): ?string {
		$origin = trim( $origin );
		if ( $origin === '' ) {
			return null;
		}
		$parts = parse_url( $origin );
		if ( !is_array( $parts ) || !isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( $scheme !== 'http' && $scheme !== 'https' ) {
			return null;
		}
		$path = $parts['path'] ?? '';
		if ( $path !== '' && $path !== '/' ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? ':' . (int)$parts['port'] : '';
		return $scheme . '://' . strtolower( $parts['host'] ) . $port;
	}

	/**
	 * @param string[] $keywords CSP keywords (`'unsafe-inline'`, …)
	 * @param string[] $origins
	 */
	private static function join( array $keywords, array $origins ): string {
		$sources = $keywords;
		foreach ( $origins as $origin ) {
			$clean = self::sanitizeOrigin( (string)$origin );
			if ( $clean !== null && !in_array( $clean, $sources, true ) ) {
				$sources[] = $clean;
			}
		}
		return $sources === [] ? "'none'" : implode( ' ', $sources );
	}
}
