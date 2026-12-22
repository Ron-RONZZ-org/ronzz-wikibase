<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\FindReplace;

use MediaWiki\Content\TextContent;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Find and replace over one page (any logged-in editor) or many pages
 * (administrators). Exact/regex matching, optional case-insensitive search,
 * an approximate-match threshold, per-occurrence selection and case-aware
 * replacement; a partial-case match is never guessed at — it is listed for
 * manual resolution after the automatic pass.
 *
 * @license GPL-2.0-or-later
 */
class SpecialFindReplace extends SpecialPage {

	private const PAGE_LIMIT = 500;

	/**
	 * Multi-page replacements up to this many pages are applied immediately
	 * in the request; larger batches go through the job queue (which on this
	 * instance drains every 5 minutes).
	 */
	private const SYNC_PAGE_LIMIT = 20;

	public function __construct() {
		parent::__construct( 'FindReplace' );
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'findreplace-page';
	}

	/** @inheritDoc */
	public function doesWrites(): bool {
		return true;
	}

	/** CSRF check for a plain SpecialPage (which has no checkToken()). */
	private function tokenOk(): bool {
		return $this->getUser()->matchEditToken(
			(string)$this->getRequest()->getVal( 'wpEditToken' )
		);
	}

	/** @inheritDoc */
	public function execute( $par ) {
		$this->checkPermissions();
		$this->setHeaders();
		$out = $this->getOutput();
		$out->addModuleStyles( [
			'ext.findreplace',
			'mediawiki.codex.messagebox.styles',
		] );
		$out->addModules( 'ext.findreplace' );
		$request = $this->getRequest();
		switch ( $request->getVal( 'wpAction', '' ) ) {
			case 'search':
				$this->doSearch();
				break;
			case 'replace':
				$this->doReplace();
				break;
			case 'manual':
				$this->doManual();
				break;
			default:
				$this->showForm();
		}
	}

	private function showForm( ?string $notice = null, bool $success = false ): void {
		$out = $this->getOutput();
		$request = $this->getRequest();
		if ( $notice !== null ) {
			if ( $success ) {
				$out->addHTML( Html::successBox( $notice ) );
			} else {
				$out->addHTML( Html::errorBox( $notice ) );
			}
		}
		$pagePrefill = (string)$request->getVal( 'wpPage', (string)$request->getVal( 'page', '' ) );
		if ( $pagePrefill === '' ) {
			$pagePrefill = $this->getPageTitle()->getPrefixedText();
		}
		$namespaces = '';
		foreach ( $this->contentNamespaces() as $id => $name ) {
			$namespaces .= Html::rawElement(
				'label',
				[ 'class' => 'wb-findreplace-ns' ],
				Html::element( 'input', [ 'type' => 'checkbox', 'name' => 'wpNamespaces[]', 'value' => (string)$id ] )
					. ' ' . htmlspecialchars( $name )
			) . ' ';
		}
		$fields =
			$this->field( 'wpTerm', 'Search for', $request->getText( 'wpTerm' ) )
			. $this->field( 'wpReplace', 'Replace with', $request->getText( 'wpReplace' ) )
			. Html::rawElement( 'p', [], Html::rawElement( 'label', [], Html::element( 'input', [
				'type' => 'checkbox', 'name' => 'wpRegex', 'value' => '1',
				'checked' => $request->getBool( 'wpRegex' ) ? 'checked' : null,
			] ) . ' Use regular expressions' ) )
			. Html::rawElement( 'p', [], Html::rawElement( 'label', [], Html::element( 'input', [
				'type' => 'checkbox', 'name' => 'wpIgnoreCase', 'value' => '1',
				'checked' => $request->getBool( 'wpIgnoreCase', true ) ? 'checked' : null,
			] ) . ' Ignore capitalisation' ) )
			. Html::rawElement( 'p', [], Html::rawElement( 'label', [], 'Fuzzy match score: '
				. Html::element( 'input', [ 'type' => 'range', 'name' => 'wpFuzzy', 'min' => '0', 'max' => '100',
					'value' => (string)max( 0, min( 100, $request->getInt( 'wpFuzzy', 0 ) ) ) ] ) . ' (0 = exact)' ) )
			. Html::rawElement( 'p', [], Html::rawElement( 'label', [], 'Scope: '
				. Html::rawElement( 'select', [ 'name' => 'wpScope' ],
					Html::element( 'option', [ 'value' => 'page', 'selected' => $request->getVal( 'wpScope', 'page' ) === 'page' ? 'selected' : null ], 'Current page' )
					. Html::element( 'option', [ 'value' => 'all', 'selected' => $request->getVal( 'wpScope' ) === 'all' ? 'selected' : null ], 'All content pages' )
					. Html::element( 'option', [ 'value' => 'namespaces', 'selected' => $request->getVal( 'wpScope' ) === 'namespaces' ? 'selected' : null ], 'Selected namespaces' )
				) ) )
			. Html::rawElement( 'p', [], Html::rawElement( 'label', [], Html::element( 'input', [
				'type' => 'checkbox', 'name' => 'wpAutoCase', 'value' => '1',
				'checked' => $request->getBool( 'wpAutoCase', true ) ? 'checked' : null,
			] ) . ' Auto capitalisation' ) )
			. Html::rawElement( 'p', [ 'class' => 'wb-findreplace-namespaces' ], $namespaces )
			. Html::hidden( 'wpPage', $pagePrefill )
			. Html::hidden( 'wpAction', 'search' )
			. Html::hidden( 'wpEditToken', $this->getUser()->getEditToken() )
			. Html::element( 'button', [ 'type' => 'submit', 'class' => 'wb-embed-toolbar-btn' ], 'Find' );
		$out->addHTML( Html::rawElement( 'form', [ 'method' => 'post', 'class' => 'wb-findreplace' ], $fields ) );
		$out->addHTML( Html::rawElement( 'p', [ 'class' => 'wb-findreplace-note' ],
			'Single-page replace needs a logged-in editor; replacing across pages needs administrator rights.' ) );
	}

