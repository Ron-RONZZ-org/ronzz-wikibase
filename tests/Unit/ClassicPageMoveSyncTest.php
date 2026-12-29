<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use LibreScienceTools\Flow\ClassicPageMoveSync;
use PHPUnit\Framework\TestCase;

/**
 * Detection of a page deletion that exists only to vacate a title for a move.
 *
 * @license GPL-2.0-or-later
 */
class ClassicPageMoveSyncTest extends TestCase {

	private const TEMPLATE = 'Deleted to make way for move from "[[__WB_MOVE_SOURCE__]]"';

	public function testDeleteAndMoveReasonMatchesLocalizedTemplate(): void {
		$this->assertTrue( ClassicPageMoveSync::matchesMoveOverDeletion(
			'delete',
			'Deleted to make way for move from "[[Fluid mechanics]]"',
			self::TEMPLATE
		) );
	}

	public function testOrdinaryDeletionReasonDoesNotMatch(): void {
		$this->assertFalse( ClassicPageMoveSync::matchesMoveOverDeletion(
			'delete',
			'Spam',
			self::TEMPLATE
		) );
	}

	public function testRedirectDeleteSubtypesAreMoveOverDeletions(): void {
		$this->assertTrue( ClassicPageMoveSync::matchesMoveOverDeletion(
			'delete_redir',
			'',
			self::TEMPLATE
		) );
		$this->assertTrue( ClassicPageMoveSync::matchesMoveOverDeletion(
			'delete_redir2',
			'',
			self::TEMPLATE
		) );
	}

	public function testEmptyTemplateNeverMatches(): void {
		$this->assertFalse( ClassicPageMoveSync::matchesMoveOverDeletion(
			'delete',
			'Deleted to make way for move from "[[Fluid mechanics]]"',
			''
		) );
	}

}
