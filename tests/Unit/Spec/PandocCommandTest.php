<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\PandocCommand;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Spec\PandocCommand
 * @license GPL-2.0-or-later
 */
final class PandocCommandTest extends TestCase {

	public function testBuildReturnsAnArgvArray(): void {
		$argv = PandocCommand::build( '/usr/bin/pandoc', 'html', '/tmp/File:page.html' );
		$this->assertSame(
			[
				'/usr/bin/pandoc',
				'--from=html',
				'--to=gfm+tex_math_dollars',
				'--wrap=none',
				'/tmp/File:page.html',
			],
			$argv
		);
		// An argv array, so a path with spaces or quotes needs no escaping.
		$this->assertSame(
			'/tmp/My Chapter (1).html',
			PandocCommand::build( 'pandoc', 'html', '/tmp/My Chapter (1).html' )[4]
		);
	}

	public function testBuildAddsExtractMediaWhenADirectoryIsGiven(): void {
		$argv = PandocCommand::build( 'pandoc', 'epub', '/tmp/book.epub', '/tmp/media/' );
		$this->assertSame(
			[
				'pandoc',
				'--from=epub',
				'--to=gfm+tex_math_dollars',
				'--wrap=none',
				'--extract-media=/tmp/media',
				'/tmp/book.epub',
			],
			$argv
		);
		// No media directory: the argv is unchanged.
		$this->assertSame(
			[
				'pandoc',
				'--from=html',
				'--to=gfm+tex_math_dollars',
				'--wrap=none',
				'/tmp/page.html',
			],
			PandocCommand::build( 'pandoc', 'html', '/tmp/page.html', '' )
		);
	}

	public function testVersionCommand(): void {
		$this->assertSame( [ '/usr/bin/pandoc', '--version' ], PandocCommand::versionCommand( '/usr/bin/pandoc' ) );
	}

	public function testInputFormatForExtensions(): void {
		$this->assertSame( 'html', PandocCommand::inputFormatFor( 'html' ) );
		$this->assertSame( 'html', PandocCommand::inputFormatFor( 'htm' ) );
		$this->assertSame( 'html', PandocCommand::inputFormatFor( 'xhtml' ) );
		$this->assertSame( 'html', PandocCommand::inputFormatFor( '.HTML' ) );
		$this->assertSame( 'epub', PandocCommand::inputFormatFor( 'epub' ) );
		$this->assertSame( 'jats', PandocCommand::inputFormatFor( 'xml', '<?xml version="1.0"?><article dtd-version="1.3">' ) );
	}

	public function testUnsupportedXmlReturnsNoFormatInsteadOfGuessing(): void {
		$this->assertNull( PandocCommand::inputFormatFor( 'xml', '<pretext xml:lang="en"><article>' ) );
		$this->assertNull( PandocCommand::inputFormatFor( 'xml', '<?xml version="1.0"?><TEI>' ) );
		$this->assertNull( PandocCommand::inputFormatFor( 'xml', '' ) );
	}

	public function testNativeAndPdfFormatsAreNotConverted(): void {
		$this->assertNull( PandocCommand::inputFormatFor( 'md' ) );
		$this->assertNull( PandocCommand::inputFormatFor( 'txt' ) );
		$this->assertNull( PandocCommand::inputFormatFor( 'tex' ) );
		$this->assertNull( PandocCommand::inputFormatFor( 'pdf' ) );
		$this->assertNull( PandocCommand::inputFormatFor( '' ) );
	}

	public function testIsJatsXmlSkipsProlog(): void {
		$this->assertTrue( PandocCommand::isJatsXml( '<article><front/></article>' ) );
		$this->assertTrue( PandocCommand::isJatsXml(
			"\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
			. "<!DOCTYPE article PUBLIC \"-//NLM//DTD JATS (Z39.96) Journal Archiving DTD v1.3 20210610//EN\" "
			. "\"JATS-archivearticle1-3.dtd\">\n"
			. "<!-- generated -->\n"
			. '<article dtd-version="1.3" xmlns:xlink="http://www.w3.org/1999/xlink">'
		) );
		$this->assertTrue( PandocCommand::isJatsXml( '<!DOCTYPE article [ <!ENTITY x "y"> ]><article>' ) );
		$this->assertTrue( PandocCommand::isJatsXml( '<article xmlns="http://jats.nlm.nih.gov/ns/archiving/1.3/">' ) );
	}

	public function testIsJatsXmlRejectsOtherRootElements(): void {
		$this->assertFalse( PandocCommand::isJatsXml( '<pretext><article>x</article></pretext>' ) );
		$this->assertFalse( PandocCommand::isJatsXml( '<TEI xmlns="http://www.tei-c.org/ns/1.0">' ) );
		$this->assertFalse( PandocCommand::isJatsXml( '<article-info>' ) );
		$this->assertFalse( PandocCommand::isJatsXml( 'plain text' ) );
		$this->assertFalse( PandocCommand::isJatsXml( '' ) );
	}

	public function testVersionFromBanner(): void {
		$banner = "pandoc 3.1.3\nFeatures: +server +lua\nScripting engine: Lua 5.4\n";
		$this->assertSame( '3.1.3', PandocCommand::versionFromBanner( $banner ) );
		$this->assertSame( '2.17', PandocCommand::versionFromBanner( "pandoc 2.17\n" ) );
		$this->assertSame( '3.1.3', PandocCommand::versionFromBanner( 'pandoc 3.1.3' ) );
		$this->assertSame( '', PandocCommand::versionFromBanner( '' ) );
		$this->assertSame( 'something else', PandocCommand::versionFromBanner( "something else\nline two" ) );
	}
}