	private function field( string $name, string $label, string $value ): string {
		return Html::rawElement( 'p', [], Html::rawElement( 'label', [],
			htmlspecialchars( $label ) . ' ' . Html::element( 'input', [
				'type' => 'text', 'name' => $name, 'value' => $value, 'size' => '60',
			] ) ) );
	}

	private function doSearch(): void {
		if ( !$this->tokenOk() ) {
			$this->showForm( 'Your session expired; try again.' );
			return;
		}
		$request = $this->getRequest();
		$term = trim( (string)$request->getVal( 'wpTerm', '' ) );
		if ( $term === '' ) {
			$this->showForm( 'Enter the text to find.' );
			return;
		}
		$options = $this->options();
		$pages = $this->resolvePages( $options, $term );
		if ( $pages === null ) {
			return;
		}
		$groups = [];
		foreach ( $pages as $page ) {
			$matches = Matcher::find(
				$page['text'], $term, $options['regex'], $options['ignore_case'], $options['fuzzy']
			);
			if ( $matches === [] ) {
				continue;
			}
			$groups[] = [ 'page' => $page, 'matches' => $matches ];
		}
		$this->renderResults( $groups, $options, $term );
	}

	/** @return array<string,mixed> */
	private function options(): array {
		$request = $this->getRequest();
		return [
			'term' => trim( (string)$request->getVal( 'wpTerm', '' ) ),
			'replacement' => (string)$request->getVal( 'wpReplace', '' ),
			'regex' => $request->getBool( 'wpRegex' ),
			'ignore_case' => $request->getBool( 'wpIgnoreCase', true ),
			'fuzzy' => max( 0, min( 100, $request->getInt( 'wpFuzzy', 0 ) ) ),
			'auto_case' => $request->getBool( 'wpAutoCase', true ),
			'scope' => (string)$request->getVal( 'wpScope', 'page' ),
			'page' => (string)$request->getVal( 'wpPage', '' ),
		];
	}

