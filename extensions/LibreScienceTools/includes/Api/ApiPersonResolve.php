<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

use LibreScienceTools\Flow\AuthorResolver;
use LibreScienceTools\Spec\AuthorNameList;
use MediaWiki\Api\ApiBase;

/**
 * api.php?action=personresolve — batch local resolution of a pasted person
 * name string for the AddSource person panels (authors, editors) and the
 * MCP person-resolution tool (`source-resolve-person`).
 *
 * The module parses the names (AuthorNameList) and resolves each against
 * Person-class items (AuthorResolver). It is READ-ONLY and never accepts a
 * match: every candidate is returned for explicit confirmation, including
 * an exact label match (common names such as "John Smith" are ambiguous).
 * The resolution is field-agnostic — authors and editors resolve the same
 * way.
 *
 * It also returns `collectives` — group-of-humans items whose labels are
 * themselves person-name lists (the legacy "author list stored as a
 * collective" pattern) — so the client can offer to split them into
 * individual Persons.
 *
 * `action=authorresolve` stays accepted as a legacy alias (ApiAuthorResolve),
 * returning the same result under its old key.
 *
 * @license GPL-2.0-or-later
 */
class ApiPersonResolve extends ApiBase {

	private AuthorResolver $resolver;

	public function __construct( $mainModule, $moduleName, AuthorResolver $resolver ) {
		parent::__construct( $mainModule, $moduleName );
		$this->resolver = $resolver;
	}

	public function execute() {
		$params = $this->extractRequestParams();
		$input = trim( (string)$params['names'] );
		$parsed = AuthorNameList::parse( $input, (string)$params['nameFormat'] );
		$result = $this->resolver->resolveNames(
			$input,
			$parsed['names'],
			(string)$params['language'],
			(int)$params['limit']
		);
		$result['warnings'] = $parsed['warnings'];
		$result['input'] = $input;
		$this->getResult()->addValue( null, $this->resultKey(), $result );
	}

	/** The result key: `personresolve` (the legacy alias overrides it). */
	protected function resultKey(): string {
		return 'personresolve';
	}

	public function getAllowedParams() {
		return [
			'names' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => true,
				self::PARAM_MAX_BYTES => 2000,
			],
			'nameFormat' => [
				self::PARAM_TYPE => [
					AuthorNameList::FORMAT_AUTO,
					AuthorNameList::FORMAT_COMMA,
					AuthorNameList::FORMAT_SEMICOLON,
					AuthorNameList::FORMAT_SINGLE,
				],
				self::PARAM_DFLT => AuthorNameList::FORMAT_AUTO,
			],
			'language' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_DFLT => 'en',
				self::PARAM_MAX_BYTES => 20,
			],
			'limit' => [
				self::PARAM_TYPE => 'limit',
				self::PARAM_DFLT => 8,
				self::PARAM_MIN => 1,
				self::PARAM_MAX => 25,
				self::PARAM_MAX2 => 25,
			],
		];
	}

	public function isWriteMode() {
		return false;
	}

	public function mustBePosted() {
		return false;
	}

	public function getHelpUrls() {
		return [ 'https://librescience.org/wiki/Help:Contributing/import' ];
	}
}
