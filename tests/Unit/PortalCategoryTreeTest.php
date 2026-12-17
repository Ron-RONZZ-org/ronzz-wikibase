<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Portal\CategoryTree;
use PHPUnit\Framework\TestCase;

/**
 * Pure-PHP tests for the browse root selection rules.
 *
 * @covers \MediaWiki\Extension\Portal\CategoryTree
 * @license GPL-2.0-or-later
 */
final class PortalCategoryTreeTest extends TestCase {

	public function testRootsExcludeHiddenAndParentedCategories(): void {
		$roots = CategoryTree::roots(
			[ 'Mathematics', 'Calculus', 'HiddenBucket', 'Science' ],
			[
				'Calculus' => [ 'Mathematics' ],
				'Mathematics' => [],
				'Science' => [],
				'HiddenBucket' => [],
			],
			[ 'HiddenBucket' ]
		);
		$this->assertSame( [ 'Mathematics', 'Science' ], $roots );
	}

	public function testSelfParentIsIgnored(): void {
		$roots = CategoryTree::roots(
			[ 'Topic' ],
			[ 'Topic' => [ 'Topic' ] ],
			[]
		);
		$this->assertSame( [ 'Topic' ], $roots );
	}

	public function testRootsAreCaseInsensitivelySorted(): void {
		$roots = CategoryTree::roots(
			[ 'science', 'Mathematics', 'arts' ],
			[],
			[]
		);
		$this->assertSame( [ 'arts', 'Mathematics', 'science' ], $roots );
	}
}
