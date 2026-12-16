<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards the ResourceLoader dependency wiring that is invisible to the
 * server-rendered HTML: sectionactions.js uses mw.embeddableContent.mentionContext
 * (right-click menu), so the module must declare mentioncontext as a
 * dependency or the controls silently fail on pages that do not load
 * contentpagetoolbar (User:, Help:, …).
 *
 * @license GPL-2.0-or-later
 */
final class ResourceModuleDependenciesTest extends TestCase {

	private function modules(): array {
		$json = file_get_contents(
			__DIR__ . '/../../extensions/EmbeddableContent/extension.json'
		);
		$this->assertIsString( $json );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );
		return $data['ResourceModules'];
	}

	public function testSectionActionsDependsOnMentionContext(): void {
		$modules = $this->modules();
		$this->assertArrayHasKey( 'ext.embeddableContent.sectionactions', $modules );
		$this->assertContains(
			'ext.embeddableContent.mentioncontext',
			$modules['ext.embeddableContent.sectionactions']['dependencies']
		);
	}

	public function testContentFormPreviewUsesSharedAttributionModule(): void {
		$modules = $this->modules();
		$this->assertArrayHasKey( 'ext.embeddableContent.attribution', $modules );
		$this->assertContains(
			'ext.embeddableContent.attribution',
			$modules['ext.embeddableContent.contentformpreview']['dependencies']
		);
	}

	public function testContentPageToolbarDependsOnMentionContext(): void {
		$modules = $this->modules();
		$this->assertContains(
			'ext.embeddableContent.mentioncontext',
			$modules['ext.embeddableContent.contentpagetoolbar']['dependencies']
		);
	}

	public function testMathRendererModulesWiring(): void {
		$modules = $this->modules();
		$this->assertContains(
			'ext.CookieConsent',
			$modules['ext.embeddableContent.mathrenderer']['dependencies']
		);
		$this->assertContains(
			'ext.embeddableContent.mathmenu',
			$modules['ext.embeddableContent.katex']['dependencies']
		);
		$this->assertContains(
			'ext.embeddableContent.katex',
			$modules['ext.embeddableContent.contentmath']['dependencies']
		);
	}

	public function testLlmContextDependsOnToolbar(): void {
		$modules = $this->modules();
		$this->assertContains(
			'ext.embeddableContent.toolbar',
			$modules['ext.embeddableContent.llmcontext']['dependencies']
		);
		$this->assertContains(
			'embeddablecontent-contentpage-llmcontext',
			$modules['ext.embeddableContent.llmcontext']['messages']
		);
	}

}
