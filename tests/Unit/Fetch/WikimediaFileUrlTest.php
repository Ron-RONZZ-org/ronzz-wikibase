<?php

declare( strict_types = 1 );

namespace Tests\Unit\Fetch;

use EmbeddableContent\Fetch\WikimediaFileUrl;
use PHPUnit\Framework\TestCase;

/**
 * @covers \EmbeddableContent\Fetch\WikimediaFileUrl
 * @license GPL-2.0-or-later
 */
final class WikimediaFileUrlTest extends TestCase {

	/** @return array<string,array{string,bool}> */
	public static function hostProvider(): array {
		return [
			'commons' => [ 'https://commons.wikimedia.org/wiki/File:A.jpg', true ],
			'enwiki' => [ 'https://en.wikipedia.org/wiki/File:A.jpg', true ],
			'upload' => [ 'https://upload.wikimedia.org/wikipedia/commons/A.jpg', true ],
			'wikidata' => [ 'https://www.wikidata.org/wiki/Q42', true ],
			'other' => [ 'https://example.com/image.jpg', false ],
			'subdomain-other' => [ 'https://cdn.notwikimedia.org/x.jpg', false ],
		];
	}

	/** @dataProvider hostProvider */
	public function testIsWikimediaHost( string $url, bool $expected ): void {
		$this->assertSame( $expected, WikimediaFileUrl::isWikimediaHost( $url ) );
	}

	/** @return array<string,array{string,?string}> */
	public static function titleProvider(): array {
		return [
			'wiki-file-underscores' => [
				'https://en.wikipedia.org/wiki/File:Albert_Einstein_1947.jpg',
				'File:Albert Einstein 1947.jpg',
			],
			'wiki-file-spaces' => [ 'https://commons.wikimedia.org/wiki/File:Example.svg', 'File:Example.svg' ],
			'special-filepath' => [
				'https://commons.wikimedia.org/wiki/Special:FilePath/Example.jpg',
				'File:Example.jpg',
			],
			'upload-original' => [
				'https://upload.wikimedia.org/wikipedia/commons/8/85/Example.jpg',
				'File:Example.jpg',
			],
			'upload-thumb' => [
				'https://upload.wikimedia.org/wikipedia/commons/thumb/8/85/Example.jpg/220px-Example.jpg',
				'File:Example.jpg',
			],
			// A transcoded video/audio rendition carries the ORIGINAL file
			// name before the rendition segment — the derivative name is not
			// a Commons title (the lookups missed and fell back to the
			// rate-limited server probe).
			'upload-transcoded-video' => [
				'https://upload.wikimedia.org/wikipedia/commons/transcoded/8/82/Video_of_watch_rotor_turning_in_automatic_wristwatch_%28with_glass_back%29_when_the_watch_is_moved_by_hand_V.2.webm/Video_of_watch_rotor_turning_in_automatic_wristwatch_%28with_glass_back%29_when_the_watch_is_moved_by_hand_V.2.webm.480p.vp9.webm',
				'File:Video of watch rotor turning in automatic wristwatch (with glass back) when the watch is moved by hand V.2.webm',
			],
			'upload-transcoded-audio' => [
				'https://upload.wikimedia.org/wikipedia/commons/transcoded/1/2/Foo.ogg/Foo.ogg.mp3',
				'File:Foo.ogg',
			],
			'upload-query' => [
				'https://upload.wikimedia.org/wikipedia/commons/8/85/Example.jpg?download=1',
				'File:Example.jpg',
			],
			// Percent-encoded file names must be decoded before the title
			// reaches the Commons API — the literal "%28"/"%29" was sent
			// as-is and matched no file (the http-bad-status fallback bug).
			'upload-thumb-encoded-name' => [
				'https://upload.wikimedia.org/wikipedia/commons/thumb/c/c0/Magnus-manske-2024_%28cropped%29.jpg/250px-Magnus-manske-2024_%28cropped%29.jpg?utm_source=fr.wikipedia.org&utm_campaign=parser&utm_content=thumbnail',
				'File:Magnus-manske-2024 (cropped).jpg',
			],
			'wiki-file-encoded' => [
				'https://commons.wikimedia.org/wiki/File:Foo%20Bar%28baz%29.svg',
				'File:Foo Bar(baz).svg',
			],
			'special-filepath-encoded' => [
				'https://commons.wikimedia.org/wiki/Special:FilePath/Foo%20Bar.jpg',
				'File:Foo Bar.jpg',
			],
			'upload-original-encoded' => [
				'https://upload.wikimedia.org/wikipedia/commons/8/85/Foo%20Bar.jpg',
				'File:Foo Bar.jpg',
			],
			'upload-encoded-percent-literal' => [
				'https://upload.wikimedia.org/wikipedia/commons/8/85/100%25.jpg',
				'File:100%.jpg',
			],
			'not-a-file-page' => [ 'https://en.wikipedia.org/wiki/Albert_Einstein', null ],
			'not-wikimedia' => [ 'https://example.com/pic.jpg', null ],
			'no-path' => [ 'https://commons.wikimedia.org', null ],
		];
	}

