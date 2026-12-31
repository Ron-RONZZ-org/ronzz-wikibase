<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

use MediaWiki\Extension\Animations\Spec\SimulateAssets;
use MediaWiki\SpecialPage\SpecialPage;

/**
 * Special:Simulate/<path> — serves the vendored Libre Science Simulate
 * runtime bundle, its contract.json and the self-hosted KaTeX assets
 * (JS/CSS/woff2 fonts) from `resources/simulate/`.
 *
 * The files are release artefacts installed by the vendor script (never wiki
 * pages). Immutable cache, CORS for the opaque-origin animation frame, and
 * a strict filename allowlist — not a general file server.
 *
 * @license GPL-2.0-or-later
 */
class SpecialSimulate extends SpecialPage {

	public function __construct() {
		parent::__construct( 'Simulate' );
	}

	/** @param string|null $par relative asset path */
	public function execute( $par ) {
		$par = str_replace( '\\', '/', trim( (string)$par ) );
		$baseDir = __DIR__ . '/../resources/simulate';
		$resolved = SimulateAssets::resolve( $baseDir, $par );

		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		$output->disable();
		$response = $this->getRequest()->response();
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'X-Robots-Tag: noindex' );
		$response->header( 'Access-Control-Allow-Origin: *' );

		if ( $resolved === null ) {
			$response->statusHeader( 404 );
			$response->header( 'Content-Type: text/plain; charset=utf-8' );
			$response->header( 'Cache-Control: no-store' );
			echo "Not found\n";
			return;
		}

		$data = file_get_contents( $resolved['path'] );
		if ( $data === false ) {
			$response->statusHeader( 500 );
			$response->header( 'Content-Type: text/plain; charset=utf-8' );
			$response->header( 'Cache-Control: no-store' );
			echo "Read failed\n";
			return;
		}
		$response->statusHeader( 200 );
		$response->header( 'Content-Type: ' . $resolved['mime'] );
		$response->header( 'Content-Length: ' . strlen( $data ) );
		$response->header( 'Cache-Control: public, max-age=31536000, immutable' );
		echo $data;
	}

	public function isListed() {
		return false;
	}

	protected function getGroupName() {
		return 'media';
	}

}
