<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Portal;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Special:Browse — the public category browser.
 *
 * Root view lists categories with no parent category (hidden categories and
 * empty categories excluded). A category view lists subcategories as square
 * tiles and pages as cards, with a breadcrumb, parent links, pagination and
 * the global search form always at the top. Page listings respect read
 * permissions, so gated namespaces (RonzzIT/RonzzInt) never leak.
 *
 * @license GPL-2.0-or-later
 */
final class SpecialBrowse extends SpecialPage {

	private const PAGE_LIMIT = 60;
	private const SUB_CATEGORY_LIMIT = 500;

	public function __construct() {
		parent::__construct( 'Browse' );
	}

	public function getDescription() {
		return $this->msg( 'portal-browse-title' );
	}

	protected function getGroupName(): string {
		return 'pages';
	}

	/** @param string|null $par category name from the subpage */
	public function execute( $par ) {
		$this->setHeaders();
		$output = $this->getOutput();
		$output->addModuleStyles( [ 'ext.portal' ] );
		$output->addModules( [ 'ext.portal.searchsuggest' ] );

		$searchUrl = SpecialPage::getTitleFor( 'Search' )->getLinkURL();
		$output->addHTML( PortalHtml::searchForm(
			$searchUrl,
			$this->msg( 'portal-search-placeholder' )->text(),
			$this->msg( 'portal-search-button' )->text()
		) );

		$category = trim( (string)$par );
		if ( $category === '' ) {
			$category = trim( $this->getRequest()->getText( 'cat', '' ) );
		}
		$services = MediaWikiServices::getInstance();
		$repository = new CategoryRepository( $services->getConnectionProvider() );

		if ( $category === '' ) {
			$this->renderRoots( $repository );
			return;
		}
		$this->renderCategory(
			$repository,
			$services->getPermissionManager(),
			$category
		);
	}

	private function renderRoots( CategoryRepository $repository ): void {
		$output = $this->getOutput();
		$roots = $repository->roots();
		$pageIds = $repository->categoryPageIds( $roots );
		$icons = $repository->iconValues( array_values( $pageIds ) );

		$output->addHTML(
			'<div class="wb-portal-browse" data-wb-portal-browse="root">'
			. '<h2 class="wb-portal-heading">'
			. $this->msg( 'portal-browse-root-heading' )->escaped() . '</h2>'
		);
		if ( $roots === [] ) {
			$output->addHTML(
				'<p class="wb-portal-empty">'
				. $this->msg( 'portal-browse-empty' )->escaped() . '</p>'
			);
		} else {
			$tiles = [];
			foreach ( $roots as $dbkey ) {
				$title = Title::makeTitle( NS_CATEGORY, $dbkey );
				if ( $title === null ) {
					continue;
				}
				$pageId = $pageIds[$dbkey] ?? null;
				$iconValue = $pageId !== null ? ( $icons[$pageId] ?? null ) : null;
				$tiles[] = PortalHtml::tile(
					SpecialPage::getTitleFor( 'Browse', $title->getText() )->getLinkURL(),
					$title->getText(),
					IconResolver::render( $iconValue, 48 )
				);
			}
			$output->addHTML( PortalHtml::grid( $tiles ) );
		}
		$output->addHTML( '</div>' );
	}

