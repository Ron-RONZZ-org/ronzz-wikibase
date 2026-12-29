<?php

declare( strict_types = 1 );

namespace EmbeddableContent\SourceText;

use EmbeddableContent\EmbeddableContentConfig;

/**
 * HTTP client of the standalone PDF media service
 * (`ronzz-pdf-figures-mcp`'s `python -m pdf_figures.media.service`).
 *
 * Endpoints used here (every response is JSON):
 *
 *   POST /v1/outline   PDF bytes (Content-Type: application/pdf)
 *                      → [ { "level": int, "title": string, "page": int|null }, … ]
 *   POST /v1/extract?pages=1-5&max_items=50   PDF bytes
 *                      → { "pages": int,
 *                          "items": [ { "id": string|null, "kind": string,
 *                                       "page": int, "bbox": [x0,y0,x1,y1],
 *                                       "caption": string|null,
 *                                       "caption_found": bool,
 *                                       "embedded_raster": bool,
 *                                       "png": "<base64 png>",
 *                                       "width": int, "height": int,
 *                                       "dpi": number, "bytes": int }, … ],
 *                          "next_page": int|null, "max_items": int,
 *                          "scanned_pages": [int], "notes": [string] }
 *
 * The token, when configured (`pdfMediaToken`), rides
 * `Authorization: Bearer <token>`; the service ignores the header when it
 * runs without `PDF_MEDIA_TOKEN`. Transport is a PHP stream context, so the
 * extension needs no HTTP client library.
 *
 * EVERY failure (unreachable service — e.g. CI has none — a non-2xx answer,
 * invalid JSON, a timeout) is logged at WARNING and returns null, so a
 * `SourceTextBuilder` run degrades to the text-only companion instead of
 * failing. Never log the token.
 *
 * MediaWiki-bound (wfLogWarning); the response shapes are asserted here,
 * the pure helpers live in `Spec\SourceMedia` / `Spec\SourcePageMedia`.
 *
 * @license GPL-2.0-or-later
 */
final class PdfMediaClient {

	/** The default service URL: host loopback, outside the 8090–8093 hosts. */
	public const DEFAULT_URL = 'http://127.0.0.1:8094';

	/** Default media time budget for one companion build (seconds). */
	public const DEFAULT_MAX_SECONDS = 300.0;

	/** Default cap of extracted figures/tables per companion build. */
	public const DEFAULT_MAX_FIGURES = 250;

	/**
	 * Default page window per `/v1/extract` request: the service OCRs scanned
	 * pages, so an unbounded `<next>-<total>` range times out on a large book.
	 */
	public const DEFAULT_PAGE_WINDOW = 20;

	/** Default timeout (seconds) of one `/v1/extract` request. */
	public const DEFAULT_REQUEST_TIMEOUT = 120.0;

	/** The longest stderr excerpt quoted in a log line. */
	private const BODY_EXCERPT_LENGTH = 300;

	public function __construct(
		private string $baseUrl,
		private string $token = ''
	) {
	}

	/** The client of the configured service (`pdfMediaUrl`/`pdfMediaToken`). */
	public static function fromConfig( EmbeddableContentConfig $config ): self {
		return new self( $config->pdfMediaUrl(), $config->pdfMediaToken() );
	}

	/** Whether the service answers `GET /healthz` with `{"status":"ok"}`. */
	public function healthz( float $timeout = 5.0 ): bool {
		$response = $this->request( 'GET', '/healthz', null, 'application/json', $timeout );
		if ( $response === null ) {
			return false;
		}
		$data = json_decode( $response['body'], true );
		return is_array( $data ) && ( $data['status'] ?? '' ) === 'ok';
	}

	/**
	 * `POST /v1/outline` → the outline rows (`level`, `title`, `page`), or
	 * null on any failure.
	 *
	 * @return list<array{level:int,title:string,page:?int}>|null
	 */
	public function outline( string $pdfBytes, float $timeout ): ?array {
		if ( trim( $pdfBytes ) === '' ) {
			return null;
		}
		$response = $this->request( 'POST', '/v1/outline', $pdfBytes, 'application/pdf', $timeout );
		if ( $response === null ) {
			return null;
		}
		$data = json_decode( $response['body'], true );
		if ( !is_array( $data ) ) {
			wfLogWarning( 'PdfMediaClient: /v1/outline returned invalid JSON' );
			return null;
		}
		$outline = [];
		foreach ( $data as $row ) {
			if ( !is_array( $row ) ) {
				continue;
			}
			$page = $row['page'] ?? null;
			$outline[] = [
				'level' => (int)( $row['level'] ?? 0 ),
				'title' => (string)( $row['title'] ?? '' ),
				'page' => is_numeric( $page ) && (int)$page >= 1 ? (int)$page : null,
			];
		}
		return $outline;
	}

