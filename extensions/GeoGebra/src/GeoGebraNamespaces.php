<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\GeoGebra;

/**
 * The `GeoGebra:` namespace id.
 *
 * The namespace is registered in LocalSettings.php (production) and in
 * dev/config/Extensions.php (CI), following the instance convention of
 * declaring namespaces in configuration rather than in extension.json.
 *
 * The fallback keeps the extension loadable on a wiki that has not declared
 * the namespace yet (the parser function then renders an error instead of
 * crashing).
 *
 * @license GPL-2.0-or-later
 */
final class GeoGebraNamespaces {

	/** Value of the `GeoGebra:` namespace when the instance does not define NS_GEOGEBRA. */
	public const FALLBACK_ID = 2022;

	public static function id(): int {
		return defined( 'NS_GEOGEBRA' ) ? (int)NS_GEOGEBRA : self::FALLBACK_ID;
	}

}
