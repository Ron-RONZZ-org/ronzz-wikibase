<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Spec;

/**
 * Short-lived access token for the "Copy LLM context" links of ACCESS-GATED
 * resources (Lockdown-gated namespaces, internal-use files/companions).
 *
 * The token lets a remote LLM fetch the raw context of ONE resource without a
 * wiki session. It is stateless and unforgeable:
 *
 *   base64url( json payload ) . base64url( hmac_sha256( encoded, key ) )
 *
 * Payload: `v` (format version), `r` (resource key), `u` (owner user id),
 * `e` (expiry, unix seconds) and `n` (128-bit random nonce). The signing key
 * is derived from the instance secret with a domain-separation label
 * (`signingKey()` — unit tests pass the raw secret, the MediaWiki-bound
 * `LLMContextGate` resolves the instance secret and derives the key).
 *
 * Resource keys scope the token to ONE resource (`page:<PrefixedTitle>` or
 * `item:<Qid>`); the same token is accepted on every raw part of that
 * resource (action=raw sections, Special:SourceText /page/ /section/ /media/
 * suffixes) until it expires.
 *
 * Pure PHP (no MediaWiki runtime) — unit-tested by
 * tests/Unit/Spec/LLMContextTokenTest.php.
 *
 * @license GPL-2.0-or-later
 */
final class LLMContextToken {

	/** Query parameter carrying the token. */
	public const PARAM = 'wbllmtoken';

	/** Token format version. */
	public const VERSION = 1;

	/** Default lifetime in seconds (30 minutes). */
	public const DEFAULT_TTL = 1800;

	/** Key-derivation label (domain separation from the media cookie). */
	private const KEY_LABEL = 'embeddablecontent-llm-context-token-v1';

	/** The resource key of a wiki page (or File: page). */
	public static function pageResource( string $prefixedText ): string {
		return 'page:' . $prefixedText;
	}

	/** The resource key of a Source item. */
	public static function itemResource( string $itemId ): string {
		return 'item:' . strtoupper( trim( $itemId ) );
	}

	/**
	 * Derive the HMAC signing key from the instance secret. Empty secret
	 * yields an empty key (which makes every token invalid).
	 */
	public static function signingKey( string $secret ): string {
		if ( $secret === '' ) {
			return '';
		}
		return hash_hmac( 'sha256', self::KEY_LABEL, $secret );
	}

	/**
	 * Mint a signed token. `$nonce` is injectable for deterministic tests;
	 * production callers leave it null so 128 bits of randomness are used.
	 *
	 * @throws \InvalidArgumentException on an empty secret/resource, a
	 *   non-registered owner or a non-positive lifetime
	 */
	public static function mint(
		string $resource,
		int $uid,
		string $secret,
		int $now,
		int $ttl = self::DEFAULT_TTL,
		?string $nonce = null
	): string {
		if ( $secret === '' ) {
			throw new \InvalidArgumentException( 'LLM context token secret is empty.' );
		}
		if ( $resource === '' ) {
			throw new \InvalidArgumentException( 'LLM context token resource is empty.' );
		}
		if ( $uid <= 0 ) {
			throw new \InvalidArgumentException( 'LLM context token requires a registered user.' );
		}
		if ( $ttl <= 0 ) {
			throw new \InvalidArgumentException( 'LLM context token lifetime must be positive.' );
		}
		$payload = [
			'v' => self::VERSION,
			'r' => $resource,
			'u' => $uid,
			'e' => $now + $ttl,
			'n' => $nonce !== null && $nonce !== '' ? $nonce : bin2hex( random_bytes( 16 ) ),
		];
		$encoded = self::base64UrlEncode(
			(string)json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		);
		$signature = hash_hmac( 'sha256', $encoded, self::signingKey( $secret ), true );
		return $encoded . '.' . self::base64UrlEncode( $signature );
	}

	/**
	 * Verify a token for the expected resource at `$now`. Returns the payload
	 * (`v`, `r`, `u`, `e`, `n`) or null when the signature, version, resource
	 * or expiry does not match.
	 *
	 * @return array{v:int,r:string,u:int,e:int,n:string}|null
	 */
	public static function verify(
		string $token,
		string $secret,
		string $expectedResource,
		int $now
	): ?array {
		$key = self::signingKey( $secret );
		if ( $key === '' || $token === '' || $expectedResource === '' ) {
			return null;
		}
		$parts = explode( '.', $token );
		if ( count( $parts ) !== 2 ) {
			return null;
		}
		[ $encoded, $signatureEncoded ] = $parts;
		$signature = self::base64UrlDecode( $signatureEncoded );
		if ( $signature === null ) {
			return null;
		}
		$expectedSignature = hash_hmac( 'sha256', $encoded, $key, true );
		if ( !hash_equals( $expectedSignature, $signature ) ) {
			return null;
		}
		$json = self::base64UrlDecode( $encoded );
		if ( $json === null ) {
			return null;
		}
		$payload = json_decode( $json, true );
		if ( !is_array( $payload ) ) {
			return null;
		}
		if ( ( $payload['v'] ?? null ) !== self::VERSION ) {
			return null;
		}
		if ( !is_string( $payload['r'] ?? null ) || $payload['r'] !== $expectedResource ) {
			return null;
		}
		if ( !is_int( $payload['u'] ?? null ) || $payload['u'] <= 0 ) {
			return null;
		}
		if ( !is_int( $payload['e'] ?? null ) || $payload['e'] < $now ) {
			return null;
		}
		if ( !is_string( $payload['n'] ?? null ) || $payload['n'] === '' ) {
			return null;
		}
		return $payload;
	}

	/**
	 * Append the token to a URL as the `wbllmtoken` query parameter, keeping
	 * any `#fragment` last.
	 */
	public static function appendToUrl( string $url, string $token ): string {
		if ( $token === '' ) {
			return $url;
		}
		$fragment = '';
		$hash = strpos( $url, '#' );
		if ( $hash !== false ) {
			$fragment = substr( $url, $hash );
			$url = substr( $url, 0, $hash );
		}
		$separator = strpos( $url, '?' ) === false ? '?' : '&';
		return $url . $separator . self::PARAM . '=' . rawurlencode( $token ) . $fragment;
	}

	/** Base64url without padding (RFC 4648 §5). */
	public static function base64UrlEncode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/** Decode a base64url string, or null when it is not valid base64url. */
	public static function base64UrlDecode( string $data ): ?string {
		if ( $data === '' ) {
			return null;
		}
		$padded = strtr( $data, '-_', '+/' );
		$remainder = strlen( $padded ) % 4;
		if ( $remainder === 1 ) {
			return null;
		}
		if ( $remainder > 0 ) {
			$padded .= str_repeat( '=', 4 - $remainder );
		}
		$decoded = base64_decode( $padded, true );
		return $decoded === false ? null : $decoded;
	}
}
