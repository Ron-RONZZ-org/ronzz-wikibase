<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Spec;

/**
 * Resolves a Special:Simulate/<path> asset request against the vendored
 * Libre Science Simulate runtime and KaTeX files. Pure PHP, unit-tested
 * without MediaWiki: no path traversal, no arbitrary files.
 *
 * @license GPL-2.0-or-later
 */
final class SimulateAssets {

	/** Allowed relative paths => Content-Type. */
	private const PATTERNS = [
		'~^lssim-\d+\.\d+\.\d+\.js$~' => 'text/javascript; charset=utf-8',
		'~^contract\.json$~' => 'application/json; charset=utf-8',
		'~^katex-\d+\.\d+\.\d+/(katex\.min\.js)$~' => 'text/javascript; charset=utf-8',
		'~^katex-\d+\.\d+\.\d+/(katex\.min\.css)$~' => 'text/css; charset=utf-8',
		'~^katex-\d+\.\d+\.\d+/fonts/KaTeX_[A-Za-z0-9_-]+\.woff2$~' => 'font/woff2',
	];

	/** The Content-Type for an allowed relative path, or null. */
	public static function mimeFor( string $par ): ?string {
		foreach ( self::PATTERNS as $pattern => $mime ) {
			if ( preg_match( $pattern, $par ) === 1 ) {
				return $mime;
			}
		}
		return null;
	}

	/**
	 * @return array{path:string,mime:string}|null the real file path + MIME, or null
	 */
	public static function resolve( string $baseDir, string $par ): ?array {
		$par = trim( $par );
		if ( $par === '' || str_contains( $par, '..' ) || str_starts_with( $par, '/' ) || str_contains( $par, '\\' ) ) {
			return null;
		}
		$mime = self::mimeFor( $par );
		if ( $mime === null ) {
			return null;
		}
		$base = realpath( $baseDir );
		if ( $base === false ) {
			return null;
		}
		$candidate = realpath( $base . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $par ) );
		if ( $candidate === false || !is_file( $candidate ) ) {
			return null;
		}
		if ( !str_starts_with( $candidate, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		return [ 'path' => $candidate, 'mime' => $mime ];
	}

}
