<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\OpenLicence;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\OpenLicence
 * @license GPL-2.0-or-later
 */
final class OpenLicenceTest extends TestCase {

	public function testTheResolvedClassIdMatchesWithoutALabelLookup(): void {
		$this->assertTrue( OpenLicence::isOpenLicenceStatement(
			[ OpenLicence::RESOLVED_CLASS_ID ],
			[]
		) );
	}

	public function testALabelMatchIsCaseInsensitiveAndTrimmed(): void {
		$this->assertTrue( OpenLicence::isOpenLicenceStatement(
			[ 'Q77' ],
			[ 'Q77' => '  Open Licence ' ]
		) );
		$this->assertTrue( OpenLicence::isOpenLicenceStatement(
			[ 'Q10', 'Q77' ],
			[ 'Q77' => 'open licence' ]
		) );
	}

	public function testUnresolvedTargetsAndOtherClassesAreNotOpen(): void {
		$this->assertFalse( OpenLicence::isOpenLicenceStatement( [], [] ) );
		$this->assertFalse( OpenLicence::isOpenLicenceStatement( [ 'Q77' ], [] ) );
		$this->assertFalse( OpenLicence::isOpenLicenceStatement(
			[ 'Q77' ],
			[ 'Q77' => 'creative commons license' ]
		) );
		$this->assertFalse( OpenLicence::isOpenLicenceStatement(
			[ 'Q77' ],
			[ 'Q77' => 'proprietary' ]
		) );
	}

	public function testTheConfigResolvedClassIdOverridesTheDefault(): void {
		$this->assertTrue( OpenLicence::isOpenLicenceStatement( [ 'Q900' ], [], 'Q900' ) );
		$this->assertFalse( OpenLicence::isOpenLicenceStatement( [ 'Q900' ], [], '' ) );
	}

	public function testIsOpenLabelAcceptsOnlyTheExactLabel(): void {
		$this->assertTrue( OpenLicence::isOpenLabel( 'open licence' ) );
		$this->assertTrue( OpenLicence::isOpenLabel( 'OPEN LICENCE' ) );
		$this->assertFalse( OpenLicence::isOpenLabel( 'open licenses' ) );
		$this->assertFalse( OpenLicence::isOpenLabel( '' ) );
	}

	public function testCompanionGateTruthTable(): void {
		// Public entry: never internal.
		$this->assertFalse( OpenLicence::companionInternal( true, false, false ) );
		// Non-public entry with no open licence: internal.
		$this->assertTrue( OpenLicence::companionInternal( false, false, false ) );
		// The work's own licence is open: public companion.
		$this->assertFalse( OpenLicence::companionInternal( false, true, false ) );
		// The access file's licence is open: public companion.
		$this->assertFalse( OpenLicence::companionInternal( false, false, true ) );
		$this->assertFalse( OpenLicence::companionInternal( false, true, true ) );
	}
}
