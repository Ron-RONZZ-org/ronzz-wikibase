<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use LibreScienceTools\Lint\ContentLintService;
use LibreScienceTools\Lint\LintRepair;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Special:ContentLint — the content lint worklist.
 *
 *  - Special:ContentLint/<page> (or ?page=…) lists one page's problems
 *    (line, rule, message, hint, excerpt) with an Edit link.
 *  - Special:ContentLint (no arguments) has a title form and a "scan recent
 *    changes" action: the pages modified in the last N days (default 7,
 *    capped) that still carry lint problems, so a non-coding editor has a
 *    worklist without opening each page.
 *
 * The lint itself is the shared pure Spec\ContentLint (same rules as
 * action=wbcontentlint and the edit-form banner).
 *
 * @license GPL-2.0-or-later
 */
class SpecialContentLint extends SpecialPage {

	/** Hard cap on pages scanned by the recent-changes worklist. */
	private const SCAN_LIMIT = 200;

	public function __construct() {
		parent::__construct( 'ContentLint' );
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$output = $this->getOutput();
		$output->addModuleStyles( [ 'mediawiki.codex.messagebox.styles' ] );
		$request = $this->getRequest();

		$raw = trim( (string)$subPage );
		if ( $raw === '' ) {
			$raw = trim( (string)$request->getVal( 'page', '' ) );
		}
		if ( $raw !== '' ) {
			$this->showPage( $raw );
			return;
		}

		$output->addHTML( $this->formHtml() );

		$days = $request->getInt( 'days', 0 );
		if ( $request->getCheck( 'scan' ) || $days > 0 ) {
			$days = $days > 0 ? min( $days, 90 ) : 7;
			$this->showRecentScan( $days );
		}
	}

	private function formHtml(): string {
		return Html::rawElement( 'form', [ 'method' => 'get', 'class' => 'wb-contentlint-form' ],
			Html::element( 'label', [ 'for' => 'wb-contentlint-page' ],
				$this->msg( 'libresciencetools-contentlint-special-form-label' )->text() )
			. ' '
			. Html::input( 'page', '', 'text', [ 'id' => 'wb-contentlint-page', 'size' => 40 ] )
			. ' '
			. Html::element( 'button', [ 'type' => 'submit', 'class' => 'mw-ui-button mw-ui-progressive' ],
				$this->msg( 'libresciencetools-contentlint-special-form-submit' )->text() )
			. ' '
			. Html::element( 'button', [
				'type' => 'submit',
				'name' => 'scan',
				'value' => '1',
				'class' => 'mw-ui-button',
			], $this->msg( 'libresciencetools-contentlint-special-scan-button' )->text() )
			. ' '
			. Html::element( 'input', [ 'type' => 'hidden', 'name' => 'days', 'value' => '7' ] )
		);
	}

	private function resolveTitle( string $raw ): ?Title {
		$title = Title::newFromText( rawurldecode( trim( $raw ) ) );
		return $title;
	}

	private function showPage( string $raw ): void {
		$output = $this->getOutput();
		$title = $this->resolveTitle( $raw );
		if ( $title === null ) {
			$output->addHTML( Html::errorBox(
				$this->msg( 'libresciencetools-contentlint-special-missing' )->escaped()
			) );
			return;
		}
		$output->setPageTitle(
			$this->msg( 'libresciencetools-contentlint-special-title', $title->getPrefixedText() )->text()
		);
		$services = MediaWikiServices::getInstance();
		if ( !$services->getPermissionManager()->userCan( 'read', $this->getAuthority(), $title ) ) {
			$output->showPermissionsErrorPage( [ 'read' ] );
			return;
		}
		if ( !ContentLintService::isEligibleTitle( $title ) ) {
			$output->addHTML( Html::errorBox(
				$this->msg( 'libresciencetools-contentlint-special-noteligible' )->escaped()
			) );
			return;
		}
		if ( !$title->isKnown() ) {
			$output->addHTML( Html::errorBox(
				$this->msg( 'libresciencetools-contentlint-special-missing' )->escaped()
			) );
			return;
		}
		$text = ContentLintService::pageWikitext( $title );
		$report = $text === null ? null : ContentLintService::lintText( $text );
		if ( $report === null || $text === null ) {
			$output->addHTML( Html::errorBox(
				$this->msg( 'libresciencetools-contentlint-special-noteligible' )->escaped()
			) );
			return;
		}
		$language = $output->getLanguage();
		$editUrl = $title->getLocalURL( [ 'action' => 'edit' ] );
		$html = Html::rawElement( 'p', [],
			Html::element( 'a', [ 'href' => $editUrl ],
				$this->msg( 'libresciencetools-contentlint-edit' )->text() )
		);
		$repair = LintRepair::build( $title, $text, $report );
		if ( $repair !== null && !$report['optedOut'] ) {
			$html .= Html::rawElement( 'p', [ 'class' => 'wb-contentlint-repair-row' ],
				Html::element( 'a', [
					'href' => $repair['url'],
					'class' => 'mw-ui-button mw-ui-progressive wb-contentlint-repair',
				], $this->msg( 'libresciencetools-contentlint-repair' )->text() )
			);
		}
		if ( $report['optedOut'] ) {
			$html .= Html::rawElement( 'p', [ 'class' => 'wb-contentlint-optedout' ],
				$this->msg( 'libresciencetools-contentlint-special-optedout' )->escaped() );
		}
		if ( $report['problems'] === [] ) {
			$html .= Html::element( 'p', [ 'class' => 'wb-contentlint-clean' ],
				$this->msg( 'libresciencetools-contentlint-special-clean' )->text() );
		} else {
			$html .= ContentLintService::problemsHtml( $report, $language );
		}
		$output->addHTML( $html );
	}

