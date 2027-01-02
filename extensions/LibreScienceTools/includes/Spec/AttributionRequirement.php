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
 *  - optional  → an open licence is recorded and none of the recorded
 *                licences carries the `need attribution` marker;
 *  - required  → otherwise: no licence recorded, no open licence among the
 *                recorded licences (Proprietary / All rights reserved /
 *                unknown), or any licence marked `need attribution`;
 *  - warning   → no licence recorded, or none of the recorded licences is an
 *                open licence (the same closed/unknown case).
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
		$anyOpen = false;
		$anyNeedAttribution = false;
		foreach ( $licences as $licence ) {
			if ( !empty( $licence['needAttribution'] ) ) {
				$anyNeedAttribution = true;
			}
			if ( !empty( $licence['open'] ) ) {
				$anyOpen = true;
			}
		}
		$warning = !$hasLicence || !$anyOpen;
		$required = $warning || $anyNeedAttribution;
		return [
			'attribution' => $required ? self::REQUIRED : self::OPTIONAL,
			'licenseWarning' => $warning,
		];
	}
}
