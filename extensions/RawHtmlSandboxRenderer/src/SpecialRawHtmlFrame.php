<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\RawHtmlSandboxRenderer;

use MediaWiki\Config\Config;
use MediaWiki\Content\TextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Revision\SuppressedDataException;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;

/**
 * Special:RawHtmlFrame — serves a registered document page as its own HTML
 * document with an isolation CSP. Only titles accepted by a registered
 * DocumentRule are served; it is not a general raw-text endpoint.
 *
 * @license GPL-2.0-or-later
 */
final class SpecialRawHtmlFrame extends SpecialPage {

	public function __construct(
		private readonly PermissionManager $permissionManager,
		private readonly Config $config,
		private readonly RevisionLookup $revisionLookup,
		private readonly UserFactory $userFactory,
		private readonly DocumentRuleRegistry $rules
	) {
		parent::__construct( 'RawHtmlFrame' );
	}

	/** @param string|null $par prefixed title or namespace-implied page name */
	public function execute( $par ): void {
		$par = trim( (string)$par );
		if ( $par === '' ) {
			$this->respondError( 404, 'rawhtmlsandboxrenderer-frame-no-page' );
			return;
		}
		$title = $this->rules->resolveTitle( $par );
		$rule = $title !== null ? $this->rules->forTitle( $title ) : null;
		if ( $title === null || $rule === null || !$title->getId() ) {
			$this->respondError( 404, 'rawhtmlsandboxrenderer-frame-not-found', $par );
			return;
		}
		if ( !$this->permissionManager->userCan( 'read', $this->getUser(), $title ) ) {
			$this->respondError( 403, 'rawhtmlsandboxrenderer-frame-forbidden' );
			return;
		}
		$revId = $this->getRequest()->getInt( 'rev', 0 );
		$revision = $revId > 0
			? $this->revisionLookup->getRevisionById( $revId )
			: $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null || $revision->getPageId() !== $title->getId() ) {
			$this->respondError( 404, 'rawhtmlsandboxrenderer-frame-not-found', $par );
			return;
		}
		try {
			$content = $revision->getContent( SlotRecord::MAIN );
		} catch ( SuppressedDataException ) {
			$this->respondError( 403, 'rawhtmlsandboxrenderer-frame-forbidden' );
			return;
		}
		if ( !$content instanceof TextContent ) {
			$this->respondError( 415, 'rawhtmlsandboxrenderer-frame-model', $content === null ? '' : $content->getModel() );
			return;
		}

		$text = $content->getText();
		$full = $this->getRequest()->getBool( 'full' );
		$isHtml = DocumentMetadata::looksLikeHtml( $text );
		$infoTitle = $rule->infoTitle( $title );
		if ( $isHtml ) {
			// An empty data: icon stops the browser asking the wiki for
			// /favicon.ico, which the frame document never carries.
			$text = DocumentMetadata::withEmptyIcon( $text );
		}
		if ( $full && $isHtml ) {
			$text = DocumentMetadata::withCenteringStyle( $text );
			$text = DocumentMetadata::withPageLink( $text, $infoTitle->getFullURL(), $rule->pageLinkLabel() );
		}
		$credit = ( !$full && $isHtml ) ? $this->frameCredit( $title, $infoTitle ) : null;
		$currentCredit = $credit['version'] ?? 'none';
		if ( $credit !== null ) {
			$text = DocumentMetadata::withFrameCredit( $text, $credit['html'] );
		}
		$requestedCredit = (string)$this->getRequest()->getVal( 'credit', '' );
		$creditVersioned = $full
			|| ( $requestedCredit !== '' && $requestedCredit === $currentCredit );
		$this->respondDocument( $title, $rule, $text, $revId > 0, $creditVersioned );
	}

	private function respondDocument(
		Title $title,
		DocumentRule $rule,
		string $text,
		bool $isPinned,
		bool $creditVersioned
	): void {
		$request = $this->getRequest();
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
		$output->disable();
		$response = $request->response();
		$response->statusHeader( 200 );
		$response->header( 'Content-Type: ' . $rule->mimeFor( $title ) );
		$response->header( 'Content-Security-Policy: ' . $this->contentSecurityPolicy() );
		$response->header( 'X-Content-Type-Options: nosniff' );
		$response->header( 'Referrer-Policy: no-referrer' );
		$response->header( 'Cache-Control: ' . $cacheControl );
		if ( !$this->config->get( 'RawHtmlSandboxRendererAllowIndexing' ) ) {
			$response->header( 'X-Robots-Tag: noindex' );
		}
		echo $text;
	}

	/** @return array{html:string,version:string}|null */
	private function frameCredit( Title $documentTitle, Title $infoTitle ): ?array {
		$result = [ 'frameCredit' => null, 'pageInfoHtml' => '', 'pageLink' => null ];
		MediaWikiServices::getInstance()->getHookContainer()->run(
			'RawHtmlSandboxRendererDocumentInfo',
			[ $documentTitle, $infoTitle, &$result ]
		);
		return is_array( $result['frameCredit'] ) ? $result['frameCredit'] : null;
	}

	private function contentSecurityPolicy(): string {
		$script = array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererScriptSources' ),
			(array)$this->config->get( 'AnimationScriptSources' )
		) ) );
		$style = array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererStyleSources' ),
			(array)$this->config->get( 'AnimationStyleSources' )
		) ) );
		$image = array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererImageSources' ),
			(array)$this->config->get( 'AnimationImageSources' )
		) ) );
		$font = array_values( array_unique( array_merge(
			(array)$this->config->get( 'RawHtmlSandboxRendererFontSources' ),
			(array)$this->config->get( 'AnimationFontSources' )
		) ) );
		return DocumentCsp::forConfigValues( (string)$this->config->get( 'Server' ), $script, $style, $image, $font );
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
