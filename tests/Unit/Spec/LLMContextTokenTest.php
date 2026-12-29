<?php

declare( strict_types = 1 );

namespace Tests\Unit\Spec;

use EmbeddableContent\Spec\LLMContextToken;
use PHPUnit\Framework\TestCase;

/**
 * Pure token logic for the access-gated "Copy LLM context" links: HMAC
 * signing, expiry, resource scoping, tamper rejection and base64url helpers.
 *
 * @covers \EmbeddableContent\Spec\LLMContextToken
 * @license GPL-2.0-or-later
 */
final class LLMContextTokenTest extends TestCase {

	private const SECRET = 'unit-test-secret';
	private const NOW = 1700000000;

	public function testMintThenVerifyReturnsThePayload(): void {
		$token = LLMContextToken::mint(
			LLMContextToken::pageResource( 'RonzzIT:Runbook' ),
			7,
			self::SECRET,
			self::NOW,
			1800,
			'nonce-abc'
		);
		$payload = LLMContextToken::verify(
			$token,
			self::SECRET,
			'page:RonzzIT:Runbook',
			self::NOW + 60
		);
		$this->assertNotNull( $payload );
		$this->assertSame( LLMContextToken::VERSION, $payload['v'] );
		$this->assertSame( 'page:RonzzIT:Runbook', $payload['r'] );
		$this->assertSame( 7, $payload['u'] );
		$this->assertSame( self::NOW + 1800, $payload['e'] );
		$this->assertSame( 'nonce-abc', $payload['n'] );
	}

	public function testTokenIsUrlSafeAndCarriesTwoParts(): void {
		$token = LLMContextToken::mint( 'item:Q5228', 42, self::SECRET, self::NOW );
		$this->assertSame( 2, count( explode( '.', $token ) ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token );
	}

	public function testResourceHelpersNormalize(): void {
		$this->assertSame( 'page:File:X.jpg', LLMContextToken::pageResource( 'File:X.jpg' ) );
		$this->assertSame( 'item:Q42', LLMContextToken::itemResource( ' q42 ' ) );
	}

	public function testVerifyRejectsAnotherResource(): void {
		$token = LLMContextToken::mint( 'page:RonzzIT:Runbook', 7, self::SECRET, self::NOW );
		$this->assertNull( LLMContextToken::verify(
			$token, self::SECRET, 'page:RonzzInt:Other', self::NOW
		) );
		$this->assertNull( LLMContextToken::verify(
			$token, self::SECRET, 'item:Q1', self::NOW
		) );
	}

	public function testVerifyRejectsAnotherSecret(): void {
		$token = LLMContextToken::mint( 'page:A', 7, self::SECRET, self::NOW );
		$this->assertNull( LLMContextToken::verify( $token, 'other-secret', 'page:A', self::NOW ) );
	}

	public function testVerifyRejectsTamperedPayloadAndSignature(): void {
		$token = LLMContextToken::mint( 'page:A', 7, self::SECRET, self::NOW );
		[ $payload, $signature ] = explode( '.', $token );

		// Mutate one character of the payload.
		$payload[0] = $payload[0] === 'A' ? 'B' : 'A';
		$this->assertNull( LLMContextToken::verify(
			$payload . '.' . $signature, self::SECRET, 'page:A', self::NOW
		) );

		// Mutate the signature.
		$signature[0] = $signature[0] === 'A' ? 'B' : 'A';
		$this->assertNull( LLMContextToken::verify(
			explode( '.', $token )[0] . '.' . $signature, self::SECRET, 'page:A', self::NOW
		) );

		// Malformed tokens.
		$this->assertNull( LLMContextToken::verify( '', self::SECRET, 'page:A', self::NOW ) );
		$this->assertNull( LLMContextToken::verify( 'a', self::SECRET, 'page:A', self::NOW ) );
		$this->assertNull( LLMContextToken::verify( 'a.b.c', self::SECRET, 'page:A', self::NOW ) );
		$this->assertNull( LLMContextToken::verify( '!!!.???', self::SECRET, 'page:A', self::NOW ) );
	}

	public function testExpiryAndEmptySecret(): void {
		$token = LLMContextToken::mint( 'page:A', 7, self::SECRET, self::NOW, 60 );
		$this->assertNotNull( LLMContextToken::verify( $token, self::SECRET, 'page:A', self::NOW + 60 ) );
		$this->assertNull( LLMContextToken::verify( $token, self::SECRET, 'page:A', self::NOW + 61 ) );
		$this->assertNull( LLMContextToken::verify( $token, '', 'page:A', self::NOW ) );
		$this->assertSame( '', LLMContextToken::signingKey( '' ) );
	}

	public function testMintGuardsInvalidInputs(): void {
		foreach ( [
			[ '', 7, self::SECRET, self::NOW, 1800 ],
			[ 'page:A', 0, self::SECRET, self::NOW, 1800 ],
			[ 'page:A', 7, '', self::NOW, 1800 ],
			[ 'page:A', 7, self::SECRET, self::NOW, 0 ],
		] as [ $resource, $uid, $secret, $now, $ttl ] ) {
			try {
				LLMContextToken::mint( $resource, $uid, $secret, $now, $ttl );
				$this->fail( 'mint should reject invalid input' );
			} catch ( \InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function testTwoMintsDifferByNonce(): void {
		$a = LLMContextToken::mint( 'page:A', 7, self::SECRET, self::NOW );
		$b = LLMContextToken::mint( 'page:A', 7, self::SECRET, self::NOW );
		$this->assertNotSame( $a, $b );
	}

	public function testAppendToUrlRespectsQueryAndFragment(): void {
		$this->assertSame(
			'https://w/index.php?title=A&action=raw&wbllmtoken=abc',
			LLMContextToken::appendToUrl( 'https://w/index.php?title=A&action=raw', 'abc' )
		);
		$this->assertSame(
			'https://w/wiki/Special:SourceText/raw/item/Q1?wbllmtoken=abc',
			LLMContextToken::appendToUrl(
				'https://w/wiki/Special:SourceText/raw/item/Q1', 'abc'
			)
		);
		$this->assertSame(
			'https://w/page?x=1&wbllmtoken=abc#frag',
			LLMContextToken::appendToUrl( 'https://w/page?x=1#frag', 'abc' )
		);
		$this->assertSame( 'https://w/page', LLMContextToken::appendToUrl( 'https://w/page', '' ) );
	}

	public function testBase64UrlRoundTrip(): void {
		$binary = "\x00\xfb\xff\x10hello";
		$encoded = LLMContextToken::base64UrlEncode( $binary );
		$this->assertStringNotContainsString( '+', $encoded );
		$this->assertStringNotContainsString( '/', $encoded );
		$this->assertStringNotContainsString( '=', $encoded );
		$this->assertSame( $binary, LLMContextToken::base64UrlDecode( $encoded ) );
		$this->assertNull( LLMContextToken::base64UrlDecode( '' ) );
		$this->assertNull( LLMContextToken::base64UrlDecode( 'a' ) );
	}
}
