<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Pdf;

/**
 * Apache Tika 4 client for PDF → Markdown extraction.
 *
 * Tika 4's `PUT /tika/json/md` returns a JSON envelope whose content lives
 * under `tk:content` (Tika 3's `X-TIKA:content` is accepted as a fallback).
 * The service already runs with Tesseract OCR for the Open WebUI deployment;
 * the wiki reaches it on host loopback (127.0.0.1:9998).
 *
 * The transport is injectable for unit tests (a callable taking the endpoint,
 * file path and timeout and returning `[httpStatus, body, error]`).
 *
 * Tika 4 ignores the `X-Tika-PDFOcrStrategy` request header (removed in 4.x),
 * so the no-OCR extraction strategy targets a named preset route
 * (`/tika/preset/<name>/html`, defined in tika-config.json); see
 * `docs/decisions/pdf-extraction-budget.md`.
 *
 * @license GPL-2.0-or-later
 */
final class TikaClient {

	public const DEFAULT_ENDPOINT = 'http://127.0.0.1:9998/tika/json/md';
	public const DEFAULT_TIMEOUT = 360.0;

	/** OCR strategy: Tika's default — OCR pages whose text layer is poor. */
	public const OCR_AUTO = 'auto';

	/** OCR strategy: text layer only, never run OCR (born-digital fast path). */
	public const OCR_NO = 'no_ocr';

	/**
	 * The Tika 4 named preset that means OCR_NO. Tika 4 removed the
	 * `X-Tika-PDF*` / `X-Tika-OCR*` request headers (they are silently
	 * ignored), so the documented per-request alternative is a named preset
	 * route `/tika/preset/<name>/html` defined in tika-config.json:
	 *
	 *   "presets": { "no-ocr": { "pages": { "text": "EXTRACT" } } }
	 */
	public const DEFAULT_NO_OCR_PRESET = 'no-ocr';

	/**
	 * Minimum non-whitespace text-layer characters per page for a no-OCR
	 * extraction to be kept; below this the chunk is re-extracted with OCR.
	 */
	public const MIN_TEXT_CHARS_PER_PAGE = 120;

	/**
	 * @var callable(string,string,float,string):array{0:int,1:string,2:string}
	 *   (endpoint, file path, timeout, accept header)
	 */
	private $transport;

	/**
	 * @var callable(string,string,string,float,string):array{0:int,1:string,2:string}
	 *   (endpoint, body, content type, timeout, accept header)
	 */
	private $bodyTransport;

	/**
	 * Why the preset no-OCR route failed, or null when it has not failed in
	 * this client's lifetime (the caller falls back to OCR-auto).
	 */
	private ?string $noOcrFailure = null;

	public function __construct(
		private string $endpoint = self::DEFAULT_ENDPOINT,
		private float $timeout = self::DEFAULT_TIMEOUT,
		?callable $transport = null,
		?callable $bodyTransport = null,
		private string $noOcrPreset = self::DEFAULT_NO_OCR_PRESET
	) {
		$this->transport = $transport ?? [ self::class, 'curlPut' ];
		$this->bodyTransport = $bodyTransport ?? [ self::class, 'curlPutBody' ];
	}

	/** The configured request timeout in seconds. */
	public function timeout(): float {
		return $this->timeout;
	}

	/** The configured no-OCR preset name ('' disables the fast path). */
	public function noOcrPreset(): string {
		return $this->noOcrPreset;
	}

	/** Whether a no-OCR extraction request can still be tried. */
	public function supportsNoOcr(): bool {
		return $this->noOcrPreset !== ''
			&& self::presetEndpoint( $this->endpoint, $this->noOcrPreset ) !== null
			&& $this->noOcrFailure === null;
	}

	/** Why the preset no-OCR route failed (null when it has not failed). */
	public function noOcrFailure(): ?string {
		return $this->noOcrFailure;
	}

