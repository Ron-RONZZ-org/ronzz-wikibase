<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use LibreScienceTools\Spec\ContentLint;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../extensions/SimpleMathJax/MathDelimiterScan.php';
require_once __DIR__ . '/../../extensions/LibreScienceTools/includes/Spec/ContentLint.php';

/**
 * Guards the tracked wiki pages (wiki_pages/: MediaWiki: and Template:
 * pages) against the content lint rules: unbalanced math delimiters, colour
 * literals in inline styles (must use MediaWiki:Common.css classes or
 * var(--token, fallback)) and !important. Uses the same engine as the wiki
 * surfaces (action=wbcontentlint, Special:ContentLint, the edit-form banner),
 * and honours the same [[Category:noLint]] opt-out.
 *
 * @license GPL-2.0-or-later
 */
final class WikiPagesContentLintTest extends TestCase {

	public function testWikiPagesAreContentLintClean(): void {
		$root = __DIR__ . '/../../wiki_pages';
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
		);
		$violations = [];
		$checked = 0;
		foreach ( $iterator as $file ) {
			if ( !$file->isFile() || $file->getExtension() !== 'wiki' ) {
				continue;
			}
			$checked++;
			$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
			$report = ContentLint::lint( (string)file_get_contents( $file->getPathname() ) );
			if ( $report['optedOut'] ) {
				continue;
			}
			foreach ( $report['problems'] as $problem ) {
				$violations[] = sprintf(
					'%s:%d:%d [%s] %s — %s',
					$relative,
					$problem['line'],
					$problem['column'],
					$problem['rule'],
					$problem['messageKey'],
					$problem['excerpt']
				);
			}
		}
		$this->assertGreaterThan( 50, $checked, 'wiki_pages/ scan found almost no .wiki files' );
		$this->assertSame(
			[],
			$violations,
			"Content lint problems in wiki_pages/ (use Common.css classes or var(--token, fallback); "
				. "fix unbalanced math; or opt out with [[Category:noLint]]):\n"
				. implode( "\n", $violations )
		);
	}

	public function testTemplatesUseThemeTokenClasses(): void {
		$styleLayer = (string)file_get_contents( __DIR__ . '/../../wiki_pages/Template/Style layer.wiki' );
		$this->assertStringContainsString( 'class="wb-style-layer"', $styleLayer );
		$this->assertStringNotContainsString( '#36c', $styleLayer );
		$book = (string)file_get_contents( __DIR__ . '/../../wiki_pages/Template/Book.wiki' );
		$this->assertStringContainsString( 'class="wb-source-banner"', $book );
		$this->assertStringContainsString( 'class="wb-infobox-title"', $book );
		$translation = (string)file_get_contents( __DIR__ . '/../../wiki_pages/Template/Translation.wiki' );
		$this->assertStringContainsString( 'class="translation-banner"', $translation );
		$this->assertStringNotContainsString( 'style=', $translation );
	}
}
