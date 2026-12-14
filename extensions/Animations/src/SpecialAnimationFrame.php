<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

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
 * Special:AnimationFrame — serves an `Animation:` page as its own document.
 *
 * The page content is a complete HTML file (or a `.js` library), emitted
 * verbatim so the animation page can be written and edited like any other wiki
 * page, with no code change per animation. It is only ever opened inside
 * `{{#animation:}}`'s sandboxed iframe, which is why the response carries a
 * restrictive Content-Security-Policy instead of the wiki's own.
 *
 * Never use this page as a general raw-text endpoint: it exists to serve the
 * `Animation:` namespace, and `Animation:` is the only readable namespace.
 *
 * @license GPL-2.0-or-later
 */
final class SpecialAnimationFrame extends SpecialPage {

	public function __construct(
		private readonly PermissionManager $permissionManager,
		private readonly Config $config,
		private readonly RevisionLookup $revisionLookup,
		private readonly UserFactory $userFactory
	) {
		parent::__construct( 'AnimationFrame' );
	}

	/** @param string|null $par the Animation: page name (namespace implied) */
	public function execute( $par ): void {
		$par = trim( (string)$par );
		if ( $par === '' ) {
			$this->respondError( 404, 'animations-frame-no-page' );
			return;
		}

		$title = Title::newFromText( $par, AnimationNamespaces::id() );
		if (
			$title === null ||
			$title->getNamespace() !== AnimationNamespaces::id() ||
			!$title->getId()
		) {
			$this->respondError( 404, 'animations-frame-not-found', $par );
			return;
		}

		if ( !$this->permissionManager->userCan( 'read', $this->getUser(), $title ) ) {
			$this->respondError( 403, 'animations-frame-forbidden' );
			return;
		}

		$revId = $this->getRequest()->getInt( 'rev', 0 );
		$revision = $revId > 0
			? $this->revisionLookup->getRevisionById( $revId )
			: $this->revisionLookup->getRevisionByTitle( $title );

		// A revision pin must belong to the requested page, or a crafted URL
		// could read another page through this endpoint.
		if ( $revision === null || $revision->getPageId() !== $title->getId() ) {
			$this->respondError( 404, 'animations-frame-not-found', $par );
			return;
		}

		try {
			// Argument #1 is the SLOT ROLE, not the audience: the DEFAULT view
			// (main slot) as seen by the public. Passing FOR_PUBLIC here asks
			// for a slot whose role is "1" and throws.
			$content = $revision->getContent( SlotRecord::MAIN );
		} catch ( SuppressedDataException ) {
			$this->respondError( 403, 'animations-frame-forbidden' );
			return;
		}

		if ( !$content instanceof TextContent ) {
			$this->respondError(
				415,
				'animations-frame-model',
				$content === null ? '' : $content->getModel()
			);
			return;
		}

		$text = $content->getText();
		$full = $this->getRequest()->getBool( 'full' );
		$isHtml = AnimationDocument::looksLikeHtml( $text );
		// The full-size tab centres the document on screen; the embed (no
		// `full` flag) serves the document untouched at its native size.
		if ( $full && $isHtml ) {
			$text = AnimationDocument::withCenteringStyle( $text );
			// The full tab has no wiki chrome: give the reader a way back to
			// the Animation: page (the same "Animation info" action the embed
			// caption offers). Inline embeds (no `full`) stay untouched.
			$text = AnimationDocument::withPageLink(
				$text,
				$title->getFullURL(),
				$this->msg( 'animations-page-link' )->text()
			);
		}
		// The in-frame authorship line is an EMBED overlay. The full-size tab
		// already carries the "Animation info" page link; adding a fixed bar
		// there would cover it and duplicate the link. A `.js` library is never
		// decorated.
		$credit = ( !$full && $isHtml ) ? $this->frameCredit( $title ) : null;
		$currentCredit = $credit['version'] ?? 'none';
		if ( $credit !== null ) {
			$text = AnimationDocument::withFrameCredit( $text, $credit['html'] );
		}
		$requestedCredit = (string)$this->getRequest()->getVal( 'credit', '' );
		// The embed's long cache is only safe when the URL carries the CURRENT
		// credit version; a direct/unversioned request must revalidate. The
		// full-size tab does not depend on the item, so its cache is unchanged.
		$creditVersioned = $full
			|| ( $requestedCredit !== '' && $requestedCredit === $currentCredit );
		$this->respondDocument( $title, $text, $revId > 0, $creditVersioned );
	}

	private function respondDocument(
		Title $title,
		string $text,
		bool $isPinned,
		bool $creditVersioned
	): void {
		$request = $this->getRequest();

		// A pinned document has no per-user variation, so it is cacheable for
		// ever; anything else must not be stored by a shared cache.
		$anonymousCanRead = $this->permissionManager->userCan(
			'read',
			$this->userFactory->newAnonymous(),
			$title
		);
		$cacheControl = ( $isPinned && $creditVersioned && $anonymousCanRead )
			? 'public, max-age=31536000, immutable'
			: 'private, no-store';

		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		// Keep OutputPage from overriding the Content-Type below.
		$output->disable();

		$response = $request->response();
		$response->statusHeader( 200 );
		$response->header( 'Content-Type: ' . AnimationDocument::mimeFor( $title->getDBkey() ) );
		$response->header( 'Content-Security-Policy: ' . $this->contentSecurityPolicy() );
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'Referrer-Policy: no-referrer' );
		$response->header( 'Cache-Control: ' . $cacheControl );
		if ( !$this->config->get( 'AnimationAllowIndexing' ) ) {
			$response->header( 'X-Robots-Tag: noindex' );
		}

		echo $text;
	}

	/**
	 * The in-frame authorship line and its cache version, or null when
	 * EmbeddableContent is absent or the item lacks an author/licence.
	 *
	 * @return array{html:string,version:string}|null
	 */
	private function frameCredit( Title $title ): ?array {
		if ( !class_exists( '\\EmbeddableContent\\Media\\AnimationCredit' ) ) {
			return null;
		}
		return \EmbeddableContent\Media\AnimationCredit::frameCredit( $title );
	}

	/**
	 * The frame's isolation policy. The sandbox attribute is the boundary (an
	 * opaque origin: no cookies, no parent DOM); the CSP removes the remaining
	 * escape hatches — network egress and form submission.
	 */
	private function contentSecurityPolicy(): string {
		return AnimationCsp::forConfigValues(
			(string)$this->config->get( 'Server' ),
			(array)$this->config->get( 'AnimationScriptSources' ),
			(array)$this->config->get( 'AnimationStyleSources' ),
			(array)$this->config->get( 'AnimationImageSources' )
		);
	}

	private function respondError( int $status, string $messageKey, string ...$args ): void {
		$output = $this->getOutput();
		$output->setArticleBodyOnly( true );
		$output->disable();

		$response = $this->getRequest()->response();
		$response->statusHeader( $status );
		$response->header( 'Content-Type: text/html; charset=utf-8' );
		$response->header( 'Content-Security-Policy: ' . $this->contentSecurityPolicy() );
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'Cache-Control: no-store' );
		$response->header( 'X-Robots-Tag: noindex' );

		$heading = $this->msg( $messageKey, ...$args )->text();
		echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>'
			. htmlspecialchars( $heading, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			. '</title></head><body><p>'
			. $this->msg( $messageKey, ...$args )->escaped()
			. '</p></body></html>';
	}
}
