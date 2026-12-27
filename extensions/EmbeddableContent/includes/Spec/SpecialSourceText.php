<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use EmbeddableContent\Pdf\PageDelimitedMarkdown;
use EmbeddableContent\Pdf\PdfTextExtractor;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Special:SourceText — the human-readable view of a PDF's Markdown
 * extraction, plus the raw-text endpoint used by LLM context links.
 *
 * HTML view: Special:SourceText?file=File:X.pdf (or /File:X.pdf).
 * Raw text:  Special:SourceText/raw/File:X.pdf[/page/N | /page/N-M]
 *            (plain text, the same access rule as the source file).
 *
 * Both forms share the access rule: public PDFs are readable by anyone;
 * internal-use PDFs require a logged-in session. For a large document
 * (more than `EmbeddableContentSourceTextTocThreshold` physical pages) the
 * raw endpoint with no page suffix returns the Source's recorded table of
 * contents instead of the full text.
 *
 * @license GPL-2.0-or-later
 */
class SpecialSourceText extends SpecialPage {

	public function __construct() {
		parent::__construct( 'SourceText' );
	}

	public function execute( $subPage ) {
		$subPage = trim( (string)$subPage );
		if ( str_starts_with( $subPage, 'raw/' ) ) {
			$this->executeRaw( substr( $subPage, 4 ) );
			return;
		}
		$this->setHeaders();
		$request = $this->getRequest();
		$fileParam = trim( (string)( $request->getVal( 'file' ) ?: $subPage ) );
		$title = Title::newFromText( $fileParam, NS_FILE );
		if ( $title === null || $title->getNamespace() !== NS_FILE || !$title->exists() ) {
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'embeddablecontent-sourcefile-invalidfile', $fileParam ?: '?' )->escaped() )
			);
			return;
		}
		if ( !PdfTextExtractor::isPdf( $title ) ) {
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'embeddablecontent-sourcefile-invalidfile', $title->getPrefixedText() )->escaped() )
			);
			return;
		}
		$this->getOutput()->setPageTitle(
			$this->msg( 'embeddablecontent-source-text-title', $title->getText() )->text()
		);
		if ( InternalFile::isInternal( $title ) && $this->getUser()->isAnon() ) {
			$login = SpecialPage::getTitleFor( 'UserLogin' )->getFullURL( [
				'returnto' => $this->getPageTitle()->getPrefixedText(),
				'returntoquery' => $request->getRawQueryString(),
			] );
			$this->getOutput()->addHTML( Html::warningBox(
				$this->msg( 'embeddablecontent-internal-file-loginrequired' )->escaped()
				. ' ' . Html::element( 'a', [ 'href' => $login ], $this->msg( 'login' )->text() )
			) );
			return;
		}
		$extracted = PdfTextExtractor::read( $title );
		if ( $extracted === null ) {
			$this->getOutput()->addHTML( Html::errorBox(
				$this->msg( 'embeddablecontent-source-text-missing', $title->getPrefixedText() )->escaped()
			) );
			return;
		}
		$mdTitle = PdfTextExtractor::extractedTitle( $title );
		$this->getOutput()->addModules( 'ext.embeddableContent.sourcefiletext' );
		$this->getOutput()->addHTML( Html::warningBox(
			$this->msg( 'embeddablecontent-source-text-notice' )->escaped()
			. ( $extracted['partial'] ? ' ' . $this->msg( 'embeddablecontent-source-text-partial' )->escaped() : '' )
			. ' ' . Html::element(
				'a',
				[ 'href' => $title->getLocalURL() ],
				$this->msg( 'embeddablecontent-source-text-pdf' )->text()
			)
			. ( $mdTitle !== null ? ' · ' . Html::element(
				'a',
				[ 'href' => $mdTitle->getLocalURL() ],
				$mdTitle->getPrefixedText()
			) : '' )
		) );
		$this->getOutput()->addHTML(
			'<div class="wb-source-text-toolbar">'
			. Html::element( 'button', [
				'type' => 'button',
				'class' => 'wb-source-text-copy mw-ui-button',
			], $this->msg( 'embeddablecontent-source-text-copy' )->text() )
			. '</div>'
			. '<pre class="wb-source-text">' . htmlspecialchars( $extracted['text'] ) . '</pre>'
		);
	}

	/**
	 * Raw text response: `Special:SourceText/raw/File:X.pdf[/page/N[-M]]`.
	 * Plain text (Markdown), no HTML chrome; the same access gate as the
	 * access file; large files without a page suffix return the Source's
	 * recorded table of contents with page-range instructions.
	 */
	private function executeRaw( string $subPage ): void {
		$parsed = PageDelimitedMarkdown::parseFileParam( $subPage );
		$fileParam = trim( $parsed['file'] );
		$title = Title::newFromText( $fileParam, NS_FILE );
		if ( $title === null || $title->getNamespace() !== NS_FILE || !$title->exists() ) {
			$this->respondRaw( 404, $this->msg(
				'embeddablecontent-sourcefile-invalidfile',
				$fileParam !== '' ? $fileParam : '?'
			)->inContentLanguage()->text() );
			return;
		}
		if ( InternalFile::isInternal( $title ) && !$this->getUser()->isRegistered() ) {
			$this->respondRaw( 403, $this->msg(
				'embeddablecontent-source-raw-loginrequired'
			)->inContentLanguage()->text() );
			return;
		}
		$permissionManager = MediaWikiServices::getInstance()->getPermissionManager();
		if ( !$permissionManager->userCan( 'read', $this->getUser(), $title ) ) {
			$this->respondRaw( 403, $this->msg(
				'embeddablecontent-source-raw-forbidden'
			)->inContentLanguage()->text() );
			return;
		}
		if ( !PdfTextExtractor::isPdf( $title ) ) {
			$this->respondRaw( 400, $this->msg(
				'embeddablecontent-sourcefile-invalidfile',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$extracted = PdfTextExtractor::read( $title );
		if ( $extracted === null ) {
			$this->respondRaw( 404, $this->msg(
				'embeddablecontent-source-raw-missing',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$pages = PageDelimitedMarkdown::splitPages( $extracted['text'] );
		$pageCount = count( $pages );
		if ( $pageCount === 0 ) {
			$this->respondRaw( 404, $this->msg(
				'embeddablecontent-source-raw-missing',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}

		$header = $this->msg( 'embeddablecontent-source-raw-header-pages', (string)$pageCount )
			->inContentLanguage()->text()
			. "\n" . $this->msg( 'embeddablecontent-source-raw-header-physical' )
				->inContentLanguage()->text();

		$from = $parsed['from'];
		if ( $from !== null ) {
			$to = $parsed['to'] ?? $from;
			if ( $from < 1 || $to < $from ) {
				$this->respondRaw( 400, $this->msg(
					'embeddablecontent-source-raw-invalidpage',
					$from . '-' . $to
				)->inContentLanguage()->text() );
				return;
			}
			if ( $from > $pageCount ) {
				$this->respondRaw( 400, $this->msg(
					'embeddablecontent-source-raw-outofrange',
					(string)$from,
					(string)$pageCount
				)->inContentLanguage()->text() );
				return;
			}
			if ( $to > $pageCount ) {
				$to = $pageCount;
			}
			$header .= "\n" . $this->msg(
				'embeddablecontent-source-raw-showing',
				(string)$from,
				(string)$to
			)->inContentLanguage()->text();
			$body = PageDelimitedMarkdown::slice( $extracted['text'], $from, $to );
			$this->respondRaw( 200, $header . "\n\n" . $body . "\n" );
			return;
		}

		$threshold = (int)$this->getConfig()->get( 'EmbeddableContentSourceTextTocThreshold' );
		if ( $threshold <= 0 ) {
			$threshold = 10;
		}
		if ( $pageCount > $threshold ) {
			$toc = PdfTextExtractor::tableOfContentsForPdf( $title );
			if ( $toc !== null && $toc !== '' ) {
				$header .= "\n" . $this->msg(
					'embeddablecontent-source-raw-header-instruction'
				)->inContentLanguage()->text()
					. "\n" . $this->msg( 'embeddablecontent-source-raw-toc' )
						->inContentLanguage()->text();
				$this->respondRaw( 200, $header . "\n\n" . $toc . "\n" );
				return;
			}
		}
		$this->respondRaw( 200, $header . "\n\n" . trim( $extracted['text'] ) . "\n" );
	}

	private function respondRaw( int $status, string $text ): void {
		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		$output->disable();
		$response = $this->getRequest()->response();
		$response->statusHeader( $status );
		$response->header( 'Content-Type: text/plain; charset=utf-8' );
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'Cache-Control: private, no-store' );
		$response->header( 'X-Robots-Tag: noindex' );
		echo $text;
	}
}
