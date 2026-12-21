<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Animations\Spec\AnimationLabel;
use PHPUnit\Framework\TestCase;

/**
 * @license GPL-2.0-or-later
 */
class AnimationLabelTest extends TestCase {

	public function testAppendsTheSuffix(): void {
		$this->assertSame( 'Butane Newman projection (Animation)', AnimationLabel::apply( 'Butane Newman projection' ) );
	}

	public function testAlreadySuffixedLabelIsUnchanged(): void {
		$this->assertSame( 'X (Animation)', AnimationLabel::apply( 'X (Animation)' ) );
	}

	public function testEmptyLabelStaysEmpty(): void {
		$this->assertSame( '', AnimationLabel::apply( '  ' ) );
	}

}
