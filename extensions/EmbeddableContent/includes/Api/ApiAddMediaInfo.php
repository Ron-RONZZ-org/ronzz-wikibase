<?php

declare( strict_types = 1 );

namespace EmbeddableContent\Api;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Flow\MediaFieldMap;
use EmbeddableContent\Flow\MediaFlowService;
use EmbeddableContent\Flow\MediaItemWriter;
use EmbeddableContent\Media\MediaNamespace;
use EmbeddableContent\Media\MediaNamespaceRegistry;
use EmbeddableContent\Spec\AnimationContent;
use MediaWiki\Api\ApiBase;
use MediaWiki\Content\TextContent;
use MediaWiki\Language\RawMessage;
use MediaWiki\Title\Title;

/**
 * api.php?action=addmediainfo — create or update a media-namespace page and
 * its semantic item in one call (the generic counterpart of
 * action=addanimation, and the machine-client path for GeoGebra: and future
 * media namespaces).
 *
 * The `type` parameter selects the descriptor (animation/geogebra). Create:
 * `page` + `content` are required. Update: `content` is optional and the
 * provided facts replace the managed statements; `clear` removes a fact.
 *
 * @license GPL-2.0-or-later
 */
class ApiAddMediaInfo extends ApiBase {

	private MediaFlowService $flow;

	private MediaItemWriter $writer;

	private EmbeddableContentConfig $config;

	private MediaNamespaceRegistry $registry;

	public function __construct(
		$mainModule,
		string $moduleName,
		MediaFlowService $flow,
		MediaItemWriter $writer,
		EmbeddableContentConfig $config,
		MediaNamespaceRegistry $registry
	) {
		parent::__construct( $mainModule, $moduleName );
		$this->flow = $flow;
		$this->writer = $writer;
		$this->config = $config;
		$this->registry = $registry;
	}

	public function execute() {
		$this->checkUserRightsAny( 'edit' );
		$params = $this->extractRequestParams();
		$creating = empty( $params['update'] );
		$type = trim( (string)( $params['type'] ?? 'animation' ) );
		$namespace = $this->registry->forType( $type );
		if ( $namespace === null ) {
			$this->dieWithError(
				new RawMessage( "type must be one of: {$this->registry->types()}." ),
				'invalid_type'
			);
		}
		$label = $namespace->namespaceName();

		$title = $this->resolveTitle( (string)$params['page'], $namespace );
		if ( $title === null ) {
			$this->dieWithError(
				new RawMessage( "page must name a {$label}: page." ),
				'invalid_page'
			);
		}
		if ( $creating && $title->exists() ) {
			$this->dieWithError(
				new RawMessage( "{$label} page \"{$title->getPrefixedText()}\" already exists; use update=1." ),
				'page_exists'
			);
		}
		if ( !$creating && !$title->exists() ) {
			$this->dieWithError(
				new RawMessage( "{$label} page \"{$title->getPrefixedText()}\" does not exist." ),
				'not_found'
			);
		}
		if ( !$this->getAuthority()->probablyCan( 'edit', $title ) ) {
			$this->dieWithError( 'permissiondenied', 'permissiondenied' );
		}

		$record = [ 'page' => $title->getPrefixedText() ];
		foreach ( MediaFieldMap::ALL_FIELDS as $field ) {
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
			if ( $namespace->contentKind() === MediaNamespace::CONTENT_HTML ) {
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
			} else {
				$record['content'] = $content;
			}
		}

		$clearFields = $this->parseClear( (string)( $params['clear'] ?? '' ) );
		$error = $this->flow->validate( $record, $creating, $clearFields, $namespace );
		if ( $error !== null ) {
			$this->dieWithError( new RawMessage( $error ), 'invalid_input' );
		}

		$user = $this->getUser();
		$summary = $params['summary'] ?? ( $creating ? "Create {$type}" : "Update {$type}" );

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
					new RawMessage( "Could not save the {$label} page: "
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
			'type' => [
				self::PARAM_TYPE => 'string',
				self::PARAM_REQUIRED => false,
				self::PARAM_DFLT => 'animation',
				self::PARAM_MAX_BYTES => 32,
			],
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
		foreach ( MediaFieldMap::ALL_FIELDS as $field ) {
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

	private function resolveTitle( string $page, MediaNamespace $namespace ): ?Title {
		$page = trim( $page );
		if ( $page === '' ) {
			return null;
		}
		$namespaceId = $namespace->namespaceId();
		$title = Title::newFromText( $page );
		if ( $title !== null && $title->getNamespace() === $namespaceId ) {
			return $title;
		}
		$title = Title::newFromText( $page, $namespaceId );
		return $title !== null && $title->getNamespace() === $namespaceId ? $title : null;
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
