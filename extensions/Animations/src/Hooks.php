<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

use LibreScienceTools\PageEntity\HtmlMeta;
use LibreScienceTools\PageEntity\PageEntityKind;
use LibreScienceTools\PageEntity\PageEntityRegistry;
use LibreScienceTools\Media\MediaNamespace;
use LibreScienceTools\Media\MediaNamespaceRegistry;
use LibreScienceTools\LibreScienceToolsConfig;
use MediaWiki\Config\Config;
use MediaWiki\Content\TextContent;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\Parser;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\Extension\Animations\Spec\AnimationContent;
use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentEmbed;
use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentMetadata;
use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentRuleRegistry;

/**
 * Animation extension: {{#animation:}} embed, namespace descriptor hooks and
 * the animation page toolbar. Document serving/rendering lives in
 * RawHtmlSandboxRenderer; semantic item lifecycle/credit lives in
 * LibreScienceTools (descriptor-driven).
 *
 * @license GPL-2.0-or-later
 */
final class Hooks {

	public function __construct(
		private readonly Config $config,
		private readonly WikiPageFactory $wikiPageFactory
	) {
	}

	public function onParserFirstCallInit( Parser $parser ): void {
		$parser->setFunctionHook( 'animation', [ $this, 'renderAnimation' ] );
	}

	/** Register the Animation document rule with RawHtmlSandboxRenderer. */
	public function onRawHtmlSandboxRendererRegisterRules( DocumentRuleRegistry $registry ): void {
		$registry->add( new AnimationDocumentRule() );
	}

	/** Register the Animation entity kind + media namespace descriptor. */
	public function onLibreScienceToolsRegisterPageEntityKinds( PageEntityRegistry $registry ): void {
		$services = MediaWikiServices::getInstance();
		if ( !$services->hasService( 'LibreScienceTools.Config' ) ) {
			return;
		}
		$config = $services->get( 'LibreScienceTools.Config' );
		if ( !$config instanceof LibreScienceToolsConfig ) {
			return;
		}
		$provenance = $config->provenancePropertyIds();
		$imageProps = $config->imagePropertyIds();
		$nsId = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$fields = [
			'page' => [ 'property' => null, 'type' => 'nonstatement', 'required' => true, 'clearable' => false ],
			'content' => [ 'property' => null, 'type' => 'html', 'required' => true, 'clearable' => false ],
			'description' => [ 'property' => null, 'type' => 'description', 'clearable' => false ],
			'attributedTo' => [ 'property' => $provenance['attributedTo'] ?? null, 'type' => 'items' ],
			'author' => [ 'property' => $config->authorNamePropertyId(), 'type' => 'string', 'maxLength' => 250 ],
			'source' => [ 'property' => $provenance['source'] ?? null, 'type' => 'items' ],
			'sourceUrl' => [ 'property' => $provenance['sourceUrl'] ?? null, 'type' => 'url' ],
			'year' => [ 'property' => $provenance['date'] ?? null, 'type' => 'year' ],
			'license' => [ 'property' => $imageProps['license'] ?? null, 'type' => 'item' ],
			'licenseInfo' => [ 'property' => $imageProps['imageLicenseInfo'] ?? null, 'type' => 'string', 'maxLength' => 250 ],
			'topic' => [ 'property' => $config->topicPropertyId(), 'type' => 'items' ],
		];
		$classId = $config->animationClasses()['animation'] ?? ( $config->mediaClasses()['animation'] ?? '' );
		$registry->add( new PageEntityKind(
			'animation',
			$classId,
			static fn ( Title $title ): bool => $title->getNamespace() === $nsId,
			static fn ( Title $title ): string => Spec\AnimationLabel::apply( $title->getSubpageText() ),
			$fields,
			[
				'author' => 'attributedTo',
				'authorString' => 'author',
				'license' => 'license',
				'year' => 'year',
				'licenseInfo' => 'licenseInfo',
				'source' => 'source',
				'sourceUrl' => 'sourceUrl',
				'description' => 'description',
			],
			'Animation',
			true,
			true,
			static fn ( string $text ): bool => HtmlMeta::looksLikeHtml( $text ),
			static fn ( string $text ): ?string => HtmlMeta::description( $text ),
			wfMessage( 'animations-page-link' )->inContentLanguage()->text()
		) );
	}

