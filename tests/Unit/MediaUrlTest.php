<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use EmbeddableContent\Media\MediaUrl;
use PHPUnit\Framework\TestCase;

/**
 * @license GPL-2.0-or-later
 */
final class MediaUrlTest extends TestCase {

	/** @return iterable<string,array{string,string,bool,string}> */
	public static function versionProvider(): iterable {
		yield 'plain URL' => [
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg',
			'20261210151820',
			true,
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg?_=20261210151820',
		];
		yield 'existing query' => [
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg?format=original',
			'20261210151820',
			true,
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg?format=original&_=20261210151820',
		];
		yield 'already versioned' => [
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg?_=20261210151820',
			'20261211023028',
			true,
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg?_=20261210151820',
		];
		yield 'fragment stays last' => [
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg#frag',
			'20261210151820',
			true,
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg?_=20261210151820#frag',
		];
		yield 'foreign repo untouched' => [
			'https://upload.wikimedia.org/wikipedia/commons/8/80/Foo.svg',
			'20261210151820',
			false,
			'https://upload.wikimedia.org/wikipedia/commons/8/80/Foo.svg',
		];
		yield 'empty URL' => [ '', '20261210151820', true, '' ];
		yield 'empty timestamp' => [
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg',
			'',
			true,
			'https://wikibase.ronzz.org/images/a/a4/Foo.svg',
		];
	}

	/** @dataProvider versionProvider */
	public function testVersionRaw( string $url, string $timestamp, bool $local, string $expected ): void {
		$this->assertSame( $expected, MediaUrl::versionRaw( $url, $timestamp, $local ) );
	}

	/** @return iterable<string,array{string,string}> */
	public static function srcSetProvider(): iterable {
		yield 'densities' => [
			'/images/thumb/1/1b/Foo.png/250px-Foo.png 1.5x, /images/thumb/1/1b/Foo.png/500px-Foo.png 2x',
			'/images/thumb/1/1b/Foo.png/250px-Foo.png?_=20261210151820 1.5x, '
				. '/images/thumb/1/1b/Foo.png/500px-Foo.png?_=20261210151820 2x',
		];
		yield 'widths' => [
			'/images/thumb/1/1b/Foo.png/300px-Foo.png 300w, /images/thumb/1/1b/Foo.png/600px-Foo.png 600w',
			'/images/thumb/1/1b/Foo.png/300px-Foo.png?_=20261210151820 300w, '
				. '/images/thumb/1/1b/Foo.png/600px-Foo.png?_=20261210151820 600w',
		];
		yield 'already versioned candidate' => [
			'/images/thumb/1/1b/Foo.png/250px-Foo.png?_=20260101000000 1x, /images/thumb/1/1b/Foo.png/500px-Foo.png 2x',
			'/images/thumb/1/1b/Foo.png/250px-Foo.png?_=20260101000000 1x, '
				. '/images/thumb/1/1b/Foo.png/500px-Foo.png?_=20261210151820 2x',
		];
		yield 'empty' => [ '', '' ];
	}

	/** @dataProvider srcSetProvider */
	public function testVersionSrcSetRaw( string $srcset, string $expected ): void {
		$this->assertSame(
			$expected,
			MediaUrl::versionSrcSetRaw( $srcset, '20261210151820', true )
		);
	}

	public function testVersionSrcSetRawForeign(): void {
		$srcset = 'https://upload.wikimedia.org/a.png 2x';
		$this->assertSame(
			$srcset,
			MediaUrl::versionSrcSetRaw( $srcset, '20261210151820', false )
		);
	}

	public function testIsVersioned(): void {
		$this->assertTrue( MediaUrl::isVersioned( '/a.png?_=123' ) );
		$this->assertTrue( MediaUrl::isVersioned( '/a.png?x=1&_=123' ) );
		$this->assertFalse( MediaUrl::isVersioned( '/a.png' ) );
		$this->assertFalse( MediaUrl::isVersioned( '/a.png?x=1' ) );
	}
}