	/** @dataProvider titleProvider */
	public function testFileTitle( string $url, ?string $expected ): void {
		$this->assertSame( $expected, WikimediaFileUrl::fileTitle( $url ) );
	}

	/** @return array<string,array{string,?string}> */
	public static function originalSvgProvider(): array {
		return [
			// The reported shape: an SVG thumbnail whose rendered PNG must NOT
			// be uploaded under the ".svg" destination name.
			'svg-thumb' => [
				'https://upload.wikimedia.org/wikipedia/commons/thumb/9/96/Parallelogram_law_squares.svg/960px-Parallelogram_law_squares.svg.png?utm_source=en.wikipedia.org&utm_campaign=imageinfo&utm_content=thumbnail',
				'https://upload.wikimedia.org/wikipedia/commons/9/96/Parallelogram_law_squares.svg',
			],
			// thumb.wikimedia.org serves the same renditions; the original is
			// returned on the canonical upload.wikimedia.org host (it 301s
			// originals there).
			'svg-thumb-alias-host' => [
				'https://thumb.wikimedia.org/wikipedia/commons/thumb/9/96/Parallelogram_law_squares.svg/960px-Parallelogram_law_squares.svg.png',
				'https://upload.wikimedia.org/wikipedia/commons/9/96/Parallelogram_law_squares.svg',
			],
			// A language-wiki (non-Commons) SVG thumbnail.
			'svg-thumb-language-repo' => [
				'https://upload.wikimedia.org/wikipedia/en/thumb/a/ab/Local_Logo.svg/220px-Local_Logo.svg.png',
				'https://upload.wikimedia.org/wikipedia/en/a/ab/Local_Logo.svg',
			],
			// Percent-encoded names keep their encoding (this is a FETCH URL,
			// not an API title).
			'svg-thumb-encoded-name' => [
				'https://upload.wikimedia.org/wikipedia/commons/thumb/c/c0/Foo%20Bar%28baz%29.svg/250px-Foo%20Bar%28baz%29.svg.png',
				'https://upload.wikimedia.org/wikipedia/commons/c/c0/Foo%20Bar%28baz%29.svg',
			],
			// A raster thumbnail is left alone (the PNG rendition is the
			// intended, smaller fetch).
			'jpg-thumb' => [
				'https://upload.wikimedia.org/wikipedia/commons/thumb/8/85/Example.jpg/220px-Example.jpg',
				null,
			],
			// An already-original SVG URL is not a rendition.
			'svg-original' => [
				'https://upload.wikimedia.org/wikipedia/commons/9/96/Foo.svg',
				null,
			],
			// A PDF/TIFF rendition is not an SVG.
			'pdf-thumb' => [
				'https://upload.wikimedia.org/wikipedia/commons/thumb/a/ab/Doc.pdf/page1-220px-Doc.pdf.jpg',
				null,
			],
			'not-wikimedia' => [ 'https://example.com/thumb/9/96/Foo.svg/220px-Foo.svg.png', null ],
			'not-a-thumb' => [ 'https://en.wikipedia.org/wiki/File:Foo.svg', null ],
		];
	}

	/** @dataProvider originalSvgProvider */
	public function testOriginalSvgUrl( string $url, ?string $expected ): void {
		$this->assertSame( $expected, WikimediaFileUrl::originalSvgUrl( $url ) );
	}