	public function onLibreScienceToolsRegisterMediaNamespaces( MediaNamespaceRegistry $registry, LibreScienceToolsConfig $config ): void {
		$nsId = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$classId = $config->animationClasses()['animation'] ?? ( $config->mediaClasses()['animation'] ?? null );
		$registry->add( new MediaNamespace(
			'animation',
			$nsId,
			'Animation',
			$classId,
			' (Animation)',
			'Animation:',
			MediaNamespace::CONTENT_HTML,
			MediaNamespace::DESCRIPTION_META,
			MediaNamespace::RAW_COMMENT_HTML
		) );
	}

	/** Extra animation toolbar wiring on a document page view. */
	public function onRawHtmlSandboxRendererPageView( Title $documentTitle, Title $infoTitle, $output ): void {
		if ( $documentTitle->getNamespace() !== ( defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020 ) ) {
			return;
		}
		$revision = MediaWikiServices::getInstance()->getWikiPageFactory()
			->newFromTitle( $documentTitle )->getRevisionRecord();
		$frameUrl = DocumentEmbed::frameSrcForTitle(
			SpecialPage::getTitleFor( 'RawHtmlFrame' )->getLocalURL(),
			$documentTitle,
			$revision?->getId()
		);
		$output->addModules( 'ext.animations.page' );
		$output->addJsConfigVars( 'wbAnimationEmbedSnippet', '{{#animation:' . $documentTitle->getText() . '}}' );
		$output->addJsConfigVars( 'wbAnimationSourceUrl', $documentTitle->getLocalURL( [ 'action' => 'raw', 'download' => '1' ] ) );
		$output->addJsConfigVars( 'wbAnimationDownloadName', DocumentMetadata::downloadName( $documentTitle->getDBkey() ) );
		$output->addJsConfigVars( 'wbAnimationOpenUrl', $frameUrl . ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'full=1' );
	}