	/**
	 * @param array<string,mixed> $options
	 * @return list<array{page_id:int,title:string,text:string}>|null null when an
	 *  error was already rendered
	 */
	private function resolvePages( array $options, string $term ): ?array {
		$services = MediaWikiServices::getInstance();
		$titleFactory = $services->getTitleFactory();
		$wikiPageFactory = $services->getWikiPageFactory();
		$namespaces = $this->contentNamespaces();
		if ( $options['scope'] === 'page' ) {
			$title = $titleFactory->newFromText( (string)$options['page'] );
			if ( $title === null || !$title->exists() ) {
				$this->showForm( 'The page does not exist.' );
				return null;
			}
			$content = $wikiPageFactory->newFromTitle( $title )->getContent();
			$text = $content instanceof TextContent ? $content->getText() : '';
			return [ [ 'page_id' => $title->getArticleID(), 'title' => $title->getPrefixedText(), 'text' => $text ] ];
		}
		if ( !$this->getUser()->isAllowed( 'findreplace-bulk' ) ) {
			$this->showForm( 'Replacing across pages requires administrator rights.' );
			return null;
		}
		$selected = $this->getRequest()->getArray( 'wpNamespaces', [] );
		$ids = [];
		foreach ( $selected as $value ) {
			$id = (int)$value;
			if ( array_key_exists( $id, $namespaces ) ) {
				$ids[] = $id;
			}
		}
		if ( $ids === [] ) {
			$ids = array_keys( $namespaces );
		}
		$finder = new PageFinder( $services->getConnectionProvider(), $services->getMainConfig() );
		$rows = $finder->find( $term, $ids, self::PAGE_LIMIT, $options['regex'], $options['ignore_case'] );
		$pages = [];
		foreach ( $rows as $row ) {
			$title = $titleFactory->newFromID( $row['page_id'] );
			if ( $title === null ) {
				continue;
			}
			$pages[] = [ 'page_id' => $row['page_id'], 'title' => $title->getPrefixedText(), 'text' => $row['old_text'] ];
		}
		return $pages;
	}

	/**
	 * @param list<array{page:array,matches:array}> $groups
	 * @param array<string,mixed> $options
	 */
	private function renderResults( array $groups, array $options, string $term ): void {
		$out = $this->getOutput();
		$count = 0;
		foreach ( $groups as $group ) {
			$count += count( $group['matches'] );
		}
		$out->setPageTitle( $this->msg( 'findreplace' )->text() );
		$out->addHTML( Html::element( 'p', [ 'class' => 'wb-findreplace-summary' ],
			$count === 0 ? 'No matches.' : "$count matches." ) );
		if ( $count === 0 ) {
			$this->showForm();
			return;
		}
		$rows = '';
		foreach ( $groups as $group ) {
			$pageId = $group['page']['page_id'];
			$title = Title::newFromText( $group['page']['title'] );
			$link = $title !== null ? $this->getLinkRenderer()->makeLink( $title ) : htmlspecialchars( $group['page']['title'] );
			foreach ( $group['matches'] as $index => $match ) {
				$rows .= Html::rawElement( 'tr', [], Html::rawElement( 'td', [],
					Html::element( 'input', [ 'type' => 'checkbox', 'name' => 'wpMatch[]',
						'value' => $pageId . ':' . $index, 'checked' => 'checked' ] )
				) . Html::rawElement( 'td', [], $link )
					. Html::rawElement( 'td', [], $this->context( $group['page']['text'], $match ) )
					. Html::rawElement( 'td', [], (string)$match['score'] )
					. Html::rawElement( 'td', [], $match['variant'] ) );
			}
		}
		$form = Html::rawElement( 'table', [ 'class' => 'wikitable wb-findreplace-results' ],
			Html::rawElement( 'tr', [], Html::element( 'th', [], '' ) . Html::element( 'th', [], 'Page' )
				. Html::element( 'th', [], 'Match' ) . Html::element( 'th', [], 'Score' )
				. Html::element( 'th', [], 'Case' ) ) . $rows );
		$toolbar = Html::rawElement( 'div', [ 'class' => 'wb-findreplace-toolbar' ],
			Html::element( 'button', [ 'type' => 'button', 'class' => 'wb-embed-toolbar-btn', 'data-wb-select' => 'all' ], 'Select all' )
			. Html::element( 'button', [ 'type' => 'button', 'class' => 'wb-embed-toolbar-btn', 'data-wb-select' => 'none' ], 'Deselect all' )
			. Html::rawElement( 'label', [], ' Replace selected with '
				. Html::element( 'input', [ 'type' => 'text', 'name' => 'wpReplace', 'value' => (string)$options['replacement'], 'size' => '40' ] ) )
			. Html::element( 'button', [ 'type' => 'submit', 'class' => 'wb-embed-toolbar-btn' ], 'Replace selected' )
		);
		$hidden = Html::hidden( 'wpAction', 'replace' )
			. Html::hidden( 'wpTerm', $term )
			. Html::hidden( 'wpRegex', $options['regex'] ? '1' : '' )
			. Html::hidden( 'wpIgnoreCase', $options['ignore_case'] ? '1' : '' )
			. Html::hidden( 'wpFuzzy', (string)$options['fuzzy'] )
			. Html::hidden( 'wpAutoCase', $options['auto_case'] ? '1' : '' )
			. Html::hidden( 'wpScope', (string)$options['scope'] )
			. Html::hidden( 'wpPage', (string)$options['page'] )
			. Html::hidden( 'wpEditToken', $this->getUser()->getEditToken() );
		$out->addHTML( Html::rawElement( 'form', [ 'method' => 'post', 'class' => 'wb-findreplace' ],
			$hidden . $toolbar . $form ) );
	}

