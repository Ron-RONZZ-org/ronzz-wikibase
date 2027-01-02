<?php

declare( strict_types = 1 );

namespace Tests\Unit;

use LibreScienceTools\Spec\DatasetSchema;
use LibreScienceTools\Store\DatasetManifestValidator;
use PHPUnit\Framework\TestCase;

/**
 * The cross-language conformance corpus of the curated-dataset manifest
 * contract (contract/dataset-conformance.json).
 *
 * Each case patches the golden example and declares the expected outcome of
 * every implementation layer: the manifest JSON Schema (checked by the
 * consumers with Ajv2020 / jsonschema), the wiki-side DatasetManifestValidator
 * (dry run and apply mode, checked here) and the mediawiki-mcp-server client
 * pre-check. Keeping one corpus in the repo that every consumer runs is what
 * stops the PHP validator, the JSON Schema and the TypeScript client from
 * drifting apart silently.
 *
 * @license GPL-2.0-or-later
 */
class DatasetConformanceTest extends TestCase {

	private const CONTRACT = __DIR__ . '/../../extensions/LibreScienceTools/contract';

	/**
	 * @return array<string,mixed>
	 */
	private function corpus(): array {
		$path = self::CONTRACT . '/dataset-conformance.json';
		$this->assertFileExists( $path );
		$data = json_decode( (string)file_get_contents( $path ), true );
		$this->assertIsArray( $data, 'dataset-conformance.json is not valid JSON' );
		return $data;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function baseExample(): array {
		$path = self::CONTRACT . '/dataset-manifest.example.json';
		$data = json_decode( (string)file_get_contents( $path ), true );
		$this->assertIsArray( $data );
		return $data;
	}

	public function testCorpusStructure(): void {
		$corpus = $this->corpus();
		$this->assertSame( 1, $corpus['corpus_version'] );
		$this->assertSame( DatasetSchema::VERSION, $corpus['manifest_version'] );
		$this->assertSame( 'dataset-manifest.example.json', $corpus['base'] );
		$this->assertIsArray( $corpus['cases'] );
		$this->assertNotEmpty( $corpus['cases'], 'the conformance corpus has no cases' );
		$names = [];
		foreach ( $corpus['cases'] as $case ) {
			$this->assertIsString( $case['name'] ?? null );
			$this->assertNotContains( $case['name'], $names, "duplicate conformance case name: {$case['name']}" );
			$names[] = $case['name'];
			$this->assertContains( $case['schema'], [ 'valid', 'invalid' ], $case['name'] );
			$this->assertContains( $case['wiki_validate'], [ 'ok', 'errors' ], $case['name'] );
			$this->assertContains( $case['wiki_apply'], [ 'ok', 'errors' ], $case['name'] );
			$this->assertContains( $case['client_apply'], [ 'ok', 'errors' ], $case['name'] );
			$this->assertIsArray( $case['wiki_errors'], $case['name'] );
			$this->assertIsArray( $case['client_errors'], $case['name'] );
			foreach ( $case['patch'] ?? [] as $operation ) {
				$this->assertContains( $operation['op'], [ 'add', 'remove', 'replace' ],
					"unsupported patch op in case {$case['name']}" );
			}
			// The client can only reject on schema failure or a missing apply-required path.
			if ( $case['client_apply'] === 'errors' ) {
				$this->assertTrue(
					$case['schema'] === 'invalid' || $case['wiki_apply'] === 'errors',
					"case {$case['name']}: client_apply errors must be explained by schema invalid or wiki_apply errors"
				);
			}
		}
	}

	public function testEveryCaseMatchesTheDeclaredOutcomes(): void {
		$corpus = $this->corpus();
		$base = $this->baseExample();
		$validator = new DatasetManifestValidator();
		foreach ( $corpus['cases'] as $case ) {
			$name = (string)$case['name'];
			$manifest = self::applyPatch( $base, $case['patch'] ?? [] );

			$dry = $validator->validate( $manifest, false );
			$apply = $validator->validate( $manifest, true );

			$this->assertSame( $case['wiki_validate'], $dry['status'],
				"$name: dry-run status (" . json_encode( $dry['checks'] ) . ')' );
			$this->assertSame( $case['wiki_apply'], $apply['status'],
				"$name: apply status (" . json_encode( $apply['checks'] ) . ')' );

			// The authoritative validator must be at least as strict as the JSON Schema.
			if ( $case['schema'] === 'invalid' ) {
				$this->assertSame( 'errors', $dry['status'], "$name: schema-invalid but dry run passed" );
			}

			$report = $case['wiki_validate'] === 'errors' ? $dry : $apply;
			foreach ( $case['wiki_errors'] as $token ) {
				$this->assertTrue( self::reportContains( $report, $token ),
					"$name: no validator check mentions \"$token\" (" . json_encode( $report['checks'] ) . ')' );
			}
		}
	}

	/**
	 * Applies the RFC 6902 add/remove/replace subset used by the corpus.
	 *
	 * @param array<string,mixed> $document
	 * @param array<int,array<string,mixed>> $operations
	 * @return array<string,mixed>
	 */
	private static function applyPatch( array $document, array $operations ): array {
		foreach ( $operations as $operation ) {
			$path = (string)$operation['path'];
			if ( $path === '' || $path[0] !== '/' ) {
				throw new \RuntimeException( "invalid JSON pointer: $path" );
			}
			$segments = array_map(
				static fn ( string $segment ): string => str_replace( [ '~1', '~0' ], [ '/', '~' ], $segment ),
				explode( '/', substr( $path, 1 ) )
			);
			self::applyAt( $document, $segments, (string)$operation['op'], $operation['value'] ?? null );
		}
		return $document;
	}

	/**
	 * @param mixed $node
	 * @param array<int,string> $segments
	 * @param mixed $value
	 */
	private static function applyAt( &$node, array $segments, string $op, $value ): void {
		$segment = array_shift( $segments );
		if ( !is_array( $node ) ) {
			throw new \RuntimeException( "patch path traverses a non-container at $segment" );
		}
		if ( array_is_list( $node ) && $segment !== '-' ) {
			if ( !ctype_digit( $segment ) || !array_key_exists( (int)$segment, $node ) ) {
				throw new \RuntimeException( "patch index out of range: $segment" );
			}
			$index = (int)$segment;
			if ( $segments !== [] ) {
				self::applyAt( $node[$index], $segments, $op, $value );
				return;
			}
			if ( $op === 'remove' ) {
				array_splice( $node, $index, 1 );
			} elseif ( $op === 'add' ) {
				array_splice( $node, $index, 0, [ $value ] );
			} elseif ( $op === 'replace' ) {
				$node[$index] = $value;
			} else {
				throw new \RuntimeException( "unsupported patch op: $op" );
			}
			return;
		}
		if ( $segment === '-' && $segments === [] && $op === 'add' ) {
			$node[] = $value;
			return;
		}
		// object member (or an empty array-as-object, which array_is_list treats as a list)
		if ( $segments !== [] ) {
			if ( !array_key_exists( $segment, $node ) ) {
				throw new \RuntimeException( "patch path does not exist: $segment" );
			}
			self::applyAt( $node[$segment], $segments, $op, $value );
			return;
		}
		if ( $op === 'remove' ) {
			unset( $node[$segment] );
		} elseif ( $op === 'add' || $op === 'replace' ) {
			$node[$segment] = $value;
		} else {
			throw new \RuntimeException( "unsupported patch op: $op" );
		}
	}

	/**
	 * @param array<string,mixed> $report
	 */
	private static function reportContains( array $report, string $token ): bool {
		foreach ( $report['checks'] as $check ) {
			if ( str_contains( (string)$check['path'], $token )
				|| str_contains( (string)$check['message'], $token )
				|| str_contains( (string)$check['code'], $token ) ) {
				return true;
			}
		}
		return false;
	}
}