	private function showRecentScan( int $days ): void {
		$output = $this->getOutput();
		$services = MediaWikiServices::getInstance();
		$dbr = $services->getConnectionProvider()->getReplicaDatabase();
		$cutoff = $dbr->timestamp( time() - $days * 86400 );
		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'rc_namespace', 'rc_title' ] )
			->from( 'recentchanges' )
			->where( [ 'rc_timestamp >= ' . $dbr->addQuotes( $cutoff ) ] )
			->orderBy( 'rc_timestamp', 'DESC' )
			->limit( 1000 )
			->caller( __METHOD__ )
			->fetchResultSet();

		$seen = [];
		$affected = 0;
		$optedOut = 0;
		$rows = '';
		foreach ( $res as $row ) {
			if ( count( $seen ) >= self::SCAN_LIMIT ) {
				break;
			}
			$key = (int)$row->rc_namespace . ':' . (string)$row->rc_title;
			if ( isset( $seen[$key] ) ) {
				continue;
			}
			$seen[$key] = true;
			$title = Title::makeTitleSafe( (int)$row->rc_namespace, (string)$row->rc_title );
			if ( $title === null || !ContentLintService::isEligibleTitle( $title ) || !$title->isKnown() ) {
				continue;
			}
			if ( !$services->getPermissionManager()->userCan( 'read', $this->getAuthority(), $title ) ) {
				continue;
			}
			$report = ContentLintService::lintTitle( $title );
			if ( $report === null || $report['problems'] === [] ) {
				continue;
			}
			if ( $report['optedOut'] ) {
				$optedOut++;
				continue;
			}
			$affected++;
			$rows .= Html::rawElement( 'li', [],
				Html::element( 'a', [
					'href' => SpecialPage::getTitleFor(
						'ContentLint',
						$title->getPrefixedText()
					)->getLocalURL(),
				], $title->getPrefixedText() )
				. ' (' . count( $report['problems'] ) . ')'
			);
		}

		$html = Html::element( 'h2', [], $this->msg( 'libresciencetools-contentlint-special-scan-heading' )->text() );
		if ( $affected === 0 ) {
			$html .= Html::element( 'p', [],
				$this->msg( 'libresciencetools-contentlint-special-scan-none' )->text() );
		} else {
			$html .= Html::element( 'p', [],
				$this->msg( 'libresciencetools-contentlint-special-scan-days', (string)$days,
					(string)$affected )->text() );
			$html .= Html::rawElement( 'ul', [ 'class' => 'wb-contentlint-worklist' ], $rows );
		}
		if ( $optedOut > 0 ) {
			$html .= Html::element( 'p', [ 'class' => 'wb-contentlint-optedout' ],
				$this->msg( 'libresciencetools-contentlint-special-scan-optedout', (string)$optedOut )->text() );
		}
		$output->addHTML( $html );
	}

	public function getDescription() {
		return $this->msg( 'special-' . strtolower( $this->getName() ) );
	}

	protected function getGroupName(): string {
		return 'other';
	}
}
