<?php

declare( strict_types = 1 );

use EmbeddableContent\Content\ContentRenderer;
use EmbeddableContent\EmbeddableContentConfig;
use EmbeddableContent\Fetch\AuthoritySearch;
use EmbeddableContent\Fetch\CurlHttpClient;
use EmbeddableContent\Fetch\NominatimProvider;
use EmbeddableContent\Fetch\PageMetadataFetcher;
use EmbeddableContent\Fetch\ProviderClient;
use EmbeddableContent\Fetch\RateLimitedHttpClient;
use EmbeddableContent\Fetch\WikipediaContentProvider;
use EmbeddableContent\Flow\MediaFlowService;
use EmbeddableContent\Flow\MediaItemWriter;
use EmbeddableContent\Media\MediaNamespaceRegistry;
use EmbeddableContent\Flow\LawCiteService;
use EmbeddableContent\Flow\LawItemWriter;
use EmbeddableContent\Search\EntityTermSearch;
use EmbeddableContent\Store\LawStore;
use EmbeddableContent\Store\DatasetApplyService;
use EmbeddableContent\Store\DatasetItemWriter;
use EmbeddableContent\Store\DatasetManifestValidator;
use EmbeddableContent\Store\DatasetPageRenderer;
use EmbeddableContent\Store\DatasetStore;
use MediaWiki\Title\Title;
use MediaWiki\MediaWikiServices;
use Wikibase\Repo\WikibaseRepo;

/**
 * Service wiring for EmbeddableContent (issue #6 §4.2; issue #7 fetch layer).
 *
 * @license GPL-2.0-or-later
 */
