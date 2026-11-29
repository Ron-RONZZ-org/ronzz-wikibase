<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

/**
 * The `Animation:` namespace id.
 *
 * The namespace is registered in LocalSettings.php (production) and in
 * dev/config/Extensions.php (CI), following the instance's convention of
 * declaring namespaces in configuration rather than in extension.json —
 * `$wgNamespacesWithSubpages` must be set before the NamespaceInfo service is
 * constructed, so the id must be known at config time, not at Setup time.
 *
 * The fallback keeps the extension loadable on a wiki that has not declared
 * the namespace yet (the `{{#animation:}}` call then renders an error instead
 * of crashing the parser).
 *
 * No MediaWiki runtime dependencies.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationNamespaces {

	/** Value of the `Animation:` namespace when the instance does not define NS_ANIMATION. */
	public const FALLBACK_ID = 2020;

	public static function id(): int {
		return defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : self::FALLBACK_ID;
	}
}
