<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\InteractiveSvg;

use MediaWiki\Config\Config;
use MediaWiki\FileRepo\File\File;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;

/**
 * Registers `{{#interactive-svg:File.svg|300px|center|Caption}}`.
 *
 * The server renders the container, the caption row (caption + "Open full
 * size" + "File page") and the file's automatic credit line; the
 * `ext.interactiveSvg` ResourceLoader module fetches the SVG, sanitises it
 * with the bundled DOMPurify and inlines it so the `inkscape:label`
 * hotspot/bubble groups can be wired.
 *
 * The parameter syntax mimics `[[File:…]]`: positional, order-independent
 * options (width, alignment) with any remaining token as the caption. See
 * InteractiveSvgEmbed::parseArgs().
 *
 * @license GPL-2.0-or-later
 */
final class Hooks {

	public function __construct(
		private readonly Config $config
	) {
	}

	public function onParserFirstCallInit( Parser $parser ): void {
		$parser->setFunctionHook( 'interactivesvg', [ $this, 'renderInteractiveSvg' ] );
	}

	/**
	 * `{{#interactive-svg:File.svg|300px|center|Caption}}`.
	 *
	 * @param Parser $parser
	 * @param string ...$args function arguments (already expanded)
	 * @return array{0:string,isHTML:true,noparse:true}
	 */
	public function renderInteractiveSvg( Parser $parser, ...$args ): array {
		$fileArg = trim( (string)( $args[0] ?? '' ) );
		if ( $fileArg === '' ) {
			return self::parserError( $parser, 'interactivesvg-error-no-file' );
		}
		$maxWidth = (int)$this->config->get( 'InteractiveSvgMaxWidth' );
		$parsed = InteractiveSvgEmbed::parseArgs(
			array_map( 'strval', array_slice( $args, 1 ) ),
			$maxWidth
		);
		if ( $parsed['error'] === 'size' ) {
			return self::parserError(
				$parser,
				'interactivesvg-error-bad-size',
				$parsed['errorValue'] ?? '',
				$maxWidth
			);
		}

		$title = Title::newFromText( $fileArg, NS_FILE );
		if ( $title === null || !$title->inNamespace( NS_FILE ) ) {
			return self::parserError( $parser, 'interactivesvg-error-bad-title', $fileArg );
		}
		$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $title );
		if ( !$file instanceof File || !$file->exists() ) {
			return self::parserError( $parser, 'interactivesvg-error-missing', $title->getText() );
		}
		if ( $file->getMimeType() !== 'image/svg+xml' ) {
			return self::parserError( $parser, 'interactivesvg-error-not-svg', $title->getText() );
		}

		// The file is used on the page: re-uploading it purges this page.
		$parser->getOutput()->addImage(
			$file->getName(),
			$file->getTimestamp(),
			$file->getSha1()
		);

		$rawUrl = $file->getFullUrl();
		if ( class_exists( '\\EmbeddableContent\\Media\\MediaUrl' ) ) {
			$rawUrl = \EmbeddableContent\Media\MediaUrl::version( $file, $rawUrl );
		}

		$captionHtml = '';
		$captionWikitext = $parsed['caption'];
		if ( trim( $captionWikitext ) !== '' ) {
			$parsedCaption = $parser->recursiveTagParse( $captionWikitext );
			if ( trim( $parsedCaption ) !== '' ) {
				$captionHtml = Html::rawElement(
					'span',
					[ 'class' => 'isvg-caption-text' ],
					$parsedCaption
				);
			}
		}

		$actionsHtml = InteractiveSvgEmbed::buildActions(
			$rawUrl,
			$title->getFullURL(),
			$parser->msg( 'interactivesvg-caption-fullsize' )->text(),
			$parser->msg( 'interactivesvg-caption-filepage' )->text()
		);

		$creditHtml = '';
		if ( class_exists( '\\EmbeddableContent\\Media\\ImageCredit' ) ) {
			$creditLine = \EmbeddableContent\Media\ImageCredit::creditLineFor( $title, $parser );
			if ( $creditLine !== '' ) {
				$creditHtml = Html::rawElement( 'span', [ 'class' => 'isvg-credit' ], $creditLine );
			}
		}

		$html = InteractiveSvgEmbed::buildHtml(
			$title->getPrefixedText(),
			$parsed['width'],
			$parsed['align'],
			$captionHtml,
			$actionsHtml,
			$creditHtml,
			$parser->msg( 'interactivesvg-warning' )->text(),
			$rawUrl
		);

		$parser->getOutput()->setJsConfigVar(
			'wgInteractiveSvgAllowlist',
			array_values( array_map( 'strval', (array)$this->config->get( 'InteractiveSvgAllowlist' ) ) )
		);
		$parser->getOutput()->setJsConfigVar(
			'wgInteractiveSvgPathRestrictions',
			array_values(
				array_map( 'strval', (array)$this->config->get( 'InteractiveSvgPathRestrictions' ) )
			)
		);
		$parser->getOutput()->addModuleStyles( [ 'ext.interactiveSvg.styles' ] );
		$parser->getOutput()->addModules( [ 'ext.interactiveSvg' ] );

		return self::parserResult( $html );
	}

	/** @return array{0:string,isHTML:true,noparse:true} */
	private static function parserResult( string $html ): array {
		return [ $html, 'noparse' => true, 'isHTML' => true ];
	}

	/** @return array{0:string,isHTML:true,noparse:true} */
	private static function parserError( Parser $parser, string $messageKey, ...$params ): array {
		$message = $parser->msg( $messageKey, ...$params )->text();
		$html = Html::element( 'span', [ 'class' => 'error isvg-embed-error' ], $message );
		return self::parserResult( $html );
	}
}
