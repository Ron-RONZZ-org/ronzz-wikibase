<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use LibreScienceTools\Spec\EpubPageList;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LibreScienceTools\Spec\EpubPageList
 * @license GPL-2.0-or-later
 */
final class EpubPageListTest extends TestCase {

	private const CONTAINER = <<<'XML'
<?xml version="1.0"?>
<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
  <rootfiles>
    <rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/>
  </rootfiles>
</container>
XML;

	private const OPF = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0">
 <manifest>
  <item id="css" href="style.css" media-type="text/css"/>
  <item id="nav" href="nav/toc.xhtml" media-type="application/xhtml+xml" properties="nav"/>
  <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
 </manifest>
</package>
XML;

	private const NAV = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops">
 <body>
  <nav epub:type="toc"><ol><li><a href="../ch1.xhtml#s1">One</a></li></ol></nav>
  <nav epub:type="page-list">
   <ol>
    <li><a href="../ch1.xhtml#p1">1</a></li>
    <li><a href="../ch%201.xhtml#p2">2</a></li>
    <li><a href="../ch1.xhtml#front">iii</a></li>
    <li><a href="../ch2.xhtml">12</a></li>
   </ol>
  </nav>
 </body>
</html>
XML;

	private const NCX = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">
 <navMap><navPoint id="n1"><navLabel><text>Start</text></navLabel><content src="ch1.xhtml"/></navPoint></navMap>
 <pageList>
  <pageTarget id="pt1" type="normal" value="1"><navLabel><text>1</text></navLabel><content src="ch1.xhtml#p1"/></pageTarget>
  <pageTarget id="pt2" type="normal"><navLabel><text>2</text></navLabel><content src="ch1.xhtml#p2"/></pageTarget>
 </pageList>
</ncx>
XML;

	public function testContainerRootfileIsParsedAndNormalized(): void {
		$this->assertSame( 'OEBPS/content.opf', EpubPageList::containerRootfile( self::CONTAINER ) );
		$this->assertSame(
			'content.opf',
			EpubPageList::containerRootfile( '<rootfile full-path="./content.opf"/>' )
		);
		$this->assertNull( EpubPageList::containerRootfile( '<container/>' ) );
	}

	public function testParseOpfFindsTheNavAndNcxDocuments(): void {
		$refs = EpubPageList::parseOpf( self::OPF );
		$this->assertSame( 'nav/toc.xhtml', $refs['nav'] );
		$this->assertSame( 'toc.ncx', $refs['ncx'] );
	}

	public function testParseNavResolvesRelativeHrefsAndSkipsNonNumericLabels(): void {
		$pages = EpubPageList::parseNav( self::NAV, 'OEBPS/nav/toc.xhtml' );
		$this->assertSame( 1, $pages['OEBPS/ch1.xhtml']['p1'] );
		$this->assertSame( 2, $pages['OEBPS/ch 1.xhtml']['p2'] );
		$this->assertArrayNotHasKey( 'front', $pages['OEBPS/ch1.xhtml'] );
		$this->assertSame( 12, $pages['OEBPS/ch2.xhtml'][''] );
	}

	public function testParseNavIgnoresANavWithoutAPageList(): void {
		$this->assertSame( [], EpubPageList::parseNav(
			'<nav epub:type="toc"><ol><li><a href="ch1.xhtml">1</a></li></ol></nav>',
			'OEBPS/nav.xhtml'
		) );
	}

	public function testParseNcxPageList(): void {
		$pages = EpubPageList::parseNcx( self::NCX, 'OEBPS/toc.ncx' );
		$this->assertSame( 1, $pages['OEBPS/ch1.xhtml']['p1'] );
		$this->assertSame( 2, $pages['OEBPS/ch1.xhtml']['p2'] );
	}

	public function testResolveHrefNormalizesDotSegmentsAndFragments(): void {
		$this->assertSame(
			[ 'OEBPS/ch1.xhtml', 'p_1' ],
			EpubPageList::resolveHref( 'OEBPS/nav/toc.xhtml', '../ch1.xhtml#p%5F1' )
		);
		$this->assertSame(
			[ 'OEBPS/nav/toc.xhtml', 'x' ],
			EpubPageList::resolveHref( 'OEBPS/nav/toc.xhtml', '#x' )
		);
		$this->assertSame(
			[ 'OEBPS/ch2.xhtml', '' ],
			EpubPageList::resolveHref( 'OEBPS/nav/toc.xhtml', '../ch2.xhtml' )
		);
	}

	public function testInjectPlaceholdersIntoPairedAndSelfClosingAnchors(): void {
		$xhtml = '<html><body><p>Intro<span id="p1"></span></p>'
			. '<p>More</p><span id="p2"/><p>End</p></body></html>';
		$result = EpubPageList::injectPlaceholders(
			$xhtml,
			[ 'p1' => 1, 'p2' => 2, 'absent' => 3 ]
		);
		$this->assertStringContainsString(
			'<p>Intro<span id="p1">WBPAGEBREAK1END</span></p>',
			$result
		);
		$this->assertStringContainsString(
			'<span id="p2">WBPAGEBREAK2END</span>',
			$result
		);
		$this->assertStringNotContainsString( 'WBPAGEBREAK3END', $result );
	}

	public function testInjectPlaceholdersAtDocumentStart(): void {
		$result = EpubPageList::injectPlaceholders(
			'<html><body><h1>Title</h1></body></html>',
			[ '' => 4 ]
		);
		$this->assertStringContainsString(
			'<body>WBPAGEBREAK4END<h1>Title</h1>',
			$result
		);
	}

	public function testInjectPlaceholdersIsANoOpWithoutPages(): void {
		$html = '<html><body><p id="p1">x</p></body></html>';
		$this->assertSame( $html, EpubPageList::injectPlaceholders( $html, [] ) );
	}
}
