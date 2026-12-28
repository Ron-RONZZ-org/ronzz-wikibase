<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Api;

use EmbeddableContent\Search\TitleSuggestionSearch;
use MediaWiki\Api\ApiBase;

/**
 * api.php?action=titlesuggest&search=…&namespaces=0|2012&limit=… —
 * CONTAINS title suggestions for the search typeahead (Vector 2022 header
 * and the Portal home search box). Replaces core `action=opensearch` in the
 * custom search client so titles not starting with the typed text are
 * suggested too.
 *
 * @license GPL-2.0-or-later
 */
class ApiTitleSuggest extends ApiBase {

	private const MAX_LIMIT = 20;

	private TitleSuggestionSearch $search;

	public function __construct(
		$mainModule,
		string $moduleName,
		TitleSuggestionSearch $search
	) {
		parent::__construct( $mainModule, $moduleName );
		$this->search = $search;
	}

	public function execute() {
		$params = $this->extractRequestParams();
		$term = trim( (string)$params['search'] );
		if ( $term === '' ) {
			$this->getResult()->addValue( null, 'results', [] );
			return;
		}
		$limit = (int)min( $params['limit'], self::MAX_LIMIT );
		$namespaceIds = [];
		foreach ( explode( '|', (string)$params['namespaces'] ) as $id ) {
			$id = trim( $id );
			if ( $id !== '' && ctype_digit( $id ) ) {
				$namespaceIds[] = (int)$id;
			}
		}
		$results = $this->search->search(
			$term,
			$namespaceIds,
			$limit,
			$this->getUser()
		);
		$this->getResult()->addValue( null, 'searchinfo', [ 'search' => $term ] );
		$this->getResult()->addValue( null, 'results', $results );
		$this->getResult()->addIndexedTagName( [ 'results' ], 'result' );
	}

	public function getAllowedParams() {
		return [
			'search' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => true,
				self::PARAM_MAX_BYTES => 100,
			],
			'namespaces' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => false,
				self::PARAM_DFLT => '',
				self::PARAM_MAX_BYTES => 200,
			],
			'limit' => [
				self::PARAM_TYPE => 'limit',
				self::PARAM_DFLT => 10,
				self::PARAM_MIN => 1,
				self::PARAM_MAX => self::MAX_LIMIT,
				self::PARAM_MAX2 => self::MAX_LIMIT,
			],
		];
	}

	public function isWriteMode() {
		return false;
	}

	public function mustBePosted() {
		return false;
	}
}
