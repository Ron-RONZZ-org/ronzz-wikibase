<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\SourceLinkSnippets;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Spec\SourceLinkSnippets
 * @license GPL-2.0-or-later
 */
class SourceLinkSnippetsTest extends TestCase {

	private const PAGE = 'Source:Human Memory: A Proposed System and its Control Processes (Scholarly article)';

	public function testFullSnippetBlock(): void {
		$links = SourceLinkSnippets::build(
			'Q5413',
			self::PAGE,
			'Atkinson-Shiffrin (1968)',
			'https://librescience.org/wiki/Source:Human_Memory',
			'https://librescience.org/wiki/Item:Q5413'
		);
		$this->assertSame( [
			'qid' => 'Q5413',
			'sourcePage' => self::PAGE,
			'mention' => '[[' . self::PAGE . '|name-author]]',
			'mentionPlain' => '[[' . self::PAGE . ']]',
			'authorYear' => 'Atkinson-Shiffrin (1968)',
			'pageUrl' => 'https://librescience.org/wiki/Source:Human_Memory',
			'cite' => '<ref>{{#cite:Q5413}}</ref>',
			'itemUrl' => 'https://librescience.org/wiki/Item:Q5413',
		], $links );
	}

	public function testWithoutAuthorYearTheAuthorYearKeyIsOmitted(): void {
		$links = SourceLinkSnippets::build(
			'Q1',
			'Source:Beloved (Book)',
			null,
			'https://librescience.org/wiki/Source:Beloved_(Book)',
			null
		);
		$this->assertArrayHasKey( 'mention', $links );
		$this->assertArrayNotHasKey( 'authorYear', $links );
		$this->assertArrayNotHasKey( 'itemUrl', $links );
		$this->assertSame( '[[Source:Beloved (Book)|name-author]]', $links['mention'] );
	}

	public function testWithoutASourcePageOnlyTheCiteFallbackIsReturned(): void {
		$links = SourceLinkSnippets::build( 'Q2', null, null, null, 'https://librescience.org/wiki/Item:Q2' );
		$this->assertSame( [
			'qid' => 'Q2',
			'cite' => '<ref>{{#cite:Q2}}</ref>',
			'itemUrl' => 'https://librescience.org/wiki/Item:Q2',
		], $links );
		$this->assertArrayNotHasKey( 'mention', $links );
		$this->assertArrayNotHasKey( 'sourcePage', $links );
	}

	public function testBlankPageTitleIsTreatedAsAbsent(): void {
		$links = SourceLinkSnippets::build( 'Q3', '  ', null, null, null );
		$this->assertArrayNotHasKey( 'sourcePage', $links );
		$this->assertSame( '<ref>{{#cite:Q3}}</ref>', $links['cite'] );
	}

	public function testPageTitleIsTrimmed(): void {
		$links = SourceLinkSnippets::build( 'Q4', ' Source:Example (Book) ', null, null, null );
		$this->assertSame( 'Source:Example (Book)', $links['sourcePage'] );
		$this->assertSame( '[[Source:Example (Book)|name-author]]', $links['mention'] );
	}
}
