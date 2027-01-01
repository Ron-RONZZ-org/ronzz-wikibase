<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Animations\Flow\AnimationFlowService;
use PHPUnit\Framework\TestCase;

/**
 * @license GPL-2.0-or-later
 */
class AnimationFlowServiceTest extends TestCase {

	private function service(): AnimationFlowService {
		return new AnimationFlowService();
	}

	public function testAValidCreatePasses(): void {
		$this->assertNull( $this->service()->validate( [
			'page' => 'PolymerBasics/Newman',
			'content' => '<!DOCTYPE html><html><body></body></html>',
			'license' => 'Q34',
			'topic' => 'Q4395, Q4404',
			'year' => '2026',
		], true ) );
	}

	public function testContentIsRequiredOnCreate(): void {
		$this->assertStringContainsString(
			'content is required',
			(string)$this->service()->validate( [ 'page' => 'X' ], true )
		);
	}

	public function testAnUnnormalizedSvgIsRejected(): void {
		$this->assertStringContainsString(
			'complete HTML document',
			(string)$this->service()->validate( [ 'page' => 'X', 'content' => '<svg></svg>' ], true )
		);
	}

	public function testABadLicenseIdIsRejected(): void {
		$this->assertStringContainsString(
			'not an item ID',
			(string)$this->service()->validate( [
				'page' => 'X',
				'content' => '<html></html>',
				'license' => 'License',
			], true )
		);
	}

	public function testABadYearIsRejected(): void {
		$this->assertStringContainsString(
			'four-digit',
			(string)$this->service()->validate( [
				'page' => 'X',
				'content' => '<html></html>',
				'year' => '26',
			], true )
		);
	}

	public function testABadEntityListIsRejected(): void {
		$this->assertStringContainsString(
			'comma/semicolon-separated list',
			(string)$this->service()->validate( [
				'page' => 'X',
				'content' => '<html></html>',
				'topic' => 'Polymer',
			], true )
		);
	}

	public function testClearAndValueConflictIsRejected(): void {
		$this->assertStringContainsString(
			'use one or the other',
			(string)$this->service()->validate(
				[ 'page' => 'X', 'license' => 'Q34' ],
				false,
				[ 'license' ]
			)
		);
	}

	public function testAnUnknownClearFieldIsRejected(): void {
		$this->assertStringContainsString(
			'not one of',
			(string)$this->service()->validate( [ 'page' => 'X' ], false, [ 'page' ] )
		);
	}

	public function testAnUnknownFieldIsRejected(): void {
		$this->assertStringContainsString(
			'unknown field',
			(string)$this->service()->validate( [ 'page' => 'X', 'bogus' => 'y' ], false )
		);
	}


	public function testCaptionWithLanguageIsAccepted(): void {
		$this->assertNull( $this->service()->validate( [
			'page' => 'X',
			'content' => '<html></html>',
			'caption' => 'A $\\tau$ [[Link]]',
			'captionLang' => 'fr',
		], true ) );
	}

	public function testCaptionLanguageCodeIsValidated(): void {
		$this->assertStringContainsString(
			'language code',
			(string)$this->service()->validate( [
				'page' => 'X',
				'content' => '<html></html>',
				'caption' => 'x',
				'captionLang' => 'Not A Lang',
			], true )
		);
	}

	public function testCaptionLanguageClearSyntaxIsAccepted(): void {
		$this->assertNull( $this->service()->validate(
			[ 'page' => 'X' ],
			false,
			[ 'caption:fr' ]
		) );
	}
}
