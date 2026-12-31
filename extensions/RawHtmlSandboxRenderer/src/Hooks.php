<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\RawHtmlSandboxRenderer;

use MediaWiki\Config\Config;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\EditPage\EditPage;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Generic page-view / edit-preview rendering for registered HTML document
 * pages. Embedding extensions (Animations, Lego, …) only register rules and
 * optional page-view extras.
 *
 * @license GPL-2.0-or-later
 */
final class Hooks {

	private static bool $previewActive = false;

	public function __construct(
		private readonly Config $config,
		private readonly DocumentRuleRegistry $rules
	) {
	}

	public function onParserFirstCallInit( Parser $parser ): void {
		$parser->setHook( 'document-preview', [ $this, 'renderDocumentPreview' ] );
	}

	/** Show preview of a document page as the rendered document, not raw text. */
	public function onEditPageGetPreviewContent( $editPage, &$content ): void {
		if ( !$editPage instanceof EditPage ) {
			return;
		}
		$title = $editPage->getTitle();
		if ( $title === null || $this->rules->forTitle( $title ) === null ) {
			return;
		}
		if ( !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( !DocumentMetadata::looksLikeHtml( $text ) ) {
			return;
		}
		self::$previewActive = true;
		try {
			$content = new WikitextContent( '<document-preview>' . $text . '</document-preview>' );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'RawHtmlSandboxRenderer preview content failed: ' . $e->getMessage() );
		}
	}