	/**
	 * @return array{markdown:string,partial:bool,status:string,exception:string}
	 * @throws TikaException
	 */
	public function extractMarkdown( string $pdfPath, ?float $timeout = null ): array {
		$this->assertReadablePdf( $pdfPath );
		[ $status, $body, $error ] = ( $this->transport )(
			$this->endpoint,
			$pdfPath,
			self::effectiveTimeout( $this->timeout, $timeout ),
			'application/json'
		);
		return $this->parseEnvelope( $status, $body, $error );
	}

	/**
	 * Extract page-delimited Markdown: the PDF is sent to Tika's HTML
	 * endpoint (one `<div class="page">` per physical page, OCR included),
	 * a numbered marker is injected at each page start, and the marked-up
	 * HTML is converted to Markdown through Tika's Markdown endpoint. The
	 * canonical `<!-- wb-page:N -->` markers make physical page ranges
	 * sliceable.
	 *
	 * With `$ocrStrategy = OCR_NO` the HTML request goes to the Tika 4
	 * named preset route (`/tika/preset/<noOcrPreset>/html`) so no OCR runs;
	 * the caller decides from the returned text whether the chunk has a real
	 * text layer, else re-extracts with OCR_AUTO.
	 *
	 * `$timeout`, when given, shortens (never lengthens) the configured
	 * timeout — the chunked extractor clamps it to its remaining budget.
	 *
	 * @return array{markdown:string,pageCount:int,partial:bool,status:string,exception:string}
	 * @throws TikaException
	 */
	public function extractPaginatedMarkdown(
		string $pdfPath,
		string $ocrStrategy = self::OCR_AUTO,
		?float $timeout = null
	): array {
		$this->assertReadablePdf( $pdfPath );
		[ $mdEndpoint, $htmlEndpoint ] = self::endpoints( $this->endpoint );
		$noOcr = $ocrStrategy === self::OCR_NO;
		if ( $noOcr ) {
			$presetEndpoint = self::presetEndpoint( $this->endpoint, $this->noOcrPreset );
			if ( $presetEndpoint === null ) {
				throw new TikaException(
					'no-OCR extraction needs a Tika preset name (see '
					. self::DEFAULT_NO_OCR_PRESET . ').'
				);
			}
			if ( $this->noOcrFailure !== null ) {
				throw new TikaException( 'no-OCR extraction unavailable: ' . $this->noOcrFailure );
			}
			$htmlEndpoint = $presetEndpoint;
		}
		$effectiveTimeout = self::effectiveTimeout( $this->timeout, $timeout );
		try {
			[ $status, $html, $error ] = ( $this->transport )(
				$htmlEndpoint,
				$pdfPath,
				$effectiveTimeout,
				'text/html'
			);
		} catch ( \Throwable $e ) {
			if ( $noOcr ) {
				$this->noOcrFailure = $e->getMessage();
			}
			throw new TikaException( 'Tika HTML request failed: ' . $e->getMessage(), 0, $e );
		}
		if ( $error !== '' ) {
			if ( $noOcr ) {
				$this->noOcrFailure = $error;
			}
			throw new TikaException( "Tika HTML request failed: {$error}" );
		}
		if ( $status >= 400 ) {
			if ( $noOcr ) {
				$this->noOcrFailure = "HTTP {$status}";
			}
			throw new TikaException( "Tika HTML request failed (HTTP {$status})." );
		}
		$wrapped = PageDelimitedMarkdown::wrapHtmlPages( $html );
		if ( $wrapped['pageCount'] === 0 ) {
			if ( $noOcr ) {
				// An unexpected no-OCR response shape: let the caller fall
				// back to the regular OCR-auto extraction.
				throw new TikaException( 'Tika returned no page divs for the no-OCR request.' );
			}
			// No page divs (an unexpected response shape): keep the document
			// as a single page rather than losing the extraction.
			$plain = $this->extractMarkdown( $pdfPath, $effectiveTimeout );
			$normalized = PageDelimitedMarkdown::normalizeMarkers( $plain['markdown'] );
			return [
				'markdown' => $normalized['markdown'],
				'pageCount' => $normalized['pageCount'],
				'partial' => $plain['partial'],
				'status' => $plain['status'],
				'exception' => $plain['exception'],
			];
		}
		[ $status, $body, $error ] = ( $this->bodyTransport )(
			$mdEndpoint,
			$wrapped['html'],
			'text/html',
			$effectiveTimeout,
			'application/json'
		);
		$parsed = $this->parseEnvelope( $status, $body, $error );
		$normalized = PageDelimitedMarkdown::normalizeMarkers( $parsed['markdown'] );
		return [
			'markdown' => $normalized['markdown'],
			'pageCount' => $normalized['pageCount'],
			'partial' => $parsed['partial'],
			'status' => $parsed['status'],
			'exception' => $parsed['exception'],
		];
	}