	/** @param array{start:int,length:int,matched:string} $match */
	private function context( string $text, array $match ): string {
		$start = max( 0, $match['start'] - 60 );
		$before = htmlspecialchars( substr( $text, $start, $match['start'] - $start ) );
		$hit = htmlspecialchars( substr( $text, $match['start'], $match['length'] ) );
		$after = htmlspecialchars( substr( $text, $match['start'] + $match['length'], 60 ) );
		return $before . Html::rawElement( 'mark', [], $hit ) . $after;
	}

	private function doReplace(): void {
		if ( !$this->tokenOk() ) {
			$this->showForm( 'Your session expired; try again.' );
			return;
		}
		$options = $this->options();
		$selected = $this->getRequest()->getArray( 'wpMatch', [] );
		if ( $selected === [] ) {
			$this->showForm( 'Select at least one match.' );
			return;
		}
		$byPage = [];
		foreach ( $selected as $value ) {
			$parts = explode( ':', (string)$value, 2 );
			if ( count( $parts ) === 2 ) {
				$byPage[ (int)$parts[0] ][] = (int)$parts[1];
			}
		}
		$services = MediaWikiServices::getInstance();
		$titleFactory = $services->getTitleFactory();
		$wikiPageFactory = $services->getWikiPageFactory();
		$user = $this->getUser();
		$bulk = $options['scope'] !== 'page';
		if ( $bulk && !$user->isAllowed( 'findreplace-bulk' ) ) {
			$this->showForm( 'Replacing across pages requires administrator rights.' );
			return;
		}
		$work = [];
		$manual = [];
		foreach ( $byPage as $pageId => $indices ) {
			$title = $titleFactory->newFromID( $pageId );
			if ( $title === null ) {
				continue;
			}
			$wikiPage = $wikiPageFactory->newFromTitle( $title );
			$content = $wikiPage->getContent();
			if ( !$content instanceof TextContent ) {
				continue;
			}
			$text = $content->getText();
			$matches = Matcher::find(
				$text, $options['term'], $options['regex'], $options['ignore_case'], $options['fuzzy']
			);
			$selectedEntries = [];
			foreach ( $indices as $index ) {
				if ( !isset( $matches[$index] ) ) {
					continue;
				}
				$new = Matcher::replacementFor(
					$matches[$index]['matched'], $options['term'], $options['replacement'], $options['auto_case']
				);
				if ( $new === null ) {
					$manual[] = [ 'page_id' => $pageId, 'title' => $title->getPrefixedText(),
						'index' => $index, 'matched' => $matches[$index]['matched'] ];
					continue;
				}
				$selectedEntries[] = [ $index, $matches[$index]['matched'] ];
			}
			if ( $selectedEntries === [] ) {
				continue;
			}
			$work[] = [
				'title' => $title,
				'wikiPage' => $wikiPage,
				'content' => $content,
				'text' => $text,
				'matches' => $matches,
				'entries' => $selectedEntries,
			];
		}
		$sync = !$bulk || count( $work ) <= self::SYNC_PAGE_LIMIT;
		$applied = 0;
		$queued = 0;
		$errors = [];
		if ( $sync ) {
			foreach ( $work as $item ) {
				$title = $item['title'];
				if ( !$user->isAllowed( 'edit' ) || !$user->probablyCan( 'edit', $title ) ) {
					$errors[] = $title->getPrefixedText() . ': permission denied';
					continue;
				}
				$text = $this->applyToText( $item['text'], $item['matches'], $item['entries'], $options );
				$status = $item['wikiPage']->doUserEditContent(
					\MediaWiki\Content\ContentHandler::makeContent( $text, $title, $item['content']->getModel() ),
					$user,
					'Find and replace: "' . $options['term'] . '" → "' . $options['replacement'] . '"',
					EDIT_UPDATE
				);
				if ( $status->isOK() ) {
					$applied++;
				} else {
					$errors[] = $title->getPrefixedText() . ': ' . (string)$status->getWikiText();
				}
			}
		} else {
			$jobQueue = $services->getJobQueueGroup();
			foreach ( $work as $item ) {
				$title = $item['title'];
				$job = $services->getJobFactory()->newJob( 'findReplace', [
					'namespace' => $title->getNamespace(),
					'title' => $title->getDBkey(),
					'user_id' => $user->getId(),
					'term' => $options['term'],
					'replacement' => $options['replacement'],
					'regex' => $options['regex'],
					'ignore_case' => $options['ignore_case'],
					'fuzzy' => $options['fuzzy'],
					'auto_case' => $options['auto_case'],
					'selected' => $item['entries'],
					'edit_summary' => 'Find and replace via Special:FindReplace',
				] );
				if ( $job !== null ) {
					$jobQueue->push( $job );
					$queued++;
				} else {
					$errors[] = $title->getPrefixedText() . ': could not queue job';
				}
			}
		}
		$out = $this->getOutput();
		if ( $applied > 0 ) {
			$out->addHTML( Html::successBox( "Updated $applied page(s)." ) );
		}
		if ( $queued > 0 ) {
			$out->addHTML( Html::successBox(
				"Queued on $queued page(s). The job queue applies them within about 5 minutes."
			) );
		}
		if ( $errors !== [] ) {
			$out->addHTML( Html::errorBox(
				Html::element( 'p', [], 'Some edits could not be applied:' )
				. Html::rawElement( 'ul', [], implode( '', array_map(
					static fn ( string $error ): string => Html::rawElement( 'li', [], htmlspecialchars( $error ) ),
					$errors
				) ) )
			) );
		}
		$this->renderManual( $manual, $options );
		if ( $manual !== [] ) {
			return;
		}
		if ( $errors === [] && ( $applied > 0 || $queued > 0 ) ) {
			$this->showForm( 'Done.', true );
		} elseif ( $errors === [] ) {
			$this->showForm( 'No edits were applied — the selected matches no longer exist.' );
		} else {
			$this->showForm();
		}
	}

