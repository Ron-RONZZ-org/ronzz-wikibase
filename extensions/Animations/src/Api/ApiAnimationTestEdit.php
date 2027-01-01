<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Content\TextContent;
use MediaWiki\Extension\Animations\Spec\AnimationTestManifest;
use MediaWiki\Language\RawMessage;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * action=animationtestedit — read and surgically edit the name-keyed
 * `Animation:<Title>/test` manifest subpage.
 *
 * Operations: get, replace, append, insert (before/after name),
 * replace-case, set-viewport, remove (names or all=1 deletes the subpage).
 *
 * @license GPL-2.0-or-later
 */
class ApiAnimationTestEdit extends ApiBase {

	public function execute() {
		$params = $this->extractRequestParams();
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$page = Title::newFromText( (string)$params['page'] );
		if ( $page === null || $page->getNamespace() !== $namespace ) {
			$page = Title::newFromText( (string)$params['page'], $namespace );
		}
		if ( $page === null || $page->getNamespace() !== $namespace || !$page->exists() ) {
			$this->dieWithError( new RawMessage( 'page must name an existing Animation: page.' ), 'notfound' );
		}
		$testTitle = Title::newFromText( $page->getPrefixedText() . '/test' );
		if ( $testTitle === null ) {
			$this->dieWithError( new RawMessage( 'could not build the test subpage title.' ), 'invalid_page' );
		}
		$wikiPage = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $testTitle );
		$revision = $wikiPage->getRevisionRecord();
		$currentRev = $revision?->getId() ?? 0;
		$content = $wikiPage->getContent();
		$source = $content instanceof TextContent ? $content->getText() : '';
		$exists = $testTitle->exists();
		$manifest = [ 'version' => 1, 'cases' => [] ];
		if ( $exists ) {
			$decoded = json_decode( $source, true );
			if ( !is_array( $decoded ) ) {
				if ( $params['operation'] === 'get' ) {
					$this->getResult()->addValue( null, 'animationtestedit', [
						'exists' => true, 'testRev' => $currentRev, 'error' => 'stored manifest is not valid JSON', 'source' => $source,
					] );
					return;
				}
				$this->dieWithError( new RawMessage( 'the stored test manifest is not valid JSON; repair it with replace.' ), 'invalid_manifest' );
			}
			$manifest = $decoded;
		}
		$operation = (string)$params['operation'];
		if ( $operation === 'get' ) {
			$this->getResult()->addValue( null, 'animationtestedit', [
				'exists' => $exists,
				'testRev' => $currentRev,
				'manifest' => $exists ? $manifest : null,
				'source' => $exists ? $source : '',
			] );
			return;
		}

		$this->checkUserRightsAny( 'edit' );
		if ( !$this->getAuthority()->probablyCan( 'edit', $testTitle ) ) {
			$this->dieWithError( 'permissiondenied', 'permissiondenied' );
		}
		$latestId = (int)$params['latestId'];
		if ( $latestId > 0 && $latestId !== $currentRev ) {
			$this->dieWithError( [
				'apierror-animations-test-conflict', (string)$latestId, (string)$currentRev,
			], 'edit_conflict' );
		}
		$user = $this->getUser();
		$summary = (string)( $params['summary'] ?? '' ) ?: 'Update animation test manifest';

		if ( $operation === 'remove' && ( $params['all'] || trim( (string)$params['names'] ) === '' ) ) {
			if ( $exists ) {
				$deletePage = MediaWikiServices::getInstance()->getDeletePageFactory()
					->newDeletePage( $wikiPage, $user );
				$status = $deletePage->deleteUnsafe( 'Remove animation test manifest' );
				if ( !$status->isGood() ) {
					$this->dieWithError( new RawMessage( 'could not delete the test subpage: '
						. $status->getMessage()->plain() ), 'delete_failed' );
				}
			}
			$this->getResult()->addValue( null, 'animationtestedit', [ 'deleted' => true, 'exists' => false ] );
			return;
		}

