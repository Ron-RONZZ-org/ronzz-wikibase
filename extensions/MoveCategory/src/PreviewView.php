<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\MoveCategory;

use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Renders the Special:MoveCategory dry-run preview and confirmation form.
 *
 * @license GPL-2.0-or-later
 */
final class PreviewView {

	public function __construct( private readonly SpecialPage $page ) {
	}

	/** @param array<string,mixed> $preview */
	public function render(
		array $preview,
		array $namespaceIds,
		string $reason,
		?string $noticeKey = null
	): void {
		$out = $this->page->getOutput();
		if ( $noticeKey !== null ) {
			$out->addHTML( Html::errorBox( $this->page->msg( $noticeKey )->escaped() ) );
		}
		foreach ( $preview['errors'] as $error ) {
			$out->addHTML( Html::errorBox( $this->formatMessage( $error ) ) );
		}
		foreach ( $preview['warnings'] as $warning ) {
			$out->addHTML( Html::warningBox( $this->formatMessage( $warning ) ) );
		}
		$from = $preview['from'];
		$to = $preview['to'];
		$out->addHTML( Html::rawElement( 'h2', [],
			$this->page->msg( 'movecategory-preview-heading' )->escaped() ) );
		$out->addHTML( Html::rawElement( 'p', [],
			$this->page->msg(
				'movecategory-preview-summary',
				$from->getPrefixedText(),
				$to->getPrefixedText(),
				count( $preview['matches'] ),
				(int)$preview['memberTotal']
			)->escaped()
		) );
		if ( $preview['memberCounts'] !== [] ) {
			$counts = [];
			foreach ( $preview['memberCounts'] as $type => $count ) {
				$counts[] = $type . ': ' . $count;
			}
			$out->addHTML( Html::element( 'p', [], implode( ', ', $counts ) ) );
		}
		if ( $preview['unmatchedMembers'] !== [] ) {
			$links = [];
			foreach ( $preview['unmatchedMembers'] as $member ) {
				$title = Title::makeTitleSafe( (int)$member['namespace'], (string)$member['title'] );
				$links[] = $title !== null
					? $this->page->getLinkRenderer()->makeLink( $title )
					: htmlspecialchars( (string)$member['title'] );
			}
			$out->addHTML( Html::rawElement( 'p', [],
				$this->page->msg( 'movecategory-unmatched-sample' )->escaped() .
				' ' . implode( ', ', $links )
			) );
		}
		if ( $preview['matches'] !== [] ) {
			$rows = '';
			foreach ( $preview['matches'] as $match ) {
				$title = Title::makeTitleSafe( (int)$match['namespace'], (string)$match['title'] );
				$link = $title !== null
					? $this->page->getLinkRenderer()->makeLink( $title )
					: htmlspecialchars( (string)$match['prefixed'] );
				$editable = $match['editable']
					? $this->page->msg( 'movecategory-item-editable' )->escaped()
					: $this->page->msg( 'movecategory-item-uneditable' )->escaped();
				$rows .= Html::rawElement( 'tr', [],
					Html::rawElement( 'td', [], $link ) .
					Html::element( 'td', [], (string)$match['snippet'] ) .
					Html::rawElement( 'td', [], $editable )
				);
			}
			$out->addHTML( Html::rawElement( 'table', [ 'class' => 'wikitable movecategory-preview' ],
				Html::rawElement( 'tr', [],
					Html::element( 'th', [], $this->page->msg( 'movecategory-col-page' )->text() ) .
					Html::element( 'th', [], $this->page->msg( 'movecategory-col-context' )->text() ) .
					Html::element( 'th', [], $this->page->msg( 'movecategory-col-editable' )->text() )
				) . $rows
			) );
		}
		if ( $preview['errors'] !== [] ) {
			$out->addHTML( Html::rawElement( 'p', [],
				Html::element( 'a', [ 'href' => $this->page->getPageTitle()->getLocalURL() ],
					$this->page->msg( 'movecategory-back' )->text() )
			) );
			return;
		}
		$out->addHTML( Html::openElement( 'form', [
			'method' => 'post',
			'action' => $this->page->getPageTitle()->getLocalURL(),
			'class' => 'movecategory-confirm',
		] ) );
		$out->addHTML( Html::hidden( 'title', $this->page->getPageTitle()->getPrefixedText() ) );
		$out->addHTML( Html::hidden( 'wpAction', 'confirm' ) );
		$out->addHTML( Html::hidden( 'wpEditToken', $this->page->getUser()->getEditToken() ) );
		$out->addHTML( Html::hidden( 'wpFrom', $from->getPrefixedText() ) );
		$out->addHTML( Html::hidden( 'wpTo', $to->getPrefixedText() ) );
		$out->addHTML( Html::hidden( 'wpReason', $reason ) );
		$out->addHTML( Html::hidden( 'wpPreviewHash', (string)$preview['hash'] ) );
		foreach ( $namespaceIds as $nsId ) {
			$out->addHTML( Html::hidden( 'wpNamespaces[]', (string)$nsId ) );
		}
		$out->addHTML( Html::rawElement( 'p', [], Html::rawElement( 'label', [],
			Html::element( 'input', [ 'type' => 'checkbox', 'name' => 'wpConfirm', 'value' => '1' ] ) .
			' ' . $this->page->msg(
				'movecategory-confirm-label',
				$from->getPrefixedText()
			)->escaped()
		) ) );
		$out->addHTML( Html::element( 'button', [ 'type' => 'submit' ],
			$this->page->msg( 'movecategory-confirm-button' )->text() ) );
		$out->addHTML( Html::closeElement( 'form' ) );
	}

	/** @param array{key:string,params?:array} $definition */
	private function formatMessage( array $definition ): string {
		$params = $definition['params'] ?? [];
		return $this->page->msg( (string)$definition['key'], ...$params )->escaped();
	}
}