	/**
	 * @param array{start:int,length:int,matched:string}[] $matches
	 * @param list<array{0:int,1:string}> $entries
	 * @param array<string,mixed> $options
	 */
	private function applyToText( string $text, array $matches, array $entries, array $options ): string {
		$replacements = [];
		foreach ( $entries as [ $index, $expected ] ) {
			if ( !isset( $matches[$index] ) || $matches[$index]['matched'] !== $expected ) {
				continue;
			}
			$new = Matcher::replacementFor(
				$matches[$index]['matched'], $options['term'], $options['replacement'], $options['auto_case']
			);
			if ( $new !== null ) {
				$replacements[] = [ $matches[$index], $new ];
			}
		}
		usort( $replacements, static fn ( array $a, array $b ): int => $b[0]['start'] <=> $a[0]['start'] );
		foreach ( $replacements as [ $match, $new ] ) {
			$text = substr_replace( $text, $new, $match['start'], $match['length'] );
		}
		return $text;
	}

	/** @param list<array{page:string,index:int,matched:string}> $manual */
	private function renderManual( array $manual, array $options ): void {
		if ( $manual === [] ) {
			return;
		}
		$out = $this->getOutput();
		$out->addHTML( Html::element( 'h2', [], 'Needs manual case resolution' ) );
		$rows = '';
		foreach ( $manual as $entry ) {
			$key = $entry['page_id'] . ':' . $entry['index'];
			$rows .= Html::rawElement( 'tr', [], Html::rawElement( 'td', [], htmlspecialchars( $entry['title'] ) )
				. Html::rawElement( 'td', [], htmlspecialchars( $entry['matched'] ) )
				. Html::rawElement( 'td', [], Html::element( 'input', [
					'type' => 'text', 'name' => 'wpManual[' . $key . ']',
					'value' => $options['replacement'], 'size' => '40',
				] ) ) );
		}
		$form = Html::hidden( 'wpAction', 'manual' )
			. Html::hidden( 'wpTerm', (string)$options['term'] )
			. Html::hidden( 'wpRegex', $options['regex'] ? '1' : '' )
			. Html::hidden( 'wpIgnoreCase', $options['ignore_case'] ? '1' : '' )
			. Html::hidden( 'wpFuzzy', (string)$options['fuzzy'] )
			. Html::hidden( 'wpEditToken', $this->getUser()->getEditToken() )
			. Html::rawElement( 'table', [ 'class' => 'wikitable' ],
				Html::rawElement( 'tr', [], Html::element( 'th', [], 'Page' ) . Html::element( 'th', [], 'Matched' )
					. Html::element( 'th', [], 'Replace with' ) ) . $rows )
			. Html::element( 'button', [ 'type' => 'submit', 'class' => 'wb-embed-toolbar-btn' ], 'Replace entries' );
		$out->addHTML( Html::rawElement( 'form', [ 'method' => 'post' ], $form ) );
	}

