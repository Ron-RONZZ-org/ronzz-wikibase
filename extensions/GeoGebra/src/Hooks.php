<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\GeoGebra;

use MediaWiki\Content\TextContent;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\Article;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Parser\Parser;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;

/**
 * MIME registration for .ggb files, the `<geogebra>` tag, and the
 * `{{#geogebra:}}` / `GeoGebra:` page namespace.
 *
 * A .ggb is a renamed ZIP (containing geogebra.xml), so the content sniffer
 * detects it as application/zip. Two hooks are needed:
 *  - MimeMagicInit teaches the analyzer the extension <-> MIME pair and maps
 *    the MIME to a media type (DRAWING — the closest core type, so
 *    [[File:x.ggb]] embeds rather than links);
 *  - MimeMagicImproveFromExtension rewrites the ZIP-detected type back to
 *    application/geogebra for .ggb uploads.
 *
 * The `<geogebra>` tag renders RAW GeoGebra commands (one per line) from the
 * tag body. `{{#geogebra:Page}}` renders a reusable `GeoGebra:` page: the
 * page commands are served by Special:GeoGebraCommands (cross-origin, CORS)
 * and the player fetches them; optional `command=` / `commands=` arguments
 * are appended per embedding page.
 *
 * @license GPL-2.0-or-later
 */
final class Hooks {

	/**
	 * @param \Wikimedia\Mime\MimeAnalyzer $mimeMagic
	 */
	public static function onMimeMagicInit( $mimeMagic ): void {
		$mimeMagic->addExtraTypes( GeoGebraEmbed::MIME . ' ' . GeoGebraEmbed::EXTENSION );
		// "[MEDIATYPE]\nMIME" — registers application/geogebra as a DRAWING.
		$mimeMagic->addExtraInfo( "[DRAWING]\n" . GeoGebraEmbed::MIME );
	}

	/**
	 * @param \Wikimedia\Mime\MimeAnalyzer $mimeMagic
	 * @param string $ext
	 * @param string &$mime
	 */
	public static function onMimeMagicImproveFromExtension( $mimeMagic, $ext, &$mime ): void {
		if ( strtolower( (string)$ext ) === GeoGebraEmbed::EXTENSION ) {
			$mime = GeoGebraEmbed::MIME;
		}
	}

	/**
	 * Register the `<geogebra>` tag and the `{{#geogebra:}}` parser function.
	 */
	public static function onParserFirstCallInit( Parser $parser ): void {
		$parser->setHook( 'geogebra', [ self::class, 'renderGeoGebra' ] );
		$parser->setFunctionHook( 'geogebra', [ self::class, 'renderGeogebraPage' ] );
	}

	/**
	 * Render `<geogebra>command per line</geogebra>` as a sandboxed player
	 * iframe carrying the commands. Attributes: `width`, `height`, `app`.
	 *
	 * @param string|null $input the raw GeoGebra commands
	 * @param array<string,string> $args the tag attributes
	 * @return string HTML
	 */
	public static function renderGeoGebra( $input, array $args, Parser $parser, PPFrame $frame ): string {
		$config = MediaWikiServices::getInstance()->getMainConfig();

		if ( !$config->get( 'GeoGebraEnableCommands' ) ) {
			return self::errorBox( 'geogebra-commands-disabled' );
		}

		$commands = trim( (string)$input );
		if ( $commands === '' ) {
			return self::errorBox( 'geogebra-empty' );
		}
		$maxLength = (int)$config->get( 'GeoGebraCommandMaxLength' );
		if ( $maxLength > 0 && strlen( $commands ) > $maxLength ) {
			return self::errorBox( 'geogebra-too-long', $maxLength );
		}

		$playerUrl = (string)$config->get( 'GeoGebraPlayerUrl' );
		if ( $playerUrl === '' ) {
			return self::errorBox( 'geogebra-no-player' );
		}

		[ $width, $height ] = self::sizeFromArgs( $args, $config );
		$view = self::normaliseView( (string)( $args['view'] ?? '' ) );

		$parser->getOutput()->addModuleStyles( [ 'ext.geogebra.styles' ] );

		$attribs = GeoGebraEmbed::commandIframeAttributes(
			$playerUrl,
			$commands,
			$width,
			$height,
			(string)$config->get( 'GeoGebraIframeSandbox' ),
			self::appFromArgs( $args, $config ),
			$view ?? ''
		);
		$maxUrl = (int)$config->get( 'GeoGebraCommandsMaxUrlLength' );
		if ( !GeoGebraEmbed::isSafeSrcLength( $attribs['src'], $maxUrl ) ) {
			return self::errorBox( 'geogebra-commands-url-too-long' );
		}
		return Html::element( 'iframe', $attribs );
	}

