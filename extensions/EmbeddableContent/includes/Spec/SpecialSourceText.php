<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

use EmbeddableContent\Pdf\PageDelimitedMarkdown;
use EmbeddableContent\Pdf\PdfTextExtractor;
use EmbeddableContent\Pdf\SourceRawTextView;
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
		$parsed = SourceTextSuffix::parse( $subPage );
		if ( $parsed['error'] === 'both' ) {
			$this->respondRaw( 400, $this->msg(
				'embeddablecontent-source-raw-bothranges'
			)->inContentLanguage()->text() );
			return;
		}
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
		if ( count( $pages ) === 0 ) {
			$this->respondRaw( 404, $this->msg(
				'embeddablecontent-source-raw-missing',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$threshold = (int)$this->getConfig()->get( 'EmbeddableContentSourceTextTocThreshold' );
		if ( $threshold <= 0 ) {
			$threshold = 10;
		}
		$sections = SourceSectionMarkers::parse( $extracted['text'] );
		$sectionMax = SourceSectionMarkers::max( $sections );
		if ( $parsed['error'] === 'number' ) {
			$last = $parsed['failedKind'] === 'section' ? $sectionMax : count( $pages );
			$key = $parsed['failedKind'] === 'section'
				? 'embeddablecontent-source-raw-sectionrange-outofrange'
				: 'embeddablecontent-source-raw-pagerange-outofrange';
			$this->respondRaw( 400, $this->msg( $key, (string)$last )
				->inContentLanguage()->text() );
			return;
		}
		$isSection = $parsed['kind'] === 'section';
		$toc = null;
		if ( $parsed['from'] === null && count( $pages ) > $threshold ) {
			$toc = PdfTextExtractor::tableOfContentsForPdf( $title );
		}
		// The APA citation of the Source item linking the PDF sits above the
		// page-count header so an LLM always receives the reference first.
		$citation = SourceCitation::apaForPdf( $title, $this->getLanguage()->getCode() );
		$view = SourceRawTextView::build(
			$extracted['text'],
			$isSection ? null : $parsed['from'],
			$isSection ? null : $parsed['to'],
			$toc,
			$threshold,
			fn ( string $key, ...$args ): string => $this->msg(
				$key,
				...array_map( 'strval', $args )
			)->inContentLanguage()->text(),
			$citation,
			$isSection ? $parsed['from'] : null,
			$isSection ? $parsed['to'] : null
		);
		$this->respondRaw( $view['status'], $view['body'] );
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
