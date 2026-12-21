<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\RawHtmlSandboxRenderer;

use MediaWiki\Title\Title;

/**
 * Pure helpers for the `{{#animation:}}` embed.
 *
 * No MediaWiki runtime dependencies — unit-tested by
 * tests/Unit/AnimationEmbedTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class DocumentEmbed {

	/**
	 * The frame is isolated: scripts run in an opaque origin — no cookies, no
	 * parent DOM, no form submission, no top navigation. `allow-same-origin`
	 * would defeat the entire model and must never be added here.
	 *
	 * `allow-popups` is the documented exception for the injected authorship
	 * line: its `<a target="_blank">` opens the Animation: page in a new tab.
	 * The popup inherits the sandbox (opaque origin) unless
	 * `allow-popups-to-escape-sandbox` is also added — which is deliberately
	 * NOT done, so the new tab stays anonymous and isolated.
	 */
	public const SANDBOX = 'allow-scripts allow-popups';

	/** Hard upper bound for a width/height value (guards a broken article). */
	public const MAX_SIZE = 4000;

	/**
	 * URL of the animation document served by Special:AnimationFrame.
	 *
	 * @param string $base e.g. "/wiki/Special:AnimationFrame"
	 * @param string $pageDbKey the Animation: page db key ("PolymerBasics/Newman")
	 * @param int|null $revId revision pin, so the article renders the revision
	 *  it was parsed against
	 */
	public static function frameSrc( string $base, string $pageDbKey, ?int $revId = null ): string {
		$segments = array_map(
			static fn ( string $segment ): string => rawurlencode( $segment ),
			explode( '/', $pageDbKey )
		);
		$src = rtrim( $base, '/' ) . '/' . implode( '/', $segments );
		if ( $revId !== null && $revId > 0 ) {
			// A `…/index.php?title=Special:AnimationFrame` base already has a
			// query string; the subpage rides the title value, so the revision
			// must join with `&`.
			$src .= ( str_contains( $src, '?' ) ? '&' : '?' ) . 'rev=' . $revId;
		}
		return $src;
	}

	/**
	 * URL of a registered document page served by Special:RawHtmlFrame.
	 * Accepts any prefixed title (Animation:Page, Lego:Page/manual).
	 */
	public static function frameSrcForTitle( string $base, Title $title, ?int $revId = null ): string {
		$segments = array_map(
			static fn ( string $segment ): string => rawurlencode( $segment ),
			explode( '/', $title->getPrefixedDBkey() )
		);
		$src = rtrim( $base, '/' ) . '/' . implode( '/', $segments );
		if ( $revId !== null && $revId > 0 ) {
			$src .= ( str_contains( $src, '?' ) ? '&' : '?' ) . 'rev=' . $revId;
		}
		return $src;
	}

	/**
	 * The iframe attributes. Attribute escaping is the caller's job
	 * (Html::element escapes every value).
	 *
	 * @return array<string,string>
	 */
	public static function iframeAttributes(
		string $src,
		int $width,
		int $height,
		string $sandbox,
		string $title
	): array {
		return [
			'class' => 'animation-frame',
			'src' => $src,
			'width' => (string)$width,
			'height' => (string)$height,
			// HTML width/height attributes do NOT give an iframe an intrinsic
			// aspect ratio: with CSS `width:100%; height:auto` the used height
			// falls back to the iframe default (150px). State the ratio
			// explicitly so the embed scales to the column width.
			'style' => 'aspect-ratio: ' . $width . ' / ' . $height,
			'sandbox' => $sandbox,
			'loading' => 'lazy',
			'referrerpolicy' => 'no-referrer',
			'frameborder' => '0',
			'title' => $title,
		];
	}

	/**
	 * The inline style of the embed container (`.animation-embed`).
	 *
	 * The iframe is `width:100%`, so on a wide content column it would be
	 * stretched far past the animation's native size, leaving large empty
	 * margins around the fixed-size document. Cap the container at the
	 * resolved width and centre it; on a narrower column the block still
	 * fills the available width (CSS `max-width:100%`).
	 */
	public static function containerStyle( int $width ): string {
		return 'max-width: ' . $width . 'px; margin-inline: auto;';
	}

	/**
	 * Size precedence: an explicit `{{#animation:…|width=/|height=}}` argument,
	 * then the animation's own `<meta name="animation-viewport">`, then the
	 * instance defaults. An animation declares its size once, in the page, so
	 * embeds usually need no arguments at all.
	 *
	 * @param array{0:int,1:int}|null $viewport
	 * @return array{0:int,1:int}
	 */
	public static function resolveSize(
		?int $argWidth,
		?int $argHeight,
		?array $viewport,
		int $defaultWidth,
		int $defaultHeight
	): array {
		return [
			$argWidth ?? $viewport[0] ?? $defaultWidth,
			$argHeight ?? $viewport[1] ?? $defaultHeight,
		];
	}

	public static function isValidSize( int $size ): bool {
		return $size >= 1 && $size <= self::MAX_SIZE;
	}
}