	public function onMovePageIsValidMove( $oldTitle, $newTitle, $status ): bool {
		if ( !$oldTitle instanceof Title || !$newTitle instanceof Title || !$status instanceof Status ) {
			return true;
		}
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$fromAnimation = $oldTitle->getNamespace() === $namespace;
		$toAnimation = $newTitle->getNamespace() === $namespace;
		if ( $fromAnimation === $toAnimation ) {
			return true;
		}
		$status->fatal( 'animations-move-outside-namespace' );
		return false;
	}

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
			if ( !ctype_digit( $value ) || !DocumentEmbed::isValidSize( (int)$value ) ) {
				return self::error( $parser, 'animations-error-bad-size', (string)( (int)$this->config->get( 'RawHtmlSandboxRendererMaxSize' ) ?: 4000 ) );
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
			$parser->getOutput()->addTemplate( $title, 0, 0 );
			$parser->getOutput()->addModuleStyles( [ 'ext.animations' ] );
			return self::error( $parser, 'animations-error-missing', [], Html::element(
				'a', [ 'href' => $title->getFullURL( [ 'action' => 'edit' ] ) ], $title->getPrefixedText()
			) );
		}
		if ( !$content instanceof TextContent ) {
			return self::error( $parser, 'animations-error-model', $content->getModel() );
		}
		$text = $content->getText();
		if ( trim( $text ) === '' ) {
			$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revision->getId() );
			$parser->getOutput()->addModuleStyles( [ 'ext.animations' ] );
			return self::error( $parser, 'animations-error-empty', $title->getPrefixedText() );
		}
		[ $width, $height ] = DocumentEmbed::resolveSize(
			$sizes['width'] ?? null,
			$sizes['height'] ?? null,
			DocumentMetadata::extractViewport( $text ),
			(int)$this->config->get( 'AnimationDefaultWidth' ),
			(int)$this->config->get( 'AnimationDefaultHeight' )
		);
		$frameUrl = DocumentEmbed::frameSrcForTitle(
			SpecialPage::getTitleFor( 'RawHtmlFrame' )->getLocalURL(),
			$title,
			$revision->getId()
		);
		$frameCredit = DocumentMetadata::looksLikeHtml( $text ) ? self::frameCredit( $title, $parser ) : null;
		$frameUrl .= ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'credit='
			. rawurlencode( $frameCredit['version'] ?? 'none' );
		$caption = DocumentMetadata::extractTitle( $text ) ?? $title->getText();
		$description = DocumentMetadata::extractDescription( $text );
		$sandbox = (string)$this->config->get( 'RawHtmlSandboxRendererSandbox' );
		$iframe = Html::element( 'iframe', DocumentEmbed::iframeAttributes(
			$frameUrl, $width, $height, $sandbox,
			$description !== null ? $caption . ' — ' . $description : $caption
		) );
		$parsedCaption = AnimationCaption::html( $title, $parser );
		if ( $parsedCaption !== null ) {
			$captionHtml = Html::rawElement( 'div', [ 'class' => 'animation-caption-text' ], $parsedCaption );
		} else {
			$captionHtml = Html::element( 'span', [ 'class' => 'animation-caption-title' ], $caption );
			if ( $description !== null ) {
				$captionHtml .= ' ' . Html::element( 'span', [ 'class' => 'animation-caption-desc' ], $description );
			}
		}
		$fullSizeUrl = $frameUrl . ( str_contains( $frameUrl, '?' ) ? '&' : '?' ) . 'full=1';
		$captionHtml .= ' ' . Html::rawElement( 'span', [ 'class' => 'animation-caption-actions' ],
			Html::element( 'a', [
				'class' => 'animation-caption-fullsize', 'href' => $fullSizeUrl,
				'rel' => 'nofollow noopener noreferrer', 'target' => '_blank',
			], $parser->msg( 'animations-caption-fullsize' )->text() )
			. ' ' . Html::element( 'a', [
				'class' => 'animation-caption-info', 'href' => $title->getFullURL(),
			], $parser->msg( 'animations-caption-info' )->text() )
		);
		$credit = self::creditHtml( $title, $parser );
		if ( $credit !== '' ) {
			$captionHtml .= ' ' . $credit;
		}
		$html = Html::rawElement( 'div', [
			'class' => 'animation-embed',
			'style' => DocumentEmbed::containerStyle( $width ),
		], $iframe . Html::rawElement( 'div', [ 'class' => 'animation-caption' ], $captionHtml ) );
		$parser->getOutput()->addModuleStyles( [ 'ext.animations' ] );
		$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revision->getId() );
		return [ $html, 'noparse' => true, 'isHTML' => true ];
	}

	private function resolveAnimationTitle( string $pageArg ): ?Title {
		$namespaceId = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$title = Title::newFromText( $pageArg );
		if ( $title !== null && $title->getNamespace() === $namespaceId ) {
			return $title;
		}
		$title = Title::newFromText( $pageArg, $namespaceId );
		return ( $title !== null && $title->getNamespace() === $namespaceId ) ? $title : null;
	}

	private static function creditHtml( Title $title, ?Parser $parser ): string {
		return AnimationCredit::creditHtml( $title, $parser );
	}

	private static function frameCredit( Title $title, ?Parser $parser ): ?array {
		return AnimationCredit::frameCredit( $title, $parser );
	}

	private static function error( Parser $parser, string $messageKey, string|array $args = [], string $extraHtml = '' ): array {
		$message = $parser->msg( $messageKey, ...(array)$args );
		$html = Html::errorBox( $message->escaped() . ( $extraHtml !== '' ? ' ' . $extraHtml : '' ) );
		return [ $html, 'noparse' => true, 'isHTML' => true ];
	}

}
