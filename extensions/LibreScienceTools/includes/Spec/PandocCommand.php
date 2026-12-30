<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * The pure part of the pandoc conversion pipeline: the input format a source
 * file converts from, the argv of a pandoc run, and the version banner
 * parsing. No process is started here — `SourceText\PandocConverter` does
 * that with the argv built by `build()`.
 *
 * A source file is converted only when its dialect is unambiguous:
 *
 *   `.html` / `.htm` / `.xhtml` → html
 *   `.epub`                     → epub
 *   `.xml` with a JATS root     → jats   (`<article …>`)
 *
 * Anything else — PreTeXt XML, an unknown XML dialect, a format with no
 * conversion — has no input format and yields null, so the caller reports a
 * clear error instead of guessing (a wrong assumption produces plausible but
 * wrong text).
 *
 * Pure PHP (no MediaWiki runtime, no pandoc needed) — unit-tested by
 * tests/Unit/Spec/PandocCommandTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class PandocCommand {

	/** The pandoc input format of an HTML document. */
	public const INPUT_HTML = 'html';

	/** The pandoc input format of an EPUB container. */
	public const INPUT_EPUB = 'epub';

	/** The pandoc input format of a JATS XML article. */
	public const INPUT_JATS = 'jats';

	/**
	 * The pandoc output format: GitHub-flavoured Markdown with `$…$` inline
	 * math preserved (the canonical companion keeps the maths an LLM reads).
	 */
	public const OUTPUT_FORMAT = 'gfm+tex_math_dollars';

	/** How many bytes of an XML file the root-element sniff reads. */
	public const XML_SNIFF_BYTES = 8192;

	/**
	 * The argv converting $path from $inputFormat to the canonical Markdown
	 * (an argv array — never a shell string). When $extractMediaDir is a
	 * non-empty directory, embedded media is extracted there
	 * (`--extract-media=<dir>`), so the Markdown references real files.
	 *
	 * @return list<string>
	 */
	public static function build(
		string $binary,
		string $inputFormat,
		string $path,
		?string $extractMediaDir = null
	): array {
		$argv = [
			$binary,
			'--from=' . $inputFormat,
			'--to=' . self::OUTPUT_FORMAT,
			'--wrap=none',
		];
		if ( $extractMediaDir !== null && trim( $extractMediaDir ) !== '' ) {
			$argv[] = '--extract-media=' . rtrim( trim( $extractMediaDir ), '/' );
		}
		$argv[] = $path;
		return $argv;
	}

	/**
	 * The argv that prints the pandoc version banner.
	 *
	 * @return list<string>
	 */
	public static function versionCommand( string $binary ): array {
		return [ $binary, '--version' ];
	}

	/**
	 * The pandoc input format for a file, or null when the format must not
	 * be converted. `$xmlHead` is the first bytes of an `.xml` file (needed
	 * only for the JATS sniff).
	 */
	public static function inputFormatFor( string $extension, string $xmlHead = '' ): ?string {
		$extension = strtolower( ltrim( trim( $extension ), '.' ) );
		switch ( $extension ) {
			case 'html':
			case 'htm':
			case 'xhtml':
				return self::INPUT_HTML;
			case 'epub':
				return self::INPUT_EPUB;
			case 'xml':
				return self::isJatsXml( $xmlHead ) ? self::INPUT_JATS : null;
			default:
				return null;
		}
	}

	/**
	 * Whether the head of an XML document has a JATS root element: the root
	 * element is `<article …>` (JATS), after the XML declaration, doctype and
	 * leading comments. A PreTeXt (`<pretext>`) or any other root is false.
	 */
	public static function isJatsXml( string $head ): bool {
		$rest = ltrim( preg_replace( '/^\xEF\xBB\xBF/', '', $head ) ?? $head );
		// Skip the XML declaration, doctype (with an optional internal
		// subset), processing instructions and comments.
		$guard = 0;
		while ( $rest !== '' && $guard < 32 ) {
			$guard++;
			if ( preg_match( '/^<\?.*?\?>/s', $rest, $m ) === 1 ) {
				$rest = ltrim( substr( $rest, strlen( $m[0] ) ) );
				continue;
			}
			if ( preg_match( '/^<!--.*?-->/s', $rest, $m ) === 1 ) {
				$rest = ltrim( substr( $rest, strlen( $m[0] ) ) );
				continue;
			}
			if ( preg_match( '/^<!DOCTYPE\b[^>\[]*(?:\[.*?\])?\s*>/si', $rest, $m ) === 1 ) {
				$rest = ltrim( substr( $rest, strlen( $m[0] ) ) );
				continue;
			}
			break;
		}
		return preg_match( '/^<(?:[A-Za-z0-9_.-]+:)?article(?=[\s>\/])/', $rest ) === 1;
	}

	/**
	 * The version token of a `pandoc --version` banner (`3.1.3` for
	 * `pandoc 3.1.3`); the trimmed first line when the banner has another
	 * shape; `''` for empty output.
	 */
	public static function versionFromBanner( string $banner ): string {
		$firstLine = strtok( $banner, "\n" );
		$firstLine = $firstLine === false ? '' : trim( $firstLine );
		if ( $firstLine === '' ) {
			return '';
		}
		if ( preg_match( '/^pandoc\s+(\S+)/i', $firstLine, $m ) === 1 ) {
			return trim( (string)$m[1] );
		}
		return $firstLine;
	}
}
