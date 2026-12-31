<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use MediaWiki\Extension\Animations\Spec\SimulateAssets;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\Animations\Spec\SimulateAssets
 * @license GPL-2.0-or-later
 */
final class SimulateAssetsTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/simulate-assets-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/katex-0.19.6/fonts', 0777, true );
		file_put_contents( $this->dir . '/lssim-1.0.0.js', 'console.log(1)' );
		file_put_contents( $this->dir . '/contract.json', '{}' );
		file_put_contents( $this->dir . '/katex-0.19.6/katex.min.js', 'k' );
		file_put_contents( $this->dir . '/katex-0.19.6/katex.min.css', 'c' );
		file_put_contents( $this->dir . '/katex-0.19.6/fonts/KaTeX_Main-Regular.woff2', 'f' );
		file_put_contents( $this->dir . '/secret.txt', 'nope' );
	}

	protected function tearDown(): void {
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $this->dir );
	}

	public function testResolvesAllowedRuntimeAndKaTeXAssets(): void {
		$runtime = SimulateAssets::resolve( $this->dir, 'lssim-1.0.0.js' );
		$this->assertNotNull( $runtime );
		$this->assertSame( 'text/javascript; charset=utf-8', $runtime['mime'] );

		$css = SimulateAssets::resolve( $this->dir, 'katex-0.19.6/katex.min.css' );
		$this->assertNotNull( $css );
		$this->assertSame( 'text/css; charset=utf-8', $css['mime'] );

		$font = SimulateAssets::resolve( $this->dir, 'katex-0.19.6/fonts/KaTeX_Main-Regular.woff2' );
		$this->assertNotNull( $font );
		$this->assertSame( 'font/woff2', $font['mime'] );

		$contract = SimulateAssets::resolve( $this->dir, 'contract.json' );
		$this->assertNotNull( $contract );
		$this->assertSame( 'application/json; charset=utf-8', $contract['mime'] );
	}

	public function testRejectsTraversalAndUnknownFiles(): void {
		$this->assertNull( SimulateAssets::resolve( $this->dir, '../secret.txt' ) );
		$this->assertNull( SimulateAssets::resolve( $this->dir, 'secret.txt' ) );
		$this->assertNull( SimulateAssets::resolve( $this->dir, 'lssim-1.0.0.js/../../secret.txt' ) );
		$this->assertNull( SimulateAssets::resolve( $this->dir, '' ) );
		$this->assertNull( SimulateAssets::resolve( $this->dir, 'katex-0.19.6/fonts/..%2fsecret.txt' ) );
	}

	public function testMissingAllowedFileIsNull(): void {
		$this->assertNull( SimulateAssets::resolve( $this->dir, 'lssim-2.0.0.js' ) );
	}

}
