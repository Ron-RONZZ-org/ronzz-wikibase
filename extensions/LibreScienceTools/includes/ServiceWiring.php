<?php

declare( strict_types = 1 );

use LibreScienceTools\Content\ContentRenderer;
use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Fetch\AuthoritySearch;
use LibreScienceTools\Fetch\CurlHttpClient;
use LibreScienceTools\Fetch\NominatimProvider;
use LibreScienceTools\Fetch\PageMetadataFetcher;
use LibreScienceTools\Fetch\ProviderClient;
use LibreScienceTools\Fetch\RateLimitedHttpClient;
use LibreScienceTools\Fetch\WikipediaContentProvider;
use LibreScienceTools\Flow\MediaFlowService;
use LibreScienceTools\Flow\MediaItemWriter;
use LibreScienceTools\Media\MediaNamespaceRegistry;
use LibreScienceTools\Flow\LawCiteService;
use LibreScienceTools\LlmContext\LlmContextLocator;
use LibreScienceTools\LlmContext\LlmContextService;
use LibreScienceTools\LlmContext\PageContextComposer;
use LibreScienceTools\LlmContext\SourceContextComposer;
use LibreScienceTools\Flow\LawItemWriter;
use LibreScienceTools\Search\EntityTermSearch;
use LibreScienceTools\Store\LawStore;
use LibreScienceTools\Store\DatasetApplyService;
use LibreScienceTools\Store\DatasetItemWriter;
use LibreScienceTools\Store\DatasetManifestValidator;
use LibreScienceTools\Store\DatasetPageRenderer;
use LibreScienceTools\Store\DatasetStore;
use MediaWiki\Title\Title;
use MediaWiki\MediaWikiServices;
use Wikibase\Repo\WikibaseRepo;

/**
 * Service wiring for LibreScienceTools (issue #6 §4.2; issue #7 fetch layer).
 *
 * @license GPL-2.0-or-later
 */