	private function doManual(): void {
		if ( !$this->tokenOk() ) {
			$this->showForm( 'Your session expired; try again.' );
			return;
		}
		$request = $this->getRequest();
		$entries = $request->getArray( 'wpManual', [] );
		$term = (string)$request->getVal( 'wpTerm', '' );
		$regex = $request->getBool( 'wpRegex' );
		$ignoreCase = $request->getBool( 'wpIgnoreCase', true );
		$fuzzy = max( 0, min( 100, $request->getInt( 'wpFuzzy', 0 ) ) );
		$services = MediaWikiServices::getInstance();
		$titleFactory = $services->getTitleFactory();
		$wikiPageFactory = $services->getWikiPageFactory();
		$user = $this->getUser();
		$byPage = [];
		foreach ( $entries as $key => $new ) {
			$parts = explode( ':', (string)$key, 2 );
			if ( count( $parts ) === 2 && trim( (string)$new ) !== '' ) {
				$byPage[ (int)$parts[0] ][] = [ (int)$parts[1], (string)$new ];
			}
		}
		$count = 0;
		foreach ( $byPage as $pageId => $list ) {
			$title = $titleFactory->newFromID( (int)$pageId );
			if ( $title === null || !$user->probablyCan( 'edit', $title ) ) {
				continue;
			}
			$wikiPage = $wikiPageFactory->newFromTitle( $title );
			$content = $wikiPage->getContent();
			if ( !$content instanceof TextContent ) {
				continue;
			}
			$text = $content->getText();
			$matches = Matcher::find( $text, $term, $regex, $ignoreCase, $fuzzy );
			$replacements = [];
			foreach ( $list as [ $index, $new ] ) {
				if ( isset( $matches[$index] ) ) {
					$replacements[] = [ $matches[$index], $new ];
				}
			}
			usort( $replacements, static fn ( array $a, array $b ): int => $b[0]['start'] <=> $a[0]['start'] );
			foreach ( $replacements as [ $match, $new ] ) {
				$text = substr_replace( $text, $new, $match['start'], $match['length'] );
			}
			$status = $wikiPage->doUserEditContent(
				\MediaWiki\Content\ContentHandler::makeContent( $text, $title, $content->getModel() ),
				$user, 'Find and replace (manual case)', EDIT_UPDATE
			);
			if ( $status->isOK() ) {
				$count++;
			}
		}
		$out = $this->getOutput();
		if ( $count > 0 ) {
			$out->addHTML( Html::successBox( "Updated $count page(s)." ) );
			$this->showForm( 'Done.', true );
		} else {
			$this->showForm( 'No edits were applied.' );
		}
	}

	/** @return array<int,string> namespace id => display name */
	private function contentNamespaces(): array {
		$info = MediaWikiServices::getInstance()->getNamespaceInfo();
		$out = [];
		foreach ( $info->getContentNamespaces() as $id ) {
			$name = $info->getCanonicalName( $id );
			$out[ $id ] = $name === false || $name === '' ? "Namespace $id" : $name;
		}
		return $out;
	}
}
