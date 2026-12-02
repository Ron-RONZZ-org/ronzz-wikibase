<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\GeoGebra;

use MediaWiki\Config\Config;
use MediaWiki\Content\TextContent;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Revision\SuppressedDataException;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;

/**
 * Special:GeoGebraCommands — serves a `GeoGebra:` page's raw commands as
 * `text/plain` for the cookie-less player origin.
 *
 * The player fetches this endpoint cross-origin (CORS), so the page commands
 * never have to fit in the player URL. The endpoint is restricted to the
 * `GeoGebra:` namespace and to a revision that belongs to the requested
 * page; it is not a general raw-text endpoint.
 *
 * @license GPL-2.0-or-later
 */
final class SpecialGeoGebraCommands extends SpecialPage {

	public function __construct(
		private readonly PermissionManager $permissionManager,
		private readonly Config $config,
		private readonly RevisionLookup $revisionLookup,
		private readonly UserFactory $userFactory
	) {
		parent::__construct( 'GeoGebraCommands' );
	}

	/** @param string|null $par the GeoGebra: page name (namespace implied) */
	public function execute( $par ): void {
		$par = trim( (string)$par );
		if ( $par === '' ) {
			$this->respondError( 404, 'geogebra-commands-frame-no-page' );
			return;
		}

		$title = Title::newFromText( $par, GeoGebraNamespaces::id() );
		if (
			$title === null ||
			$title->getNamespace() !== GeoGebraNamespaces::id() ||
			!$title->getId()
		) {
			$this->respondError( 404, 'geogebra-commands-frame-not-found', $par );
			return;
		}

		if ( !$this->permissionManager->userCan( 'read', $this->getUser(), $title ) ) {
			$this->respondError( 403, 'geogebra-commands-frame-forbidden' );
			return;
		}

		$revId = $this->getRequest()->getInt( 'rev', 0 );
		$revision = $revId > 0
			? $this->revisionLookup->getRevisionById( $revId )
			: $this->revisionLookup->getRevisionByTitle( $title );

		// A revision pin must belong to the requested page, or a crafted URL
		// could read another page through this endpoint.
		if ( $revision === null || $revision->getPageId() !== $title->getId() ) {
			$this->respondError( 404, 'geogebra-commands-frame-not-found', $par );
			return;
		}

		try {
			$content = $revision->getContent( SlotRecord::MAIN );
		} catch ( SuppressedDataException ) {
			$this->respondError( 403, 'geogebra-commands-frame-forbidden' );
			return;
		}

		if ( !$content instanceof TextContent ) {
			$this->respondError(
				415,
				'geogebra-commands-frame-model',
				$content === null ? '' : $content->getModel()
			);
			return;
		}

		$text = $content->getText();
		$max = (int)$this->config->get( 'GeoGebraCommandMaxLength' );
		if ( $max > 0 && strlen( $text ) > $max ) {
			$this->respondError( 413, 'geogebra-commands-frame-too-long', (string)$max );
			return;
		}

		$this->respondText( $title, $text, $revId > 0 );
	}

	private function respondText( Title $title, string $text, bool $isPinned ): void {
		$request = $this->getRequest();

		// A pinned endpoint with anonymous read is immutable; anything else
		// must not be stored by a shared cache.
		$anonymousCanRead = $this->permissionManager->userCan(
			'read',
			$this->userFactory->newAnonymous(),
			$title
		);
		$cacheControl = ( $isPinned && $anonymousCanRead )
			? 'public, max-age=31536000, immutable'
			: 'private, no-store';

		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		// Keep OutputPage from overriding the Content-Type below.
		$output->disable();

		$response = $request->response();
		$response->statusHeader( 200 );
		$response->header( 'Content-Type: text/plain; charset=utf-8' );
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'X-Robots-Tag: noindex' );
		$response->header( 'Referrer-Policy: no-referrer' );
		$response->header( 'Cache-Control: ' . $cacheControl );
		$response->header( 'Vary: Origin' );
		$origin = self::playerOrigin( (string)$this->config->get( 'GeoGebraPlayerUrl' ) );
		if ( $origin !== null ) {
			$response->header( 'Access-Control-Allow-Origin: ' . $origin );
		}

		echo $text;
	}

	/** The cookie-less player origin (scheme + host + port), or null. */
	private static function playerOrigin( string $playerUrl ): ?string {
		$parts = parse_url( $playerUrl );
		if ( !is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}
		return $origin;
	}

	private function respondError( int $status, string $messageKey, string ...$args ): void {
		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		$output->disable();

		$response = $this->getRequest()->response();
		$response->statusHeader( $status );
		$response->header( 'Content-Type: text/plain; charset=utf-8' );
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'X-Robots-Tag: noindex' );
		echo wfMessage( $messageKey, ...$args )->text();
	}

}
