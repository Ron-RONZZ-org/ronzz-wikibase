<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Spec;

use MediaWiki\Config\Config;
use MediaWiki\Extension\Animations\AnimationTestService;
use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Special:AnimationTest/<Animation page> — one-click run of the page's
 * declarative browser tests (implicit baseline + `/test` manifest cases).
 *
 * @license GPL-2.0-or-later
 */
class SpecialAnimationTest extends SpecialPage {

	private Config $config;

	public function __construct( Config $config ) {
		parent::__construct( 'AnimationTest' );
		$this->config = $config;
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$page = $this->resolveTitle( $subPage );
		if ( $page === null ) {
			$this->getOutput()->addHTML( Html::errorBox(
				$this->msg( 'animations-test-missing-page' )->escaped()
			) );
			return;
		}
		$this->getOutput()->setPageTitle(
			$this->msg( 'animations-test-title', $page->getPrefixedText() )->text()
		);
		$request = $this->getRequest();
		$service = new AnimationTestService( $this->config );
		$result = null;
		if ( $request->wasPosted() ) {
			if ( !$this->getUser()->matchEditToken( (string)$request->getVal( 'token', '' ) ) ) {
				$this->getOutput()->addHTML( Html::errorBox( $this->msg( 'animations-test-badtoken' )->escaped() ) );
				return;
			}
			$result = $service->run( $page );
		}
		$form = Html::rawElement( 'form', [ 'method' => 'post' ],
			Html::hidden( 'token', $this->getUser()->getEditToken() )
			. Html::element( 'button', [ 'type' => 'submit', 'class' => 'mw-ui-button mw-ui-progressive' ],
				$this->msg( 'animations-test-run' )->text() )
		);
		$html = $form;
		if ( is_array( $result ) ) {
			$status = !empty( $result['pass'] )
				? Html::element( 'p', [ 'class' => 'success' ], $this->msg( 'animations-test-passed' )->text() )
				: Html::element( 'p', [ 'class' => 'error' ], $this->msg( 'animations-test-failed' )->text() );
			$html .= $status;
			if ( isset( $result['error'] ) ) {
				$html .= Html::element( 'p', [ 'class' => 'error' ], (string)$result['error'] );
			}
			$html .= Html::element( 'p', [], $this->msg( 'animations-test-revs',
				(string)( $result['rev'] ?? '?' ), (string)( $result['testRev'] ?? '0' ) )->text() );
			$html .= Html::rawElement( 'pre', [], htmlspecialchars(
				(string)json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), ENT_QUOTES | ENT_HTML5, 'UTF-8'
			) );
		}
		$this->getOutput()->addHTML( $html );
	}

	private function resolveTitle( $subPage ): ?Title {
		$raw = is_string( $subPage ) && $subPage !== ''
			? $subPage
			: (string)$this->getRequest()->getVal( 'page', '' );
		$raw = trim( rawurldecode( $raw ) );
		if ( $raw === '' ) {
			return null;
		}
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$title = Title::newFromText( $raw );
		if ( $title === null || $title->getNamespace() !== $namespace ) {
			$title = Title::newFromText( $raw, $namespace );
		}
		if ( $title === null || $title->getNamespace() !== $namespace || !$title->exists() ) {
			return null;
		}
		return $title;
	}

}