	/**
	 * `POST /v1/extract?pages=<range>&max_items=<n>` → the decoded JSON
	 * envelope, or null on any failure.
	 *
	 * @return array{items:list<array<string,mixed>>,next_page:?int,pages:int}|null
	 */
	public function extract(
		string $pdfBytes,
		?string $pages,
		int $maxItems,
		float $timeout
	): ?array {
		if ( trim( $pdfBytes ) === '' ) {
			return null;
		}
		$query = [ 'max_items' => max( 1, $maxItems ) ];
		if ( $pages !== null && trim( $pages ) !== '' ) {
			$query['pages'] = trim( $pages );
		}
		$path = '/v1/extract?' . http_build_query( $query );
		$response = $this->request( 'POST', $path, $pdfBytes, 'application/pdf', $timeout );
		if ( $response === null ) {
			return null;
		}
		$data = json_decode( $response['body'], true );
		if ( !is_array( $data ) ) {
			wfLogWarning( 'PdfMediaClient: /v1/extract returned invalid JSON' );
			return null;
		}
		$items = [];
		foreach ( (array)( $data['items'] ?? [] ) as $item ) {
			if ( is_array( $item ) ) {
				$items[] = $item;
			}
		}
		$nextPage = $data['next_page'] ?? null;
		return [
			'items' => $items,
			'next_page' => is_numeric( $nextPage ) && (int)$nextPage >= 1 ? (int)$nextPage : null,
			'pages' => (int)( $data['pages'] ?? 0 ),
		];
	}

	/**
	 * The `pages` query value for one bounded extraction window:
	 * `<start>-<min(start + window - 1, totalPages)>` (the service clamps
	 * out-of-range pages, so `totalPages = 0` — unknown yet — yields
	 * `<start>-<start + window - 1>`).
	 */
	public static function pageRange( int $start, int $window, int $totalPages = 0 ): string {
		$start = max( 1, $start );
		$window = max( 1, $window );
		$end = $start + $window - 1;
		if ( $totalPages > 0 ) {
			$end = min( $end, $totalPages );
		}
		return $start . '-' . max( $start, $end );
	}

	/**
	 * Next window start after a bounded /v1/extract batch. The service's
	 * next_page only advances INSIDE the requested range (it is null when the
	 * range was fully scanned), so a null next_page with pages remaining still
	 * advances by one window; null means the document is finished.
	 */
	public static function nextWindowStart(
		int $windowStart,
		int $window,
		?int $nextPage,
		int $totalPages
	): ?int {
		$window = max( 1, $window );
		if ( $nextPage !== null && $nextPage > $windowStart
			&& ( $totalPages <= 0 || $nextPage <= $totalPages )
		) {
			return $nextPage;
		}
		if ( $totalPages <= 0 ) {
			return null;
		}
		$next = $windowStart + $window;
		return $next <= $totalPages ? $next : null;
	}

	/**
	 * One HTTP request; null (logged) on any transport or status failure.
	 *
	 * @return array{status:int,body:string}|null
	 */
	private function request(
		string $method,
		string $path,
		?string $body,
		string $contentType,
		float $timeout
	): ?array {
		$baseUrl = trim( $this->baseUrl );
		if ( $baseUrl === '' || preg_match( '#^https?://#i', $baseUrl ) !== 1 ) {
			wfLogWarning( 'PdfMediaClient: pdfMediaUrl is not an http(s) URL; skipping the media service' );
			return null;
		}
		$url = rtrim( $baseUrl, '/' ) . $path;
		$headers = [ 'Accept: application/json' ];
		if ( $body !== null ) {
			$headers[] = 'Content-Type: ' . $contentType;
			$headers[] = 'Content-Length: ' . strlen( $body );
		}
		if ( $this->token !== '' ) {
			$headers[] = 'Authorization: Bearer ' . $this->token;
		}
		$http = [
			'method' => $method,
			'header' => implode( "\r\n", $headers ),
			'timeout' => max( 1.0, $timeout ),
			'ignore_errors' => true,
			'follow_location' => 0,
			'protocol_version' => 1.1,
		];
		if ( $body !== null ) {
			$http['content'] = $body;
		}
		$context = stream_context_create( [ 'http' => $http ] );
		$responseBody = @file_get_contents( $url, false, $context );
		$responseHeaders = $http_response_header ?? [];
		if ( $responseBody === false || !is_array( $responseHeaders ) || $responseHeaders === [] ) {
			wfLogWarning( sprintf(
				'PdfMediaClient: %s %s is unreachable; using the text-only companion',
				$method,
				$url
			) );
			return null;
		}
		$status = 0;
		if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', (string)$responseHeaders[0], $match ) === 1 ) {
			$status = (int)$match[1];
		}
		if ( $status < 200 || $status >= 300 ) {
			$excerpt = trim( preg_replace( '/\s+/', ' ', $responseBody ) ?? $responseBody );
			if ( strlen( $excerpt ) > self::BODY_EXCERPT_LENGTH ) {
				$excerpt = substr( $excerpt, 0, self::BODY_EXCERPT_LENGTH ) . '…';
			}
			wfLogWarning( sprintf(
				'PdfMediaClient: %s %s answered HTTP %d: %s',
				$method,
				$path,
				$status,
				$excerpt
			) );
			return null;
		}
		return [ 'status' => $status, 'body' => (string)$responseBody ];
	}
}