return [
	'LibreScienceTools.Config' => static function ( MediaWikiServices $services ): LibreScienceToolsConfig {
		return new LibreScienceToolsConfig(
			$services->getMainConfig()->get( 'LibreScienceToolsConfig' )
		);
	},

	'LibreScienceTools.LlmContextLocator' => static function ( MediaWikiServices $services ): LlmContextLocator {
		return new LlmContextLocator(
			$services->getPermissionManager(),
			$services->getRepoGroup(),
			$services->getUserFactory(),
			$services->get( 'LibreScienceTools.Config' )
		);
	},

	'LibreScienceTools.LlmContextService' => static function ( MediaWikiServices $services ): LlmContextService {
		$locator = $services->get( 'LibreScienceTools.LlmContextLocator' );
		$threshold = (int)$services->getMainConfig()->get( 'LibreScienceToolsSourceTextTocThreshold' );
		return new LlmContextService(
			$locator,
			new PageContextComposer(
				$services->getPermissionManager(),
				$services->getParserFactory(),
				$services->getRevisionLookup(),
				$locator
			),
			new SourceContextComposer(
				$services->getPermissionManager(),
				$threshold > 0 ? $threshold : 10
			)
		);
	},

	'LibreScienceTools.MediaNamespaceRegistry' => static function ( MediaWikiServices $services ): MediaNamespaceRegistry {
		$registry = new MediaNamespaceRegistry( $services->get( 'LibreScienceTools.Config' ) );
		$services->getHookContainer()->run( 'LibreScienceToolsRegisterMediaNamespaces', [ $registry, $services->get( 'LibreScienceTools.Config' ) ] );
		return $registry;
	},

	'LibreScienceTools.PageEntityRegistry' => static function ( MediaWikiServices $services ): \LibreScienceTools\PageEntity\PageEntityRegistry {
		$registry = new \LibreScienceTools\PageEntity\PageEntityRegistry();
		$services->getHookContainer()->run( 'LibreScienceToolsRegisterPageEntityKinds', [ $registry ] );
		return $registry;
	},

	'LibreScienceTools.EntityItemWriter' => static function ( MediaWikiServices $services ): \LibreScienceTools\PageEntity\EntityItemWriter {
		return new \LibreScienceTools\PageEntity\EntityItemWriter( $services->get( 'LibreScienceTools.Config' ) );
	},

	'LibreScienceTools.PageEntityFlowService' => static function (): \LibreScienceTools\PageEntity\PageEntityFlowService {
		return new \LibreScienceTools\PageEntity\PageEntityFlowService();
	},

	'LibreScienceTools.MediaFlowService' => static function (): MediaFlowService {
		return new MediaFlowService();
	},

	'LibreScienceTools.MediaItemWriter' => static function ( MediaWikiServices $services ): MediaItemWriter {
		return new MediaItemWriter(
			$services->get( 'LibreScienceTools.Config' ),
			$services->get( 'LibreScienceTools.MediaNamespaceRegistry' )
		);
	},

	'LibreScienceTools.EntityTermSearch' => static function ( MediaWikiServices $services ): EntityTermSearch {
		// CONTAINS search over the Wikibase term store — shared by
		// action=entitysearch and the Special:Search "Items" section.
		return new EntityTermSearch( $services->get( 'LibreScienceTools.Config' ) );
	},

	'LibreScienceTools.TitleSuggestionSearch' => static function (): \LibreScienceTools\Search\TitleSuggestionSearch {
		// CONTAINS title suggestions for the search typeahead / Portal
		// home search box (action=titlesuggest).
		return new \LibreScienceTools\Search\TitleSuggestionSearch();
	},

	'LibreScienceTools.ContentRenderer' => static function ( MediaWikiServices $services ): ContentRenderer {
		return new ContentRenderer(
			$services->get( 'LibreScienceTools.Config' ),
			WikibaseRepo::getEntityLookup( $services ),
			WikibaseRepo::getEntityRevisionLookup( $services ),
			$services->getMainObjectStash()
		);
	},

	'LibreScienceTools.ProviderClient' => static function ( MediaWikiServices $services ): ProviderClient {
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
		$config = $services->get( 'LibreScienceTools.Config' );
		return ProviderClient::default(
			new RateLimitedHttpClient( new CurlHttpClient() ),
			10.0,
			$config->youtubeApiKey(),
			10,
			$services->getMainObjectStash(),
			$config->youtubeSearchCacheTtl()
		);
	},

	'LibreScienceTools.PageMetadataFetcher' => static function (): PageMetadataFetcher {
		// SSRF-guarded URL metadata fetch (website/webpage AddSource step).
		// The default transport is MediaWiki's HttpRequestFactory with
		// rejectLocalUrls; unit tests inject their own transport.
		return new PageMetadataFetcher();
	},

	'LibreScienceTools.GroupMembers' => static function ( MediaWikiServices $services ): \LibreScienceTools\Spec\GroupMembers {
		// Group-of-humans membership reads/expansion for Source authors.
		return new \LibreScienceTools\Spec\GroupMembers(
			$services->get( 'LibreScienceTools.Config' ),
			WikibaseRepo::getEntityLookup( $services )
		);
	},

	'LibreScienceTools.PropertyCatalog' => static function ( MediaWikiServices $services ): \LibreScienceTools\Search\PropertyCatalog {
		// Property combobox options for the additional-statements cloner.
		return new \LibreScienceTools\Search\PropertyCatalog(
			$services->get( 'LibreScienceTools.Config' )
		);
	},

	'LibreScienceTools.AuthorResolver' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\AuthorResolver {
		// Batch local author-name resolution for the AddSource author panel
		// and action=authorresolve. Read-only; the caller confirms matches.
		return new \LibreScienceTools\Flow\AuthorResolver(
			$services->get( 'LibreScienceTools.EntityTermSearch' ),
			$services->get( 'LibreScienceTools.Config' )
		);
	},

	'LibreScienceTools.PersonPanelPayload' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\PersonPanelPayload {
		// Shared author/member batch payload handling for the API modules.
		return new \LibreScienceTools\Flow\PersonPanelPayload(
			$services->get( 'LibreScienceTools.AuthorResolver' ),
			$services->get( 'LibreScienceTools.AuthorCreator' )
		);
	},

	'LibreScienceTools.PersonPanel' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\PersonPanel {
		// Shared form half of the author/member panels (AddSource,
		// AddCollective, the content Add* author panel): validate the
		// per-name decisions and create/reuse the decided entities.
		return new \LibreScienceTools\Flow\PersonPanel(
			$services->get( 'LibreScienceTools.AuthorCreator' )
		);
	},

	'LibreScienceTools.AuthorCreator' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\AuthorCreator {
		// Creates/reuses the Person items decided by the AddSource author
		// panel (the same flow service + Person: page machinery as AddPerson).
		return new \LibreScienceTools\Flow\AuthorCreator(
			$services->get( 'LibreScienceTools.Config' ),
			$services->get( 'LibreScienceTools.SemanticEntityFlowService' ),
			$services->get( 'LibreScienceTools.ClassicPageCreator' )
		);
	},

	'LibreScienceTools.AuthoritySearch' => static function ( MediaWikiServices $services ): AuthoritySearch {
		// Read-only authority search for the action=authority-search API
		// module and the MCP authority-search tool. Reuses the one provider
		// cascade the browser forms call.
		return new AuthoritySearch(
			$services->get( 'LibreScienceTools.ProviderClient' ),
			$services->get( 'LibreScienceTools.PageMetadataFetcher' ),
			$services->get( 'LibreScienceTools.EntityTermSearch' ),
			$services->get( 'LibreScienceTools.Config' )
		);
	},

	'LibreScienceTools.WikipediaContent' => static function ( MediaWikiServices $services ): WikipediaContentProvider {
		// Fixed-host (en.wikipedia.org) content provider behind the shared
		// WMF rate limiter — the lead-intro/Plot/Lyrics fetch used by the
		// Add* page-content step.
		return new WikipediaContentProvider(
			new RateLimitedHttpClient( new CurlHttpClient( [ 'en.wikipedia.org' ] ) )
		);
	},

	'LibreScienceTools.Nominatim' => static function ( MediaWikiServices $services ): NominatimProvider {
		// Fixed-host OpenStreetMap Nominatim search (osm-places): the
		// harvest-on-pick label→OSM auto-match. Pinned allowlist + the
		// shared rate limiter at Nominatim's usage-policy minimum (1 req/s).
		return new NominatimProvider(
			new RateLimitedHttpClient( new CurlHttpClient( [ 'nominatim.openstreetmap.org' ] ), 1.1 )
		);
	},

	'LibreScienceTools.SourceFlowService' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\SourceFlowService {
		return new \LibreScienceTools\Flow\SourceFlowService(
			$services->get( 'LibreScienceTools.Config' ),
			WikibaseRepo::getEntityLookup( $services ),
			// Content messages (book-excerpt auto-description, the class
			// disambiguation suffix) render in English, the language the
			// item terms are stored in.
			static fn ( string $key, array $params ) => wfMessage( $key, ...$params )->inLanguage( 'en' )->text()
		);
	},

	'LibreScienceTools.ClassicPageCreator' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\ClassicPageCreator {
		return new \LibreScienceTools\Flow\ClassicPageCreator();
	},

	'LibreScienceTools.SpecialContentFlowService' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\SpecialContentFlowService {
		return new \LibreScienceTools\Flow\SpecialContentFlowService(
			$services->get( 'LibreScienceTools.Config' ),
			static fn ( string $key, array $params ) => wfMessage( $key, ...$params )->inLanguage( 'en' )->text()
		);
	},

	'LibreScienceTools.SemanticEntityFlowService' => static function ( MediaWikiServices $services ): \LibreScienceTools\Flow\SemanticEntityFlowService {
		return new \LibreScienceTools\Flow\SemanticEntityFlowService(
			$services->get( 'LibreScienceTools.Config' ),
			WikibaseRepo::getEntityLookup( $services ),
			static fn ( string $key, array $params ) => wfMessage( $key, ...$params )->inLanguage( 'en' )->text()
		);
	},

	'LibreScienceTools.DatasetStore' => static function ( MediaWikiServices $services ): DatasetStore {
		return new DatasetStore(
			$services->getConnectionProvider(),
			$services->getMainConfig()->get( 'LibreScienceToolsDatasetInternalGroups' )
		);
	},

	'LibreScienceTools.DatasetValidator' => static function ( MediaWikiServices $services ): DatasetManifestValidator {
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

	'LibreScienceTools.DatasetItemWriter' => static function ( MediaWikiServices $services ): DatasetItemWriter {
		return new DatasetItemWriter( $services->get( 'LibreScienceTools.Config' ) );
	},

	'LibreScienceTools.DatasetPageRenderer' => static function (): DatasetPageRenderer {
		return new DatasetPageRenderer();
	},

	'LibreScienceTools.DatasetApplyService' => static function ( MediaWikiServices $services ): DatasetApplyService {
		return new DatasetApplyService(
			$services->get( 'LibreScienceTools.DatasetStore' ),
			$services->get( 'LibreScienceTools.DatasetItemWriter' ),
			$services->get( 'LibreScienceTools.DatasetPageRenderer' )
		);
	},

	'LibreScienceTools.LawStore' => static function ( MediaWikiServices $services ): LawStore {
		return new LawStore( $services->getConnectionProvider() );
	},

	'LibreScienceTools.LawItemWriter' => static function ( MediaWikiServices $services ): LawItemWriter {
		return new LawItemWriter(
			$services->get( 'LibreScienceTools.Config' ),
			$services->get( 'LibreScienceTools.EntityTermSearch' )
		);
	},

	'LibreScienceTools.LawCiteService' => static function ( MediaWikiServices $services ): LawCiteService {
		return new LawCiteService(
			$services->get( 'LibreScienceTools.LawStore' ),
			$services->get( 'LibreScienceTools.LawItemWriter' )
		);
	},
];