	/**
	 * Whether a no-OCR extraction (or any extraction) of `$pageCount` pages
	 * carries a real text layer: at least
	 * MIN_TEXT_CHARS_PER_PAGE non-whitespace characters per page once
	 * HTML comments (the page/section markers) and whitespace are removed.
	 */
	public static function hasTextLayer( string $markdown, int $pageCount ): bool {
		if ( $pageCount < 1 ) {
			return false;
		}
		$text = preg_replace( '/<!--.*?-->/s', '', $markdown ) ?? $markdown;
		$text = preg_replace( '/\s+/u', '', $text ) ?? $text;
		return mb_strlen( $text ) >= self::MIN_TEXT_CHARS_PER_PAGE * $pageCount;
	}

	/**
	 * The Tika base URL without any `/tika…` path suffix.
	 */
	public static function baseUrl( string $endpoint ): string {
		$endpoint = rtrim( trim( $endpoint ), '/' );
		if ( preg_match( '#/tika(?:/.*)?$#', $endpoint ) === 1 ) {
			return (string)preg_replace( '#/tika(?:/.*)?$#', '', $endpoint );
		}
		return $endpoint;
	}

	/**
	 * Derive Tika's Markdown and HTML endpoints from a configured endpoint
	 * (default `http://127.0.0.1:9998/tika/json/md`).
	 *
	 * @return array{0:string,1:string} [mdEndpoint, htmlEndpoint]
	 */
	public static function endpoints( string $endpoint ): array {
		$base = self::baseUrl( $endpoint );
		return [ $base . '/tika/json/md', $base . '/tika/html' ];
	}

