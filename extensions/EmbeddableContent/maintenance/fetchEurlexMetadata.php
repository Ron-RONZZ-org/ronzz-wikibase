<?php
// phpcs:disable MediaWiki.Files.ClassMatchesFilename.WrongCase -- maintenance entry point

declare( strict_types = 1 );

use MediaWiki\Maintenance\Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false || $IP === '' ) {
	$IP = dirname( __DIR__, 3 );
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Resolve the dump's Cellar work UUIDs to CELEX / ELI / in-force flags.
 *
 *   php maintenance/run.php .../fetchEurlexMetadata.php \
 *     --zip=/srv/law-corpus/eu/incoming/<date>/LEG_EN_FMX_<date>.zip \
 *     --out=/srv/law-corpus/eu/metadata/<date>.json [--resume]
 *
 * The Cellar SPARQL endpoint is public (no EU Login). Requests are batched by
 * work UUID; every batch is checkpointed, so an interrupted run resumes.
 */
class FetchEurlexMetadata extends Maintenance {

	private const ENDPOINT = 'https://publications.europa.eu/webapi/rdf/sparql';

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Fetch CELEX/ELI/in-force metadata for a EUR-Lex dump.' );
		$this->addOption( 'zip', 'Path to the dump zip', true, true );
		$this->addOption( 'out', 'Output JSON path', true, true );
		$this->addOption( 'batch', 'Work UUIDs per SPARQL request (default 40)', false, true );
		$this->addOption( 'limit', 'Only resolve the first N works (smoke test)', false, true );
		$this->addOption( 'resume', 'Keep the works already in the output file' );
	}

	public function execute() {
		$zipPath = (string)$this->getOption( 'zip' );
		$outPath = (string)$this->getOption( 'out' );
		$batchSize = max( 1, min( 100, (int)( $this->getOption( 'batch' ) ?: 40 ) ) );
		$limit = (int)$this->getOption( 'limit' );
		$zip = new ZipArchive();
		if ( $zip->open( $zipPath ) !== true ) {
			$this->fatalError( "cannot open zip: $zipPath" );
		}
		$uuids = $this->workUuids( $zip );
		$zip->close();
		$this->output( 'works in the dump: ' . count( $uuids ) . "\n" );

		$works = [];
		if ( $this->getOption( 'resume' ) && is_file( $outPath ) ) {
			$existing = json_decode( (string)file_get_contents( $outPath ), true );
			if ( is_array( $existing['works'] ?? null ) ) {
				$works = $existing['works'];
				$this->output( 'resuming with ' . count( $works ) . " known works\n" );
			}
		}
		$pending = array_values( array_filter( $uuids, static fn ( $uuid ) => !isset( $works[$uuid] ) ) );
		if ( $limit > 0 ) {
			$pending = array_slice( $pending, 0, $limit );
		}
		$total = count( $pending );
		$done = 0;
		foreach ( array_chunk( $pending, $batchSize ) as $batch ) {
			$found = $this->fetchBatch( $batch );
			foreach ( $found as $uuid => $meta ) {
				$works[$uuid] = $meta;
			}
			$done += count( $batch );
			$this->write( $outPath, $works, $zipPath );
			$this->output( "  $done/$total works resolved (" . count( $works ) . " total)\n" );
			sleep( 1 );
		}
		$this->write( $outPath, $works, $zipPath );
		$this->output( 'matched works: ' . count( $works ) . "\n" );
	}

	/**
	 * @return string[]
	 */
	private function workUuids( ZipArchive $zip ): array {
		$uuids = [];
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( is_string( $name ) && preg_match( '#^([0-9a-f-]{36})/fmx4/#', $name, $matches ) === 1 ) {
				$uuids[$matches[1]] = true;
			}
		}
		return array_keys( $uuids );
	}

	/**
	 * @param string[] $batch
	 * @return array<string,array{celex:string,eli:?string,in_force:bool}>
	 */
	private function fetchBatch( array $batch ): array {
		$values = implode( ' ', array_map(
			static fn ( $uuid ) => '<http://publications.europa.eu/resource/cellar/' . $uuid . '>',
			$batch
		) );
		$query = "PREFIX cdm: <http://publications.europa.eu/ontology/cdm#>\n"
			. "SELECT ?work ?celex ?eli ?inforce WHERE {\n"
			. "  VALUES ?work { $values }\n"
			. "  ?work cdm:resource_legal_id_celex ?celex .\n"
			. "  OPTIONAL { ?work cdm:resource_legal_eli ?eli }\n"
			. "  OPTIONAL { ?work cdm:resource_legal_in-force ?inforce }\n"
			. '}';
		$url = self::ENDPOINT . '?' . http_build_query( [ 'query' => $query ] );
		$context = stream_context_create( [ 'http' => [
			'timeout' => 90,
			'header' => "Accept: application/sparql-results+json\r\nUser-Agent: ronzz-wikibase-law-corpus/1.0\r\n",
		] ] );
		for ( $attempt = 1; $attempt <= 5; $attempt++ ) {
			$body = @file_get_contents( $url, false, $context );
			if ( is_string( $body ) && $body !== '' ) {
				$json = json_decode( $body, true );
				if ( is_array( $json['results']['bindings'] ?? null ) ) {
					return $this->parseBindings( $json['results']['bindings'] );
				}
			}
			$this->output( "  request failed (attempt $attempt), retrying\n" );
			sleep( 2 ** $attempt );
		}
		return [];
	}

	/**
	 * @param array<int,array<string,array<string,string>>> $bindings
	 * @return array<string,array{celex:string,eli:?string,in_force:bool}>
	 */
	private function parseBindings( array $bindings ): array {
		$out = [];
		foreach ( $bindings as $binding ) {
			$work = (string)( $binding['work']['value'] ?? '' );
			$celex = trim( (string)( $binding['celex']['value'] ?? '' ) );
			if ( $work === '' || $celex === '' ) {
				continue;
			}
			$uuid = basename( parse_url( $work, PHP_URL_PATH ) ?? '' );
			if ( $uuid === '' ) {
				continue;
			}
			$inForce = (string)( $binding['inforce']['value'] ?? '1' );
			$out[$uuid] = [
				'celex' => $celex,
				'eli' => trim( (string)( $binding['eli']['value'] ?? '' ) ) ?: null,
				'in_force' => !in_array( $inForce, [ '0', 'false', '' ], true ),
			];
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $works
	 */
	private function write( string $path, array $works, string $zipPath ): void {
		$directory = dirname( $path );
		if ( !is_dir( $directory ) ) {
			mkdir( $directory, 0775, true );
		}
		$tmp = $path . '.tmp';
		file_put_contents( $tmp, json_encode( [
			'generated_at' => gmdate( 'c' ),
			'zip' => basename( $zipPath ),
			'works' => $works,
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		rename( $tmp, $path );
	}
}

$maintClass = FetchEurlexMetadata::class;
require_once RUN_MAINTENANCE_IF_MAIN;
