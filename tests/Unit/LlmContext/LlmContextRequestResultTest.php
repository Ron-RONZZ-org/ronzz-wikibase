<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Tests\Unit\LlmContext;

use LibreScienceTools\LlmContext\LlmContextRange;
use LibreScienceTools\LlmContext\LlmContextRequest;
use LibreScienceTools\LlmContext\LlmContextResult;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\LlmContext\LlmContextRequest
 * @covers \LibreScienceTools\LlmContext\LlmContextResult
 * @license GPL-2.0-or-later
 */
final class LlmContextRequestResultTest extends TestCase {

	public function testRequestFactoriesNormalizeTargetsAndDefaults(): void {
		$title = LlmContextRequest::forTitle( '  Source:Book  ' );
		$this->assertSame( LlmContextRequest::TARGET_TITLE, $title->targetKind );
		$this->assertSame( 'Source:Book', $title->target );
		$this->assertTrue( $title->range->isNone() );
		$this->assertNull( $title->pageSection );
		$this->assertFalse( $title->includeMedia );

		$item = LlmContextRequest::forItem( ' q42 ', LlmContextRange::fromParams( '1', null, null, null ), true );
		$this->assertSame( LlmContextRequest::TARGET_ITEM, $item->targetKind );
		$this->assertSame( 'Q42', $item->target );
		$this->assertSame( 1, $item->range->from );
		$this->assertTrue( $item->includeMedia );
	}

	public function testApiPayloadCarriesOptionalFieldsOnlyWhenSet(): void {
		$page = new LlmContextResult(
			LlmContextResult::KIND_PAGE,
			'Help:Contributing',
			'expanded text',
			'text/x-wiki',
			'https://example.test/wiki/Help:Contributing?action=raw&templates=expand'
		);
		$this->assertSame(
			[
				'kind' => 'page',
				'title' => 'Help:Contributing',
				'text' => 'expanded text',
				'contentType' => 'text/x-wiki',
				'url' => 'https://example.test/wiki/Help:Contributing?action=raw&templates=expand',
			],
			$page->toApiPayload()
		);

		$source = new LlmContextResult(
			LlmContextResult::KIND_SOURCE,
			'Q42',
			'body',
			'text/plain',
			'https://example.test/wiki/Special:SourceText/raw/item/Q42',
			'Author (2020).',
			12,
			4,
			[ 'items' => [] ]
		);
		$payload = $source->toApiPayload();
		$this->assertSame( 'Author (2020).', $payload['citation'] );
		$this->assertSame( 12, $payload['pageCount'] );
		$this->assertSame( 4, $payload['sectionCount'] );
		$this->assertSame( [ 'items' => [] ], $payload['media'] );
	}
}
