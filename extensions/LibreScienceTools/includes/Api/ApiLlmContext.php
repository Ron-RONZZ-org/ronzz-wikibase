<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

use LibreScienceTools\LlmContext\LlmContextError;
use LibreScienceTools\LlmContext\LlmContextException;
use LibreScienceTools\LlmContext\LlmContextRange;
use LibreScienceTools\LlmContext\LlmContextRequest;
use LibreScienceTools\LlmContext\LlmContextService;
use MediaWiki\Api\ApiBase;
use MediaWiki\Language\RawMessage;

/**
 * api.php?action=llmcontext — the self-service LLM context of a wiki page or
 * a Source item, for agents connected through the MediaWiki MCP server.
 *
 * Serves the same text the "Copy LLM context" URLs serve — expanded page
 * wikitext (templates, `{{#content:}}`, recursively expanded `<ref>`
 * citations, File: media link) or a Source's canonical companion / access
 * file text with APA citation, page/section ranges and outline — under the
 * API session's own read rights. No access token is needed or minted: the
 * API request is already authenticated (bot password or OAuth), so gated
 * pages and internal-use files follow the session user's permissions.
 *
 * Parameters:
 *  - title          a wiki page (Source: pages resolve like their Copy URL)
 *  - item           a Source item id (Q…)
 *  - pagefrom/pageto    physical page range (Source texts)
 *  - sectionfrom/sectionto  section range (Source texts)
 *  - section        wikitext section number (page targets)
 *  - media          include the Source item's media manifest (item targets)
 *
 * Returns `llmcontext: { kind, title, text, contentType, url, citation?,
 * pageCount?, sectionCount?, media? }`; errors use `llmcontext-<reason>`
 * codes.
 *
 * @license GPL-2.0-or-later
 */
class ApiLlmContext extends ApiBase {

	/** @var LlmContextService */
	private $llmContext;

	public function __construct( $main, $moduleName, LlmContextService $llmContext ) {
		parent::__construct( $main, $moduleName );
		$this->llmContext = $llmContext;
	}

	public function execute() {
		$params = $this->extractRequestParams();
		$title = trim( (string)( $params['title'] ?? '' ) );
		$item = trim( (string)( $params['item'] ?? '' ) );
		if ( ( $title === '' ) === ( $item === '' ) ) {
			$this->fail( new LlmContextException(
				LlmContextError::INVALID_TARGET,
				[ 'reason' => 'title-or-item' ]
			) );
		}
		try {
			$range = LlmContextRange::fromParams(
				$params['pagefrom'] ?? null,
				$params['pageto'] ?? null,
				$params['sectionfrom'] ?? null,
				$params['sectionto'] ?? null
			);
			$pageSection = null;
			$sectionParam = trim( (string)( $params['section'] ?? '' ) );
			if ( $sectionParam !== '' ) {
				if ( preg_match( '/^\d+$/', $sectionParam ) !== 1 ) {
					throw new LlmContextException(
						LlmContextError::INVALID_RANGE,
						[ 'parameter' => 'section' ]
					);
				}
				$pageSection = (int)$sectionParam;
			}
			$request = $title !== ''
				? LlmContextRequest::forTitle(
					$title,
					$range,
					$pageSection,
					(bool)$params['media']
				)
				: LlmContextRequest::forItem( $item, $range, (bool)$params['media'] );
			$result = $this->llmContext->resolve(
				$request,
				$this->getUser(),
				$this->getLanguage()
			);
		} catch ( LlmContextException $e ) {
			$this->fail( $e );
		}
		$this->getResult()->addValue( null, 'llmcontext', $result->toApiPayload() );
	}

	/** Turn a typed LLM-context failure into an API error with its HTTP status. */
	private function fail( LlmContextException $e ): never {
		$context = $e->context;
		$reason = $e->reason;
		$message = $this->errorMessage( $e );
		$status = 400;
		switch ( $reason ) {
			case LlmContextError::LOGIN_REQUIRED:
			case LlmContextError::FORBIDDEN:
				$status = 403;
				break;
			case LlmContextError::NOT_FOUND:
			case LlmContextError::INVALID_ITEM:
			case LlmContextError::NO_COMPANION:
			case LlmContextError::MISSING_TEXT:
				$status = 404;
				break;
			case LlmContextError::INVALID_FILE:
				$status = (int)( $context['status'] ?? 404 );
				break;
			default:
				$status = 400;
		}
		$this->dieWithError(
			new RawMessage( $message ),
			'llmcontext-' . $reason,
			[ 'reason' => $reason ],
			$status
		);
	}

