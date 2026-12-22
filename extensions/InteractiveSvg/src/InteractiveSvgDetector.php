<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\InteractiveSvg;

use MediaWiki\FileRepo\File\File;
use MediaWiki\Logger\LoggerFactory;

/**
 * Server-side detection of an uploaded interactive SVG figure.
 *
 * The contract lives in the figure itself: at least one
 * `inkscape:label="hotspot-<key>"` marker (see InteractiveSvgEmbed and
 * resources/interactiveSvg.js). Other extensions (EmbeddableContent's File:
 * page "Copy internal embed code") use this to emit
 * `{{#interactive-svg:Name.svg}}` instead of `[[File:Name.svg]]`.
 *
 * @license GPL-2.0-or-later
 */
final class InteractiveSvgDetector {

	/**
	 * Whether an uploaded file is an SVG carrying interactive hotspot markup.
	 * Any read/resolve failure is logged and treated as non-interactive (the
	 * File: page must still render with the plain `[[File:…]]` snippet).
	 */
	public static function isInteractiveFile( File $file ): bool {
		if ( $file->getMimeType() !== 'image/svg+xml' ) {
			return false;
		}
		$path = $file->getLocalRefPath();
		if ( !is_string( $path ) || $path === '' || !is_file( $path ) ) {
			LoggerFactory::getInstance( 'InteractiveSvg' )->warning(
				'cannot resolve the local SVG path for ' . $file->getName()
			);
			return false;
		}
		$contents = file_get_contents( $path );
		if ( $contents === false ) {
			LoggerFactory::getInstance( 'InteractiveSvg' )->warning(
				'cannot read SVG contents for ' . $file->getName()
			);
			return false;
		}
		return InteractiveSvgEmbed::hasInteractiveHotspots( $contents );
	}
}
