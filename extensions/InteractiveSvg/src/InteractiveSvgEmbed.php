<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\InteractiveSvg;

/**
 * Pure builders for the {{#interactive-svg:}} embed.
 *
 * No MediaWiki imports: argument parsing and markup assembly are unit-tested
 * without a MediaWiki runtime (tests/Unit/InteractiveSvgEmbedTest.php). The
 * parser-function hook (File resolution, wikitext parsing, credit/module
 * wiring) lives in Hooks.php.
 *
 * @license GPL-2.0-or-later
 */
final class InteractiveSvgEmbed {

	public const DEFAULT_ALIGN = 'center';

	/** The alignment keywords accepted (image-syntax spelling). */
	public const ALIGNS = [ 'center', 'left', 'right', 'none' ];

	/**
	 * Parse the positional arguments after the file name, mimicking the
	 * `[[File:…]]` image options:
	 *
	 *  - `300` or `300px` sets the width (last one wins);
	 *  - `left` / `right` / `center` / `none` sets the alignment (last one
	 *    wins, default center);
	 *  - any other argument is the caption. Like core's image parser, the
	 *    last non-option argument wins (a later unnamed token replaces an
	 *    earlier one).
	 *
	 * @param string[] $args positional arguments after the file name
	 * @param int $maxWidth upper bound for a width in pixels (0 = unlimited)
	 * @return array{width:?int,align:string,caption:string,error:?string,errorValue:?string}
	 */
	public static function parseArgs( array $args, int $maxWidth = 0 ): array {
		$width = null;
		$align = self::DEFAULT_ALIGN;
		$caption = '';
		foreach ( $args as $raw ) {
			$arg = trim( (string)$raw );
			if ( $arg === '' ) {
				continue;
			}
			if ( preg_match( '/^(\d+)(?:px)?$/i', $arg, $m ) === 1 ) {
				$value = (int)$m[1];
				if ( $value <= 0 || ( $maxWidth > 0 && $value > $maxWidth ) ) {
					return [
						'width' => null,
						'align' => $align,
						'caption' => '',
						'error' => 'size',
						'errorValue' => $arg,
					];
				}
				$width = $value;
				continue;
			}
			$lower = strtolower( $arg );
			if ( in_array( $lower, self::ALIGNS, true ) ) {
				$align = $lower;
				continue;
			}
			$caption = $arg;
		}
		return [
			'width' => $width,
			'align' => $align,
			'caption' => $caption,
			'error' => null,
			'errorValue' => null,
		];
	}

	/**
	 * The caption action row: "Open full size" (the raw SVG, new tab) and
	 * "File page". URLs and labels are attribute/text-escaped here.
	 */
	public static function buildActions(
		string $fullSizeUrl,
		string $filePageUrl,
		string $fullSizeLabel,
		string $filePageLabel
	): string {
		return '<span class="isvg-caption-actions noprint">'
			. '<a class="isvg-caption-fullsize" href="' . self::esc( $fullSizeUrl ) . '"'
			. ' target="_blank" rel="nofollow noopener noreferrer">' . self::esc( $fullSizeLabel ) . '</a>'
			. ' '
			. '<a class="isvg-caption-filepage" href="' . self::esc( $filePageUrl ) . '">'
			. self::esc( $filePageLabel ) . '</a>'
			. '</span>';
	}

	/**
	 * The caption row: parsed caption (optional), action row, credit (optional).
	 * The three HTML fragments are pre-rendered, already-escaped HTML.
	 */
	public static function buildCaption(
		string $captionHtml,
		string $actionsHtml,
		string $creditHtml
	): string {
		if ( $captionHtml === '' && $actionsHtml === '' && $creditHtml === '' ) {
			return '';
		}
		return '<p class="isvg-caption">' . $captionHtml . $actionsHtml . $creditHtml . '</p>';
	}

	/**
	 * Assemble the embed container. Every scalar emitted here is escaped;
	 * the `*Html` arguments are pre-rendered HTML fragments.
	 *
	 * @param string $fileTitle the File: page title (e.g. `File:Name.svg`)
	 * @param int|null $width width in pixels, null = natural size (capped by CSS)
	 * @param string $align one of self::ALIGNS
	 * @param string $warningText the no-JS warning note (escaped here)
	 * @param string $svgUrl the raw SVG URL the module fetches (versioned via
	 *  MediaUrl::version when available, so a re-upload bypasses stale caches)
	 */
	public static function buildHtml(
		string $fileTitle,
		?int $width,
		string $align,
		string $captionHtml,
		string $actionsHtml,
		string $creditHtml,
		string $warningText,
		string $svgUrl = ''
	): string {
		if ( !in_array( $align, self::ALIGNS, true ) ) {
			$align = self::DEFAULT_ALIGN;
		}
		$html = '<div class="interactive-svg isvg-align-' . $align . '"'
			. ' data-interactive-svg="' . self::esc( $fileTitle ) . '"';
		if ( $svgUrl !== '' ) {
			$html .= ' data-isvg-src="' . self::esc( $svgUrl ) . '"';
		}
		if ( $width !== null ) {
			$html .= ' data-isvg-width="' . $width . '" style="width: ' . $width . 'px;"';
		}
		$html .= '>'
			. '<span class="isvg-warning" role="note">' . self::esc( $warningText ) . '</span>'
			. self::buildCaption( $captionHtml, $actionsHtml, $creditHtml )
			. '</div>';
		return $html;
	}

	/**
	 * Whether the raw SVG source carries at least one interactive hotspot
	 * marker (`inkscape:label="hotspot-<key>"`). This mirrors the contract
	 * the client module enforces in `collectParts()` — a figure with no
	 * labelled hotspot is rejected there, and a `bubble-*` alone is not
	 * enough. The match is limited to a start tag so commented-out markup,
	 * CDATA and plain text do not count; a literal `inkscape:label` check is
	 * deliberate because `mount()` restores the namespace declaration after
	 * DOMPurify, so figures with an undeclared prefix still work.
	 */
	public static function hasInteractiveHotspots( string $svg ): bool {
		$markup = preg_replace( '/<!--.*?-->/s', '', $svg );
		if ( !is_string( $markup ) ) {
			return false;
		}
		return preg_match(
			'/<[a-zA-Z][^>]*\sinkscape:label\s*=\s*(["\'])hotspot-/s',
			$markup
		) === 1;
	}

	private static function esc( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
