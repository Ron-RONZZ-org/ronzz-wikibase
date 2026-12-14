<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

use MediaWiki\Config\Config;
use MediaWiki\Content\TextContent;
use MediaWiki\Html\Html;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\Parser;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;

/**
 * Registers `{{#animation:Page}}`.
 *
 * The animation itself is content: a full HTML document in the `Animation:`
 * namespace, served into a sandboxed iframe by Special:AnimationFrame. This
 * hook only emits the embed — it never interprets the document, so adding an
 * animation needs no code change and no deploy.
 *
 * @license GPL-2.0-or-later
 */
final class Hooks {

	/**
	 * True while an edit-page preview is being rendered. The
	 * `<animation-preview>` tag is internal to the preview (set by
	 * onEditPageGetPreviewContent); a page that writes the tag directly gets
	 * nothing.
	 */
	private static bool $previewActive = false;

	public function __construct(
		private readonly Config $config,
		private readonly WikiPageFactory $wikiPageFactory
	) {
	}

	public function onParserFirstCallInit( Parser $parser ): void {
		$parser->setFunctionHook( 'animation', [ $this, 'renderAnimation' ] );
		// A TAG, not a #function: the tag body is the raw unsaved document,
		// so it needs no magic word and cannot be confused with wikitext.
		$parser->setHook( 'animation-preview', [ $this, 'renderAnimationPreview' ] );
	}

