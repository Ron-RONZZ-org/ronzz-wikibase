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
 * @license GPL-2.0-or-later
 */
final class TikaClient {

	public const DEFAULT_ENDPOINT = 'http://127.0.0.1:9998/tika/json/md';
	public const DEFAULT_TIMEOUT = 360.0;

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

	public function __construct(
		private string $endpoint = self::DEFAULT_ENDPOINT,
		private float $timeout = self::DEFAULT_TIMEOUT,
		?callable $transport = null,
		?callable $bodyTransport = null
	) {
		$this->transport = $transport ?? [ self::class, 'curlPut' ];
		$this->bodyTransport = $bodyTransport ?? [ self::class, 'curlPutBody' ];
	}

	/**
	 * @return array{markdown:string,partial:bool,status:string,exception:string}
	 * @throws TikaException
	 */
	public function extractMarkdown( string $pdfPath ): array {
		$this->assertReadablePdf( $pdfPath );
		[ $status, $body, $error ] = ( $this->transport )(
			$this->endpoint,
			$pdfPath,
			$this->timeout,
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
	 * @return array{markdown:string,pageCount:int,partial:bool,status:string,exception:string}
	 * @throws TikaException
	 */
	public function extractPaginatedMarkdown( string $pdfPath ): array {
		$this->assertReadablePdf( $pdfPath );
		[ $mdEndpoint, $htmlEndpoint ] = self::endpoints( $this->endpoint );
		[ $status, $html, $error ] = ( $this->transport )(
			$htmlEndpoint,
			$pdfPath,
			$this->timeout,
			'text/html'
		);
		if ( $error !== '' ) {
			throw new TikaException( "Tika HTML request failed: {$error}" );
		}
		if ( $status >= 400 ) {
			throw new TikaException( "Tika HTML request failed (HTTP {$status})." );
		}
		$wrapped = PageDelimitedMarkdown::wrapHtmlPages( $html );
		if ( $wrapped['pageCount'] === 0 ) {
			// No page divs (an unexpected response shape): keep the document
			// as a single page rather than losing the extraction.
			$plain = $this->extractMarkdown( $pdfPath );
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
			$this->timeout,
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
	 * Derive Tika's Markdown and HTML endpoints from a configured endpoint
	 * (default `http://127.0.0.1:9998/tika/json/md`).
	 *
	 * @return array{0:string,1:string} [mdEndpoint, htmlEndpoint]
	 */
	public static function endpoints( string $endpoint ): array {
		$endpoint = rtrim( trim( $endpoint ), '/' );
		if ( preg_match( '#/tika(?:/.*)?$#', $endpoint ) === 1 ) {
			$base = (string)preg_replace( '#/tika(?:/.*)?$#', '', $endpoint );
		} else {
			$base = $endpoint;
		}
		return [ $base . '/tika/json/md', $base . '/tika/html' ];
	}

	private function assertReadablePdf( string $pdfPath ): void {
		if ( !is_file( $pdfPath ) || !is_readable( $pdfPath ) ) {
			throw new TikaException( "PDF is not readable: {$pdfPath}" );
		}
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
			CURLOPT_TIMEOUT => (int)$timeout,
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
			CURLOPT_TIMEOUT => (int)$timeout,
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
