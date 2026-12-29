<?php

declare( strict_types = 1 );

namespace EmbeddableContent;

use EmbeddableContent\Spec\LLMContextToken;
use EmbeddableContent\Spec\SourceTextRoute;
use MediaWiki\Context\RequestContext;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * MediaWiki-bound half of the "Copy LLM context" access token (see
 * Spec\LLMContextToken).
 *
 * Minting: `wireLLMContext` mints a token for an access-gated resource when
 * the viewer is a registered user with access.
 *
 * Verification: `onBeforeInitialize` (registered on the BeforeInitialize hook)
 * honours a valid `wbllmtoken` on the allow-listed read-only raw endpoints
 * — `action=raw` on the bound page and the `Special:SourceText/raw/...`
 * routes — by delegating the request context user to the token owner, so
 * Lockdown, core read checks and the internal-use gate all run with that
 * user's rights. Any other action or path ignores the token; an invalid or
 * expired token simply leaves the request anonymous (normal denial applies).
 *
 * @license GPL-2.0-or-later
 */
final class LLMContextGate {

	/** @var array{token:string,expiry:int,resource:string}|null */
	private static ?array $authorized = null;

	/** The signing secret (domain-separated by LLMContextToken). '' disables tokens. */
	public static function secret(): string {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$override = trim( (string)$config->get( 'EmbeddableContentLLMContextSecret' ) );
		if ( $override !== '' ) {
			return $override;
		}
		return trim( (string)$config->get( 'EmbeddableContentMediaAuthSecret' ) );
	}

	/** Token lifetime in seconds (config `EmbeddableContentLLMContextTokenTtl`). */
	public static function ttl(): int {
		$ttl = (int)MediaWikiServices::getInstance()->getMainConfig()
			->get( 'EmbeddableContentLLMContextTokenTtl' );
		return $ttl > 0 ? $ttl : LLMContextToken::DEFAULT_TTL;
	}

	/** The configured lifetime as a human label ("30 minutes"). */
	public static function validityLabel( $language = null ): string {
		$language = $language ?? RequestContext::getMain()->getLanguage();
		try {
			return (string)$language->formatDuration( self::ttl() );
		} catch ( \Throwable $e ) {
			return self::ttl() . ' s';
		}
	}

	/**
	 * Mint a token for a resource key when the user is registered and a
	 * secret is configured; null otherwise.
	 */
	public static function mint( string $resource, \MediaWiki\User\User $user ): ?string {
		if ( $resource === '' || !$user->isRegistered() ) {
			return null;
		}
		$secret = self::secret();
		if ( $secret === '' ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'LLM context token: no secret configured (EmbeddableContentMediaAuthSecret'
				. ' / EmbeddableContentLLMContextSecret); not issuing a token.'
			);
			return null;
		}
		try {
			return LLMContextToken::mint(
				$resource,
				$user->getId(),
				$secret,
				time(),
				self::ttl()
			);
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->warning(
				'LLM context token mint failed: {error}',
				[ 'error' => $e->getMessage() ]
			);
			return null;
		}
	}

	/**
	 * The token authorization of the current request, or null when the
	 * request did not carry a valid token.
	 *
	 * @return array{token:string,expiry:int,resource:string}|null
	 */
	public static function authorized(): ?array {
		return self::$authorized;
	}

	/**
	 * BeforeInitialize hook: verify a token and delegate the request to its
	 * owner for the allow-listed raw read endpoints.
	 *
	 * @param mixed $title
	 * @param mixed $unused
	 * @param mixed $output
	 * @param mixed $user
	 * @param mixed $request
	 * @param mixed $wiki
	 */
	public static function onBeforeInitialize(
		$title,
		$unused,
		$output,
		$user,
		$request,
		$wiki
	): void {
		self::$authorized = null;
		if ( !$title instanceof Title ) {
			return;
		}
		if ( !$request->hasSafeMethod() ) {
			return;
		}
		$token = trim( (string)$request->getRawVal( LLMContextToken::PARAM ) );
		if ( $token === '' ) {
			return;
		}
		$resource = self::resourceForRequest( $title, $request );
		if ( $resource === null ) {
			return;
		}
		$payload = LLMContextToken::verify( $token, self::secret(), $resource, time() );
		if ( $payload === null ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->info(
				'LLM context token rejected for {resource}',
				[ 'resource' => $resource ]
			);
			return;
		}
		$services = MediaWikiServices::getInstance();
		$owner = $services->getUserFactory()->newFromId( $payload['u'] );
		if ( !$owner->isRegistered() ) {
			return;
		}
		if ( !$services->getPermissionManager()->userCan( 'read', $owner, $title ) ) {
			LoggerFactory::getInstance( 'EmbeddableContent' )->info(
				'LLM context token owner lacks read access to {resource}',
				[ 'resource' => $resource ]
			);
			return;
		}
		// The endpoint's own gates (core read check for action=raw, the
		// SourceText/InternalFile gates for the raw routes) then run as the
		// token owner.
		RequestContext::getMain()->setUser( $owner );
		self::$authorized = [
			'token' => $token,
			'expiry' => $payload['e'],
			'resource' => $resource,
		];
	}

	/**
	 * The resource key for an allow-listed read-only raw request, or null
	 * when the request is not one of them.
	 *
	 * @param mixed $request
	 */
	public static function resourceForRequest( Title $title, $request ): ?string {
		$action = (string)( $request->getRawVal( 'action' ) ?? 'view' );
		if ( !$title->isSpecialPage() ) {
			if ( $action !== 'raw' ) {
				return null;
			}
			return LLMContextToken::pageResource( $title->getPrefixedText() );
		}
		if ( $action !== 'view' ) {
			return null;
		}
		if ( !$title->isSpecial( 'SourceText' ) ) {
			return null;
		}
		$dbkey = $title->getDBkey();
		$slash = strpos( $dbkey, '/' );
		if ( $slash === false ) {
			return null;
		}
		$subpage = substr( $dbkey, $slash + 1 );
		if ( !str_starts_with( $subpage, 'raw/' ) ) {
			return null;
		}
		$raw = substr( $subpage, 4 );
		$media = SourceTextRoute::parseItemMedia( $raw );
		if ( $media !== null ) {
			$qid = strtoupper( trim( $media['target'] ) );
			return preg_match( '/^Q[1-9]\d*$/', $qid ) === 1
				? LLMContextToken::itemResource( $qid )
				: null;
		}
		$fileMedia = SourceTextRoute::parseFileMedia( $raw );
		if ( $fileMedia !== null ) {
			return self::fileResource( $fileMedia['target'] );
		}
		$route = SourceTextRoute::parse( $raw );
		if ( $route['kind'] === SourceTextRoute::KIND_ITEM ) {
			$qid = strtoupper( trim( $route['target'] ) );
			return preg_match( '/^Q[1-9]\d*$/', $qid ) === 1
				? LLMContextToken::itemResource( $qid )
				: null;
		}
		if ( $route['kind'] === SourceTextRoute::KIND_FILE ) {
			return self::fileResource( $route['target'] );
		}
		return null;
	}

	/** The `page:File:…` resource key for a raw File route target, or null. */
	private static function fileResource( string $fileParam ): ?string {
		$title = Title::newFromText( trim( $fileParam ), NS_FILE );
		if ( $title === null || $title->getNamespace() !== NS_FILE ) {
			return null;
		}
		return LLMContextToken::pageResource( $title->getPrefixedText() );
	}
}