	private function renderCategory(
		CategoryRepository $repository,
		PermissionManager $permissionManager,
		string $rawName
	): void {
		$output = $this->getOutput();
		$categoryTitle = Title::newFromText( $rawName, NS_CATEGORY );
		if ( $categoryTitle === null || $categoryTitle->getNamespace() !== NS_CATEGORY ) {
			$output->addHTML( Html::errorBox(
				$this->msg( 'portal-browse-bad-category', $rawName )->escaped()
			) );
			return;
		}
		$dbkey = $categoryTitle->getDBkey();
		$display = $categoryTitle->getText();

		$browseUrl = SpecialPage::getTitleFor( 'Browse' )->getLinkURL();
		$crumbs = '<p class="wb-portal-breadcrumb">'
			. '<a href="' . PortalHtml::escape( $browseUrl ) . '">'
			. $this->msg( 'portal-browse-title' )->escaped() . '</a>'
			. ' › ' . PortalHtml::escape( $display ) . '</p>';

		$parentLinks = [];
		foreach ( $repository->parentsOf( $dbkey ) as $parentDbkey ) {
			$parentTitle = Title::makeTitle( NS_CATEGORY, $parentDbkey );
			if ( $parentTitle === null ) {
				continue;
			}
			$parentLinks[] = '<a href="' . PortalHtml::escape(
				SpecialPage::getTitleFor( 'Browse', $parentTitle->getText() )->getLinkURL()
			) . '">' . PortalHtml::escape( $parentTitle->getText() ) . '</a>';
		}
		if ( $parentLinks !== [] ) {
			$crumbs .= '<p class="wb-portal-parents">'
				. $this->msg( 'portal-browse-parents', count( $parentLinks ) )->escaped()
				. ' ' . implode( ', ', $parentLinks ) . '</p>';
		}

		$output->addHTML(
			'<div class="wb-portal-browse" data-wb-portal-browse="category">'
			. $crumbs
			. '<h2 class="wb-portal-heading">' . PortalHtml::escape( $display ) . '</h2>'
		);

		$subcats = $repository->subcategories( $dbkey, self::SUB_CATEGORY_LIMIT );
		if ( $subcats !== [] ) {
			$pageIds = [];
			foreach ( $subcats as $sub ) {
				$pageIds[] = $sub['id'];
			}
			$icons = $repository->iconValues( $pageIds );
			$tiles = [];
			foreach ( $subcats as $sub ) {
				$subTitle = Title::makeTitle( NS_CATEGORY, $sub['title'] );
				if ( $subTitle === null ) {
					continue;
				}
				$tiles[] = PortalHtml::tile(
					SpecialPage::getTitleFor( 'Browse', $subTitle->getText() )->getLinkURL(),
					$subTitle->getText(),
					IconResolver::render( $icons[$sub['id']] ?? null, 48 )
				);
			}
			$output->addHTML(
				'<section class="wb-portal-subcategories">'
				. '<h3 class="wb-portal-section-title">'
				. $this->msg( 'portal-browse-subcategories' )->escaped() . '</h3>'
				. PortalHtml::grid( $tiles )
				. '</section>'
			);
		}

		$limit = $this->getRequest()->getInt( 'limit', self::PAGE_LIMIT );
		$limit = max( 12, min( 200, $limit ) );
		$offset = max( 0, $this->getRequest()->getInt( 'offset', 0 ) );
		$pageResult = $this->collectPages(
			$repository, $permissionManager, $dbkey, $limit, $offset
		);
		if ( $pageResult['items'] !== [] ) {
			$pageIds = [];
			foreach ( $pageResult['items'] as $item ) {
				$pageIds[] = $item['id'];
			}
			$icons = $repository->iconValues( $pageIds );
			$cards = [];
			foreach ( $pageResult['items'] as $item ) {
				/** @var Title $pageTitle */
				$pageTitle = $item['title'];
				$cards[] = PortalHtml::card(
					$pageTitle->getLinkURL(),
					$pageTitle->getPrefixedText(),
					IconResolver::render( $icons[$item['id']] ?? null, 36 )
				);
			}
			$output->addHTML(
				'<section class="wb-portal-pages">'
				. '<h3 class="wb-portal-section-title">'
				. $this->msg( 'portal-browse-pages' )->escaped() . '</h3>'
				. PortalHtml::grid( $cards, 'wb-portal-card-grid' )
				. $this->paginationHtml( $display, $offset, $limit, $pageResult )
				. '</section>'
			);
		}

		if ( $subcats === [] && $pageResult['items'] === [] ) {
			$output->addHTML(
				'<p class="wb-portal-empty">'
				. $this->msg( 'portal-browse-category-empty' )->escaped() . '</p>'
			);
		}
		$output->addHTML( '</div>' );
	}

	/**
	 * Collect a readable chunk of page members. Filtering happens before
	 * display; the offset advances over the raw rows scanned so pagination
	 * remains stable even when a gated row is skipped.
	 *
	 * @return array{items:array<int,array{id:int,title:Title}>,hasMore:bool,nextOffset:int}
	 */
	private function collectPages(
		CategoryRepository $repository,
		PermissionManager $permissionManager,
		string $dbkey,
		int $limit,
		int $offset
	): array {
		$rows = $repository->pagesChunk( $dbkey, $limit + 1, $offset );
		$items = [];
		$consumed = 0;
		$hasMore = false;
		$user = $this->getUser();
		foreach ( $rows as $row ) {
			if ( count( $items ) >= $limit ) {
				$hasMore = true;
				break;
			}
			$consumed++;
			$title = Title::makeTitle( $row['ns'], $row['title'] );
			if ( $title === null ) {
				continue;
			}
			if ( !$permissionManager->userCan( 'read', $user, $title ) ) {
				continue;
			}
			$items[] = [ 'id' => $row['id'], 'title' => $title ];
		}
		if ( count( $rows ) > $consumed || count( $rows ) > $limit ) {
			$hasMore = true;
		}
		return [
			'items' => $items,
			'hasMore' => $hasMore,
			'nextOffset' => $offset + $consumed,
		];
	}

	/**
	 * @param array{items:array,hasMore:bool,nextOffset:int} $result
	 */
	private function paginationHtml( string $display, int $offset, int $limit, array $result ): string {
		$base = SpecialPage::getTitleFor( 'Browse', $display );
		$links = [];
		if ( $offset > 0 ) {
			$prev = max( 0, $offset - $limit );
			$links[] = '<a class="wb-portal-page-link" rel="prev" href="'
				. PortalHtml::escape( $base->getLinkURL( [ 'offset' => $prev ] ) )
				. '">' . $this->msg( 'portal-browse-prev' )->escaped() . '</a>';
		}
		if ( $result['hasMore'] ) {
			$links[] = '<a class="wb-portal-page-link" rel="next" href="'
				. PortalHtml::escape( $base->getLinkURL( [ 'offset' => $result['nextOffset'] ] ) )
				. '">' . $this->msg( 'portal-browse-next' )->escaped() . '</a>';
		}
		if ( $links === [] ) {
			return '';
		}
		return '<nav class="wb-portal-pagination" aria-label="'
			. $this->msg( 'portal-browse-pagination' )->escaped() . '">'
			. implode( ' ', $links ) . '</nav>';
	}
}
