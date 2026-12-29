<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\LLMContextHeader;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Spec\LLMContextHeader
 * @license GPL-2.0-or-later
 */
final class LLMContextHeaderTest extends TestCase {

	/** @return callable(string, mixed...):string */
	private function messages(): callable {
		return static function ( string $key, ...$args ): string {
			$map = [
				'embeddablecontent-llmcontext-header-title' => 'TITLE:$1',
				'embeddablecontent-llmcontext-header-media' => 'MEDIA:$1',
				'embeddablecontent-llmcontext-header-resource' => 'RESOURCE:$1',
				'embeddablecontent-llmcontext-header-token' => 'TOKEN:$1=$2',
				'embeddablecontent-llmcontext-header-validity' => 'VALID:$1:$2',
				'embeddablecontent-llmcontext-header-validity-noexpiry' => 'VALID:$1',
				'embeddablecontent-llmcontext-header-scope' => 'SCOPE',
				'embeddablecontent-llmcontext-header-examples' => 'EXAMPLES',
				'embeddablecontent-llmcontext-header-example' => 'CURL:$1',
			];
			$text = $map[$key] ?? $key;
			foreach ( $args as $i => $arg ) {
				$text = str_replace( '$' . ( $i + 1 ), (string)$arg, $text );
			}
			return $text;
		};
	}

	public function testNothingToAddYieldsEmptyOutput(): void {
		$message = $this->messages();
		$this->assertSame( [], LLMContextHeader::lines( [], $message ) );
		$this->assertSame(
			[],
			LLMContextHeader::lines( [ 'title' => 'File:X.jpg' ], $message )
		);
		$this->assertSame( '', LLMContextHeader::rawComment( [ 'title' => 'A' ], $message ) );
	}

	public function testPublicFileHeaderCarriesOnlyTitleAndMedia(): void {
		$message = $this->messages();
		$lines = LLMContextHeader::lines( [
			'title' => 'File:X.jpg',
			'mediaUrl' => 'https://w/images/a/af/X.jpg',
		], $message );
		$this->assertSame(
			[ 'TITLE:File:X.jpg', 'MEDIA:https://w/images/a/af/X.jpg' ],
			$lines
		);
	}

	public function testTokenHeaderCarriesResourceTokenValidityScopeAndExamples(): void {
		$message = $this->messages();
		$lines = LLMContextHeader::lines( [
			'title' => 'RonzzIT:Runbook',
			'resourceUrl' => 'https://w/wiki/RonzzIT:Runbook',
			'token' => 'tok123',
			'validity' => '30 minutes',
			'expires' => '2026-12-29 16:00',
			'examples' => [ 'https://w/raw?wbllmtoken=tok123', '', 'https://w/raw&section=1' ],
		], $message );
		$this->assertSame( [
			'TITLE:RonzzIT:Runbook',
			'RESOURCE:https://w/wiki/RonzzIT:Runbook',
			'TOKEN:wbllmtoken=tok123',
			'VALID:30 minutes:2026-12-29 16:00',
			'SCOPE',
			'EXAMPLES',
			'CURL:https://w/raw?wbllmtoken=tok123',
			'CURL:https://w/raw&section=1',
		], $lines );
	}

	public function testValidityWithoutExpiryUsesTheShortForm(): void {
		$message = $this->messages();
		$lines = LLMContextHeader::lines( [
			'token' => 'tok',
			'validity' => '15 minutes',
		], $message );
		$this->assertContains( 'VALID:15 minutes', $lines );
	}

	public function testRawCommentWrapsTheLinesInAnHtmlComment(): void {
		$message = $this->messages();
		$comment = LLMContextHeader::rawComment( [
			'title' => 'File:X.jpg',
			'mediaUrl' => 'https://w/images/a/af/X.jpg',
		], $message );
		$this->assertSame(
			"<!--\nTITLE:File:X.jpg\nMEDIA:https://w/images/a/af/X.jpg\n-->\n",
			$comment
		);
	}
}
