<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Lego\Api;

use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\PageEntity\EntityItemWriter;
use EmbeddableContent\PageEntity\PageEntityFlowService;
use EmbeddableContent\PageEntity\PageEntityKind;
use EmbeddableContent\PageEntity\PageEntityRegistry;
use EmbeddableContent\PropertyIdFactory;
use EmbeddableContent\Spec\AccessEntries;
use MediaWiki\Api\ApiBase;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Language\RawMessage;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\Repo\WikibaseRepo;

/**
 * api.php?action=addlego — create or update a Lego: set page, its LEGO-set
 * item + statements, the Lego:<page>/manual HTML document and the manual
 * access entries (HTML URL + optional PDF access file). Thin domain wrapper
 * over the generic EmbeddableContent page-entity writer/flow.
 *
 * @license GPL-2.0-or-later
 */
class ApiAddLego extends ApiBase {

	public function __construct(
		$mainModule,
		string $moduleName,
		private readonly EmbeddableContentConfig $config,
		private readonly PageEntityRegistry $registry,
		private readonly EntityItemWriter $writer,
		private readonly PageEntityFlowService $flow
	) {
		parent::__construct( $mainModule, $moduleName );
	}

	public function execute() {
		$this->checkUserRightsAny( 'edit' );
		$params = $this->extractRequestParams();
		$creating = empty( $params['update'] );
		$title = $this->resolveTitle( (string)$params['page'] );
		if ( $title === null ) {
			$this->dieWithError( new RawMessage( 'page must name a Lego: page.' ), 'invalid_page' );
		}
		if ( $creating && $title->exists() ) {
			$this->dieWithError( new RawMessage( "Lego page \"{$title->getPrefixedText()}\" already exists; use update=1." ), 'page_exists' );
		}
		if ( !$creating && !$title->exists() ) {
			$this->dieWithError( new RawMessage( "Lego page \"{$title->getPrefixedText()}\" does not exist." ), 'not_found' );
		}
		if ( !$this->getAuthority()->probablyCan( 'edit', $title ) ) {
			$this->dieWithError( 'permissiondenied', 'permissiondenied' );
		}
		$kind = $this->registry->forKey( 'lego-set' );
		if ( $kind === null ) {
			$this->dieWithError( new RawMessage( 'The LEGO set page-entity kind is not registered.' ), 'lego_not_configured' );
		}

		$record = [ 'page' => $title->getPrefixedText() ];
		foreach ( \MediaWiki\Extension\Lego\LegoFieldMap::ALL_FIELDS as $field ) {
			if ( $field === 'page' ) {
				continue;
			}
			$value = $params[$field] ?? null;
			if ( $value !== null && $value !== '' ) {
				$record[$field] = $value;
			}
		}
		$clearFields = $this->parseClear( (string)( $params['clear'] ?? '' ) );
		$error = $this->flow->validate( $kind, $record, $creating, $clearFields );
		if ( $error !== null ) {
			$this->dieWithError( new RawMessage( $error ), 'invalid_input' );
		}

		$user = $this->getUser();
		$summary = $params['summary'] ?? ( $creating ? 'Create LEGO set' : 'Update LEGO set' );

		$entries = null;
		$wantAccess = array_key_exists( 'manual', $record ) || array_key_exists( 'manualPdf', $record ) || $creating;
		if ( $wantAccess ) {
			$entries = $this->buildAccessEntries( $title, $record, $summary, $user );
			if ( is_string( $entries ) ) {
				$this->dieWithError( new RawMessage( $entries ), 'access_entries' );
			}
		}
		$mutate = null;
		if ( $entries !== null ) {
			$mutate = function ( Item $item, bool $creatingItem ) use ( $entries ): void {
				$props = $this->config->sourcePropertyIds();
				foreach ( [ $props['accessUrl'] ?? null, $props['file'] ?? null, $props['hasAccessFile'] ?? null ] as $prop ) {
					if ( $prop !== null && $prop !== '' ) {
						$this->removeStatements( $item, $prop );
					}
				}
				AccessEntries::addStatements( $item, $entries, $this->config );
			};
		}

		try {
			if ( $creating ) {
				$itemId = $this->writer->createOrReuse( $kind, $title, $record, $summary, $user, $mutate );
			} else {
				$itemId = $this->writer->itemIdForTitle( $title );
				if ( $itemId === null ) {
					$itemId = $this->writer->createOrReuse( $kind, $title, $record, $summary, $user, $mutate );
				} else {
					$this->writer->updateFacts( $kind, $itemId, $record, $summary, $user, $clearFields, $mutate );
				}
			}
		} catch ( \Throwable $e ) {
			$this->dieWithError( new RawMessage( 'Could not write the LEGO set item: ' . $e->getMessage() ), 'item_save_failed' );
		}

		$pageRevisionId = null;
		$manualRevisionId = null;
		$manualTitle = $this->manualTitle( $title );
		if ( isset( $record['manual'] ) && trim( (string)$record['manual'] ) !== '' ) {
			$manualPage = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $manualTitle );
			$status = $manualPage->doUserEditContent(
				new TextContent( (string)$record['manual'] ),
				$user,
				$summary,
				$manualTitle->exists() ? EDIT_UPDATE : EDIT_NEW
			);
			if ( !$status->isOK() ) {
				$this->dieWithError( new RawMessage( 'Could not save the LEGO manual: ' . $status->getMessage()->plain() ), 'manual_save_failed' );
			}
			$manualRevisionId = $manualPage->getRevisionRecord()?->getId();
		}
		if ( $creating ) {
			$page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
			$body = "{{Lego}}\n";
			$description = trim( (string)( $record['description'] ?? '' ) );
			if ( $description !== '' ) {
				$body .= "\n== Overview ==\n\n" . $description . "\n";
			}
			$status = $page->doUserEditContent( new WikitextContent( $body ), $user, $summary, EDIT_NEW );
			if ( !$status->isOK() ) {
				$this->dieWithError( new RawMessage( 'Could not save the LEGO page: ' . $status->getMessage()->plain() ), 'page_save_failed' );
			}
			$pageRevisionId = $page->getRevisionRecord()?->getId();
		}