	private function errorMessage( LlmContextException $e ): string {
		$context = $e->context;
		$target = (string)( $context['target'] ?? $context['title'] ?? '' );
		switch ( $e->reason ) {
			case LlmContextError::INVALID_TARGET:
				if ( ( $context['reason'] ?? '' ) === 'bad-title' ) {
					return "Invalid page title \"$target\".";
				}
				return 'Provide exactly one of `title` or `item`.';
			case LlmContextError::NOT_FOUND:
				if ( isset( $context['section'] ) ) {
					return 'Page "' . (string)( $context['title'] ?? '' ) . '" has no section '
						. (int)$context['section'] . '.';
				}
				return 'Page "' . (string)( $context['title'] ?? '' ) . '" not found.';
			case LlmContextError::INVALID_ITEM:
				return 'Not a valid Source item: "' . $target . '".';
			case LlmContextError::NO_COMPANION:
				return 'Source item "' . $target . '" has no LLM-context text.';
			case LlmContextError::INVALID_FILE:
				return 'Not a valid access file: "' . $target . '".';
			case LlmContextError::MISSING_TEXT:
				return 'No extracted text is available for "' . $target . '".';
			case LlmContextError::LOGIN_REQUIRED:
				return 'Internal-use content requires a logged-in session.';
			case LlmContextError::FORBIDDEN:
				return 'You do not have permission to read this content.';
			case LlmContextError::BOTH_RANGES:
				return 'Use either a page range or a section range, not both.';
			case LlmContextError::INVALID_RANGE:
				return 'Range bounds must be positive integers.';
			case LlmContextError::PAGE_OUT_OF_RANGE:
				return 'Page is outside this document (1-'
					. (int)( $context['max'] ?? 0 ) . ').';
			case LlmContextError::SECTION_OUT_OF_RANGE:
				return 'Section is outside this document (1-'
					. (int)( $context['max'] ?? 0 ) . ').';
			case LlmContextError::PAGE_ORDER:
				return 'Page range end must be equal to or larger than the page range start.';
			case LlmContextError::SECTION_ORDER:
				return 'Section range end must be equal to or larger than the section range start.';
			case LlmContextError::RANGE_NOT_APPLICABLE:
				return 'Page and section ranges apply only to Source titles and Source items.';
			case LlmContextError::UNSUPPORTED:
				if ( ( $context['reason'] ?? '' ) === 'entity-page' ) {
					return 'Entity pages have no wikitext LLM context; fetch '
						. (string)( $context['entityDataUrl'] ?? 'Special:EntityData/<id>.json' )
						. ' or read the entity with wikibase-get-entity.';
				}
				return 'This page uses the content model "'
					. (string)( $context['model'] ?? 'unknown' )
					. '" and has no wikitext LLM context.';
			default:
				return 'LLM context request failed: ' . $e->reason;
		}
	}

	public function getAllowedParams() {
		return [
			'title' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 255,
			],
			'item' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 32,
			],
			'pagefrom' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 10,
			],
			'pageto' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 10,
			],
			'sectionfrom' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 10,
			],
			'sectionto' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 10,
			],
			'section' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_MAX_BYTES => 10,
			],
			'media' => [
				self::PARAM_TYPE => 'boolean',
				self::PARAM_DFLT => false,
			],
		];
	}

	public function isWriteMode() {
		return false;
	}

	public function mustBePosted() {
		return false;
	}

	public function needsToken() {
		return false;
	}

	public function getModuleDescription() {
		return 'Returns the LLM context of a wiki page or a Source item: expanded wikitext (templates and nested <ref> citations expanded) or the Source canonical text with citation, ranges and outline, under the session user\'s read rights.';
	}
}
