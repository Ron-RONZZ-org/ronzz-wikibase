<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\AttributionRequirement;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Spec\AttributionRequirement
 * @license GPL-2.0-or-later
 */
final class AttributionRequirementTest extends TestCase {

	public function testMissingLicenceIsRequiredWithWarning(): void {
		$this->assertSame(
			[
				'attribution' => AttributionRequirement::REQUIRED,
				'licenseWarning' => true,
			],
			AttributionRequirement::resolve( [] )
		);
	}

	public function testAnyRequiringLicenceMakesAttributionRequired(): void {
		$this->assertSame(
			[
				'attribution' => AttributionRequirement::REQUIRED,
				'licenseWarning' => false,
			],
			AttributionRequirement::resolve( [
				[ 'needAttribution' => false, 'open' => true ],
				[ 'needAttribution' => true, 'open' => true ],
			] )
		);
	}

	public function testOpenLicenceWithoutNeedAttributionIsOptional(): void {
		$this->assertSame(
			[
				'attribution' => AttributionRequirement::OPTIONAL,
				'licenseWarning' => false,
			],
			AttributionRequirement::resolve( [
				[ 'needAttribution' => false, 'open' => true ],
			] )
		);
	}

	public function testProprietaryLicenceIsRequiredWithWarning(): void {
		$this->assertSame(
			[
				'attribution' => AttributionRequirement::REQUIRED,
				'licenseWarning' => true,
			],
			AttributionRequirement::resolve( [
				[ 'needAttribution' => true, 'open' => false ],
			] )
		);
	}

	public function testClosedLicenceWithoutAttributionIsStillRequiredWithWarning(): void {
		$this->assertSame(
			[
				'attribution' => AttributionRequirement::REQUIRED,
				'licenseWarning' => true,
			],
			AttributionRequirement::resolve( [
				[ 'needAttribution' => false, 'open' => false ],
			] )
		);
	}

	public function testOneOpenLicenceClearsTheWarning(): void {
		$this->assertSame(
			[
				'attribution' => AttributionRequirement::REQUIRED,
				'licenseWarning' => false,
			],
			AttributionRequirement::resolve( [
				[ 'needAttribution' => false, 'open' => false ],
				[ 'needAttribution' => true, 'open' => true ],
			] )
		);
	}
}