	/**
	 * Render `{{#geogebra:Page|width=|height=|app=|command=…|commands=…}}`.
	 *
	 * @param string ...$args the page name, then the named arguments
	 * @return array{0:string,isHTML:true,noparse:true}
	 */
	public static function renderGeogebraPage( Parser $parser, ...$args ): array {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ( !$config->get( 'GeoGebraEnableCommands' ) ) {
			return self::parserError( 'geogebra-commands-disabled' );
		}

		$pageArg = trim( (string)( $args[0] ?? '' ) );
		if ( $pageArg === '' ) {
			return self::parserError( 'geogebra-commands-error-no-page' );
		}

		$width = 0;
		$height = 0;
		$app = '';
		$view = '';
		$extras = [];
		foreach ( array_slice( $args, 1 ) as $rawArg ) {
			$arg = trim( (string)$rawArg );
			if ( $arg === '' ) {
				continue;
			}
			if ( !str_contains( $arg, '=' ) ) {
				return self::parserError( 'geogebra-commands-error-bad-arg', $arg );
			}
			[ $key, $value ] = explode( '=', $arg, 2 );
			$key = strtolower( trim( $key ) );
			$value = trim( $value );
			switch ( $key ) {
				case 'width':
				case 'height':
					$size = self::positiveInt( $value );
					if ( $size <= 0 ) {
						return self::parserError( 'geogebra-commands-error-bad-size', $value );
					}
					if ( $key === 'width' ) {
						$width = $size;
					} else {
						$height = $size;
					}
					break;
				case 'app':
					$app = self::normaliseApp( $value, $config );
					break;
				case 'view':
					$normalisedView = self::normaliseView( $value );
					if ( $normalisedView === null ) {
						return self::parserError( 'geogebra-commands-error-bad-view', $value );
					}
					$view = $normalisedView;
					break;
				case 'command':
					if ( $value !== '' ) {
						$extras[] = $value;
					}
					break;
				case 'commands':
					foreach ( GeoGebraContent::splitCommands( $value ) as $line ) {
						$extras[] = $line;
					}
					break;
				default:
					return self::parserError( 'geogebra-commands-error-bad-arg', $key );
			}
		}

		$title = self::resolveGeogebraTitle( $pageArg );
		if ( $title === null ) {
			return self::parserError( 'geogebra-commands-error-bad-title', $pageArg );
		}

		$wikiPage = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
		$revision = $wikiPage->getRevisionRecord();
		$content = $wikiPage->getContent();

		if ( $revision === null || $content === null ) {
			// Register the dependency even for a redlink, so creating the page
			// purges every article that embeds it.
			$parser->getOutput()->addTemplate( $title, 0, 0 );
			$parser->getOutput()->addModuleStyles( [ 'ext.geogebra.styles' ] );
			return self::parserError(
				'geogebra-commands-error-missing',
				'',
				Html::element(
					'a',
					[ 'href' => $title->getFullURL( [ 'action' => 'edit' ] ) ],
					$title->getPrefixedText()
				)
			);
		}

		if ( !$content instanceof TextContent ) {
			return self::parserError( 'geogebra-commands-error-model', $content->getModel() );
		}

		$text = $content->getText();
		if ( trim( $text ) === '' ) {
			$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revision->getId() );
			$parser->getOutput()->addModuleStyles( [ 'ext.geogebra.styles' ] );
			return self::parserError( 'geogebra-commands-error-empty', $title->getPrefixedText() );
		}

