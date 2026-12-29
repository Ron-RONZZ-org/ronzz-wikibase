<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use LibreScienceTools\LLMContextGate;
use LibreScienceTools\Pdf\PageDelimitedMarkdown;
use LibreScienceTools\Pdf\PdfTextExtractor;
use LibreScienceTools\Pdf\SourceRawTextView;
use LibreScienceTools\SourceText\MediaStore;
use LibreScienceTools\SourceText\SourceTextResolver;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Special:SourceText — the human-readable view of a PDF's Markdown
 * extraction, plus the raw-text endpoint used by LLM context links.
 *
 * HTML view: Special:SourceText?file=File:X.pdf (or /File:X.pdf).
 * Raw text:  Special:SourceText/raw/File:X.pdf[/page/N | /page/N-M]
 *            Special:SourceText/raw/item/<Qid>[/page/N[-M] | /section/N[-M]]
 *            Special:SourceText/raw/item/<Qid>/media/   (media manifest, JSON)
 *            Special:SourceText/raw/item/<Qid>/media/<id> (one media File)
 *            Special:SourceText/raw/File:<name>/media   (a File page's bytes)
 *            (plain text / media bytes, the same access rule as the source
 *            file).
 *
 * A valid `wbllmtoken` (see LLMContextGate) authenticates an anonymous fetch
 * of these raw endpoints for the bound resource for the token's lifetime; the
 * raw endpoints reached with a valid token also carry the token + usage
 * instructions at the top of the response.
 *
 * The `item/` route addresses the canonical Source-level LLM context
 * (`SourceText\SourceTextResolver` — today the companion File
 * `File:<Source label> (LLM context).txt`), so the LLM-context URL is keyed
 * by the Source item and survives a rename of the companion file. Both raw
 * routes share one response composition (`composeRaw`) — the same citation,
 * page/section suffixes, headers and 400 reasons.
 *
 * Both forms share the access rule: public files are readable by anyone;
 * internal-use files (and their companions) require a logged-in session. For
 * a large document (more than `LibreScienceToolsSourceTextTocThreshold`
 * physical pages) the raw endpoint with no page suffix returns the Source's
 * recorded table of contents instead of the full text.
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
				Html::errorBox( $this->msg( 'libresciencetools-sourcefile-invalidfile', $fileParam ?: '?' )->escaped() )
			);
			return;
		}
		if ( !PdfTextExtractor::isPdf( $title ) ) {
			$this->getOutput()->addHTML(
				Html::errorBox( $this->msg( 'libresciencetools-sourcefile-invalidfile', $title->getPrefixedText() )->escaped() )
			);
			return;
		}
		$this->getOutput()->setPageTitle(
			$this->msg( 'libresciencetools-source-text-title', $title->getText() )->text()
		);
		if ( InternalFile::isInternal( $title ) && $this->getUser()->isAnon() ) {
			$login = SpecialPage::getTitleFor( 'UserLogin' )->getFullURL( [
				'returnto' => $this->getPageTitle()->getPrefixedText(),
				'returntoquery' => $request->getRawQueryString(),
			] );
			$this->getOutput()->addHTML( Html::warningBox(
				$this->msg( 'libresciencetools-internal-file-loginrequired' )->escaped()
				. ' ' . Html::element( 'a', [ 'href' => $login ], $this->msg( 'login' )->text() )
			) );
			return;
		}
		$extracted = PdfTextExtractor::read( $title );
		if ( $extracted === null ) {
			$this->getOutput()->addHTML( Html::errorBox(
				$this->msg( 'libresciencetools-source-text-missing', $title->getPrefixedText() )->escaped()
			) );
			return;
		}
		$mdTitle = PdfTextExtractor::extractedTitle( $title );
		$this->getOutput()->addModules( 'ext.libreScienceTools.sourcefiletext' );
		$this->getOutput()->addHTML( Html::warningBox(
			$this->msg( 'libresciencetools-source-text-notice' )->escaped()
			. ( $extracted['partial'] ? ' ' . $this->msg( 'libresciencetools-source-text-partial' )->escaped() : '' )
			. ' ' . Html::element(
				'a',
				[ 'href' => $title->getLocalURL() ],
				$this->msg( 'libresciencetools-source-text-pdf' )->text()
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
			], $this->msg( 'libresciencetools-source-text-copy' )->text() )
			. '</div>'
			. '<pre class="wb-source-text">' . htmlspecialchars( $extracted['text'] ) . '</pre>'
		);
	}

	/**
	 * Raw text response:
	 * `Special:SourceText/raw/File:X.pdf[/page/N[-M] | /section/N[-M]]`
	 * and `Special:SourceText/raw/item/<Qid>[/page/N[-M] | /section/N[-M]]`.
	 * Plain text (Markdown), no HTML chrome; the same access gate as the
	 * access file; large files without a range suffix return the Source's
	 * recorded table of contents with page-range instructions.
	 */
	private function executeRaw( string $subPage ): void {
		$mediaRoute = SourceTextRoute::parseItemMedia( $subPage );
		if ( $mediaRoute !== null ) {
			$this->executeRawItemMedia( $mediaRoute );
			return;
		}
		$fileMedia = SourceTextRoute::parseFileMedia( $subPage );
		if ( $fileMedia !== null ) {
			$this->executeRawFileMedia( $fileMedia['target'] );
			return;
		}
		$route = SourceTextRoute::parse( $subPage );
		$parsed = $route['suffix'];
		if ( $parsed['error'] === 'both' ) {
			$this->respondRaw( 400, $this->msg(
				'libresciencetools-source-raw-bothranges'
			)->inContentLanguage()->text() );
			return;
		}
		if ( $route['kind'] === SourceTextRoute::KIND_ITEM ) {
			$this->executeRawItem( $route['target'], $parsed );
			return;
		}
		$this->executeRawFile( $route['target'], $parsed );
	}

	/**
	 * The File route: one access PDF's Tika extraction.
	 *
	 * @param array{kind:?string,from:?int,to:?int,error:?string,failedKind:?string} $parsed
	 */
	private function executeRawFile( string $fileParam, array $parsed ): void {
		$title = Title::newFromText( $fileParam, NS_FILE );
		if ( $title === null || $title->getNamespace() !== NS_FILE || !$title->exists() ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-sourcefile-invalidfile',
				$fileParam !== '' ? $fileParam : '?'
			)->inContentLanguage()->text() );
			return;
		}
		if ( InternalFile::isInternal( $title ) && !$this->getUser()->isRegistered() ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-loginrequired'
			)->inContentLanguage()->text() );
			return;
		}
		if ( !$this->userCanRead( $title ) ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-forbidden'
			)->inContentLanguage()->text() );
			return;
		}
		if ( !PdfTextExtractor::isPdf( $title ) ) {
			$this->respondRaw( 400, $this->msg(
				'libresciencetools-sourcefile-invalidfile',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$extracted = PdfTextExtractor::read( $title );
		if ( $extracted === null ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-missing',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$text = (string)$extracted['text'];
		if ( PageDelimitedMarkdown::pageCount( $text ) === 0 ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-missing',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$this->composeRaw(
			$parsed,
			$text,
			// The APA citation of the Source item linking the PDF sits above
			// the page-count header so an LLM always receives the reference
			// first.
			fn (): ?string => SourceCitation::apaForPdf( $title, $this->getLanguage()->getCode() ),
			fn (): ?string => PdfTextExtractor::tableOfContentsForPdf( $title ),
			SpecialPage::getTitleFor( 'SourceText', 'raw/File:' . $title->getText() )->getFullURL()
		);
	}

	/**
	 * The File-page raw media sub-route (`raw/File:<name>/media`): the
	 * original bytes of a File: page's file. The gate is the file's own —
	 * public files are streamed to anyone with `read`, internal-use files
	 * require a logged-in session (a valid `wbllmtoken` authenticates the
	 * request as its owner, see LLMContextGate).
	 */
	private function executeRawFileMedia( string $fileParam ): void {
		$title = Title::newFromText( $fileParam, NS_FILE );
		if ( $title === null || $title->getNamespace() !== NS_FILE || !$title->exists() ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-sourcefile-invalidfile',
				$fileParam !== '' ? $fileParam : '?'
			)->inContentLanguage()->text() );
			return;
		}
		if ( InternalFile::isInternal( $title ) && !$this->getUser()->isRegistered() ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-loginrequired'
			)->inContentLanguage()->text() );
			return;
		}
		if ( !$this->userCanRead( $title ) ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-forbidden'
			)->inContentLanguage()->text() );
			return;
		}
		$file = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo()->findFile( $title );
		if ( $file === false || !$file->exists() ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-sourcefile-invalidfile',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$path = $file->getLocalRefPath();
		if ( $path === false || $path === '' || !is_file( $path ) || !is_readable( $path ) ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-sourcefile-invalidfile',
				$title->getPrefixedText()
			)->inContentLanguage()->text() );
			return;
		}
		$this->respondRawFile( $path, (string)$file->getMimeType(), $title->getText() );
	}

	/**
	 * The Source-item route: the canonical Source-level LLM context
	 * (`SourceText\SourceTextResolver`). The companion file's own gate
	 * applies — an internal companion requires a logged-in session, and the
	 * `read` permission is checked on the companion page.
	 *
	 * @param array{kind:?string,from:?int,to:?int,error:?string,failedKind:?string} $parsed
	 */
	private function executeRawItem( string $itemParam, array $parsed ): void {
		$qid = strtoupper( trim( $itemParam ) );
		if ( preg_match( '/^Q[1-9]\d*$/', $qid ) !== 1 ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-invaliditem',
				$itemParam !== '' ? $itemParam : '?'
			)->inContentLanguage()->text() );
			return;
		}
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $qid ) );
		} catch ( \Throwable $e ) {
			$item = null;
		}
		if ( !$item instanceof Item ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-invaliditem',
				$qid
			)->inContentLanguage()->text() );
			return;
		}
		$resolved = SourceTextResolver::forItem( $item );
		if ( $resolved === null ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-nocompanion',
				$qid
			)->inContentLanguage()->text() );
			return;
		}
		if ( $resolved['internal'] && !$this->getUser()->isRegistered() ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-loginrequired'
			)->inContentLanguage()->text() );
			return;
		}
		if ( !$this->userCanRead( $resolved['title'] ) ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-forbidden'
			)->inContentLanguage()->text() );
			return;
		}
		$text = $resolved['text'];
		if ( PageDelimitedMarkdown::pageCount( $text ) === 0 ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-nocompanion',
				$qid
			)->inContentLanguage()->text() );
			return;
		}
		$this->composeRaw(
			$parsed,
			$text,
			fn (): ?string => SourceCitation::apaForItem( $qid, $this->getLanguage()->getCode() ),
			fn (): ?string => SourceTextResolver::tableOfContents( $item ),
			SpecialPage::getTitleFor( 'SourceText', 'raw/item/' . $qid )->getFullURL()
		);
	}

	/**
	 * The Source-item media sub-route: the media manifest (JSON) or one media
	 * companion File's bytes. The gate is the companion's own — an internal
	 * companion requires a logged-in session (403 plain text) plus the `read`
	 * permission check on the companion page — and an invalid id is a 400,
	 * an unknown one a 404.
	 *
	 * @param array{kind:string,target:string,mediaId:string} $route
	 */
	private function executeRawItemMedia( array $route ): void {
		$qid = strtoupper( trim( $route['target'] ) );
		if ( preg_match( '/^Q[1-9]\d*$/', $qid ) !== 1 ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-invaliditem',
				$route['target'] !== '' ? $route['target'] : '?'
			)->inContentLanguage()->text() );
			return;
		}
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $qid ) );
		} catch ( \Throwable $e ) {
			$item = null;
		}
		if ( !$item instanceof Item ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-invaliditem',
				$qid
			)->inContentLanguage()->text() );
			return;
		}
		$resolved = SourceTextResolver::forItem( $item );
		if ( $resolved === null ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-nocompanion',
				$qid
			)->inContentLanguage()->text() );
			return;
		}
		if ( $resolved['internal'] && !$this->getUser()->isRegistered() ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-loginrequired'
			)->inContentLanguage()->text() );
			return;
		}
		if ( !$this->userCanRead( $resolved['title'] ) ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-forbidden'
			)->inContentLanguage()->text() );
			return;
		}
		if ( $route['kind'] === SourceTextRoute::KIND_ITEM_MEDIA_MANIFEST ) {
			$this->respondRawJson( 200, SourceMedia::manifestJson( MediaStore::manifest( $item ) ) );
			return;
		}
		$mediaId = $route['mediaId'];
		if ( !SourceMedia::isValidId( $mediaId ) ) {
			$this->respondRaw( 400, $this->msg(
				'libresciencetools-source-raw-media-invalidid',
				$mediaId
			)->inContentLanguage()->text() );
			return;
		}
		$entry = MediaStore::findMedia( $item, $mediaId );
		if ( $entry === null ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-media-notfound',
				$mediaId
			)->inContentLanguage()->text() );
			return;
		}
		if ( !$this->userCanRead( $entry['title'] ) ) {
			$this->respondRaw( 403, $this->msg(
				'libresciencetools-source-raw-forbidden'
			)->inContentLanguage()->text() );
			return;
		}
		$media = MediaStore::read( $item, $mediaId, $entry['extension'] );
		if ( $media === null ) {
			$this->respondRaw( 404, $this->msg(
				'libresciencetools-source-raw-media-notfound',
				$mediaId
			)->inContentLanguage()->text() );
			return;
		}
		$this->respondRawBytes(
			200,
			$media['bytes'],
			SourceMedia::contentTypeForExtension( $entry['extension'] ),
			$mediaId . '.' . $entry['extension']
		);
	}

	/**
	 * Compose and send the raw response for one resolved canonical text and
	 * its parsed range suffix. Shared by both raw routes so the citation,
	 * headers, page/section ranges and 400 reasons cannot drift apart.
	 *
	 * @param array{kind:?string,from:?int,to:?int,error:?string,failedKind:?string} $parsed
	 * @param callable():?string $citationProvider called only for a 200 response
	 * @param callable():?string $tocProvider called only when a large document
	 *   is requested without a range suffix
	 * @param string $baseUrl the unsuffixed raw URL of the resource (for the
	 *   token block's examples when the request was token-authenticated)
	 */
	private function composeRaw(
		array $parsed,
		string $text,
		callable $citationProvider,
		callable $tocProvider,
		string $baseUrl = ''
	): void {
		$pages = PageDelimitedMarkdown::splitPages( $text );
		$threshold = (int)$this->getConfig()->get( 'LibreScienceToolsSourceTextTocThreshold' );
		if ( $threshold <= 0 ) {
			$threshold = 10;
		}
		$sections = SourceSectionMarkers::parse( $text );
		$sectionMax = SourceSectionMarkers::max( $sections );
		if ( $parsed['error'] === 'number' ) {
			$last = $parsed['failedKind'] === 'section' ? $sectionMax : count( $pages );
			$key = $parsed['failedKind'] === 'section'
				? 'libresciencetools-source-raw-sectionrange-outofrange'
				: 'libresciencetools-source-raw-pagerange-outofrange';
			$this->respondRaw( 400, $this->msg( $key, (string)$last )
				->inContentLanguage()->text() );
			return;
		}
		$isSection = $parsed['kind'] === 'section';
		$toc = null;
		if ( $parsed['from'] === null && count( $pages ) > $threshold ) {
			$toc = $tocProvider();
		}
		$suffixes = [];
		if ( count( $pages ) > 0 ) {
			$suffixes[] = '/page/1-' . min( 2, count( $pages ) );
		}
		if ( $sectionMax > 0 ) {
			$suffixes[] = '/section/1-' . min( 2, $sectionMax );
		}
		$view = SourceRawTextView::build(
			$text,
			$isSection ? null : $parsed['from'],
			$isSection ? null : $parsed['to'],
			$toc,
			$threshold,
			fn ( string $key, ...$args ): string => $this->msg(
				$key,
				...array_map( 'strval', $args )
			)->inContentLanguage()->text(),
			$citationProvider(),
			$isSection ? $parsed['from'] : null,
			$isSection ? $parsed['to'] : null,
			$this->tokenAccessBlock( $baseUrl, $suffixes )
		);
		$this->respondRaw( $view['status'], $view['body'] );
	}

	/**
	 * The plain-text token block for a token-authenticated Source raw
	 * response: the token, its expiry and example range calls. Null when the
	 * request did not carry a valid token.
	 *
	 * @param string[] $suffixes path suffixes appended to the base URL in the
	 *   examples (e.g. `/page/1-2`)
	 */
	private function tokenAccessBlock( string $baseUrl, array $suffixes ): ?string {
		$auth = LLMContextGate::authorized();
		if ( $auth === null || $baseUrl === '' ) {
			return null;
		}
		$token = $auth['token'];
		$examples = [ LLMContextToken::appendToUrl( $baseUrl, $token ) ];
		foreach ( $suffixes as $suffix ) {
			$examples[] = LLMContextToken::appendToUrl( $baseUrl . $suffix, $token );
		}
		$lines = LLMContextHeader::lines(
			[
				'title' => '',
				'resourceUrl' => $baseUrl,
				'token' => $token,
				'expires' => gmdate( 'Y-m-d H:i', $auth['expiry'] ),
				'validity' => LLMContextGate::validityLabel( $this->getLanguage() ),
				'examples' => $examples,
			],
			fn ( string $key, ...$args ): string => $this->msg(
				$key,
				...array_map( 'strval', $args )
			)->inContentLanguage()->text()
		);
		return $lines === [] ? null : implode( "\n", $lines );
	}

	/** The `read` permission check on the page a raw route serves. */
	private function userCanRead( Title $title ): bool {
		$permissionManager = MediaWikiServices::getInstance()->getPermissionManager();
		return $permissionManager->userCan( 'read', $this->getUser(), $title );
	}

	private function respondRaw( int $status, string $text ): void {
		$this->respondRawBytes( $status, $text, 'text/plain; charset=utf-8' );
	}

	/** A JSON raw response (the media manifest). */
	private function respondRawJson( int $status, string $json ): void {
		$this->respondRawBytes( $status, $json, 'application/json; charset=utf-8' );
	}

	/** Send one raw response body with its content type and no cache. */
	private function respondRawBytes(
		int $status,
		string $body,
		string $contentType,
		string $filename = ''
	): void {
		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		$output->disable();
		$response = $this->getRequest()->response();
		$response->statusHeader( $status );
		$response->header( 'Content-Type: ' . $contentType );
		if ( $filename !== '' ) {
			$response->header(
				'Content-Disposition: inline; filename="' . str_replace( '"', '', $filename ) . '"'
			);
		}
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'Cache-Control: private, no-store' );
		$response->header( 'X-Robots-Tag: noindex' );
		echo $body;
	}

	/** Stream one local file's original bytes (the File media route). */
	private function respondRawFile( string $path, string $contentType, string $filename ): void {
		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		$output->disable();
		$response = $this->getRequest()->response();
		$response->statusHeader( 200 );
		$response->header(
			'Content-Type: ' . ( $contentType !== '' ? $contentType : 'application/octet-stream' )
		);
		$size = filesize( $path );
		if ( $size !== false ) {
			$response->header( 'Content-Length: ' . $size );
		}
		$response->header(
			'Content-Disposition: inline; filename="' . str_replace( '"', '', $filename ) . '"'
		);
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'Cache-Control: private, no-store' );
		$response->header( 'X-Robots-Tag: noindex' );
		readfile( $path );
	}
}