		if ( !isset( $manifest['cases'] ) || !is_array( $manifest['cases'] ) ) {
			$manifest['cases'] = [];
		}
		$manifest['version'] = 1;
		$cases = $params['cases'] !== '' ? json_decode( (string)$params['cases'], true ) : null;
		$case = $params['case'] !== '' ? json_decode( (string)$params['case'], true ) : null;
		$viewport = $params['viewport'] !== '' ? json_decode( (string)$params['viewport'], true ) : null;
		if ( $params['cases'] !== '' && !is_array( $cases ) ) {
			$this->dieWithError( new RawMessage( 'cases must be a JSON array.' ), 'invalid_cases' );
		}
		if ( $params['case'] !== '' && !is_array( $case ) ) {
			$this->dieWithError( new RawMessage( 'case must be a JSON object.' ), 'invalid_case' );
		}
		switch ( $operation ) {
			case 'replace':
				$manifest['cases'] = $cases ?? [];
				break;
			case 'append':
				foreach ( $cases ?? [] as $c ) {
					$manifest['cases'][] = $c;
				}
				break;
			case 'insert':
				if ( !is_array( $case ) ) {
					$this->dieWithError( new RawMessage( 'case is required for insert.' ), 'invalid_case' );
				}
				$anchor = (string)( $params['before'] !== '' ? $params['before'] : $params['after'] );
				$idx = null;
				foreach ( array_values( $manifest['cases'] ) as $i => $c ) {
					if ( ( $c['name'] ?? null ) === $anchor ) {
						$idx = $i;
						break;
					}
				}
				if ( $idx === null ) {
					$this->dieWithError( new RawMessage( "no case named \"{$anchor}\" to insert next to." ), 'not_found' );
				}
				array_splice( $manifest['cases'], $params['before'] !== '' ? $idx : $idx + 1, 0, [ $case ] );
				break;
			case 'replace-case':
				if ( !is_array( $case ) || $params['name'] === '' ) {
					$this->dieWithError( new RawMessage( 'name and case are required for replace-case.' ), 'invalid_case' );
				}
				$found = false;
				foreach ( $manifest['cases'] as $i => $c ) {
					if ( ( $c['name'] ?? null ) === $params['name'] ) {
						$manifest['cases'][$i] = $case;
						$found = true;
						break;
					}
				}
				if ( !$found ) {
					$this->dieWithError( new RawMessage( 'no case named "' . $params['name'] . '".' ), 'not_found' );
				}
				break;
			case 'set-viewport':
				if ( !is_array( $viewport ) || count( $viewport ) !== 2 ) {
					$this->dieWithError( new RawMessage( 'viewport must be a JSON [width, height] array.' ), 'invalid_viewport' );
				}
				$manifest['viewport'] = $viewport;
				break;
			case 'remove':
				$names = array_filter( array_map( 'trim', explode( ',', (string)$params['names'] ) ) );
				$manifest['cases'] = array_values( array_filter(
					$manifest['cases'],
					static fn ( $c ): bool => !in_array( $c['name'] ?? '', $names, true )
				) );
				break;
			default:
				$this->dieWithError( new RawMessage( 'unknown operation: ' . $operation ), 'invalid_operation' );
		}
		$manifest['cases'] = array_values( $manifest['cases'] );
		$error = AnimationTestManifest::validate( $manifest );
		if ( $error !== null ) {
			$this->dieWithError( new RawMessage( $error ), 'invalid_manifest' );
		}
		$json = json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		$status = $wikiPage->doUserEditContent(
			new TextContent( $json ),
			$user,
			$summary,
			$exists ? EDIT_UPDATE : EDIT_NEW
		);
		if ( !$status->isOK() ) {
			$this->dieWithError( new RawMessage( 'could not save the test subpage: '
				. $status->getMessage()->plain() ), 'save_failed' );
		}
		$this->getResult()->addValue( null, 'animationtestedit', [
			'exists' => true,
			'testRev' => $wikiPage->getRevisionRecord()?->getId(),
			'manifest' => $manifest,
			'cases' => array_map( static fn ( $c ) => $c['name'] ?? '', $manifest['cases'] ),
		] );
	}

	public function getAllowedParams() {
		return [
			'page' => [ self::PARAM_TYPE => 'string', self::PARAM_REQUIRED => true ],
			'operation' => [
				self::PARAM_TYPE => [ 'get', 'replace', 'append', 'insert', 'replace-case', 'set-viewport', 'remove' ],
				self::PARAM_DFLT => 'get',
			],
			'cases' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'case' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'name' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'before' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'after' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'viewport' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'names' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'all' => [ self::PARAM_TYPE => 'boolean', self::PARAM_DFLT => false ],
			'latestId' => [ self::PARAM_TYPE => 'integer', self::PARAM_DFLT => 0 ],
			'summary' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
		];
	}

	public function needsToken() {
		return $this->getRequest()->getVal( 'operation', 'get' ) === 'get' ? false : 'csrf';
	}

	public function mustBePosted() {
		return $this->getRequest()->getVal( 'operation', 'get' ) !== 'get';
	}

}