	/** @return array<string,array{string,bool}> */
	public static function filePageProvider(): array {
		return [
			'wiki-file' => [ 'https://en.wikipedia.org/wiki/File:Einstein_1947.jpg', true ],
			'special-filepath' => [ 'https://en.wikipedia.org/wiki/Special:FilePath/Einstein_1947.jpg', true ],
			'inline-article-page' => [ 'https://en.wikipedia.org/wiki/Albert_Einstein', false ],
			// A CDN URL is the file itself, not a description page.
			'upload-original' => [
				'https://upload.wikimedia.org/wikipedia/commons/8/85/Example.jpg',
				false,
			],
			'not-wikimedia' => [ 'https://example.com/wiki/File:X.jpg', false ],
		];
	}

	/** @dataProvider filePageProvider */
	public function testIsFilePage( string $url, bool $expected ): void {
		$this->assertSame( $expected, WikimediaFileUrl::isFilePage( $url ) );
	}

	/** @return array<string,array{string,bool}> */
	public static function transcodedProvider(): array {
		return [
			'video' => [
				'https://upload.wikimedia.org/wikipedia/commons/transcoded/8/82/Foo.webm/Foo.webm.480p.vp9.webm',
				true,
			],
			'audio' => [
				'https://upload.wikimedia.org/wikipedia/commons/transcoded/1/2/Foo.ogg/Foo.ogg.mp3',
				true,
			],
			'original' => [
				'https://upload.wikimedia.org/wikipedia/commons/8/82/Foo.webm',
				false,
			],
			'thumb' => [
				'https://upload.wikimedia.org/wikipedia/commons/thumb/8/85/Example.jpg/220px-Example.jpg',
				false,
			],
			'not-wikimedia' => [ 'https://example.com/transcoded/8/82/Foo.webm', false ],
		];
	}

	/** @dataProvider transcodedProvider */
	public function testIsTranscodedUrl( string $url, bool $expected ): void {
		$this->assertSame( $expected, WikimediaFileUrl::isTranscodedUrl( $url ) );
	}

	public function testFileQueryUsesTheFilePageOwnWiki(): void {
		// A `/wiki/File:X` URL is an HTML DESCRIPTION page: querying its own
		// wiki resolves a Commons file AND a locally hosted (non-free) one —
		// the Commons API cannot see the latter.
		$query = WikimediaFileUrl::fileQuery( 'https://en.wikipedia.org/wiki/File:Einstein_1947.jpg' );
		$this->assertSame( 'https://en.wikipedia.org/w/api.php', $query['api'] );
		$this->assertSame( 'File:Einstein 1947.jpg', $query['title'] );

		$commons = WikimediaFileUrl::fileQuery( 'https://commons.wikimedia.org/wiki/File:Example.svg' );
		$this->assertSame( 'https://commons.wikimedia.org/w/api.php', $commons['api'] );
	}

	public function testFileQueryUsesCommonsForCdnUrls(): void {
		// A CDN URL names no wiki of its own (a `…/wikipedia/en/…` path IS a
		// local file, but the path alone cannot tell) — Commons answers.
		$query = WikimediaFileUrl::fileQuery(
			'https://upload.wikimedia.org/wikipedia/commons/8/85/Example.jpg'
		);
		$this->assertSame( 'https://commons.wikimedia.org/w/api.php', $query['api'] );
		$this->assertSame( 'File:Example.jpg', $query['title'] );
	}

	public function testFileQueryResolvesATranscodedRenditionToItsOriginalTitle(): void {
		$query = WikimediaFileUrl::fileQuery(
			'https://upload.wikimedia.org/wikipedia/commons/transcoded/1/2/Foo.ogg/Foo.ogg.mp3'
		);
		$this->assertSame( 'https://commons.wikimedia.org/w/api.php', $query['api'] );
		$this->assertSame( 'File:Foo.ogg', $query['title'] );
	}

	public function testFileQueryIsNullForNonFileUrls(): void {
		$this->assertNull( WikimediaFileUrl::fileQuery( 'https://en.wikipedia.org/wiki/Albert_Einstein' ) );
		$this->assertNull( WikimediaFileUrl::fileQuery( 'https://example.com/x.jpg' ) );
	}
}