	/**
	 * @param string|null $input
	 * @param array<string,string> $args
	 * @param Parser $parser
	 * @param mixed $frame
	 */
	public function renderDocumentPreview( $input, array $args, Parser $parser, $frame ): string {
		if ( !self::$previewActive ) {
			return '';
		}
		$text = (string)$input;
		if ( !DocumentMetadata::looksLikeHtml( $text ) ) {
			return '';
		}
		try {
			[ $width, $height ] = DocumentEmbed::resolveSize(
				null,
				null,
				DocumentMetadata::extractViewport( $text ),
				(int)$this->config->get( 'RawHtmlSandboxRendererDefaultWidth' ),
				(int)$this->config->get( 'RawHtmlSandboxRendererDefaultHeight' )
			);
			$csp = DocumentCsp::forConfigValues(
				(string)$this->config->get( 'Server' ),
				$this->scriptSources(),
				$this->styleSources(),
				$this->imageSources(),
				$this->fontSources()
			);
			$document = DocumentMetadata::withCspMeta( $text, $csp );
			$parser->getOutput()->addModuleStyles( [ 'ext.rawhtmlsandboxrenderer' ] );
			return Html::element( 'iframe', [
				'class' => 'rawhtml-document-frame rawhtml-document-preview-frame',
				'srcdoc' => $document,
				'width' => (string)$width,
				'height' => (string)$height,
				'style' => 'aspect-ratio: ' . $width . ' / ' . $height,
				'sandbox' => $this->sandbox(),
				'referrerpolicy' => 'no-referrer',
				'frameborder' => '0',
				'title' => 'Document preview',
			] );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'RawHtmlSandboxRenderer preview failed: ' . $e->getMessage() );
			return Html::errorBox( 'Document preview failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Render a registered document page as a sandboxed iframe on its own
	 * wiki page view (Edit / action=raw keep the source).
	 */
	public function onArticleViewHeader( $article, &$outputDone, &$pcache ): void {
		if ( !$article instanceof \MediaWiki\Page\Article ) {
			return;
		}
		$title = $article->getTitle();
		if ( $title === null ) {
			return;
		}
		$rule = $this->rules->forTitle( $title );
		if ( $rule === null ) {
			return;
		}
		$page = $article->getPage();
		$revision = $page->getRevisionRecord();
		$content = $page->getContent();
		if ( $revision === null || !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( !DocumentMetadata::looksLikeHtml( $text ) ) {
			return;
		}

		$infoTitle = $rule->infoTitle( $title );
		$info = $this->documentInfo( $title, $infoTitle );

		[ $width, $height ] = DocumentEmbed::resolveSize(
			null,
			null,
			DocumentMetadata::extractViewport( $text ),
			(int)$this->config->get( 'RawHtmlSandboxRendererDefaultWidth' ),
			(int)$this->config->get( 'RawHtmlSandboxRendererDefaultHeight' )
		);
		$frameUrl = DocumentEmbed::frameSrcForTitle(
			SpecialPage::getTitleFor( 'RawHtmlFrame' )->getLocalURL(),
			$title,
			$revision->getId()
		);
		$frameUrl .= ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'credit='
			. rawurlencode( $info['frameCredit']['version'] ?? 'none' );
		$openUrl = $frameUrl . ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'full=1';
		$caption = DocumentMetadata::extractTitle( $text ) ?? $title->getText();
		$description = DocumentMetadata::extractDescription( $text );
		$iframe = Html::element( 'iframe', DocumentEmbed::iframeAttributes(
			$frameUrl,
			$width,
			$height,
			$this->sandbox(),
			$description !== null ? $caption . ' — ' . $description : $caption
		) );
		// Below the rendered document: "Open in new tab" (the full-size
		// frame endpoint, same as the Animation: title-bar action). The
		// button reuses the shared toolbar-button primitive.
		$openLink = Html::rawElement(
			'p',
			[ 'class' => 'rawhtml-document-open' ],
			Html::element(
				'a',
				[
					'class' => 'wb-embed-toolbar-btn rawhtml-document-open-link',
					'href' => $openUrl,
					'target' => '_blank',
					'rel' => 'noopener noreferrer',
				],
				$article->getContext()->msg( 'rawhtmlsandboxrenderer-open-newtab' )->text()
			)
		);
		// DocumentEmbed uses animation-* classes; keep its CSS module too.
		$output = $article->getContext()->getOutput();
		$output->addHTML( Html::rawElement(
			'div',
			[
				'class' => 'rawhtml-document-embed rawhtml-document-page-frame',
				'style' => DocumentEmbed::containerStyle( $width ),
			],
			$iframe . $openLink
		) );
		if ( $info['pageInfoHtml'] !== '' ) {
			$output->addHTML( $info['pageInfoHtml'] );
			$output->addModuleStyles( 'ext.libreScienceTools.imagecredit' );
		}
		$output->addModuleStyles( [
			'ext.rawhtmlsandboxrenderer',
			'ext.animations',
			'ext.libreScienceTools.toolbarbutton',
		] );
		MediaWikiServices::getInstance()->getHookContainer()->run(
			'RawHtmlSandboxRendererPageView',
			[ $title, $infoTitle, $output ]
		);
		$outputDone = true;
	}

	/**
	 * Collect the DocumentInfo provider output (frame credit / page info).
	 *
	 * @return array{frameCredit:?array,pageInfoHtml:string,pageLink:?array}
	 */
	private function documentInfo( Title $documentTitle, Title $infoTitle ): array {
		$result = [ 'frameCredit' => null, 'pageInfoHtml' => '', 'pageLink' => null ];
		MediaWikiServices::getInstance()->getHookContainer()->run(
			'RawHtmlSandboxRendererDocumentInfo',
			[ $documentTitle, $infoTitle, &$result ]
		);
		return $result;
	}

	public function sandbox(): string {
		return (string)$this->config->get( 'RawHtmlSandboxRendererSandbox' );
	}

	/** @return string[] */
	public function scriptSources(): array {
		return array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererScriptSources' ),
			(array)$this->config->get( 'AnimationScriptSources' )
		) ) );
	}

	/** @return string[] */
	public function styleSources(): array {
		return array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererStyleSources' ),
			(array)$this->config->get( 'AnimationStyleSources' )
		) ) );
	}

	/** @return string[] */
	public function imageSources(): array {
		return array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererImageSources' ),
			(array)$this->config->get( 'AnimationImageSources' )
		) ) );
	}

	/** @return string[] */
	public function fontSources(): array {
		return array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererFontSources' ),
			(array)$this->config->get( 'AnimationFontSources' )
		) ) );
	}

}