	/**
	 * Make "Show preview" render the animation instead of its source. The
	 * Animation: content model is plain text, so core's preview would show
	 * the raw HTML. Replace the preview content with the internal
	 * `<animation-preview>` tag; it renders the body in a sandboxed `srcdoc`
	 * frame carrying the SAME CSP the real frame gets from
	 * Special:AnimationFrame.
	 *
	 * @param mixed $editPage
	 * @param mixed $content Content (replaced with WikitextContent)
	 */
	public function onEditPageGetPreviewContent( $editPage, &$content ): void {
		if ( !$editPage instanceof \MediaWiki\EditPage\EditPage ) {
			return;
		}
		$title = $editPage->getTitle();
		if ( $title === null || $title->getNamespace() !== AnimationNamespaces::id() ) {
			return;
		}
		if ( !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( !AnimationDocument::looksLikeHtml( $text ) ) {
			return;
		}
		self::$previewActive = true;
		try {
			$content = new \MediaWiki\Content\WikitextContent(
				'<animation-preview>' . $text . '</animation-preview>'
			);
		} catch ( \Throwable $e ) {
			wfLogWarning( 'Animations preview content failed: ' . $e->getMessage() );
		}
	}

	/**
	 * `<animation-preview>raw document</animation-preview>` → the sandboxed
	 * preview frame. Only valid during an edit-page preview.
	 *
	 * @param string|null $input the unsaved HTML document
	 * @param array<string,string> $args unused
	 * @param Parser $parser
	 * @param mixed $frame unused
	 * @return string HTML
	 */
	public function renderAnimationPreview( $input, array $args, Parser $parser, $frame ): string {
		if ( !self::$previewActive ) {
			return '';
		}
		$text = (string)$input;
		if ( !AnimationDocument::looksLikeHtml( $text ) ) {
			return '';
		}
		try {
		[ $width, $height ] = AnimationEmbed::resolveSize(
			null,
			null,
			AnimationDocument::extractViewport( $text ),
			(int)$this->config->get( 'AnimationDefaultWidth' ),
			(int)$this->config->get( 'AnimationDefaultHeight' )
		);
		$csp = AnimationCsp::forConfigValues(
			(string)$this->config->get( 'Server' ),
			(array)$this->config->get( 'AnimationScriptSources' ),
			(array)$this->config->get( 'AnimationStyleSources' ),
			(array)$this->config->get( 'AnimationImageSources' )
		);
		$document = AnimationDocument::withCspMeta( $text, $csp );
		$parser->getOutput()->addModuleStyles( [ 'ext.animations' ] );
		return Html::element( 'iframe', [
			'class' => 'animation-frame animation-preview-frame',
			'srcdoc' => $document,
			'width' => (string)$width,
			'height' => (string)$height,
			'style' => 'aspect-ratio: ' . $width . ' / ' . $height,
			'sandbox' => (string)$this->config->get( 'AnimationSandbox' ),
			'referrerpolicy' => 'no-referrer',
			'frameborder' => '0',
			'title' => 'Animation preview',
		] );
		} catch ( \Throwable $e ) {
			wfLogWarning( 'Animations preview render failed: ' . $e->getMessage() );
			return Html::errorBox( 'Animation preview failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Show the animation ON ITS OWN PAGE (action=view): render the document
	 * in the same sandboxed frame the embeds use, instead of the raw source
	 * as a <pre>. The source stays available through "Edit" and action=raw.
	 *
	 * Only a complete HTML document is treated this way; a `.js` library page
	 * and a plain docs page keep the normal raw view.
	 *
	 * @param \MediaWiki\Page\Article $article
	 * @param mixed &$outputDone set to true to suppress the normal article body
	 * @param mixed &$pcache
	 */
	public function onArticleViewHeader( $article, &$outputDone, &$pcache ): void {
		if ( !$article instanceof \MediaWiki\Page\Article ) {
			return;
		}
		$title = $article->getTitle();
		if ( $title === null || $title->getNamespace() !== AnimationNamespaces::id() ) {
			return;
		}
		$page = $article->getPage();
		$revision = $page->getRevisionRecord();
		$content = $page->getContent();
		if ( $revision === null || !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( !AnimationDocument::looksLikeHtml( $text ) ) {
			return;
		}

		[ $width, $height ] = AnimationEmbed::resolveSize(
			null,
			null,
			AnimationDocument::extractViewport( $text ),
			(int)$this->config->get( 'AnimationDefaultWidth' ),
			(int)$this->config->get( 'AnimationDefaultHeight' )
		);
		$frameUrl = AnimationEmbed::frameSrc(
			SpecialPage::getTitleFor( 'AnimationFrame' )->getLocalURL(),
			$title->getDBkey(),
			$revision->getId()
		);
		// The page view's iframe is not parser-cached; recompute the credit
		// version per request so the frame URL tracks the item's facts.
		$frameCredit = self::frameCredit( $title, null );
		$frameUrl .= ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'credit='
			. rawurlencode( $frameCredit['version'] ?? 'none' );
		$caption = AnimationDocument::extractTitle( $text ) ?? $title->getText();
		$description = AnimationDocument::extractDescription( $text );
		$iframe = Html::element( 'iframe', AnimationEmbed::iframeAttributes(
			$frameUrl,
			$width,
			$height,
			(string)$this->config->get( 'AnimationSandbox' ),
			$description !== null ? $caption . ' — ' . $description : $caption
		) );
		$credit = self::creditHtml( $title, null );
		$metadata = self::metadataHtml( $title );
		$output = $article->getContext()->getOutput();
		$output->addHTML( Html::rawElement(
			'div',
			[
				'class' => 'animation-embed animation-page-frame',
				'style' => AnimationEmbed::containerStyle( $width ),
			],
			$iframe
		) );
		if ( $metadata !== '' ) {
			$output->addHTML( $metadata );
			$output->addModuleStyles( 'ext.embeddableContent.imagecredit' );
		} elseif ( $credit !== '' ) {
			$output->addHTML( Html::rawElement( 'p', [ 'class' => 'animation-credit-line' ], $credit ) );
		}
		$output->addModuleStyles( 'ext.animations' );
		$output->addModules( 'ext.animations.page' );
		$output->addJsConfigVars( 'wbAnimationEmbedSnippet', '{{#animation:' . $title->getText() . '}}' );
		// `download=1` lets EmbeddableContent's raw hook centre the downloaded
		// document; the plain action=raw source stays uncentred.
		$output->addJsConfigVars(
			'wbAnimationSourceUrl',
			$title->getLocalURL( [ 'action' => 'raw', 'download' => '1' ] )
		);
		$output->addJsConfigVars( 'wbAnimationDownloadName', AnimationDocument::downloadName( $title->getDBkey() ) );
		// The full-size frame (`full=1`) the embed caption's "Open full size"
		// link uses — the page toolbar opens the same view in a new tab.
		$output->addJsConfigVars(
			'wbAnimationOpenUrl',
			$frameUrl . ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'full=1'
		);
		$outputDone = true;
	}

	/**
	 * Keep the `Animation:` namespace closed: a page may be renamed WITHIN
	 * the namespace, but never moved into or out of it.
	 *
	 * The sitelinked item is the page's identity (the page title is only its
	 * address), so a cross-namespace move would strand the item and leave the
	 * new title without one. A rename inside the namespace is handled by
	 * EmbeddableContent's `PageMoveComplete` sync.
	 *
	 * Covers Special:MovePage, action=move and the MCP move-page tool (all go
	 * through MovePage::isValidMove).
	 *
	 * @param mixed $oldTitle the old Title
	 * @param mixed $newTitle the new Title
	 * @param mixed $status Status collecting the error
	 * @return bool false to abort the move
	 */
	public function onMovePageIsValidMove( $oldTitle, $newTitle, $status ): bool {
		// The hook params are untyped in MW 1.46's interface.
		if ( !$oldTitle instanceof Title || !$newTitle instanceof Title || !$status instanceof Status ) {
			return true;
		}
		$namespace = AnimationNamespaces::id();
		$fromAnimation = $oldTitle->getNamespace() === $namespace;
		$toAnimation = $newTitle->getNamespace() === $namespace;
		if ( $fromAnimation === $toAnimation ) {
			return true;
		}
		$status->fatal( 'animations-move-outside-namespace' );
		return false;
	}

	/**
	 * Render `{{#animation:Page|width=720|height=520}}`.
	 *
	 * @param string ...$args the page name, then any named arguments
	 * @return array{0:string,isHTML:true,noparse:true}
	 */
	public function renderAnimation( Parser $parser, ...$args ): array {
		$pageArg = trim( (string)( $args[0] ?? '' ) );
		if ( $pageArg === '' ) {
			return self::error( $parser, 'animations-error-no-page' );
		}

		$sizes = [];
		foreach ( array_slice( $args, 1 ) as $rawArg ) {
			$arg = trim( (string)$rawArg );
			if ( $arg === '' ) {
				continue;
			}
			if ( !str_contains( $arg, '=' ) ) {
				return self::error( $parser, 'animations-error-unknown-arg', $arg );
			}
			[ $key, $value ] = explode( '=', $arg, 2 );
			$key = strtolower( trim( $key ) );
			if ( $key !== 'width' && $key !== 'height' ) {
				return self::error( $parser, 'animations-error-unknown-arg', $key );
			}
			$value = trim( $value );
			if ( !ctype_digit( $value ) || !AnimationEmbed::isValidSize( (int)$value ) ) {
				return self::error(
					$parser,
					'animations-error-bad-size',
					(string)AnimationEmbed::MAX_SIZE
				);
			}
			$sizes[$key] = (int)$value;
		}

		$title = $this->resolveAnimationTitle( $pageArg );
		if ( $title === null ) {
			return self::error( $parser, 'animations-error-bad-title', $pageArg );
		}

		$wikiPage = $this->wikiPageFactory->newFromTitle( $title );
		$revision = $wikiPage->getRevisionRecord();
		$content = $wikiPage->getContent();

		if ( $revision === null || $content === null ) {
			// Register the dependency even for a redlink, so creating the
			// animation purges every article that embeds it.
			$parser->getOutput()->addTemplate( $title, 0, 0 );
			$parser->getOutput()->addModuleStyles( [ 'ext.animations' ] );
			return self::error(
				$parser,
				'animations-error-missing',
				[],
				Html::element(
					'a',
					[ 'href' => $title->getFullURL( [ 'action' => 'edit' ] ) ],
					$title->getPrefixedText()
				)
			);
		}

		if ( !$content instanceof TextContent ) {
			return self::error(
				$parser,
				'animations-error-model',
				$content->getModel()
			);
		}

		$text = $content->getText();
		if ( trim( $text ) === '' ) {
			$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revision->getId() );
			$parser->getOutput()->addModuleStyles( [ 'ext.animations' ] );
			return self::error( $parser, 'animations-error-empty', $title->getPrefixedText() );
		}

		[ $width, $height ] = AnimationEmbed::resolveSize(
			$sizes['width'] ?? null,
			$sizes['height'] ?? null,
			AnimationDocument::extractViewport( $text ),
			(int)$this->config->get( 'AnimationDefaultWidth' ),
			(int)$this->config->get( 'AnimationDefaultHeight' )
		);

		$frameUrl = AnimationEmbed::frameSrc(
			SpecialPage::getTitleFor( 'AnimationFrame' )->getLocalURL(),
			$title->getDBkey(),
			$revision->getId()
		);
		// Pin the in-frame authorship line's version into the frame URL: the
		// frame is cached immutably per URL, so a credit change must produce a
		// new URL. `frameCredit` registers the item as a parser dependency, so
		// editing the item re-parses embedding articles too.
		$frameCredit = AnimationDocument::looksLikeHtml( $text )
			? self::frameCredit( $title, $parser )
			: null;
		$frameUrl .= ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'credit='
			. rawurlencode( $frameCredit['version'] ?? 'none' );

		$caption = AnimationDocument::extractTitle( $text ) ?? $title->getText();
		$description = AnimationDocument::extractDescription( $text );

		$iframe = Html::element( 'iframe', AnimationEmbed::iframeAttributes(
			$frameUrl,
			$width,
			$height,
			(string)$this->config->get( 'AnimationSandbox' ),
			$description !== null ? $caption . ' — ' . $description : $caption
		) );

		$captionHtml = Html::element( 'span', [ 'class' => 'animation-caption-title' ], $caption );
		if ( $description !== null ) {
			$captionHtml .= ' ' . Html::element( 'span', [ 'class' => 'animation-caption-desc' ], $description );
		}
		// The full-size tab centres the document (SpecialAnimationFrame adds
		// the stage style only for `full=1`, so the embed stays untouched).
		$fullSizeUrl = $frameUrl . ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'full=1';
		// The two actions share one line: "Open full size" and "Animation
		// info" (the corresponding Animation: page).
		$captionHtml .= ' ' . Html::rawElement(
			'span',
			[ 'class' => 'animation-caption-actions' ],
			Html::element(
				'a',
				[
					'class' => 'animation-caption-fullsize',
					'href' => $fullSizeUrl,
					'rel' => 'nofollow noopener noreferrer',
					'target' => '_blank',
				],
				$parser->msg( 'animations-caption-fullsize' )->text()
			)
			. ' '
			. Html::element(
				'a',
				[
					'class' => 'animation-caption-info',
					'href' => $title->getFullURL(),
				],
				$parser->msg( 'animations-caption-info' )->text()
			)
		);
		// The sitelinked item's authorship credit (author · licence · source),
		// the same line the image embeds carry. Optional: EmbeddableContent
		// owns the item; a wiki without it renders the embed unchanged.
		$credit = self::creditHtml( $title, $parser );
		if ( $credit !== '' ) {
			$captionHtml .= ' ' . $credit;
		}

		$html = Html::rawElement(
			'div',
			[
				'class' => 'animation-embed',
				'style' => AnimationEmbed::containerStyle( $width ),
			],
			$iframe . Html::rawElement( 'p', [ 'class' => 'animation-caption' ], $captionHtml )
		);

		$parser->getOutput()->addModuleStyles( [ 'ext.animations' ] );
		$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revision->getId() );

		return self::result( $html );
	}

	/**
	 * Accept both `{{#animation:PolymerBasics/Newman}}` (the namespace is
	 * implied) and `{{#animation:Animation:PolymerBasics/Newman}}`.
	 */
	private function resolveAnimationTitle( string $pageArg ): ?Title {
		$namespaceId = AnimationNamespaces::id();

		$title = Title::newFromText( $pageArg );
		if ( $title === null ) {
			return null;
		}
		if ( $title->getNamespace() === $namespaceId ) {
			return $title;
		}

		$title = Title::newFromText( $pageArg, $namespaceId );
		return ( $title !== null && $title->getNamespace() === $namespaceId ) ? $title : null;
	}

	/**
	 * The animation item's credit line, or '' when EmbeddableContent is not
	 * loaded / the item has no facts.
	 */
	private static function creditHtml( Title $title, ?Parser $parser ): string {
		if ( !class_exists( '\\EmbeddableContent\\Media\\AnimationCredit' ) ) {
			return '';
		}
		return \EmbeddableContent\Media\AnimationCredit::creditHtml( $title, $parser );
	}

	/**
	 * The in-frame credit line and its cache version, or null when
	 * EmbeddableContent is absent or the item lacks an author/licence.
	 *
	 * @return array{html:string,version:string}|null
	 */
	private static function frameCredit( Title $title, ?Parser $parser ): ?array {
		if ( !class_exists( '\\EmbeddableContent\\Media\\AnimationCredit' ) ) {
			return null;
		}
		return \EmbeddableContent\Media\AnimationCredit::frameCredit( $title, $parser );
	}

	/**
	 * The item's metadata infobox, or '' when EmbeddableContent is not loaded
	 * / the item has no facts.
	 */
	private static function metadataHtml( Title $title ): string {
		if ( !class_exists( '\\EmbeddableContent\\Media\\AnimationCredit' ) ) {
			return '';
		}
		return \EmbeddableContent\Media\AnimationCredit::metadataHtml( $title );
	}

	/**
	 * @return array{0:string,isHTML:true,noparse:true}
	 */
	private static function result( string $html ): array {
		return [ $html, 'noparse' => true, 'isHTML' => true ];
	}

	/**
	 * @param string|string[] $args
	 * @return array{0:string,isHTML:true,noparse:true}
	 */
	private static function error(
		Parser $parser,
		string $messageKey,
		string|array $args = [],
		string $extraHtml = ''
	): array {
		$message = $parser->msg( $messageKey, ...(array)$args );
		$html = Html::errorBox(
			$message->escaped() . ( $extraHtml !== '' ? ' ' . $extraHtml : '' )
		);
		return self::result( $html );
	}
}
