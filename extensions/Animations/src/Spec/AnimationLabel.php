<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Spec;

/**
 * The " (Animation)" disambiguation suffix of an Animation: page item's
 * label (e.g. "Butane Newman projection (Animation)").
 *
 * Idempotent, empty-safe. Pure, unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationLabel {

	/** The suffix, including its leading space. */
	public const SUFFIX = ' (Animation)';

	/**
	 * @param string $label the page's leaf title
	 * @return string the label with the suffix; '' for an empty input
	 */
	public static function apply( string $label ): string {
		$label = trim( $label );
		if ( $label === '' ) {
			return '';
		}
		if ( str_ends_with( strtolower( $label ), strtolower( self::SUFFIX ) ) ) {
			return $label;
		}
		return rtrim( $label ) . self::SUFFIX;
	}

}
