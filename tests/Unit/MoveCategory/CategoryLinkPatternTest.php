<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\MoveCategory\CategoryLinkPattern;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../extensions/MoveCategory/src/CategoryLinkPattern.php';

/**
 * Pure-PHP tests for the category-link pattern used by the preview and the
 * background rewrite job.
 *
 * @covers \MediaWiki\Extension\MoveCategory\CategoryLinkPattern
 * @license GPL-2.0-or-later
 */
final class CategoryLinkPatternTest extends TestCase {

	public function testReplacesBareSortedAndUnderscoreLinks(): void {
		$pattern = CategoryLinkPattern::build( 'Old category', [ 'Category' ] );
		$text = 'Text [[Category:Old category]] and '
			. '[[Category:Old category|Sort key]] and '
			. '[[Category:Old_category|X]] and [[Category:Old category |Y]].';
		$result = CategoryLinkPattern::replace( $text, $pattern, 'New category' );
		$this->assertSame( 4, $result['count'] );
		$this->assertSame(
			'Text [[Category:New category]] and '
			. '[[Category:New category|Sort key]] and '
			. '[[Category:New category|X]] and [[Category:New category |Y]].',
			$result['text']
		);
	}

	public function testMatchesCaseAndNamespaceAliases(): void {
		$pattern = CategoryLinkPattern::build( 'Old category', [ 'Category', 'Catégorie' ] );
		$text = '[[category:old category]] [[Catégorie:Old_category|k]]';
		$result = CategoryLinkPattern::replace( $text, $pattern, 'New category' );
		$this->assertSame( 2, $result['count'] );
		$this->assertSame(
			'[[category:New category]] [[Catégorie:New category|k]]',
			$result['text']
		);
	}

	public function testDoesNotMatchLongerNamesProseOrLinks(): void {
		$pattern = CategoryLinkPattern::build( 'Old category', [ 'Category' ] );
		$text = '[[Category:Older category]] [[Category:Old category extra]] '
			. 'Category:Old category [[:Category:Old category]]';
		$result = CategoryLinkPattern::replace( $text, $pattern, 'New category' );
		$this->assertSame( 0, $result['count'] );
		$this->assertSame( $text, $result['text'] );
	}

	public function testReplacementEscapesDollarSigns(): void {
		$pattern = CategoryLinkPattern::build( 'Old', [ 'Category' ] );
		$result = CategoryLinkPattern::replace( '[[Category:Old|key]]', $pattern, 'New $1' );
		$this->assertSame( 1, $result['count'] );
		$this->assertSame( '[[Category:New $1|key]]', $result['text'] );
	}

	public function testSnippetContainsTheMatch(): void {
		$pattern = CategoryLinkPattern::build( 'Old', [ 'Category' ] );
		$snippet = CategoryLinkPattern::snippet(
			str_repeat( 'prefix ', 20 ) . '[[Category:Old|key]]' . str_repeat( ' suffix', 20 ),
			$pattern,
			20
		);
		$this->assertStringContainsString( '[[Category:Old|key]]', $snippet );
	}
}