	/**
	 * The Tika 4 named-preset HTML endpoint (`/tika/preset/<name>/html`),
	 * or null when `$preset` is not a valid preset name.
	 */
	public static function presetEndpoint( string $endpoint, string $preset ): ?string {
		$preset = trim( $preset );
		if ( preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $preset ) !== 1 ) {
			return null;
		}
		if ( str_starts_with( strtolower( $preset ), 'config' ) ) {
			return null;
		}
		return self::baseUrl( $endpoint ) . '/tika/preset/' . $preset . '/html';
	}

	private function assertReadablePdf( string $pdfPath ): void {
		if ( !is_file( $pdfPath ) || !is_readable( $pdfPath ) ) {
			throw new TikaException( "PDF is not readable: {$pdfPath}" );
		}
	}

	/**
	 * The per-request timeout: `$timeout` shortens the configured one, it
	 * never lengthens it. At least 1.0 s (a 0 s cURL timeout means none).
	 */
	private static function effectiveTimeout( float $configured, ?float $timeout ): float {
		$effective = $timeout !== null && $timeout > 0.0
			? min( $configured, $timeout )
			: $configured;
		return max( 1.0, $effective );
	}

	/**
	 * Parse the Tika JSON envelope (`tk:content`, with the Tika 3 fallback).
	 *
	 * @return array{markdown:string,partial:bool,status:string,exception:string}
	 * @throws TikaException
	 */
	private function parseEnvelope( int $status, string $body, string $error ): array {
		if ( $error !== '' ) {
			throw new TikaException( "Tika request failed: {$error}" );
		}
		$data = json_decode( $body, true );
		if ( !is_array( $data ) ) {
			throw new TikaException( "Tika returned a non-JSON response (HTTP {$status})." );
		}
		$tikaStatus = (string)( $data['status'] ?? '' );
		if ( $status >= 400 || in_array( $tikaStatus, [ 'TIMEOUT', 'OOM', 'UNSPECIFIED_CRASH' ], true ) ) {
			$message = (string)( $data['message'] ?? $tikaStatus );
			throw new TikaException( "Tika failed (HTTP {$status}): {$message}" );
		}
		$markdown = $data['tk:content'] ?? $data['content'] ?? $data['X-TIKA:content'] ?? '';
		if ( !is_string( $markdown ) ) {
			throw new TikaException( 'Tika returned a non-string content field.' );
		}
		$exception = (string)( $data['tk:exception:container-exception']
			?? $data['tk:exception:embedded-exception']
			?? '' );
		$partial = $tikaStatus === 'PARTIAL_TIMEOUT' || $exception !== '';
		return [
			'markdown' => $markdown,
			'partial' => $partial,
			'status' => $tikaStatus,
			'exception' => $exception,
		];
	}

	/**
	 * Default transport: a plain PUT of the PDF bytes. cURL rather than
	 * MediaWiki's HttpRequestFactory (the same reason as Spec\SparqlRunner:
	 * the php-fpm body transport mangles non-trivial payloads).
	 *
	 * @return array{0:int,1:string,2:string} [http status, body, error]
	 */
	public static function curlPut(
		string $endpoint,
		string $pdfPath,
		float $timeout,
		string $accept = 'application/json'
	): array {
		if ( !function_exists( 'curl_init' ) ) {
			return [ 0, '', 'the curl PHP extension is not available' ];
		}
		$fh = fopen( $pdfPath, 'rb' );
		if ( $fh === false ) {
			return [ 0, '', "could not open {$pdfPath}" ];
		}
		$size = filesize( $pdfPath );
		$ch = curl_init( $endpoint );
		if ( $ch === false ) {
			fclose( $fh );
			return [ 0, '', 'curl_init failed' ];
		}
		curl_setopt_array( $ch, [
			CURLOPT_UPLOAD => true,
			CURLOPT_INFILE => $fh,
			CURLOPT_INFILESIZE => $size !== false ? $size : 0,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => max( 1, (int)ceil( $timeout ) ),
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_HTTPHEADER => [
				'Content-Type: application/pdf',
				'Accept: ' . $accept,
			],
		] );
		$body = curl_exec( $ch );
		$status = (int)curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$error = (string)curl_error( $ch );
		curl_close( $ch );
		fclose( $fh );
		return [ $status, $body === false ? '' : (string)$body, $body === false ? $error : '' ];
	}

	/**
	 * Default body transport: a PUT of an in-memory HTML body (the Tika
	 * HTML→Markdown conversion step).
	 *
	 * @return array{0:int,1:string,2:string} [http status, body, error]
	 */
	public static function curlPutBody(
		string $endpoint,
		string $body,
		string $contentType,
		float $timeout,
		string $accept = 'application/json'
	): array {
		if ( !function_exists( 'curl_init' ) ) {
			return [ 0, '', 'the curl PHP extension is not available' ];
		}
		$ch = curl_init( $endpoint );
		if ( $ch === false ) {
			return [ 0, '', 'curl_init failed' ];
		}
		curl_setopt_array( $ch, [
			CURLOPT_CUSTOMREQUEST => 'PUT',
			CURLOPT_POSTFIELDS => $body,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => max( 1, (int)ceil( $timeout ) ),
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_HTTPHEADER => [
				'Content-Type: ' . $contentType,
				'Accept: ' . $accept,
			],
		] );
		$responseBody = curl_exec( $ch );
		$status = (int)curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$error = (string)curl_error( $ch );
		curl_close( $ch );
		return [
			$status,
			$responseBody === false ? '' : (string)$responseBody,
			$responseBody === false ? $error : '',
		];
	}

}
