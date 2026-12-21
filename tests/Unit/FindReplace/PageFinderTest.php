<?php

declare( strict_types = 1 );

namespace Tests\Unit\FindReplace;

use MediaWiki\Extension\FindReplace\PageFinder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/RdbmsStubs.php';

/**
 * PageFinder's MediaWiki-bound query construction. The ignore-case path
 * must not call the removed Database::escapeLike() (fatal on MW 1.46) and
 * must escape LIKE wildcards explicitly with ESCAPE '!'.
 *
 * @license GPL-2.0-or-later
 */
final class PageFinderTest extends TestCase {

	public function testEscapeLikeQuotesBangPercentAndUnderscore(): void {
		$this->assertSame( '!%!_!!', PageFinder::escapeLike( '%_!' ) );
		$this->assertSame( '50!% off!_v1!!', PageFinder::escapeLike( '50% off_v1!' ) );
	}

	public function testIgnoreCaseLiteralUsesExplicitEscape(): void {
		$db = new FakeDatabase();
		$finder = new PageFinder( new FakeConnectionProvider( $db ), new FakeConfig() );

		$rows = $finder->find( '50% off_v1!', [ 0 ], 10, false, true );

		$this->assertSame( [], $rows );
		$this->assertSame(
			[
				[ 'page_namespace' => [ 0 ] ],
				"LOWER(CONVERT(old_text USING utf8mb4)) LIKE LOWER('%50!% off!_v1!!%') ESCAPE '!'",
			],
			$db->query->whereCalls
		);
	}

	public function testIgnoreCaseRegexDoesNotLikeEscapeThePattern(): void {
		$db = new FakeDatabase();
		$finder = new PageFinder( new FakeConnectionProvider( $db ), new FakeConfig() );

		$finder->find( 'a%b_!', [ 0 ], 10, true, true );

		$this->assertSame(
			[
				[ 'page_namespace' => [ 0 ] ],
				"LOWER(CONVERT(old_text USING utf8mb4)) REGEXP LOWER('a%b_!')",
			],
			$db->query->whereCalls
		);
	}
}