		$extrasText = GeoGebraContent::joinCommands( $extras );
		$total = strlen( $text ) + ( $extrasText !== '' ? 1 + strlen( $extrasText ) : 0 );
		$maxLength = (int)$config->get( 'GeoGebraCommandMaxLength' );
		if ( $maxLength > 0 && $total > $maxLength ) {
			return self::parserError( 'geogebra-commands-error-too-long', (string)$maxLength );
		}

		$playerUrl = (string)$config->get( 'GeoGebraPlayerUrl' );
		if ( $playerUrl === '' ) {
			return self::parserError( 'geogebra-commands-error-no-player' );
		}

		[ $resolvedWidth, $resolvedHeight ] = self::sizeFromArgs( [
			'width' => $width > 0 ? (string)$width : null,
			'height' => $height > 0 ? (string)$height : null,
		], $config );
		$resolvedApp = $app !== '' ? $app : (string)$config->get( 'GeoGebraDefaultApp' );

		$commandsUrl = SpecialPage::getTitleFor( 'GeoGebraCommands', $title->getDBkey() )
			->getFullURL( [ 'rev' => $revision->getId() ] );

		$attribs = GeoGebraEmbed::commandUrlIframeAttributes(
			$playerUrl,
			$commandsUrl,
			$extrasText,
			$resolvedWidth,
			$resolvedHeight,
			(string)$config->get( 'GeoGebraIframeSandbox' ),
			$resolvedApp,
			$view
		);
		$maxUrl = (int)$config->get( 'GeoGebraCommandsMaxUrlLength' );
		if ( !GeoGebraEmbed::isSafeSrcLength( $attribs['src'], $maxUrl ) ) {
			return self::parserError( 'geogebra-commands-url-too-long' );
		}

