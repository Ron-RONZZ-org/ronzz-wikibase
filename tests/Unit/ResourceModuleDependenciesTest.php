<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards the ResourceLoader dependency wiring that is invisible to the
 * server-rendered HTML: the section icon toolbar reuses the shared
 * llm-context option copier (`ext.libreScienceTools.llmcontext`) and the
 * Codex icon masks (`ext.libreScienceTools.icons`), so those modules must be
 * declared dependencies; the copy-mention right-click menu stays on the
 * page-level title toolbar only (contentpagetoolbar keeps mentioncontext).
 *
 * @license GPL-2.0-or-later
 */
final class ResourceModuleDependenciesTest extends TestCase {

	private function modules(): array {
		$json = file_get_contents(
			__DIR__ . '/../../extensions/LibreScienceTools/extension.json'
		);
		$this->assertIsString( $json );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );
		return $data['ResourceModules'];
	}

	public function testSectionActionsDependsOnIconsAndLlmContext(): void {
		$modules = $this->modules();
		$this->assertArrayHasKey( 'ext.libreScienceTools.sectionactions', $modules );
		$deps = $modules['ext.libreScienceTools.sectionactions']['dependencies'];
		$this->assertContains( 'ext.libreScienceTools.icons', $deps );
		$this->assertContains( 'ext.libreScienceTools.llmcontext', $deps );
		$this->assertNotContains( 'ext.libreScienceTools.mentioncontext', $deps );
	}

	public function testPageActionsDependsOnIcons(): void {
		$modules = $this->modules();
		$this->assertArrayHasKey( 'ext.libreScienceTools.pageactions', $modules );
		$module = $modules['ext.libreScienceTools.pageactions'];
		$this->assertContains( 'ext.libreScienceTools.icons', $module['dependencies'] );
		$this->assertSame( [ 'pageactions.js' ], $module['scripts'] );
		$this->assertSame( [ 'pageactions.css' ], $module['styles'] );
		$this->assertSame( [ 'desktop' ], $module['targets'] );
	}

	public function testMediaViewerDependsOnIconsAndNotification(): void {
		$modules = $this->modules();
		$deps = $modules['ext.libreScienceTools.mediaviewer']['dependencies'];
		$this->assertContains( 'ext.libreScienceTools.icons', $deps );
		$this->assertContains( 'mediawiki.notification', $deps );
	}

	public function testContentFormPreviewUsesSharedAttributionModule(): void {
		$modules = $this->modules();
		$this->assertArrayHasKey( 'ext.libreScienceTools.attribution', $modules );
		$this->assertContains(
			'ext.libreScienceTools.attribution',
			$modules['ext.libreScienceTools.contentformpreview']['dependencies']
		);
	}

	public function testContentPageToolbarDependsOnMentionContext(): void {
		$modules = $this->modules();
		$this->assertContains(
			'ext.libreScienceTools.mentioncontext',
			$modules['ext.libreScienceTools.contentpagetoolbar']['dependencies']
		);
	}

	public function testMathRendererModulesWiring(): void {
		$modules = $this->modules();
		$this->assertContains(
			'ext.CookieConsent',
			$modules['ext.libreScienceTools.mathrenderer']['dependencies']
		);
		$this->assertContains(
			'ext.libreScienceTools.mathmenu',
			$modules['ext.libreScienceTools.katex']['dependencies']
		);
		$this->assertContains(
			'ext.libreScienceTools.katex',
			$modules['ext.libreScienceTools.contentmath']['dependencies']
		);
	}

	public function testLlmContextDependsOnToolbar(): void {
		$modules = $this->modules();
		$this->assertContains(
			'ext.libreScienceTools.toolbar',
			$modules['ext.libreScienceTools.llmcontext']['dependencies']
		);
		$this->assertContains(
			'libresciencetools-contentpage-llmcontext',
			$modules['ext.libreScienceTools.llmcontext']['messages']
		);
	}

}