		$this->getResult()->addValue( null, 'lego', [
			'entityId' => $itemId,
			'pageTitle' => $title->getPrefixedText(),
			'manualTitle' => $manualTitle->getPrefixedText(),
			'pageRevisionId' => $pageRevisionId,
			'manualRevisionId' => $manualRevisionId,
			'created' => $creating ? '1' : '',
			'updated' => $creating ? '' : '1',
		] );
	}

	private function resolveTitle( string $page ): ?Title {
		$page = trim( $page );
		if ( $page === '' ) {
			return null;
		}
		$ns = defined( 'NS_LEGO' ) ? (int)NS_LEGO : 2026;
		$title = Title::newFromText( $page );
		if ( $title !== null && $title->getNamespace() === $ns ) {
			return $title;
		}
		$title = Title::newFromText( $page, $ns );
		return ( $title !== null && $title->getNamespace() === $ns ) ? $title : null;
	}

	private function manualTitle( Title $title ): Title {
		$ns = defined( 'NS_LEGO' ) ? (int)NS_LEGO : 2026;
		return Title::newFromText( $title->getText() . '/manual', $ns ) ?? $title;
	}

	/**
	 * @param array<string,mixed> $record
	 * @return array<int,array<string,string>>|string entries or error message
	 */
	private function buildAccessEntries( Title $title, array $record, string $summary, User $user ) {
		$language = trim( (string)( $record['language'] ?? 'en' ) ) ?: 'en';
		$entries = [ [
			'type' => AccessEntries::TYPE_URL,
			'url' => $this->manualTitle( $title )->getFullURL(),
			'public' => '1',
			'language' => $language,
		] ];
		$manualPdf = trim( (string)( $record['manualPdf'] ?? '' ) );
		if ( $manualPdf !== '' ) {
			$pdfTitle = $this->resolveFileTitle( $manualPdf );
			if ( $pdfTitle === null ) {
				return "manualPdf \"{$manualPdf}\" is not a File: page or a File item.";
			}
			$entry = [
				'type' => AccessEntries::TYPE_FILE,
				'fileTitle' => $pdfTitle->getPrefixedText(),
				'public' => '1',
				'language' => $language,
			];
			$license = trim( (string)( $record['license'] ?? '' ) );
			if ( preg_match( '/^Q[1-9]\d*$/', $license ) === 1 ) {
				$entry['license'] = $license;
			}
			$entries[] = $entry;
		}
		$error = AccessEntries::resolveFileItems( $entries, $this->config, $user, $summary );
		if ( $error !== null ) {
			return $error;
		}
		return $entries;
	}

	private function resolveFileTitle( string $value ): ?Title {
		$value = trim( $value );
		if ( preg_match( '/^Q[1-9]\d*$/i', $value ) === 1 ) {
			$item = $this->writer->loadItem( strtoupper( $value ) );
			if ( $item !== null && $item->getSiteLinkList()->hasLinkWithSiteId( 'wikibase' ) ) {
				$title = Title::newFromText( $item->getSiteLinkList()->getBySiteId( 'wikibase' )->getPageName() );
				if ( $title !== null && $title->getNamespace() === NS_FILE ) {
					return $title;
				}
			}
			return null;
		}
		$title = Title::newFromText( $value );
		if ( $title !== null && $title->getNamespace() === NS_FILE ) {
			return $title;
		}
		$title = Title::newFromText( 'File:' . $value );
		return ( $title !== null && $title->getNamespace() === NS_FILE ) ? $title : null;
	}

	/** @param string[] $fields */
	private function removeStatements( Item $item, string $propertyId ): void {
		try {
			$id = PropertyIdFactory::create( $propertyId );
		} catch ( \Throwable $e ) {
			return;
		}
		foreach ( $item->getStatements()->getByPropertyId( $id ) as $statement ) {
			$guid = $statement->getGuid();
			if ( $guid !== null ) {
				$item->getStatements()->removeStatementsWithGuid( $guid );
			}
		}
	}

	/** @return string[] */
	private function parseClear( string $raw ): array {
		$out = [];
		foreach ( preg_split( '/[,;]/', $raw ) ?: [] as $token ) {
			$field = trim( $token );
			if ( $field !== '' ) {
				$out[] = $field;
			}
		}
		return $out;
	}

	public function getAllowedParams() {
		$params = [
			'page' => [ self::PARAM_TYPE => 'string', self::PARAM_REQUIRED => true, self::PARAM_MAX_BYTES => 255 ],
			'update' => [ self::PARAM_TYPE => 'boolean', self::PARAM_REQUIRED => false, self::PARAM_DFLT => false ],
			'clear' => [ self::PARAM_TYPE => 'string', self::PARAM_REQUIRED => false, self::PARAM_DFLT => '' ],
			'summary' => [ self::PARAM_TYPE => 'string', self::PARAM_REQUIRED => false, self::PARAM_MAX_BYTES => 255 ],
		];
		foreach ( \MediaWiki\Extension\Lego\LegoFieldMap::ALL_FIELDS as $field ) {
			if ( $field === 'page' ) {
				continue;
			}
			$params[$field] = [
				self::PARAM_TYPE => 'text',
				self::PARAM_REQUIRED => false,
				self::PARAM_MAX_BYTES => $field === 'manual' ? 2000000 : 2000,
			];
		}
		return $params;
	}

	public function mustBePosted() { return true; }
	public function isWriteMode() { return true; }
	public function needsToken() { return 'csrf'; }

}