		$parser->getOutput()->addModuleStyles( [ 'ext.geogebra.styles' ] );
		$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revision->getId() );

		// Caption parity with {{#animation:}}: title, "Open full size", credit.
		$src = (string)$attribs['src'];
		$openUrl = $src . ( str_contains( $src, '?' ) ? '&' : '?' ) . 'full=1';
		$caption = Html::element( 'span', [ 'class' => 'geogebra-caption-title' ], $title->getText() );
		$caption .= ' ' . Html::element(
			'a',
			[
				'class' => 'geogebra-caption-fullsize',
				'href' => $openUrl,
				'target' => '_blank',
				'rel' => 'nofollow noopener noreferrer',
			],
			wfMessage( 'geogebra-caption-fullsize' )->text()
		);
		if ( class_exists( '\\EmbeddableContent\\Media\\MediaCredit' ) ) {
			$creditHtml = \EmbeddableContent\Media\MediaCredit::creditHtml( $title, $parser );
			if ( $creditHtml !== '' ) {
				$caption .= ' ' . $creditHtml;
			}
		}
		$html = Html::rawElement(
			'div',
			[
				'class' => 'geogebra-embed',
				'style' => 'max-width: ' . $resolvedWidth . 'px; margin-inline: auto;',
			],
			Html::element( 'iframe', $attribs )
				. Html::rawElement( 'p', [ 'class' => 'geogebra-caption' ], $caption )
		);

		return self::parserResult( $html );
	}

	/**
	 * Make "Show preview" render the worksheet instead of the raw commands.
	 * The GeoGebra: content model is plain text, so core's preview would show
	 * the command source; replace it with the `<geogebra>` tag, which renders
	 * through the same sandboxed player the article/embed surfaces use.
	 *
	 * @param mixed $editPage
	 * @param mixed $content Content (replaced with WikitextContent)
	 */
	public static function onEditPageGetPreviewContent( $editPage, &$content ): void {
		if ( !$editPage instanceof \MediaWiki\EditPage\EditPage ) {
			return;
		}
		$title = $editPage->getTitle();
		if ( $title === null || $title->getNamespace() !== GeoGebraNamespaces::id() ) {
			return;
		}
		if ( !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( trim( $text ) === '' ) {
			return;
		}
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ( !$config->get( 'GeoGebraEnableCommands' ) ) {
			return;
		}
		[ $width, $height ] = self::sizeFromArgs( [], $config );
		$content = new \MediaWiki\Content\WikitextContent(
			'<geogebra width="' . $width . '" height="' . $height . '">' . "\n"
			. $text . "\n" . '</geogebra>'
		);
	}

	/**
	 * Show a `GeoGebra:` page as the interactive applet (Edit and action=raw
	 * keep the raw commands).
	 *
	 * @param mixed $article
	 * @param mixed &$outputDone
	 * @param mixed &$pcache
	 */
	public static function onArticleViewHeader( $article, &$outputDone, &$pcache ): void {
		if ( !$article instanceof Article ) {
			return;
		}
		$title = $article->getTitle();
		if ( $title === null || $title->getNamespace() !== GeoGebraNamespaces::id() ) {
			return;
		}

		$page = $article->getPage();
		$revision = $page->getRevisionRecord();
		$content = $page->getContent();
		if ( $revision === null || !$content instanceof TextContent ) {
			return;
		}
		$text = $content->getText();
		if ( trim( $text ) === '' ) {
			return;
		}

		$config = MediaWikiServices::getInstance()->getMainConfig();
		$playerUrl = (string)$config->get( 'GeoGebraPlayerUrl' );
		if ( $playerUrl === '' ) {
			return;
		}

		[ $width, $height ] = self::sizeFromArgs( [], $config );
		$app = (string)$config->get( 'GeoGebraDefaultApp' );
		$commandsUrl = SpecialPage::getTitleFor( 'GeoGebraCommands', $title->getDBkey() )
			->getFullURL( [ 'rev' => $revision->getId() ] );
		$attribs = GeoGebraEmbed::commandUrlIframeAttributes(
			$playerUrl,
			$commandsUrl,
			'',
			$width,
			$height,
			(string)$config->get( 'GeoGebraIframeSandbox' ),
			$app
		);
		if ( !GeoGebraEmbed::isSafeSrcLength( $attribs['src'], (int)$config->get( 'GeoGebraCommandsMaxUrlLength' ) ) ) {
			return;
		}

		$iframe = Html::element( 'iframe', $attribs );
		// The player's `full=1` mode sizes the applet to the whole tab.
		$openUrl = $attribs['src']
			. ( str_contains( $attribs['src'], '?' ) ? '&' : '?' ) . 'full=1';
		$toolbar = Html::rawElement(
			'span',
			[ 'class' => 'geogebra-page-toolbar', 'id' => 'wb-geogebra-page-toolbar' ],
			Html::element(
				'a',
				[
					'id' => 'wb-geogebra-open-newtab',
					'class' => 'wb-embed-toolbar-btn',
					'data-wb-order' => '30',
					'href' => $openUrl,
					'target' => '_blank',
					'rel' => 'noopener noreferrer',
				],
				wfMessage( 'geogebra-page-opennewtab' )->text()
			) . ' ' . Html::element(
				'button',
				[
					'id' => 'wb-geogebra-copy-embed',
					'class' => 'wb-embed-toolbar-btn',
					'data-wb-order' => '40',
					'type' => 'button',
				],
				wfMessage( 'geogebra-page-copyembed' )->text()
			) . ' ' . Html::element(
				'a',
				[
					'class' => 'wb-embed-toolbar-btn',
					'data-wb-order' => '45',
					'href' => $title->getLocalURL( [ 'action' => 'raw' ] ),
				],
				wfMessage( 'geogebra-page-opencommands' )->text()
			)
		);

		$credit = '';
		if ( class_exists( '\\EmbeddableContent\\Media\\MediaCredit' ) ) {
			$creditHtml = \EmbeddableContent\Media\MediaCredit::creditHtml( $title );
			if ( $creditHtml !== '' ) {
				$credit = Html::rawElement( 'p', [ 'class' => 'geogebra-credit-line' ], $creditHtml );
			}
		}

		$output = $article->getContext()->getOutput();
		$output->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'geogebra-embed geogebra-page-frame' ],
			$iframe . $toolbar . $credit
		) );
		$output->addModuleStyles( 'ext.geogebra.styles' );
		$output->addModules( 'ext.geogebra.page' );
		$output->addJsConfigVars(
			'wbGeoGebraEmbedSnippet',
			'{{#geogebra:' . $title->getSubpageText() . '}}'
		);
		$outputDone = true;
	}

	/**
	 * Keep the `GeoGebra:` namespace closed: a page may be renamed WITHIN the
	 * namespace, but never moved into or out of it.
	 *
	 * @param mixed $oldTitle
	 * @param mixed $newTitle
	 * @param mixed $status
	 */
	public static function onMovePageIsValidMove( $oldTitle, $newTitle, $status ): bool {
		// The hook params are untyped in MW 1.46's interface.
		if ( !$oldTitle instanceof Title || !$newTitle instanceof Title || !$status instanceof Status ) {
			return true;
		}
		$namespace = GeoGebraNamespaces::id();
		$fromGeoGebra = $oldTitle->getNamespace() === $namespace;
		$toGeoGebra = $newTitle->getNamespace() === $namespace;
		if ( $fromGeoGebra === $toGeoGebra ) {
			return true;
		}
		$status->fatal( 'geogebra-move-outside-namespace' );
		return false;
	}

	/**
	 * The width/height from the tag attributes, falling back to the configured
	 * defaults and preserving the default aspect ratio when only a width is
	 * given (the media handler's `normaliseParams` contract).
	 *
	 * @param array<string,string|null> $args
	 * @param \MediaWiki\Config\Config $config
	 * @return int[] [ width, height ]
	 */
	private static function sizeFromArgs( array $args, $config ): array {
		$defaultWidth = max( 1, (int)$config->get( 'GeoGebraDefaultWidth' ) );
		$defaultHeight = max( 1, (int)$config->get( 'GeoGebraDefaultHeight' ) );

		$width = self::positiveInt( $args['width'] ?? null );
		$height = self::positiveInt( $args['height'] ?? null );

		if ( $width <= 0 ) {
			$width = $defaultWidth;
			$height = $height > 0 ? $height : $defaultHeight;
		} elseif ( $height <= 0 ) {
			$height = (int)round( $width * $defaultHeight / $defaultWidth );
		}
		return [ $width, $height ];
	}

	/** @param string|null $value */
	private static function positiveInt( ?string $value ): int {
		if ( $value !== null && preg_match( '/^\d+$/', trim( $value ) ) ) {
			return (int)trim( $value );
		}
		return 0;
	}

	/**
	 * The app name from the `app` attribute (sanitized to an identifier), or
	 * the configured default.
	 *
	 * @param array<string,string> $args
	 * @param \MediaWiki\Config\Config $config
	 */
	private static function appFromArgs( array $args, $config ): string {
		return self::normaliseApp( (string)( $args['app'] ?? '' ), $config );
	}

	private static function normaliseApp( string $app, $config ): string {
		$app = strtolower( preg_replace( '/[^a-zA-Z0-9]/', '', $app ) ?? '' );
		return $app !== '' ? $app : (string)$config->get( 'GeoGebraDefaultApp' );
	}

	/** Normalise a `view=xmin,xmax,ymin,ymax` argument (commas or colons). */
	private static function normaliseView( string $view ): ?string {
		$view = trim( $view );
		if ( $view === '' ) {
			return '';
		}
		if ( preg_match( '/^-?\d+(?:\.\d+)?[,:]-?\d+(?:\.\d+)?[,:]-?\d+(?:\.\d+)?[,:]-?\d+(?:\.\d+)?$/', $view ) !== 1 ) {
			return null;
		}
		return str_replace( ':', ',', $view );
	}

	private static function resolveGeogebraTitle( string $pageArg ): ?Title {
		$namespaceId = GeoGebraNamespaces::id();
		$title = Title::newFromText( $pageArg );
		if ( $title !== null && $title->getNamespace() === $namespaceId ) {
			return $title;
		}
		$title = Title::newFromText( $pageArg, $namespaceId );
		return ( $title !== null && $title->getNamespace() === $namespaceId ) ? $title : null;
	}

	/** @return array{0:string,isHTML:true,noparse:true} */
	private static function parserResult( string $html ): array {
		return [ $html, 'noparse' => true, 'isHTML' => true ];
	}

	/** @return array{0:string,isHTML:true,noparse:true} */
	private static function parserError( string $messageKey, string|array $args = [], string $extraHtml = '' ): array {
		$message = wfMessage( $messageKey, ...(array)$args )->text();
		$html = Html::element( 'span', [ 'class' => 'error ggb-embed-error' ], $message )
			. $extraHtml;
		return self::parserResult( $html );
	}

	/** An escaped inline error notice (never a broken/blank iframe). */
	private static function errorBox( string $messageKey, ...$params ): string {
		return Html::element(
			'span',
			[ 'class' => 'error ggb-embed-error' ],
			wfMessage( $messageKey, ...$params )->text()
		);
	}


	/** Register the GeoGebra entity kind for the generic page-entity lifecycle/credit. */
	public static function onEmbeddableContentRegisterPageEntityKinds( $registry ): void {
		$services = MediaWikiServices::getInstance();
		if ( !$services->hasService( 'EmbeddableContent.Config' ) ) {
			return;
		}
		$config = $services->get( 'EmbeddableContent.Config' );
		$nsId = defined( 'NS_GEOGEBRA' ) ? (int)NS_GEOGEBRA : 2022;
		$provenance = $config->provenancePropertyIds();
		$imageProps = $config->imagePropertyIds();
		$fields = [
			'page' => [ 'property' => null, 'type' => 'nonstatement', 'required' => true, 'clearable' => false ],
			'content' => [ 'property' => null, 'type' => 'nonstatement', 'required' => true, 'clearable' => false ],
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
		$classId = $config->geogebraClasses()['geogebraWorksheet'] ?? ( $config->mediaClasses()['geogebra'] ?? '' );
		$registry->add( new \EmbeddableContent\PageEntity\PageEntityKind(
			'geogebra',
			$classId,
			static fn ( Title $title ): bool => $title->getNamespace() === $nsId,
			static fn ( Title $title ): string => rtrim( $title->getSubpageText() ) . ' (GeoGebra)',
			$fields,
			[ 'author' => 'attributedTo', 'authorString' => 'author', 'license' => 'license', 'year' => 'year', 'licenseInfo' => 'licenseInfo', 'source' => 'source', 'sourceUrl' => 'sourceUrl', 'description' => 'description' ],
			'GeoGebra',
			true,
			true,
			null,
			null,
			'GeoGebra page'
		) );
	}

	/** Register the GeoGebra media namespace descriptor (Special:UpdateMediaInfo). */
	public static function onEmbeddableContentRegisterMediaNamespaces( $registry, $config ): void {
		$nsId = defined( 'NS_GEOGEBRA' ) ? (int)NS_GEOGEBRA : 2022;
		$classId = $config->geogebraClasses()['geogebraWorksheet'] ?? ( $config->mediaClasses()['geogebra'] ?? null );
		$registry->add( new \EmbeddableContent\Media\MediaNamespace(
			'geogebra',
			$nsId,
			'GeoGebra',
			$classId,
			' (GeoGebra)',
			'GeoGebra:',
			\EmbeddableContent\Media\MediaNamespace::CONTENT_COMMANDS,
			\EmbeddableContent\Media\MediaNamespace::DESCRIPTION_NONE,
			\EmbeddableContent\Media\MediaNamespace::RAW_COMMENT_NONE
		) );
	}

}
