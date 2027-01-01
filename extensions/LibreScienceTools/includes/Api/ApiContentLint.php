<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

use LibreScienceTools\Lint\ContentLintService;
use MediaWiki\Api\ApiBase;
use MediaWiki\Content\TextContent;
use MediaWiki\Language\RawMessage;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

/**
 * api.php?action=wbcontentlint — the content lint for a page, a revision or
 * a wikitext draft.
 *
 * Parameters (exactly one):
 *  - page=Title        the current revision of a page (read right enforced)
 *  - revid=123         a specific revision
 *  - text=…            arbitrary wikitext (e.g. an unsaved draft)
 * Optional:
 *  - raw=1             include the problems of an opted-out page
 *                      ([[Category:noLint]] suppresses them by default)
 *
 * Returns { wbcontentlint: { title?, revid?, clean, optedOut, rulesSkipped,
 * problems: [ { rule, severity, line, column, excerpt, highlightStart,
 * highlightLength, message, hint } ] } } — every problem names its line and
 * character column, the surrounding source excerpt, and the offending
 * token's character span inside that excerpt.
 *
 * @license GPL-2.0-or-later
 */
class ApiContentLint extends ApiBase {

	public function execute() {
		$params = $this->extractRequestParams();
		$provided = array_values( array_filter(
			[ 'page', 'revid', 'text' ],
			static fn ( string $key ): bool => $params[$key] !== null
		) );
		if ( count( $provided ) !== 1 ) {
			$this->dieWithError(
				new RawMessage( wfMessage( 'libresciencetools-contentlint-error-oneof' )->text() ),
				'wbcontentlint-oneof'
			);
		}

		$services = MediaWikiServices::getInstance();
		$title = null;
		$revid = null;
		$text = null;

		if ( $params['text'] !== null ) {
			$text = (string)$params['text'];
		} elseif ( $params['revid'] !== null ) {
			$revision = $services->getRevisionLookup()->getRevisionById( (int)$params['revid'] );
			if ( $revision === null ) {
				$this->dieWithError(
					new RawMessage( wfMessage( 'libresciencetools-contentlint-error-nosuchrev' )->text() ),
					'wbcontentlint-nosuchrev'
				);
			}
			$title = Title::newFromPageIdentity( $revision->getPage() );
			if ( $title === null
				|| !$services->getPermissionManager()->userCan( 'read', $this->getAuthority(), $title )
			) {
				$this->dieWithError( 'apierror-permissiondenied-generic', 'permissiondenied' );
			}
			$content = $revision->getContent(
				SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $this->getAuthority()
			);
			if ( !$content instanceof TextContent ) {
				$this->dieWithError(
					new RawMessage( wfMessage( 'libresciencetools-contentlint-error-notwikitext' )->text() ),
					'wbcontentlint-notwikitext'
				);
			}
			$text = $content->getText();
			$revid = $revision->getId();
		} else {
			$title = Title::newFromText( (string)$params['page'] );
			if ( $title === null ) {
				$this->dieWithError( [ 'apierror-badtitle' ], 'badtitle' );
			}
			if ( !$services->getPermissionManager()->userCan( 'read', $this->getAuthority(), $title ) ) {
				$this->dieWithError( 'apierror-permissiondenied-generic', 'permissiondenied' );
			}
			if ( !$title->isKnown() ) {
				$this->dieWithError(
					new RawMessage( wfMessage( 'libresciencetools-contentlint-error-missingtitle' )->text() ),
					'wbcontentlint-missingtitle'
				);
			}
			$page = $services->getWikiPageFactory()->newFromTitle( $title );
			$content = $page->getContent( RevisionRecord::FOR_PUBLIC, $this->getAuthority() );
			if ( !$content instanceof TextContent ) {
				$this->dieWithError(
					new RawMessage( wfMessage( 'libresciencetools-contentlint-error-notwikitext' )->text() ),
					'wbcontentlint-notwikitext'
				);
			}
			$text = $content->getText();
			$revid = $title->getLatestRevID();
		}

		$report = ContentLintService::lintText( $text );
		$optedOut = $report['optedOut'];
		$problems = $report['problems'];
		if ( $optedOut && !$params['raw'] ) {
			$problems = [];
		}
		$language = $this->getContext()->getLanguage();
		$payload = [
			'clean' => $problems === [],
			'optedOut' => $optedOut,
			'rulesSkipped' => array_values( $report['rulesSkipped'] ),
			'problems' => array_map(
				static fn ( array $problem ): array =>
					ContentLintService::publicProblem( $problem, $language ),
				$problems
			),
		];
		if ( $title !== null ) {
			$payload['title'] = $title->getPrefixedText();
		}
		if ( $revid !== null ) {
			$payload['revid'] = $revid;
		}
		$this->getResult()->addValue( null, 'wbcontentlint', $payload );
	}

	public function getAllowedParams() {
		return [
			'page' => [ self::PARAM_TYPE => 'string' ],
			'revid' => [ self::PARAM_TYPE => 'integer' ],
			'text' => [ self::PARAM_TYPE => 'string' ],
			'raw' => [ self::PARAM_TYPE => 'boolean', self::PARAM_DFLT => false ],
		];
	}

	public function needsToken() {
		return false;
	}

	public function isReadMode() {
		return true;
	}

	public function isWriteMode() {
		return false;
	}

	protected function getExamplesMessages() {
		return [
			'action=wbcontentlint&page=Template:Style%20layer' => 'apihelp-wbcontentlint-example-page',
			'action=wbcontentlint&text=%3Cdiv%20style=%22background:%23f8f9fa%22%3Ex%3C/div%3E' =>
				'apihelp-wbcontentlint-example-text',
		];
	}
}