return [
	'EmbeddableContent.Config' => static function ( MediaWikiServices $services ): EmbeddableContentConfig {
		return new EmbeddableContentConfig(
			$services->getMainConfig()->get( 'EmbeddableContentConfig' )
		);
	},

	'EmbeddableContent.MediaNamespaceRegistry' => static function ( MediaWikiServices $services ): MediaNamespaceRegistry {
		$registry = new MediaNamespaceRegistry( $services->get( 'EmbeddableContent.Config' ) );
		$services->getHookContainer()->run( 'EmbeddableContentRegisterMediaNamespaces', [ $registry, $services->get( 'EmbeddableContent.Config' ) ] );
		return $registry;
	},

	'EmbeddableContent.PageEntityRegistry' => static function ( MediaWikiServices $services ): \EmbeddableContent\PageEntity\PageEntityRegistry {
		$registry = new \EmbeddableContent\PageEntity\PageEntityRegistry();
		$services->getHookContainer()->run( 'EmbeddableContentRegisterPageEntityKinds', [ $registry ] );
		return $registry;
	},

	'EmbeddableContent.EntityItemWriter' => static function ( MediaWikiServices $services ): \EmbeddableContent\PageEntity\EntityItemWriter {
		return new \EmbeddableContent\PageEntity\EntityItemWriter( $services->get( 'EmbeddableContent.Config' ) );
	},

	'EmbeddableContent.PageEntityFlowService' => static function (): \EmbeddableContent\PageEntity\PageEntityFlowService {
		return new \EmbeddableContent\PageEntity\PageEntityFlowService();
	},

	'EmbeddableContent.MediaFlowService' => static function (): MediaFlowService {
		return new MediaFlowService();
	},

	'EmbeddableContent.MediaItemWriter' => static function ( MediaWikiServices $services ): MediaItemWriter {
		return new MediaItemWriter(
			$services->get( 'EmbeddableContent.Config' ),
			$services->get( 'EmbeddableContent.MediaNamespaceRegistry' )
		);
	},

	'EmbeddableContent.EntityTermSearch' => static function ( MediaWikiServices $services ): EntityTermSearch {
		// CONTAINS search over the Wikibase term store — shared by
		// action=entitysearch and the Special:Search "Items" section.
		return new EntityTermSearch( $services->get( 'EmbeddableContent.Config' ) );
	},

	'EmbeddableContent.TitleSuggestionSearch' => static function (): \EmbeddableContent\Search\TitleSuggestionSearch {
		// CONTAINS title suggestions for the search typeahead / Portal
		// home search box (action=titlesuggest).
		return new \EmbeddableContent\Search\TitleSuggestionSearch();
	},

	'EmbeddableContent.ContentRenderer' => static function ( MediaWikiServices $services ): ContentRenderer {
		return new ContentRenderer(
			$services->get( 'EmbeddableContent.Config' ),
			WikibaseRepo::getEntityLookup( $services ),
			WikibaseRepo::getEntityRevisionLookup( $services ),
			$services->getMainObjectStash()
		);
	},

	'EmbeddableContent.ProviderClient' => static function ( MediaWikiServices $services ): ProviderClient {
		// External-authority fetch layer (issue #7): SSRF allowlist enforced
		// inside CurlHttpClient; the canonical cascade wiring from #7 §Fetch.
		// The YouTube key is deploy-injected (config map, never committed);
		// '' disables the provider. The name-search cache TTL defaults to 0
		// (off) — a config flip, not a code change.
		//
		// The whole cascade shares ONE rate-limited transport: WMF endpoints
		// (Wikidata hub, Wikipedia content) are throttled to the instance's
		// polite anonymous budget, so the shared Oracle-Cloud IP does not
		// draw the Wikimedia 429 blocks (fceb99d).
		$config = $services->get( 'EmbeddableContent.Config' );
		return ProviderClient::default(
			new RateLimitedHttpClient( new CurlHttpClient() ),
			10.0,
			$config->youtubeApiKey(),
			10,
			$services->getMainObjectStash(),
			$config->youtubeSearchCacheTtl()
		);
	},

	'EmbeddableContent.PageMetadataFetcher' => static function (): PageMetadataFetcher {
		// SSRF-guarded URL metadata fetch (website/webpage AddSource step).
		// The default transport is MediaWiki's HttpRequestFactory with
		// rejectLocalUrls; unit tests inject their own transport.
		return new PageMetadataFetcher();
	},

	'EmbeddableContent.GroupMembers' => static function ( MediaWikiServices $services ): \EmbeddableContent\Spec\GroupMembers {
		// Group-of-humans membership reads/expansion for Source authors.
		return new \EmbeddableContent\Spec\GroupMembers(
			$services->get( 'EmbeddableContent.Config' ),
			WikibaseRepo::getEntityLookup( $services )
		);
	},

	'EmbeddableContent.PropertyCatalog' => static function ( MediaWikiServices $services ): \EmbeddableContent\Search\PropertyCatalog {
		// Property combobox options for the additional-statements cloner.
		return new \EmbeddableContent\Search\PropertyCatalog(
			$services->get( 'EmbeddableContent.Config' )
		);
	},

	'EmbeddableContent.AuthorResolver' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\AuthorResolver {
		// Batch local author-name resolution for the AddSource author panel
		// and action=authorresolve. Read-only; the caller confirms matches.
		return new \EmbeddableContent\Flow\AuthorResolver(
			$services->get( 'EmbeddableContent.EntityTermSearch' ),
			$services->get( 'EmbeddableContent.Config' )
		);
	},

	'EmbeddableContent.PersonPanelPayload' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\PersonPanelPayload {
		// Shared author/member batch payload handling for the API modules.
		return new \EmbeddableContent\Flow\PersonPanelPayload(
			$services->get( 'EmbeddableContent.AuthorResolver' ),
			$services->get( 'EmbeddableContent.AuthorCreator' )
		);
	},

	'EmbeddableContent.PersonPanel' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\PersonPanel {
		// Shared form half of the author/member panels (AddSource,
		// AddCollective, the content Add* author panel): validate the
		// per-name decisions and create/reuse the decided entities.
		return new \EmbeddableContent\Flow\PersonPanel(
			$services->get( 'EmbeddableContent.AuthorCreator' )
		);
	},

	'EmbeddableContent.AuthorCreator' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\AuthorCreator {
		// Creates/reuses the Person items decided by the AddSource author
		// panel (the same flow service + Person: page machinery as AddPerson).
		return new \EmbeddableContent\Flow\AuthorCreator(
			$services->get( 'EmbeddableContent.Config' ),
			$services->get( 'EmbeddableContent.SemanticEntityFlowService' ),
			$services->get( 'EmbeddableContent.ClassicPageCreator' )
		);
	},

	'EmbeddableContent.AuthoritySearch' => static function ( MediaWikiServices $services ): AuthoritySearch {
		// Read-only authority search for the action=authority-search API
		// module and the MCP authority-search tool. Reuses the one provider
		// cascade the browser forms call.
		return new AuthoritySearch(
			$services->get( 'EmbeddableContent.ProviderClient' ),
			$services->get( 'EmbeddableContent.PageMetadataFetcher' ),
			$services->get( 'EmbeddableContent.EntityTermSearch' ),
			$services->get( 'EmbeddableContent.Config' )
		);
	},

	'EmbeddableContent.WikipediaContent' => static function ( MediaWikiServices $services ): WikipediaContentProvider {
		// Fixed-host (en.wikipedia.org) content provider behind the shared
		// WMF rate limiter — the lead-intro/Plot/Lyrics fetch used by the
		// Add* page-content step.
		return new WikipediaContentProvider(
			new RateLimitedHttpClient( new CurlHttpClient( [ 'en.wikipedia.org' ] ) )
		);
	},

	'EmbeddableContent.Nominatim' => static function ( MediaWikiServices $services ): NominatimProvider {
		// Fixed-host OpenStreetMap Nominatim search (osm-places): the
		// harvest-on-pick label→OSM auto-match. Pinned allowlist + the
		// shared rate limiter at Nominatim's usage-policy minimum (1 req/s).
		return new NominatimProvider(
			new RateLimitedHttpClient( new CurlHttpClient( [ 'nominatim.openstreetmap.org' ] ), 1.1 )
		);
	},

	'EmbeddableContent.SourceFlowService' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\SourceFlowService {
		return new \EmbeddableContent\Flow\SourceFlowService(
			$services->get( 'EmbeddableContent.Config' ),
			WikibaseRepo::getEntityLookup( $services ),
			// Content messages (book-excerpt auto-description, the class
			// disambiguation suffix) render in English, the language the
			// item terms are stored in.
			static fn ( string $key, array $params ) => wfMessage( $key, ...$params )->inLanguage( 'en' )->text()
		);
	},

	'EmbeddableContent.ClassicPageCreator' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\ClassicPageCreator {
		return new \EmbeddableContent\Flow\ClassicPageCreator();
	},

	'EmbeddableContent.SpecialContentFlowService' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\SpecialContentFlowService {
		return new \EmbeddableContent\Flow\SpecialContentFlowService(
			$services->get( 'EmbeddableContent.Config' ),
			static fn ( string $key, array $params ) => wfMessage( $key, ...$params )->inLanguage( 'en' )->text()
		);
	},

	'EmbeddableContent.SemanticEntityFlowService' => static function ( MediaWikiServices $services ): \EmbeddableContent\Flow\SemanticEntityFlowService {
		return new \EmbeddableContent\Flow\SemanticEntityFlowService(
			$services->get( 'EmbeddableContent.Config' ),
			WikibaseRepo::getEntityLookup( $services ),
			static fn ( string $key, array $params ) => wfMessage( $key, ...$params )->inLanguage( 'en' )->text()
		);
	},

	'EmbeddableContent.DatasetStore' => static function ( MediaWikiServices $services ): DatasetStore {
		return new DatasetStore(
			$services->getConnectionProvider(),
			$services->getMainConfig()->get( 'EmbeddableContentDatasetInternalGroups' )
		);
	},

	'EmbeddableContent.DatasetValidator' => static function ( MediaWikiServices $services ): DatasetManifestValidator {
		return new DatasetManifestValidator(
			static function ( string $pdfFile, ?int $revision ) use ( $services ): ?string {
				$title = Title::newFromText( $pdfFile, NS_FILE );
				if ( $title === null ) {
					return null;
				}
				$file = $services->getRepoGroup()->findFile( $title );
				return $file === false ? null : \Wikimedia\base_convert( $file->getSha1(), 36, 16, 40 );
			}
		);
	},

	'EmbeddableContent.DatasetItemWriter' => static function ( MediaWikiServices $services ): DatasetItemWriter {
		return new DatasetItemWriter( $services->get( 'EmbeddableContent.Config' ) );
	},

	'EmbeddableContent.DatasetPageRenderer' => static function (): DatasetPageRenderer {
		return new DatasetPageRenderer();
	},

	'EmbeddableContent.DatasetApplyService' => static function ( MediaWikiServices $services ): DatasetApplyService {
		return new DatasetApplyService(
			$services->get( 'EmbeddableContent.DatasetStore' ),
			$services->get( 'EmbeddableContent.DatasetItemWriter' ),
			$services->get( 'EmbeddableContent.DatasetPageRenderer' )
		);
	},

	'EmbeddableContent.LawStore' => static function ( MediaWikiServices $services ): LawStore {
		return new LawStore( $services->getConnectionProvider() );
	},

	'EmbeddableContent.LawItemWriter' => static function ( MediaWikiServices $services ): LawItemWriter {
		return new LawItemWriter(
			$services->get( 'EmbeddableContent.Config' ),
			$services->get( 'EmbeddableContent.EntityTermSearch' )
		);
	},

	'EmbeddableContent.LawCiteService' => static function ( MediaWikiServices $services ): LawCiteService {
		return new LawCiteService(
			$services->get( 'EmbeddableContent.LawStore' ),
			$services->get( 'EmbeddableContent.LawItemWriter' )
		);
	},
];
