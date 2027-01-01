<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations;

use MediaWiki\Config\Config;
use MediaWiki\Content\TextContent;
use MediaWiki\Extension\Animations\Spec\AnimationTestManifest;
use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentEmbed;
use MediaWiki\Extension\RawHtmlSandboxRenderer\DocumentMetadata;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Runs the wiki's declarative browser tests for an Animation: page.
 *
 * - Manifest: subpage `Animation:<Title>/test` (JSON, name-keyed cases).
 * - Baseline checks are implicit in the runner service (no manifest needed).
 * - The runner service (host loopback, Playwright) is called over HTTP;
 *   results are cached briefly by (page, rev, testRev).
 *
 * @license GPL-2.0-or-later
 */
class AnimationTestService {

	private const CACHE_TTL = 300;

	private Config $config;

	public function __construct( Config $config ) {
		$this->config = $config;
	}

	public function testTitle( Title $page ): Title {
		return Title::newFromText( $page->getPrefixedText() . '/test' ) ?? $page;
	}

	/**
	 * @return array{manifest:array<string,mixed>,testRev:int}
	 * @throws \RuntimeException when the test subpage exists but is invalid
	 */
	public function manifest( Title $page ): array {
		$testTitle = $this->testTitle( $page );
		if ( !$testTitle->exists() ) {
			return [ 'manifest' => [ 'version' => 1, 'cases' => [] ], 'testRev' => 0 ];
		}
		$wikiPage = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $testTitle );
		$revision = $wikiPage->getRevisionRecord();
		$content = $wikiPage->getContent();
		if ( $revision === null || !$content instanceof TextContent ) {
			return [ 'manifest' => [ 'version' => 1, 'cases' => [] ], 'testRev' => 0 ];
		}
		$decoded = json_decode( $content->getText(), true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new \RuntimeException( $this->testTitle( $page )->getPrefixedText() . ': invalid JSON — ' . json_last_error_msg() );
		}
		$error = AnimationTestManifest::validate( $decoded );
		if ( $error !== null ) {
			throw new \RuntimeException( $this->testTitle( $page )->getPrefixedText() . ': ' . $error );
		}
		return [ 'manifest' => $decoded, 'testRev' => $revision->getId() ];
	}

	/**
	 * @return array<string,mixed> the runner result plus page/rev/testRev
	 */
	public function run( Title $page, ?int $rev = null ): array {
		$services = MediaWikiServices::getInstance();
		$revision = $rev !== null && $rev > 0
			? $services->getRevisionLookup()->getRevisionById( $rev )
			: $services->getRevisionLookup()->getRevisionByTitle( $page );
		if ( $revision === null || $revision->getPageId() !== $page->getId() ) {
			return [ 'pass' => false, 'error' => 'page revision not found' ];
		}
		$content = $revision->getContent( SlotRecord::MAIN );
		if ( !$content instanceof TextContent || !DocumentMetadata::looksLikeHtml( $content->getText() ) ) {
			return [ 'pass' => false, 'error' => 'page is not an HTML animation document' ];
		}
		try {
			$manifestInfo = $this->manifest( $page );
		} catch ( \RuntimeException $e ) {
			return [ 'pass' => false, 'error' => $e->getMessage() ];
		}
		$pageRev = $revision->getId();
		$testRev = $manifestInfo['testRev'];
		$cacheKey = sha1( $page->getPrefixedDBkey() . '|' . $pageRev . '|' . $testRev );
		$cacheFile = sys_get_temp_dir() . '/wb-animation-test-cache/' . $cacheKey . '.json';
		if ( is_file( $cacheFile ) && ( time() - (int)filemtime( $cacheFile ) ) < self::CACHE_TTL ) {
			$cached = json_decode( (string)file_get_contents( $cacheFile ), true );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$frameBase = rtrim( (string)$this->config->get( 'AnimationTestBaseUrl' ), '/' );
		$frameLocal = DocumentEmbed::frameSrcForTitle(
			SpecialPage::getTitleFor( 'RawHtmlFrame' )->getLocalURL(),
			$page,
			$pageRev
		);
		$runnerUrl = rtrim( (string)$this->config->get( 'AnimationTestRunnerUrl' ), '/' ) . '/run';
		$payload = json_encode( [
			'frameUrl' => $frameBase . $frameLocal,
			'manifest' => $manifestInfo['manifest'],
		] );
		$result = $this->postJson( $runnerUrl, (string)$payload );
		$result['page'] = $page->getPrefixedText();
		$result['rev'] = $pageRev;
		$result['testRev'] = $testRev;
		if ( ( $result['pass'] ?? false ) || isset( $result['error'] ) ) {
			$dir = dirname( $cacheFile );
			if ( !is_dir( $dir ) ) {
				@mkdir( $dir, 0777, true );
			}
			@file_put_contents( $cacheFile, (string)json_encode( $result ) );
		}
		return $result;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function postJson( string $url, string $payload ): array {
		if ( !function_exists( 'curl_init' ) ) {
			return [ 'pass' => false, 'error' => 'curl extension is not available' ];
		}
		$ch = curl_init( $url );
		if ( $ch === false ) {
			return [ 'pass' => false, 'error' => 'could not initialise the HTTP request' ];
		}
		curl_setopt_array( $ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $payload,
			CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'Accept: application/json' ],
			CURLOPT_TIMEOUT => 90,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_FOLLOWLOCATION => false,
		] );
		$body = curl_exec( $ch );
		$errno = curl_errno( $ch );
		$status = (int)curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );
		if ( $body === false ) {
			error_log( "AnimationTestService: runner request failed (curl errno {$errno})" );
			return [ 'pass' => false, 'error' => "runner unreachable (curl errno {$errno})" ];
		}
		$decoded = json_decode( (string)$body, true );
		if ( !is_array( $decoded ) ) {
			return [ 'pass' => false, 'error' => 'runner returned invalid JSON (HTTP ' . $status . ')' ];
		}
		if ( $status < 200 || $status >= 300 ) {
			return [ 'pass' => false, 'error' => (string)( $decoded['error'] ?? ( 'runner HTTP ' . $status ) ) ];
		}
		return $decoded;
	}

}
