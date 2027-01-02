<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\AppendSectionText;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the "Add section" append assembly (the text contract of
 * AppendSectionAction).
 *
 * @covers \LibreScienceTools\Spec\AppendSectionText
 * @license GPL-2.0-or-later
 */
final class AppendSectionTextTest extends TestCase {

	public function testAppendsWithOneBlankLineSeparator(): void {
		$this->assertSame(
			"First paragraph.\n\nNew content.",
			AppendSectionText::append( 'First paragraph.', 'New content.' )
		);
	}

	public function testTrimsTheTrailingWhitespaceOfTheCurrentContent(): void {
		// However the page ended (trailing blanks/newlines), the separator is
		// exactly one blank line.
		$this->assertSame(
			"Body.\n\nAdded.",
			AppendSectionText::append( "Body.\n\n\n  \n", 'Added.' )
		);
	}

	public function testTrimsTheAddedText(): void {
		$this->assertSame(
			"Body.\n\nAdded.",
			AppendSectionText::append( 'Body.', "  \n Added. \n" )
		);
	}

	public function testEmptyPageIsJustTheAddedText(): void {
		$this->assertSame( 'Added.', AppendSectionText::append( '', 'Added.' ) );
		$this->assertSame( 'Added.', AppendSectionText::append( "  \n\n ", 'Added.' ) );
	}

	public function testBlankAddedTextIsANoOp(): void {
		$this->assertSame( 'Body.', AppendSectionText::append( 'Body.', '' ) );
		$this->assertSame( 'Body.', AppendSectionText::append( 'Body.', "  \n " ) );
	}

	public function testPrependSeparatesWithOneBlankLine(): void {
		$this->assertSame(
			"== New ==\n\nNew body.\n\n== Existing ==\nOld body.",
			AppendSectionText::prepend( "== Existing ==\nOld body.", "== New ==\n\nNew body." )
		);
	}

	public function testPrependTrimsTheAddedTextAndLeadingWhitespace(): void {
		$this->assertSame(
			"Added.\n\n== Existing ==\nBody.",
			AppendSectionText::prepend( "\n  == Existing ==\nBody.", "  \n Added. \n" )
		);
	}

	public function testPrependIntoEmptySectionIsJustTheAddedText(): void {
		$this->assertSame( 'Added.', AppendSectionText::prepend( '', 'Added.' ) );
	}

	public function testPrependBlankAddedTextIsANoOp(): void {
		$this->assertSame( 'Body.', AppendSectionText::prepend( 'Body.', "  \n " ) );
	}
}
