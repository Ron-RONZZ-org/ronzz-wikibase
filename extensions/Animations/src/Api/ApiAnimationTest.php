<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Config\Config;
use MediaWiki\Extension\Animations\AnimationTestService;
use MediaWiki\Title\Title;

/**
 * action=animationtest — run the wiki test runner for an Animation: page.
 *
 * @license GPL-2.0-or-later
 */
class ApiAnimationTest extends ApiBase {

	private Config $config;

	public function __construct( $mainModule, $moduleName, Config $config ) {
		parent::__construct( $mainModule, $moduleName );
		$this->config = $config;
	}

	public function execute() {
		$params = $this->extractRequestParams();
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$title = Title::newFromText( $params['page'] );
		if ( $title === null || $title->getNamespace() !== $namespace ) {
			$title = Title::newFromText( $params['page'], $namespace );
		}
		if ( $title === null || $title->getNamespace() !== $namespace || !$title->exists() ) {
			$this->dieWithError( [ 'apierror-animations-test-notfound', $params['page'] ], 'notfound' );
		}
		$service = new AnimationTestService( $this->config );
		$result = $service->run( $title, $params['rev'] > 0 ? $params['rev'] : null );
		$this->getResult()->addValue( null, 'animationtest', $result );
	}

	public function getAllowedParams() {
		return [
			'page' => [ ApiBase::PARAM_TYPE => 'string', ApiBase::PARAM_REQUIRED => true ],
			'rev' => [ ApiBase::PARAM_TYPE => 'integer', ApiBase::PARAM_DFLT => 0 ],
		];
	}

	public function needsToken() {
		return false;
	}

	public function mustBePosted() {
		return false;
	}

}
