<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Api;

use EmbeddableContent\EmbeddableContentConfig;
use MediaWiki\Extension\Animations\Flow\AnimationFieldMap;
use MediaWiki\Extension\Animations\Flow\AnimationFlowService;
use MediaWiki\Extension\Animations\Flow\AnimationItemWriter;
use MediaWiki\Extension\Animations\Spec\AnimationContent;
use MediaWiki\Api\ApiBase;
use MediaWiki\Content\TextContent;
use MediaWiki\Language\RawMessage;
use MediaWiki\Title\Title;

/**
 * api.php?action=addanimation — create or update an Animation: page and its
 * semantic item in one call (the machine-client counterpart of the
 * Special:UpdateAnimationInfo form and the MCP animation tools).
 *
 * Create (default): the page must NOT exist; `page` + `content` are
 * required. The content may be a complete HTML document or an SVG (wrapped
 * into the minimal HTML shell the Animations extension serves).
 *
 * Update (`update=1`): the page must exist; `content` is optional (replace
 * the page text) and the provided facts replace the managed statements;
 * `clear` removes a fact whose new value is blank.
 *
 * @license GPL-2.0-or-later
 */
class ApiAddAnimation extends ApiBase {

	private AnimationFlowService $flow;

	private AnimationItemWriter $writer;

	private EmbeddableContentConfig $config;

	public function __construct(
		$mainModule,
		string $moduleName,
		AnimationFlowService $flow,
		AnimationItemWriter $writer,
		EmbeddableContentConfig $config
	) {
		parent::__construct( $mainModule, $moduleName );
		$this->flow = $flow;
		$this->writer = $writer;
		$this->config = $config;
	}

	public function execute() {
		$this->checkUserRightsAny( 'edit' );
		$params = $this->extractRequestParams();
		$creating = empty( $params['update'] );

		$title = $this->resolveTitle( (string)$params['page'] );
		if ( $title === null ) {
			$this->dieWithError(
				new RawMessage( 'page must name an Animation: page.' ),
				'invalid_page'
			);
		}
		if ( $creating && $title->exists() ) {
			$this->dieWithError(
				new RawMessage( "Animation page \"{$title->getPrefixedText()}\" already exists; use update=1." ),
				'page_exists'
			);
		}
		if ( !$creating && !$title->exists() ) {
			$this->dieWithError(
				new RawMessage( "Animation page \"{$title->getPrefixedText()}\" does not exist." ),
				'not_found'
			);
		}
		if ( !$this->getAuthority()->probablyCan( 'edit', $title ) ) {
			$this->dieWithError( 'permissiondenied', 'permissiondenied' );
		}

		$record = [ 'page' => $title->getPrefixedText() ];
		foreach ( AnimationFieldMap::ALL_FIELDS as $field ) {
			if ( $field === 'page' || $field === 'content' ) {
				continue;
			}
			$value = $params[$field] ?? null;
			if ( $value !== null && $value !== '' ) {
				$record[$field] = $value;
			}
		}
		$content = trim( (string)( $params['content'] ?? '' ) );
		if ( $content !== '' ) {
			$normalized = AnimationContent::normalize(
				$content,
				$title->getSubpageText(),
				(string)( $record['description'] ?? '' ),
				null
			);
			if ( $normalized === null ) {
				$this->dieWithError(
					new RawMessage( 'content is neither a complete HTML document nor an SVG.' ),
					'invalid_content'
				);
			}
			$record['content'] = $normalized;
		}

		$clearFields = $this->parseClear( (string)( $params['clear'] ?? '' ) );
		$error = $this->flow->validate( $record, $creating, $clearFields );
		if ( $error !== null ) {
			$this->dieWithError( new RawMessage( $error ), 'invalid_input' );
		}

		$user = $this->getUser();
		$summary = $params['summary'] ?? ( $creating ? 'Create animation' : 'Update animation' );

		if ( $creating ) {
			$itemId = $this->writer->createOrReuse( $title, $record, $summary, $user );
		} else {
			$itemId = $this->writer->itemIdForTitle( $title );
		}
		if ( $itemId !== null && !$creating ) {
			$this->writer->updateFacts( $itemId, $record, $summary, $user, $clearFields );
		}

		// Page content is written last so the item (and its sitelink) exists
		// before the page save; the PageSaveComplete auto-create then sees
		// the sitelink and skips. The item writer is idempotent either way.
		$pageRevisionId = null;
		if ( isset( $record['content'] ) ) {
			$wikiPage = \MediaWiki\MediaWikiServices::getInstance()
				->getWikiPageFactory()->newFromTitle( $title );
			$status = $wikiPage->doUserEditContent(
				new TextContent( $record['content'] ),
				$user,
				$summary,
				$creating ? EDIT_NEW : EDIT_UPDATE
			);
			if ( !$status->isOK() ) {
				$this->dieWithError(
					new RawMessage( 'Could not save the Animation page: '
						. $status->getMessage()->plain() ),
					'page_save_failed'
				);
			}
			$pageRevisionId = $wikiPage->getRevisionRecord()?->getId();
		}

		$item = $itemId !== null ? $this->writer->loadItem( $itemId ) : null;
		$this->getResult()->addValue( null, 'content', [
			'entityId' => $itemId,
			'pageTitle' => $title->getPrefixedText(),
			'pageRevisionId' => $pageRevisionId,
			'missingAuthorship' => $item === null || $this->writer->missingAuthorship( $item ) ? '1' : '',
			'created' => $creating ? '1' : '',
			'updated' => $creating ? '' : '1',
		] );
	}

	public function getAllowedParams() {
		$params = [
			'page' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => true,
				self::PARAM_MAX_BYTES => 255,
			],
			'content' => [
				self::PARAM_TYPE => 'text',
				self::PARAM_REQUIRED => false,
			],
			'clear' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => false,
				self::PARAM_DFLT => '',
			],
			'update' => [
				self::PARAM_TYPE => 'boolean',
				self::PARAM_REQUIRED => false,
				self::PARAM_DFLT => false,
			],
			'summary' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => false,
				self::PARAM_MAX_BYTES => 255,
			],
		];
		foreach ( AnimationFieldMap::ALL_FIELDS as $field ) {
			if ( $field === 'page' || $field === 'content' ) {
				continue;
			}
			$params[$field] = [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => false,
				self::PARAM_MAX_BYTES => $field === 'description' ? 2000 : 500,
			];
		}
		return $params;
	}

	public function mustBePosted() {
		return true;
	}

	public function isWriteMode() {
		return true;
	}

	private function resolveTitle( string $page ): ?Title {
		$page = trim( $page );
		if ( $page === '' ) {
			return null;
		}
		$namespace = defined( 'NS_ANIMATION' ) ? (int)NS_ANIMATION : 2020;
		$title = Title::newFromText( $page );
		if ( $title !== null && $title->getNamespace() === $namespace ) {
			return $title;
		}
		$title = Title::newFromText( $page, $namespace );
		return $title !== null && $title->getNamespace() === $namespace ? $title : null;
	}

	/** @return string[] */
	private function parseClear( string $value ): array {
		$fields = [];
		foreach ( preg_split( '/[,;]/', $value ) ?: [] as $token ) {
			$token = trim( $token );
			if ( $token !== '' ) {
				$fields[] = $token;
			}
		}
		return array_values( array_unique( $fields ) );
	}

}
