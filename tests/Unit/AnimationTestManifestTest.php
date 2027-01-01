<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Animations\Spec\AnimationTestManifest;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\Animations\Spec\AnimationTestManifest
 * @license GPL-2.0-or-later
 */
final class AnimationTestManifestTest extends TestCase {

	public function testEmptyCasesPasses(): void {
		$this->assertNull( AnimationTestManifest::validate( [ 'version' => 1, 'cases' => [] ] ) );
	}

	public function testValidCasePasses(): void {
		$this->assertNull( AnimationTestManifest::validate( [
			'version' => 1,
			'viewport' => [ 720, 520 ],
			'cases' => [ [
				'name' => 'play toggles state',
				'steps' => [ [ 'click' => '[name=play]' ], [ 'evaluate' => 'window.__lssim.state.running', 'equals' => true ] ],
			] ],
		] ) );
	}

	public function testDuplicateCaseNamesAreRejected(): void {
		$this->assertStringContainsString( 'duplicate', (string)AnimationTestManifest::validate( [
			'version' => 1,
			'cases' => [
				[ 'name' => 'a', 'steps' => [ [ 'waitForMs' => 1 ] ] ],
				[ 'name' => 'a', 'steps' => [ [ 'waitForMs' => 1 ] ] ],
			],
		] ) );
	}

	public function testUnknownStepVerbIsRejected(): void {
		$this->assertStringContainsString( 'unknown or missing verb', (string)AnimationTestManifest::validate( [
			'version' => 1,
			'cases' => [ [ 'name' => 'a', 'steps' => [ [ 'scrollTo' => 'bottom' ] ] ] ],
		] ) );
	}

	public function testWrongVersionIsRejected(): void {
		$this->assertStringContainsString( 'version must be 1', (string)AnimationTestManifest::validate( [ 'version' => 2, 'cases' => [] ] ) );
	}

}
