<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * The attribution statement of an image's licence(s): whether reusing the
 * work requires attributing its author, and whether the licence is a
 * proprietary/unknown one (the red warning banner in the attribution card).
 *
 * Pure rule (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/AttributionRequirementTest.php. The MediaWiki-bound half
 * (Media\ImageCredit) resolves each licence item's `need attribution` marker
 * and open-licence status and delegates here.
 *
 * Rules:
 *  - no licence recorded            → required + warning;
 *  - any licence marked required    → required;
 *  - all recorded licences optional → optional;
 *  - warning                        → no licence recorded, or none of the
 *                                     recorded licences is an open licence
 *                                     (covers Proprietary / All rights
 *                                     reserved).
 *
 * @license GPL-2.0-or-later
 */
final class AttributionRequirement {

	/** Attribution is required by the licence (or the licence is unknown). */
	public const REQUIRED = 'required';

	/** Attribution is optional (an open licence that does not require it). */
	public const OPTIONAL = 'optional';

	/**
	 * Resolve the attribution state from the image's recorded licences.
	 *
	 * @param array<int,array{needAttribution:bool,open:bool}> $licences one
	 *  entry per recorded licence item; an empty list means no licence is
	 *  recorded on the image item
	 * @return array{attribution:string,licenseWarning:bool}
	 */
	public static function resolve( array $licences ): array {
		$hasLicence = $licences !== [];
		$required = !$hasLicence;
		$anyOpen = false;
		foreach ( $licences as $licence ) {
			if ( !empty( $licence['needAttribution'] ) ) {
				$required = true;
			}
			if ( !empty( $licence['open'] ) ) {
				$anyOpen = true;
			}
		}
		return [
			'attribution' => $required ? self::REQUIRED : self::OPTIONAL,
			'licenseWarning' => !$hasLicence || !$anyOpen,
		];
	}
}
