<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

use DataValues\QuantityValue;
use DataValues\StringValue;
use DataValues\TimeValue;
use LibreScienceTools\Content\FragmentSanitizer;
use LibreScienceTools\Duration;
use LibreScienceTools\EntityClassFilter;
use LibreScienceTools\Fetch\ProviderResult;
use LibreScienceTools\Fetch\WorkRecord;
use LibreScienceTools\Fetch\YouTubeProvider;
use LibreScienceTools\Fields\EntityCombobox;
use LibreScienceTools\Flow\SourceFieldMap;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Entity\NumericPropertyId;
use Wikibase\Repo\WikibaseRepo;

/**
 * Special:AddSource — create a work item (book / scholarly article / website /
 * song / film / video / YouTube channel / video, plus the child classes
 * bookExcerpt / webpage / YouTube video) from an external authority.
 *
 * Class-first flow (issue #7, follow-up): the page opens on a class picker
 * (Special:AddSource), then routes to the class-scoped search step
 * (Special:AddSource/<classKey>), selection and review — each class carrying
 * its own adapted search and verification fields. Child classes additionally
 * require an existing parent-class item, picked via an entity combobox and
 * linked automatically with a `part of` statement. Title is the only
 * required field — every other fact (authors, year, publisher, …) can
 * genuinely be unknown.
 *
 * @license GPL-2.0-or-later
 */
class SpecialAddSource extends SpecialAddExternalEntity {

	/**
	 * Classes with no external authority: the picker sends them straight to
	 * the adapted manual form (no search step).
	 */
	private const MANUAL_ONLY_CLASSES = [
		'website', 'webpage', 'bookExcerpt',
		// Zotero-aligned batch without a usable authority provider.
		'document', 'manuscript', 'patent', 'legalCase', 'legislation',
		'bill', 'treaty', 'interview', 'map', 'presentation', 'dataset',
		// A transcript: metadata-only (the text is an external access resource).
		'transcript',
		// Catch-all: no authority covers an arbitrary historical text.
		'text',
		// A legal provision of a legislation: no external authority.
		'law',
	];

	/**
	 * Classes whose FIRST page is a URL entry (website/webpage): the
	 * metadata of the entered URL is fetched and prefills the manual form.
	 */
	private const URL_ENTRY_CLASSES = [ 'website', 'webpage' ];

	/**
	 * Classes whose content can be long enough to need a recorded table of
	 * contents (a multiline string statement, shown on the Source: page and
	 * returned by the raw-text endpoint for large files). Form class keys.
	 */
	private const TABLE_OF_CONTENTS_CLASSES = [
		'book', 'bookExcerpt', 'scholarlyArticle', 'conferencePaper', 'report',
		'document', 'thesis', 'manuscript', 'transcript', 'legislation', 'bill',
		'treaty', 'video', 'film', 'youtubeVideo', 'interview', 'presentation',
		'text',
	];

	/** @var string|null class key selected for the current request */
	protected ?string $currentClassKey = null;

	/** @var \LibreScienceTools\Fetch\PageMetadataFetcher|null lazily built */
	private ?\LibreScienceTools\Fetch\PageMetadataFetcher $metadataFetcher = null;

	public function __construct(
		\LibreScienceTools\LibreScienceToolsConfig $config,
		\LibreScienceTools\Fetch\ProviderClient $client,
		string $pageName = 'AddSource'
	) {
		parent::__construct( $pageName, $config, $client );
	}

	protected function kindKey(): string {
		return 'source';
	}

	/**
	 * Class-scoped search title: "Search for book … from an external
	 * authority" — $1 is ONE of the class labels (book / scholarly article /
	 * song / film), so the user always knows which flow they are in.
	 */
	protected function searchStepTitleMessage(): \Message {
		return $this->msg(
			'libresciencetools-source-title',
			$this->msg( 'libresciencetools-source-class-' . $this->currentClassKey )->text()
		);
	}

	/**
	 * Manual-form autofill from the search inputs (issue #35): title/isbn/doi
	 * pass through via the base (same field names); the search's `author`
	 * field maps to the manual `authors` field — in entity mode (Q-ids) as-is;
	 * as a free-text NAME it is fuzzy-matched to an existing agent item and
	 * prefilled with a confirmation banner (the manual authors field requires
	 * item ids, so a plain name would fail validation — the autofill-confirm
	 * flow turns the typed name into a confirmed entity). The URL-first
	 * flow's fetched intro/keywords ride along for the content review step.
	 *
	 * @param array<string,mixed> $search
	 * @return array<string,mixed>
	 */
	protected function autofillRecord( array $search ): array {
		$out = parent::autofillRecord( $search );
		$author = trim( (string)( $search['author'] ?? '' ) );
		if ( $author !== '' ) {
			if ( ( $search['authorMode'] ?? '' ) === 'entity' ) {
				$out['authors'] = $author;
			} else {
				$resolved = $this->resolveEntityField( $author, array_values( $this->config->agentClasses() ) );
				if ( $resolved !== null ) {
					$out['authors'] = $resolved['id'];
					$out['authorsConfirm'] = [
						'fetched' => $author,
						'label' => $resolved['label'],
						'id' => $resolved['id'],
					];
				}
			}
		}
		foreach ( [ 'intro', 'keywords' ] as $key ) {
			if ( !empty( $search[$key] ) ) {
				$out[$key] = (string)$search[$key];
			}
		}
		// Webpage parent inference (URL-first flow): the structured
		// banner/hint payloads ride along with the fetched urlmeta — they are
		// arrays, so the base autofillRecord (string values only) skips them.
		foreach ( [ 'parentConfirm', 'parentUnresolved' ] as $key ) {
			if ( isset( $search[$key] ) && is_array( $search[$key] ) ) {
				$out[$key] = $search[$key];
			}
		}
		return $out;
	}

	// ------------------------------------------------------------- URL entry
	// website/webpage first page: enter a URL, the metadata is fetched and
	// prefills the manual form (the contributor corrects everything there).

	private function executeUrlEntry(): void {
		$this->getOutput()->setPageTitle(
			$this->msg(
				'libresciencetools-source-url-title',
				$this->msg( 'libresciencetools-source-class-' . $this->currentClassKey )->text()
			)->text()
		);
		// Parent-creation dialog, website: the root URL is already known.
		// Auto-fetch it so the manual form opens with the metadata filled in
		// (title/description/intro); a failed fetch degrades to the URL-only
		// form. Normal URL-entry pages never auto-submit.
		$autofetch = $this->getRequest()->getVal( 'autofetch' ) === '1';
		$prefillUrl = trim( (string)$this->getRequest()->getVal( 'url', '' ) );
		if ( $autofetch && $prefillUrl !== '' && $this->isParentDialog() ) {
			$result = $this->onUrlEntrySubmit( [ 'url' => $prefillUrl ] );
			if ( $result === true ) {
				return;
			}
			if ( is_string( $result ) && $result !== '' ) {
				$this->getOutput()->addHTML(
					\MediaWiki\Html\Html::errorBox( htmlspecialchars( $result ) )
				);
				return;
			}
			// false: the duplicate warning was rendered; show the form with
			// the acknowledge checkbox.
		}
		if ( $this->currentClassKey === 'website' ) {
			$this->getOutput()->addHTML(
				\MediaWiki\Html\Html::warningBox( $this->msg( 'libresciencetools-source-website-explanation' )->parse() )
			);
		}
		$fields = [
			'url' => [
				'type' => 'url',
				'label-message' => 'libresciencetools-source-field-url',
				'required' => true,
				'maxlength' => 500,
				'placeholder' => 'https://…',
				'help-message' => 'libresciencetools-source-url-help',
			],
		];
		// The duplication guard's "continue anyway" checkbox: revealed only
		// after onUrlEntrySubmit found an existing item with the exact URL
		// (the session flag is set by the guard and cleared on proceed).
		if ( $this->getRequest()->getSession()->get( 'extadd:urlack' ) === '1' ) {
			$fields['duplicateAcknowledge'] = [
				'type' => 'check',
				'label-message' => 'libresciencetools-duplicate-ack-url',
				'default' => false,
			];
		}
		$form = \MediaWiki\HTMLForm\HTMLForm::factory( 'ooui', $this->applyRequestPrefill( $fields ), $this->getContext() );
		$form->setTitle( $this->stepTitle() )
			->setSubmitTextMsg( 'libresciencetools-source-url-submit' )
			->setSubmitCallback( [ $this, 'onUrlEntrySubmit' ] )
			->setSubmitID( 'wb-ext-add-url' )
			->setWrapperLegendMsg( 'libresciencetools-source-url-legend' );
		$form->show();
		$this->getOutput()->addHTML( $this->manualFallbackHtml() );
	}

	/**
	 * The URL-entry duplicate warning panel (the "URL entered" trigger of
	 * the duplication guard): "We think this item may be a duplicate of
	 * [[Item:Qxxx|label]]" + [Yes, that's right → the existing item]; the
	 * continue decision is the form's acknowledge checkbox below.
	 *
	 * @param array{itemId:string,label:string,match:string} $duplicate
	 */
	private function urlDuplicateWarningHtml( array $duplicate ): string {
		$itemUrl = WikibaseRepo::getEntityTitleStoreLookup()
			->getTitleForId( new \Wikibase\DataModel\Entity\ItemId( $duplicate['itemId'] ) )->getFullURL();
		// The label rides the parsed warning message as wikilink display
		// text — sanitize it like a page title (stripMarkup).
		$safeLabel = \LibreScienceTools\Spec\LabelSanitizer::stripMarkup( $duplicate['label'] );
		return \MediaWiki\Html\Html::warningBox(
			'<p>' . $this->msg(
				'libresciencetools-duplicate-warning',
				$safeLabel,
				$duplicate['itemId']
			)->parse() . '</p>'
			. '<p><a class="wb-duplicate-guard-yes mw-ui-button mw-ui-progressive" href="'
			. htmlspecialchars( $itemUrl ) . '">'
			. $this->msg( 'libresciencetools-duplicate-yes' )->escaped() . '</a></p>'
		);
	}

	/**
	 * URL-entry submit: SSRF-guarded fetch of the entered URL, metadata
	 * stored in the session under a token, redirect to the (prefilled)
	 * manual form. A website URL is collapsed to its site root first.
	 *
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	public function onUrlEntrySubmit( array $data ) {
		$loginError = $this->loginRequiredError();
		if ( $loginError !== null ) {
			return $loginError;
		}
		$raw = trim( (string)( $data['url'] ?? '' ) );
		$url = \LibreScienceTools\Fetch\SsrfGuard::validate( $raw );
		if ( $url === null ) {
			return $this->msg( 'libresciencetools-source-url-error' )->text();
		}
		if ( $this->currentClassKey === 'website' ) {
			// A website is the SITE, not a page: collapse the entered URL to
			// its root (https://www.bbc.co.uk/article1 → https://www.bbc.co.uk).
			$url = \LibreScienceTools\Fetch\SsrfGuard::siteRoot( $url );
		}

		// Duplication guard (URL entered — the earliest trigger for the
		// website/webpage/YouTube URL flows): an existing item carrying the
		// exact URL routes to a warning panel on this page — [Yes, that's
		// right] → the existing item; the "continue" checkbox below the form
		// fetches the metadata anyway (the user judged it a different
		// record). The final create gate re-checks regardless.
		if ( !isset( $data['duplicateAcknowledge'] ) ) {
			$duplicate = \LibreScienceTools\Spec\DuplicateChecker::find(
				$this->config,
				[ 'url' => $url ],
				'',
				[]
			);
			if ( $duplicate !== null ) {
				$this->getRequest()->getSession()->set( 'extadd:urlack', '1' );
				$this->getOutput()->addHTML( $this->urlDuplicateWarningHtml( $duplicate ) );
				// false → the form re-renders silently (URL preserved) with
				// the acknowledge checkbox revealed (executeUrlEntry).
				return false;
			}
		}
		$this->getRequest()->getSession()->remove( 'extadd:urlack' );
		$this->metadataFetcher ??= new \LibreScienceTools\Fetch\PageMetadataFetcher();
		$fetched = $this->metadataFetcher->fetch( $url );

		$token = \MWCryptRand::generateHex( 16 );
		$urlMeta = [ 'url' => $url ];
		if ( $fetched !== null ) {
			$urlMeta += [
				'title' => $fetched->title,
				'description' => $fetched->description,
				'intro' => $fetched->intro,
				'keywords' => $fetched->keywords,
			];
		}
		// webpage → website parent inference: the site root of the entered
		// page URL is matched against existing website-class items (see
		// inferWebpageParent). A match stores the parent id + a
		// confirmation-banner payload for the manual form; no match stores
		// the "create the website first" hint. Runs even when the PAGE
		// fetch failed (404/slow page — example.org 404s every non-root
		// path): the inference only needs the SITE ROOT fetch, which is
		// independent of the page itself.
		if ( $this->currentClassKey === 'webpage' ) {
			$this->inferWebpageParent( $url, $urlMeta );
		}
		$this->setTokenValue( $token, ':urlmeta', $urlMeta );
		$this->getOutput()->redirect( $this->stepTitle( 'manual' )->getFullURL( [ 'token' => $token ] ) );
		return true;
	}

	/**
	 * Webpage → website parent inference (the child-class requirement):
	 * the site root of the entered webpage URL is matched against existing
	 * website-class items in two steps:
	 *
	 *  1. **Normalized-host match** (this follow-up): the root URL's host is
	 *     compared — via WDQS — against the URL statements of website-class
	 *     items. An exact host match AUTO-ASSIGNS the parent silently (no
	 *     confirmation banner): deterministic, independent of any metadata
	 *     fetch (works even when the site blocks crawling). The user can
	 *     still correct the prefilled combobox before submit.
	 *  2. **Site-name match** (round 3, the fallback): the site root's
	 *     fetched title is matched against website items — exact first,
	 *     then the fuzzy EntityLabelMatcher — with the standard
	 *     confirmation banner; no match stores the "add the website first"
	 *     hint. Used when WDQS is unavailable/stale (a website created
	 *     minutes ago on production) or the host matches nothing.
	 *
	 * Best-effort throughout: an unfetchable site root or an unreachable
	 * WDQS simply skips that step, never failing the URL-entry flow.
	 *
	 * @param array<string,mixed> $urlMeta
	 */
	private function inferWebpageParent( string $url, array &$urlMeta ): void {
		$websiteClassId = $this->config->sourceClasses()['website'] ?? null;
		if ( $websiteClassId === null ) {
			return;
		}
		$root = \LibreScienceTools\Fetch\SsrfGuard::siteRoot( $url );

		// 1) Normalized-host match → silent auto-assign (no banner).
		$byHost = $this->websiteItemByRootHost( $websiteClassId, $root );
		if ( $byHost !== null ) {
			$urlMeta['parent'] = $byHost['id'];
			$this->inheritWebpageLanguage( $byHost['id'], $urlMeta );
			return;
		}

		// 2) Site-name inference (round 3): banner / "add the website
		//    first" hint. Runs even when the PAGE fetch failed (404/slow
		//    page — example.org 404s every non-root path): the inference
		//    only needs the SITE ROOT fetch, which is independent.
		$siteMeta = $this->metadataFetcher->fetch( $root );
		$siteName = $siteMeta !== null ? trim( (string)$siteMeta->title ) : '';
		if ( $siteName === '' ) {
			return;
		}
		$resolved = $this->resolveEntityField( $siteName, [ $websiteClassId ] );
		// The exact-label branch of resolveEntityField does NOT filter by
		// class (and can return a stale term-store hit for a deleted item) —
		// re-check the class here; on failure, fall through to the fuzzy
		// matcher, which skips deleted items and filters by class itself.
		if ( $resolved !== null ) {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $resolved['id'] ) );
			if ( !$item instanceof Item || !$this->itemHasClass( $item, [ $websiteClassId ] ) ) {
				$match = ( new \LibreScienceTools\EntityLabelMatcher( null, $this->config->instanceOfPropertyId() ) )
					->findBestMatch( $siteName, [ $websiteClassId ] );
				$resolved = $match !== null
					? [ 'id' => $match['itemId'], 'label' => $match['label'], 'exact' => false ]
					: null;
			}
		}
		if ( $resolved !== null ) {
			$urlMeta['parent'] = $resolved['id'];
			$this->inheritWebpageLanguage( $resolved['id'], $urlMeta );
			$urlMeta['parentConfirm'] = [
				'fetched' => $siteName,
				'label' => $resolved['label'],
				'id' => $resolved['id'],
			];
		} else {
			$urlMeta['parentUnresolved'] = [
				'root' => $root,
				'siteName' => $siteName,
			];
		}
	}

	/**
	 * A webpage inherits its primary language from the resolved parent
	 * website's `language` statement (the requested default): the value is
	 * stored in $urlMeta so the manual form prefills it. Best-effort — a
	 * missing statement, an unavailable item or a lookup failure leaves the
	 * historical `en` default.
	 *
	 * @param array<string,mixed> $urlMeta
	 */
	private function inheritWebpageLanguage( string $parentId, array &$urlMeta ): void {
		$property = $this->config->sourcePropertyIds()['language'] ?? null;
		if ( $property === null ) {
			return;
		}
		try {
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $parentId ) );
		} catch ( \Throwable $e ) {
			return;
		}
		if ( !$item instanceof Item ) {
			return;
		}
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $property ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof StringValue && $value->getValue() !== '' ) {
				$urlMeta['language'] = $value->getValue();
				return;
			}
		}
	}

	/**
	 * Normalized-host match against website-class items' URL statements via
	 * WDQS: one SPARQL query for the (website-class × URL-statement) rows,
	 * host-compared in PHP (SPARQL string matching would not normalize).
	 *
	 * @return array{id:string,label:string}|null the matching website item,
	 *  or null when no URL statement host-matches, the endpoint is
	 *  unavailable, or the instance predates the sparqlUrl config
	 */
	private function websiteItemByRootHost( string $websiteClassId, string $root ): ?array {
		try {
			$endpoint = $this->config->sparqlUrl();
			$urlProp = $this->config->sourcePropertyIds()['url'] ?? null;
			if ( $endpoint === null || $urlProp === null ) {
				return null;
			}
			// The instance does not pre-register wd:/wdt: prefixes — declare
			// them from the entity URI namespace (the seed's own SPARQL
			// check does the same). Derive it the way Wikibase's default
			// entitySources does ($wgServer . '/entity/') — it is what WDQS
			// indexed; there is no top-level 'baseUri' setting.
			$server = $GLOBALS['wgServer'] ?? '';
			if ( !is_string( $server ) || $server === '' ) {
				return null;
			}
			$wd = rtrim( $server, '/' ) . '/entity/';
			$wdt = str_replace( '/entity/', '/prop/direct/', $wd );
			$instanceOf = $this->config->instanceOfPropertyId();
			$query = "PREFIX wd: <{$wd}> PREFIX wdt: <{$wdt}>\n"
				. "SELECT ?item ?label ?url WHERE {\n"
				. "  ?item wdt:{$instanceOf} wd:{$websiteClassId} ; wdt:{$urlProp} ?url .\n"
				. "  OPTIONAL { ?item rdfs:label ?label FILTER(LANG(?label) = \"en\") }\n"
				. "} LIMIT 500";

			$rows = $this->sparqlQuery( $endpoint, $query );
			if ( $rows === null ) {
				return null;
			}
			return \LibreScienceTools\Fetch\SiteRootMatcher::findByHost( $rows, $root );
		} catch ( \Throwable $e ) {
			// The host match is an enhancement: any failure (config shape,
			// service wiring) degrades to the site-name inference, never a
			// 500 on the URL-entry flow.
			return null;
		}
	}

	/**
	 * One read-only SPARQL query against the configured WDQS endpoint.
	 * Returns the decoded `results.bindings` rows, or null on any failure
	 * (endpoint down, malformed response, timeout) — the caller degrades
	 * to the site-name inference, never fatal.
	 *
	 * @return array<int,array<string,array{type:string,value:string}>|array<string,mixed>>|null
	 */
	private function sparqlQuery( string $endpoint, string $query ): ?array {
		try {
			$http = \MediaWiki\MediaWikiServices::getInstance()->getHttpRequestFactory();
			$request = $http->create(
				$endpoint,
				[ 'method' => 'POST', 'postData' => [ 'query' => $query ], 'timeout' => 10 ],
				__METHOD__
			);
			$request->setHeader( 'Accept', 'application/sparql-results+json' );
			if ( !$request->execute()->isOK() ) {
				return null;
			}
			$decoded = json_decode( $request->getContent(), true );
			if ( !is_array( $decoded ) || !isset( $decoded['results']['bindings'] ) ) {
				return null;
			}
			$rows = $decoded['results']['bindings'];
			return is_array( $rows ) ? $rows : null;
		} catch ( \Throwable $e ) {
			// WDQS unreachable: the host match is an enhancement, never a
			// failure — the site-name inference takes over.
			return null;
		}
	}

	protected function classUrlPrefix(): string {
		return $this->currentClassKey ?? '';
	}

	/**
	 * Class-first dispatch: / → class picker, /<classKey> → class-scoped
	 * search (or manual for manual-only classes), /<classKey>/<token>,
	 * /<classKey>/<token>/review/<i>, /<classKey>/manual.
	 */
	public function execute( $subPage ) {
		$this->setHeaders();
		// The shared Add* modules — this class overrides the base execute()
		// with its own class-scoped routing, so it must register them itself.
		// Without this call the entityconfirm.js module never loaded on any
		// AddSource/UpdateSource page: the server-rendered "we think this
		// corresponds to …" banners kept rendering but their [Yes, that's
		// right] / [No, let me correct] buttons had no handler.
		$this->registerCommonModules();
		$this->handleParentDialogRequest();

		$parts = explode( '/', trim( (string)$subPage ) );
		$first = $parts[0] ?? '';

		if ( $first === 'law' ) {
			// Special:AddSource/law is replaced by Special:Law (the law
			// corpus, cite-or-create). Existing legal items keep working.
			$this->getOutput()->redirect(
				\MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'Law' )->getFullURL()
			);
			return;
		}

		if ( $first === '' || !$this->isSourceClassKey( $first ) ) {
			// Root, or an unknown subpage (e.g. a stale pre-rework token).
			$this->executeClassPicker();
			return;
		}

		$this->currentClassKey = $first;
		if ( $first === 'law' || $this->classExposesAbstract() ) {
			// The language-text cloner's delete-confirmation dialog (the law
			// translations, the abstract rows).
			$this->getOutput()->addModules( 'ext.libreScienceTools.translations' );
		}
		$second = $parts[1] ?? '';
		if ( $second === 'parentdone' && ( $parts[2] ?? '' ) !== '' ) {
			$this->executeParentDone( $parts[2] );
			return;
		}
		if ( $second === '' ) {
			if ( in_array( $first, self::URL_ENTRY_CLASSES, true ) ) {
				// website/webpage: the first page is the URL entry — the
				// metadata of the entered URL autofills the manual form.
				$this->executeUrlEntry();
				return;
			}
			if ( in_array( $first, self::MANUAL_ONLY_CLASSES, true ) ) {
				$this->getOutput()->redirect( $this->stepTitle( 'manual' )->getFullURL() );
				return;
			}
			$this->executeSearch();
			return;
		}
		if ( $second === 'manual' ) {
			if ( ( $parts[2] ?? '' ) === 'content' ) {
				$this->executeManualContent();
				return;
			}
			$this->enableLabelPreview();
			$this->executeManual();
			return;
		}
		if ( $second === 'complete' && ( $parts[2] ?? '' ) !== '' ) {
			// Finalize step for a just-created Source: page (base class).
			$this->executeComplete( $parts[2] );
			return;
		}
		// Exact-label collision warning (the base-class route, class-scoped):
		// /<classKey>/<token>/collision — the three recovery options POST
		// back to the same URL.
		if ( ( $parts[2] ?? '' ) === 'collision' && $second !== '' ) {
			if ( $this->getRequest()->wasPosted() ) {
				$result = $this->onCollisionSubmit( $second );
				if ( is_string( $result ) && $result !== '' ) {
					$this->getOutput()->addHTML(
						\MediaWiki\Html\Html::errorBox( htmlspecialchars( $result ) )
					);
				}
				return;
			}
			$this->executeCollision( $second );
			return;
		}
		// Duplication-guard confirms (the base-class routes, class-scoped):
		// /<classKey>/<token>/duplicate/<index>/<Qid> (search-pick) and
		// /<classKey>/<token>/duplicate/<Qid> (create-gate POST).
		if ( ( $parts[2] ?? '' ) === 'duplicate' ) {
			if ( ( $parts[4] ?? '' ) !== '' && preg_match( '/^Q[1-9]\d*$/i', (string)$parts[4] ) === 1 ) {
				$this->executeDuplicatePick( $second, (int)$parts[3], strtoupper( (string)$parts[4] ) );
				return;
			}
			if ( ( $parts[3] ?? '' ) !== '' && preg_match( '/^Q[1-9]\d*$/i', (string)$parts[3] ) === 1 ) {
				if ( $this->getRequest()->wasPosted() ) {
					$this->onDuplicateCreateSubmit( $second, strtoupper( (string)$parts[3] ) );
					return;
				}
				$this->executeDuplicateCreate( $second, strtoupper( (string)$parts[3] ) );
				return;
			}
		}
		if ( ( $parts[2] ?? '' ) === 'review' && ( $parts[3] ?? '' ) !== '' ) {
			if ( ( $parts[4] ?? '' ) === 'content' ) {
				$this->executeContent( $second, (int)$parts[3] );
				return;
			}
			$this->enableLabelPreview();
			$this->executeReview( $second, (int)$parts[3] );
			return;
		}
		$this->executeSelection( $second );
	}

	/**
	 * The manual/review steps of Special:AddSource carry a Title field whose
	 * value becomes the item LABEL with the class-disambiguation suffix
	 * appended at creation ("The Hobbit" → "The Hobbit (Book)"). The suffix
	 * is invisible until submit — this loads the live label-preview module
	 * (addsource-labelpreview.js) that shows the final label in a read-only
	 * field to the right of the Title field, updating as the user types.
	 * Only on the AddSource flow: Special:UpdateSource keeps stored labels
	 * as-is (applyLabelSuffix() = false), so the preview never loads there.
	 */
	private function enableLabelPreview(): void {
		// The live label preview mirrors the Title field; a legal provision
		// has no title (its label is auto-derived), so there is nothing to
		// preview.
		if ( $this->currentClassKey === 'law' || !$this->applyLabelSuffix() ) {
			return;
		}
		$suffix = $this->sourceLabelSuffix();
		if ( $suffix === '' ) {
			return;
		}
		$this->getOutput()->addJsConfigVars( 'wbLabelSuffix', $suffix );
		$this->getOutput()->addModules( 'ext.libreScienceTools.addsourcelabelpreview' );
	}

	// ------------------------------------------------------------- class picker

	private function executeClassPicker(): void {
		$this->getOutput()->setPageTitle( $this->msg( 'libresciencetools-source-pick-title' )->text() );

		// Plain class options — no "(part of …)" suffix (the parent relation
		// is picked on the child-class form itself), no redundant field
		// label: the legend already asks the question. Sorted alphabetically
		// in the reader's language (2026-09 UX batch).
		$options = [];
		foreach ( $this->config->sourceClasses() as $key => $_ ) {
			if ( $key === 'law' ) {
				// Replaced by Special:Law (the corpus + cite-or-create view).
				continue;
			}
			$options[$this->msg( 'libresciencetools-source-class-' . $key )->text()] = $key;
		}
		$options = LabelSorter::sortByLabel( $options, $this->getLanguage()->getCode() );

		$form = \MediaWiki\HTMLForm\HTMLForm::factory( 'ooui', $this->applyRequestPrefill( [
			'class' => [
				'type' => 'radio',
				'options' => $options,
				'required' => true,
			],
		] ), $this->getContext() );
		$form->setTitle( $this->getPageTitle() )
			->setSubmitTextMsg( 'libresciencetools-source-pick-continue' )
			->setSubmitCallback( [ $this, 'onClassPickerSubmit' ] )
			->setSubmitID( 'wb-ext-add-pick-class' )
			->setWrapperLegendMsg( 'libresciencetools-source-pick-legend' );
		$form->show();
	}

	/**
	 * @param array<string,mixed> $data
	 * @return bool|string
	 */
	public function onClassPickerSubmit( array $data ) {
		$classKey = (string)( $data['class'] ?? '' );
		if ( !$this->isSourceClassKey( $classKey ) ) {
			return $this->msg( 'libresciencetools-extselect-classrequired' )->text();
		}
		// Manual-only classes route to their first step via execute()
		// (website/webpage: URL entry; bookExcerpt: manual form).
		$this->getOutput()->redirect( $this->getPageTitle( $classKey )->getFullURL() );
		return true;
	}

	private function isSourceClassKey( string $key ): bool {
		return isset( $this->config->sourceClasses()[$key] );
	}

	// ------------------------------------------------------------- step 1 (class-scoped)

	protected function buildSearchFields(): array {
		switch ( $this->currentClassKey ) {
			case 'book':
				return $this->titleAuthorFields() + [ 'isbn' => [
					'type' => 'text',
					'label-message' => 'libresciencetools-extsearch-isbn',
					'required' => false,
					'maxlength' => 17,
					'placeholder' => '978-0-00-000000-0',
				] ];
			case 'scholarlyArticle':
				return $this->titleAuthorFields() + [ 'doi' => [
					'type' => 'text',
					'label-message' => 'libresciencetools-extsearch-doi',
					'required' => false,
					'maxlength' => 250,
					'placeholder' => '10.1000/xxxx',
				] ];
			case 'film':
			case 'song':
			case 'video':
				return $this->titleAuthorFields();
			case 'newspaperArticle':
			case 'magazineArticle':
			case 'report':
			case 'thesis':
				return $this->titleAuthorFields();
			case 'conferencePaper':
				return $this->titleAuthorFields() + [ 'doi' => [
					'type' => 'text',
					'label-message' => 'libresciencetools-extsearch-doi',
					'required' => false,
					'maxlength' => 250,
					'placeholder' => '10.1000/xxxx',
				] ];
			case 'youtubeChannel':
			case 'youtubeVideo':
				return [ 'query' => [
					'type' => 'text',
					'label-message' => 'libresciencetools-extsearch-youtube',
					'help-message' => 'libresciencetools-extsearch-youtube-help',
					'required' => true,
					'maxlength' => 500,
				] ];
			default:
				return [];
		}
	}

	/** @return array<string,mixed> */
	private function titleAuthorFields(): array {
		return [
			'title' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-extsearch-title',
				'required' => false,
				'maxlength' => 250,
			],
			'author' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-extsearch-author',
				'required' => false,
				'maxlength' => 250,
				'help-message' => 'libresciencetools-extsearch-author-help',
			],
			'authorMode' => [
				'type' => 'radio',
				'label-message' => 'libresciencetools-extsearch-author-mode',
				'options-messages' => [
					'libresciencetools-extsearch-author-mode-text' => 'text',
					'libresciencetools-extsearch-author-mode-entity' => 'entity',
				],
				'default' => 'text',
			],
		];
	}

	protected function search( array $data ): ProviderResult {
		switch ( $this->currentClassKey ) {
			case 'book':
				$isbn = trim( (string)( $data['isbn'] ?? '' ) );
				if ( $isbn !== '' ) {
					return $this->client->byIsbn( $isbn );
				}
				return $this->searchByTitleAuthor( $data );
			case 'scholarlyArticle':
				$doi = trim( (string)( $data['doi'] ?? '' ) );
				if ( $doi !== '' ) {
					return $this->client->byDoi( $doi );
				}
				return $this->searchByTitleAuthor( $data );
			case 'film':
			case 'song':
			case 'video':
				return $this->searchByTitleAuthor( $data );
			case 'newspaperArticle':
			case 'magazineArticle':
			case 'report':
			case 'thesis':
				return $this->searchByTitleAuthor( $data );
			case 'conferencePaper':
				$doi = trim( (string)( $data['doi'] ?? '' ) );
				if ( $doi !== '' ) {
					return $this->client->byDoi( $doi );
				}
				return $this->searchByTitleAuthor( $data );
			case 'youtubeChannel':
			case 'youtubeVideo':
				return $this->searchYouTube( $data );
			default:
				return new ProviderResult( [], [ $this->msg( 'libresciencetools-extsearch-nohits' )->text() ] );
		}
	}

	private function searchByTitleAuthor( array $data ): ProviderResult {
		$title = trim( (string)( $data['title'] ?? '' ) );
		$author = trim( (string)( $data['author'] ?? '' ) );
		// The Wikidata hub is restricted to the selected source class
		// (book -> book + literary works); other providers are already
		// class-appropriate and stay unfiltered.
		$classQids = $this->classSearchClasses();
		if ( $author !== '' ) {
			if ( ( $data['authorMode'] ?? 'text' ) === 'entity' ) {
				$qids = array_values( array_filter(
					ItemIdList::split( $author ),
					static fn ( string $id ): bool => preg_match( '/^Q[1-9]\d*$/i', $id ) === 1
				) );
				if ( $qids === [] ) {
					return new ProviderResult( [], [ 'Entity-mode author search needs Wikidata Q-ids (e.g. Q42, Q179)' ] );
				}
				return $this->client->searchWorksByAuthorEntities( $qids, $title, $classQids );
			}
			return $this->client->searchWorksByAuthorName( $author, $title, $classQids );
		}
		if ( $title === '' ) {
			return new ProviderResult( [], [ 'No title or author given' ] );
		}
		return $this->client->searchWorks( $title, $classQids );
	}

	/**
	 * The Wikidata class scope for the current AddSource class (the emitted
	 * `sourceClassSearchClasses` map; [] = no scope, so the cascade behaves
	 * exactly as before on an unseeded/older config).
	 *
	 * @return string[]
	 */
	private function classSearchClasses(): array {
		if ( $this->currentClassKey === null ) {
			return [];
		}
		$formKey = \LibreScienceTools\Flow\SourceFieldMap::formKey( $this->currentClassKey );
		return $this->config->sourceClassSearchClasses()[$formKey] ?? [];
	}

	/**
	 * YouTube search: a URL resolves EXACTLY (no match → localized "no match
	 * for the provided URL"), a name runs the capped search.list.
	 */
	private function searchYouTube( array $data ): ProviderResult {
		$query = trim( (string)( $data['query'] ?? '' ) );
		if ( $query === '' ) {
			return new ProviderResult( [], [ $this->msg( 'libresciencetools-extsearch-nohits' )->text() ] );
		}
		if ( YouTubeProvider::isVideoUrl( $query ) || YouTubeProvider::isChannelUrl( $query ) ) {
			$result = $this->client->byYouTubeUrl( $query );
			if ( $result->records === [] && $result->warnings === [] ) {
				return new ProviderResult( [], [ $this->msg( 'libresciencetools-extsearch-youtube-urlnomatch' )->text() ] );
			}
			return $result;
		}
		return $this->currentClassKey === 'youtubeChannel'
			? $this->client->searchYouTubeChannels( $query )
			: $this->client->searchYouTubeVideos( $query );
	}

	protected function candidateOptions( array $records ): array {
		return $this->candidateOptionLabels( $records );
	}

	protected function primaryLabel( array $record ): string {
		// A legal provision has no title field: its label is derived from
		// the reference code + the parent legislation by the shared service
		// (the one label contract).
		if ( $this->currentClassKey === 'law' ) {
			$classKey = \LibreScienceTools\Flow\SourceFieldMap::apiKey( $this->currentClassKey );
			return $this->sourceFlow()->labelFor( $classKey, $record );
		}
		$title = (string)( $record['title'] ?? '' );
		// Disambiguation suffix: the review default carries it, and the
		// creation-time append covers a title typed from blank (idempotent —
		// never double-suffixed). Special:UpdateSource overrides
		// applyLabelSuffix() to keep an existing label as-is on update.
		return $this->applyLabelSuffix() ? $this->disambiguatedTitle( $title ) : $title;
	}

	/** The Source create-or-skip lookup runs in the record's label language. */
	protected function collisionLabelLanguage( array $record ): string {
		return \LibreScienceTools\Flow\SourceFlowService::termLanguage( $record );
	}

	/** The reused source item's label is written in the record's label language. */
	protected function reuseLabelLanguage( array $record ): string {
		return \LibreScienceTools\Flow\SourceFlowService::termLanguage( $record );
	}

	/**
	 * The duplicate suffix goes BEFORE the class suffix:
	 * "The Hobbit (2) (Book)", never "The Hobbit (Book) (2)".
	 */
	protected function labelWithDuplicateSuffix( array $record, string $suffix ): string {
		$label = $this->primaryLabel( $record );
		if ( $suffix === '' || !$this->applyLabelSuffix() ) {
			return $label . $suffix;
		}
		$classSuffix = $this->sourceLabelSuffix();
		if ( $classSuffix !== '' && str_ends_with( $label, $classSuffix ) ) {
			return substr( $label, 0, -strlen( $classSuffix ) ) . $suffix . $classSuffix;
		}
		return $label . $suffix;
	}

	/**
	 * The next free suffix for the base TITLE, checking the final label with
	 * the class suffix inserted before it.
	 */
	protected function nextDuplicateSuffix( array $record ): string {
		$base = LabelSanitizer::stripMarkup( trim( (string)( $record['title'] ?? '' ) ) );
		$classSuffix = $this->sourceLabelSuffix();
		if ( $base === '' ) {
			// A derived label (law): no separate base title to suffix.
			$base = $this->primaryLabel( $record );
			$classSuffix = '';
		}
		$language = $this->reuseLabelLanguage( $record );
		$namespace = $this->pageNamespaceForRecord( $record );
		return LabelSuffix::nextSuffix(
			$base,
			function ( string $suffix ) use ( $base, $classSuffix, $language, $namespace ): bool {
				$label = $base . $suffix . $classSuffix;
				if ( ItemLabelLookup::findIdByLabel( $label, $language ) !== null ) {
					return true;
				}
				$title = $namespace !== null ? PageTitle::fromLabel( $label, $namespace ) : null;
				return $title !== null && $title->exists();
			}
		);
	}

	/**
	 * Reuse the existing source item's statements through the shared source
	 * flow (the same update path Special:UpdateSource uses).
	 */
	protected function applyFlowUpdate( Item $item, array $record, string $classItemId ): void {
		$classKey = \LibreScienceTools\Flow\SourceFieldMap::apiKey( $this->currentClassKey );
		$flowRecord = $this->flowRecord( $record );
		$error = $this->sourceFlow()->prepare( $classKey, $flowRecord, false );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		$this->sourceFlow()->applyUpdate( $classKey, $item, $flowRecord );
	}

	/**
	 * Whether the class disambiguation suffix (" (Book)", " (Website)", …)
	 * applies to the label. True on the AddSource flows; Special:UpdateSource
	 * overrides to false (an update shows the item's existing label as-is —
	 * re-adding the suffix would rename every pre-convention item on its
	 * first update).
	 */
	protected function applyLabelSuffix(): bool {
		return true;
	}

	/**
	 * Appends the source class label in parentheses for disambiguation, e.g.
	 * "The Hobbit" → "The Hobbit (Book)", "Example Domain" → "Example Domain
	 * (Website)". The suffix is the ENGLISH class label (labels are stored as
	 * the item's `en` term). Idempotent: a label already ending with the
	 * suffix (case-insensitive) is returned unchanged. An empty title stays
	 * empty (the manual-from-blank form lets the user type it).
	 */
	protected function disambiguatedTitle( string $title ): string {
		// Harvested titles (notably OpenAlex) carry HTML markup (<i>…</i> for
		// taxonomic terms); it must never reach the stored label or the
		// classic-page title (MediaWiki rejects < > in titles — the Q1232
		// "Planck 2018 results" page silently missing). Strip before the
		// suffix append so the disambiguated label is clean too.
		$title = LabelSanitizer::stripMarkup( $title );
		$suffix = $this->sourceLabelSuffix();
		if ( $suffix === '' || trim( $title ) === '' ) {
			return $title;
		}
		$trimmed = rtrim( $title );
		$needle = strtolower( $suffix );
		if ( substr( strtolower( $trimmed ), -strlen( $needle ) ) === $needle ) {
			return $title;
		}
		return $trimmed . $suffix;
	}

	/**
	 * The " (Class label)" disambiguation suffix for the current class, or ''
	 * when no class is selected (the class-picker root page).
	 */
	protected function sourceLabelSuffix(): string {
		if ( $this->currentClassKey === null || !isset( $this->config->sourceClasses()[$this->currentClassKey] ) ) {
			return '';
		}
		$label = $this->msg( 'libresciencetools-source-class-' . $this->currentClassKey )
			->inLanguage( 'en' )->text();
		return $label === '' ? '' : ' (' . $label . ')';
	}

	// ------------------------------------------------------------- page content
	// Auto-fetched page content (best-effort, never fatal): abstracts +
	// keywords for scholarly articles (OpenAlex, Crossref fallback),
	// Wikipedia lead intros and sections (Plot/Lyrics) for book/song/film.
	// The content is reviewed on its own step (/review/<i>/content) before
	// it is written to the Source: page.

	/** @var \LibreScienceTools\Fetch\WikipediaContentProvider|null lazily built */
	private ?\LibreScienceTools\Fetch\WikipediaContentProvider $wikipedia = null;

	private function wikipediaContent(): \LibreScienceTools\Fetch\WikipediaContentProvider {
		$this->wikipedia ??= \MediaWiki\MediaWikiServices::getInstance()
			->get( 'LibreScienceTools.WikipediaContent' );
		return $this->wikipedia;
	}

	/** @var \LibreScienceTools\Flow\SourceFlowService|null lazily built */
	private ?\LibreScienceTools\Flow\SourceFlowService $flow = null;

	/**
	 * The shared entity-mode pipeline (the same service the action=addsource
	 * API module runs): statement building and item creation are delegated
	 * here so the browser form and the API can never drift. The form keeps
	 * its browser-specific steps — beforeCreate's access-field uploads and
	 * validation, the harvested-content review, afterCreate's page
	 * machinery — around the delegation.
	 */
	protected function sourceFlow(): \LibreScienceTools\Flow\SourceFlowService {
		$this->flow ??= \MediaWiki\MediaWikiServices::getInstance()
			->get( 'LibreScienceTools.SourceFlowService' );
		return $this->flow;
	}

	/**
	 * Harvested works carry an author array (AuthorRecord objects or their
	 * JSON-decoded array shape), not the form's Q-id string. Turn those
	 * labels into the author-name panel prefill so imported records open
	 * with the complete author list ready to confirm — the convenient path
	 * is also the correct one. The raw array is removed so the advanced
	 * Q-id combobox never stringifies it as "Array".
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function enrichRecord( array $record ): array {
		$record = parent::enrichRecord( $record );
		if ( !empty( $record['authorNames'] ) || !isset( $record['authors'] ) || !is_array( $record['authors'] ) ) {
			return $record;
		}
		$names = [];
		foreach ( $record['authors'] as $author ) {
			if ( is_object( $author ) && isset( $author->label ) ) {
				$label = (string)$author->label;
			} elseif ( is_array( $author ) ) {
				$label = (string)( $author['label'] ?? '' );
			} else {
				continue;
			}
			$label = trim( $label );
			if ( $label !== '' ) {
				$names[] = $label;
			}
		}
		if ( $names !== [] ) {
			$record['authorNames'] = implode( '; ', $names );
			// A harvested prefill is not a user decision: submitting the form
			// without confirming the names creates the source without those
			// authors instead of failing the required confirmation.
			$record['authorNamesHarvested'] = '1';
		}
		unset( $record['authors'] );
		return $record;
	}

	protected function harvestContent( array $record ): array {
		switch ( $this->currentClassKey ) {
			case 'scholarlyArticle':
				return $this->harvestArticleContent( $record );
			case 'book':
			case 'film':
			case 'song':
			case 'youtubeChannel':
				return $this->harvestWikipediaContent( $record );
			default:
				return $record;
		}
	}

	/**
	 * Scholarly-article abstract + keywords: OpenAlex by DOI (inverted-index
	 * reconstruction), Crossref as the direct-text fallback; by bare OpenAlex
	 * id when no DOI was harvested.
	 *
	 * @param array<string,mixed> $record
	 */
	private function harvestArticleContent( array $record ): array {
		$doi = trim( (string)( $record['doi'] ?? '' ) );
		$openalexId = trim( (string)( $record['openalexId'] ?? '' ) );
		if ( $doi === '' && $openalexId === '' ) {
			return $record;
		}
		$data = $doi !== ''
			? $this->client->workAbstractByDoi( $doi )
			: $this->client->workAbstractByOpenAlexId( $openalexId );
		if ( !empty( $data['abstract'] ) ) {
			$record['abstract'] = (string)$data['abstract'];
			$record['contentSources']['abstract'] = (string)( $data['source'] ?? 'openalex' );
		}
		if ( !empty( $data['keywords'] ) ) {
			$record['keywords'] = (string)$data['keywords'];
			$record['contentSources']['keywords'] = (string)( $data['source'] ?? 'openalex' );
		}
		return $record;
	}

	/**
	 * Wikipedia lead intro (book/song/film/youtubeChannel) + the class
	 * section (song → Lyrics, film → Plot) from the article wikitext.
	 *
	 * @param array<string,mixed> $record
	 */
	private function harvestWikipediaContent( array $record ): array {
		$title = trim( (string)( $record['enwikiTitle'] ?? '' ) );
		if ( $title === '' ) {
			return $record;
		}
		$wp = $this->wikipediaContent();
		if ( $this->currentClassKey === 'book' ) {
			$intro = $wp->intro( $title );
			if ( $intro !== null ) {
				$record['summary'] = $intro;
				$record['contentSources']['summary'] = 'wikipedia';
			}
			return $record;
		}
		$intro = $wp->intro( $title );
		if ( $intro !== null ) {
			$record['intro'] = $intro;
			$record['contentSources']['intro'] = 'wikipedia';
		}
		if ( $this->currentClassKey === 'song' ) {
			$lyrics = $wp->section( $title, [ 'Lyrics', 'Paroles' ] );
			if ( $lyrics !== null ) {
				$record['lyrics'] = $lyrics;
				$record['contentSources']['lyrics'] = 'wikipedia';
			}
		} elseif ( $this->currentClassKey === 'film' ) {
			$plot = $wp->section( $title, [ 'Plot', 'Synopsis', 'Premise' ] );
			if ( $plot !== null ) {
				$record['plot'] = $plot;
				$record['contentSources']['plot'] = 'wikipedia';
			}
		}
		return $record;
	}

	/**
	 * Content-review fields (multi-line textareas, one per fetched content
	 * key): the contributor confirms, corrects or clears each block before
	 * it lands on the Source: page.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function contentFieldSpecs( array $record ): array {
		$keys = $this->contentKeysForClass();
		$fields = [];
		foreach ( $keys as $key => $messageKey ) {
			$default = (string)( $record[$key] ?? '' );
			if ( $key === 'abstract' ) {
				// The abstract lives as language rows now: the content step
				// edits the source-language row.
				$default = $this->abstractContentText( $record );
			}
			$field = [
				'type' => 'textarea',
				'rows' => 8,
				'label-message' => $messageKey,
				'default' => $default,
			];
			$source = $record['contentSources'][$key] ?? null;
			if ( $source !== null ) {
				$field['help'] = $this->msg( 'libresciencetools-content-from-' . $source )->parse();
			}
			$fields[$key] = $field;
		}
		return $fields;
	}

	/**
	 * Applies the content-step POST: the `abstract` key edits the
	 * source-language row of the language-row list instead of replacing the
	 * whole record value, so the other languages written on the review form
	 * survive the content step.
	 *
	 * @param array<string,mixed> $record
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	protected function applyContentFields( array $record, array $data ): array {
		$abstract = $data['abstract'] ?? null;
		unset( $data['abstract'] );
		$record = parent::applyContentFields( $record, $data );
		if ( $abstract !== null ) {
			$language = \LibreScienceTools\Spec\AbstractValue::defaultLanguage( $record );
			$rows = [];
			$existing = $record['abstract'] ?? null;
			if ( is_array( $existing ) ) {
				foreach ( $existing as $row ) {
					if ( is_array( $row )
						&& strcasecmp( (string)( $row['language'] ?? '' ), $language ) !== 0
					) {
						$rows[] = [
							'language' => (string)( $row['language'] ?? '' ),
							'text' => (string)( $row['text'] ?? '' ),
						];
					}
				}
			}
			$text = is_array( $abstract ) ? '' : trim( (string)$abstract );
			if ( $text !== '' ) {
				$rows[] = [ 'language' => $language, 'text' => $text ];
			}
			$record['abstract'] = $rows;
		}
		return $record;
	}

	/**
	 * The content step is SYSTEMATIC for scholarly articles and books: even
	 * when nothing was fetched, the contributor gets the abstract/summary
	 * step so the Source: page can carry the prose. Other classes keep the
	 * fetch-driven behaviour (skip when there is nothing to review).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function recordHasContent( array $record ): bool {
		if ( in_array( $this->currentClassKey, [ 'scholarlyArticle', 'book' ], true ) ) {
			return true;
		}
		return parent::recordHasContent( $record );
	}

	protected function contentStepTitle(): \Message {
		if ( $this->currentClassKey === 'scholarlyArticle' ) {
			return $this->msg( 'libresciencetools-content-step-abstract-title' );
		}
		if ( $this->currentClassKey === 'book' ) {
			return $this->msg( 'libresciencetools-content-step-summary-title' );
		}
		return parent::contentStepTitle();
	}

	protected function contentStepLegend(): \Message {
		if ( $this->currentClassKey === 'scholarlyArticle' ) {
			return $this->msg( 'libresciencetools-content-step-abstract-legend' );
		}
		if ( $this->currentClassKey === 'book' ) {
			return $this->msg( 'libresciencetools-content-step-summary-legend' );
		}
		return parent::contentStepLegend();
	}

	/** @return array<string,string> content key => label message key */
	private function contentKeysForClass(): array {
		switch ( $this->currentClassKey ) {
			case 'scholarlyArticle':
				return [ 'abstract' => 'libresciencetools-content-field-abstract', 'keywords' => 'libresciencetools-content-field-keywords' ];
			case 'book':
				return [ 'summary' => 'libresciencetools-content-field-summary', 'keywords' => 'libresciencetools-content-field-keywords' ];
			case 'song':
				return [ 'intro' => 'libresciencetools-content-field-intro', 'lyrics' => 'libresciencetools-content-field-lyrics' ];
			case 'film':
				return [ 'intro' => 'libresciencetools-content-field-intro', 'plot' => 'libresciencetools-content-field-plot' ];
			case 'webpage':
				return [ 'summary' => 'libresciencetools-content-field-summary', 'keywords' => 'libresciencetools-content-field-keywords' ];
			case 'website':
			case 'youtubeChannel':
				return [ 'intro' => 'libresciencetools-content-field-intro' ];
			default:
				return [];
		}
	}

	/** Class-specific authority identifiers (per-class review/create). */
	protected function externalIdRecordMap(): array {
		switch ( $this->currentClassKey ) {
			case 'book':
				return [ 'wikidata' => 'wikidataId', 'isbn' => 'isbn' ];
			case 'scholarlyArticle':
				return [ 'wikidata' => 'wikidataId', 'doi' => 'doi', 'openalex' => 'openalexId', 'pubmed' => 'pubmedId' ];
			case 'film':
			case 'song':
			case 'video':
				return [ 'wikidata' => 'wikidataId' ];
			case 'conferencePaper':
				return [ 'wikidata' => 'wikidataId', 'doi' => 'doi', 'openalex' => 'openalexId' ];
			case 'bookExcerpt':
				// A chapter carries its own DOI (e.g. a numbered
				// book-chapter record); the parent book keeps its ISBN.
				return [ 'doi' => 'doi' ];
			case 'newspaperArticle':
			case 'magazineArticle':
			case 'report':
			case 'document':
			case 'thesis':
			case 'manuscript':
			case 'patent':
			case 'legalCase':
			case 'legislation':
			case 'bill':
			case 'treaty':
			case 'interview':
			case 'map':
			case 'presentation':
			case 'dataset':
				return [ 'wikidata' => 'wikidataId' ];
			default:
				return [];
		}
	}

	protected function harvest( string $qid ): ProviderResult {
		return $this->client->harvestWork( $qid );
	}

	protected function reviewFieldSpecs( array $record ): array {
		// A legal provision has its own field set: parent legislation,
		// reference code, the clause text (monolingual, language inherited
		// from the parent) and optional added translations — no title,
		// authors or language field.
		if ( $this->currentClassKey === 'law' ) {
			return $this->lawFieldSpecs( $record );
		}
		// bookExcerpt: default the language fields from the parent book when
		// the parent is already known at form load (the `?parent=` deep link
		// or a previous submit) — see inheritBookExcerptLanguage().
		if ( $this->currentClassKey === 'bookExcerpt' ) {
			$record = $this->inheritBookExcerptLanguage( $record );
		}
		$title = (string)( $record['title'] ?? '' );
		$fields = $this->labelFieldSpec(
			'title',
			'libresciencetools-extsearch-title',
			$this->applyLabelSuffix() ? $this->disambiguatedTitle( $title ) : $title
		)
			+ $this->descriptionFieldSpec( (string)( $record['description'] ?? '' ) )
			+ $this->languageFieldSpec( $record );
		// Legal texts (legalCase/legislation/bill/treaty) do not expose
		// authors — the court / jurisdiction carry the attribution.
		if ( $this->classExposesAuthors() ) {
			$fields += $this->authorsFieldSpec( $record );
		}
		// The abstract: one language-text row per language (a statement, not
		// page prose). Exposed for the classes the contract accepts it on.
		if ( $this->classExposesAbstract() ) {
			$fields += $this->abstractFieldSpec( $record );
		}
		// The editors of a collective work / book chapter (book and
		// book-excerpt): the same person-name panel as the authors, writing
		// the `editors` field.
		if ( $this->classExposesEditors() ) {
			$fields += $this->editorsFieldSpec( $record );
		}

		switch ( $this->currentClassKey ) {
			case 'book':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields['pages'] = $this->plainTextField( 'libresciencetools-field-pages', (string)( $record['pages'] ?? '' ) );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'scholarlyArticle':
				$fields['journal'] = $this->journalFieldSpec( $record );
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields['volume'] = $this->plainTextField( 'libresciencetools-field-volume', (string)( $record['volume'] ?? '' ) );
				$fields['issue'] = $this->plainTextField( 'libresciencetools-field-issue', (string)( $record['issue'] ?? '' ) );
				$fields['pages'] = $this->plainTextField( 'libresciencetools-field-pages', (string)( $record['pages'] ?? '' ) );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'film':
			case 'song':
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->durationFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'video':
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->durationFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				break;
			case 'youtubeChannel':
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields['youtubeChannelId'] = $this->plainTextField(
					'libresciencetools-source-field-youtubechannelid',
					(string)( $record['youtubeChannelId'] ?? '' ),
					64
				);
				break;
			case 'youtubeVideo':
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->durationFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields['youtubeVideoId'] = $this->plainTextField(
					'libresciencetools-source-field-youtubevideoid',
					(string)( $record['youtubeVideoId'] ?? '' ),
					16
				);
				break;
			case 'website':
			case 'webpage':
				$fields += $this->urlFieldSpec( $record );
				// A website is dynamic — no fixed year (the /website class);
				// a webpage can carry a publication date.
				if ( $this->currentClassKey === 'webpage' ) {
					$fields += $this->issuedYearFieldSpec( $record );
					// Fetch + archive the page text as the
					// `Source:<label>/archivedText` wikitext subpage.
					// Add-only: the Update form has no afterCreate step.
					if ( $this->archivesPageText() ) {
						$fields['archiveText'] = [
							'type' => 'check',
							'label-message' => 'libresciencetools-source-archive-check',
							'default' => true,
						];
					}
				}
				break;
			case 'bookExcerpt':
				$fields['pages'] = $this->plainTextField( 'libresciencetools-field-pages', (string)( $record['pages'] ?? '' ) );
				$fields['volume'] = $this->plainTextField( 'libresciencetools-field-volume', (string)( $record['volume'] ?? '' ) );
				$fields['chapters'] = $this->plainTextField( 'libresciencetools-source-field-chapters', (string)( $record['chapters'] ?? '' ) );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				// The description auto-generates from pages/volume + the
				// parent book when left blank; year/authors fall back to the
				// parent book's own statements (see beforeCreate).
				$fields['description']['help'] = $this->msg(
					'libresciencetools-source-bookexcerpt-desc-help'
				)->parse();
				$parentLabel = $this->parentClassLabel();
				$sameAsParent = $this->msg(
					'libresciencetools-source-bookexcerpt-sameparent-help',
					$parentLabel
				)->parse();
				$fields['issuedYear']['help'] = $sameAsParent;
				$fields['authors']['help'] = ( $fields['authors']['help'] ?? '' ) . ' ' . $sameAsParent;
				// Authors may be left blank: they (like the year) are
				// inferred from the parent book in beforeCreate, so the
				// HTMLForm required flag must not block the submit.
				$fields['authors']['required'] = false;
				break;
			// ------------------------------------------------ Zotero-aligned
			case 'newspaperArticle':
			case 'magazineArticle':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				if ( $this->currentClassKey === 'magazineArticle' ) {
					$fields['volume'] = $this->plainTextField( 'libresciencetools-field-volume', (string)( $record['volume'] ?? '' ) );
					$fields['issue'] = $this->plainTextField( 'libresciencetools-field-issue', (string)( $record['issue'] ?? '' ) );
				}
				$fields['pages'] = $this->plainTextField( 'libresciencetools-field-pages', (string)( $record['pages'] ?? '' ) );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'conferencePaper':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields['pages'] = $this->plainTextField( 'libresciencetools-field-pages', (string)( $record['pages'] ?? '' ) );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'report':
			case 'document':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields['reportNumber'] = $this->plainTextField(
					'libresciencetools-source-field-reportnumber',
					(string)( $record['reportNumber'] ?? '' )
				);
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'thesis':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'manuscript':
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'patent':
				$fields['patentNumber'] = $this->plainTextField(
					'libresciencetools-source-field-patentnumber',
					(string)( $record['patentNumber'] ?? '' )
				);
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				break;
			case 'legalCase':
				$fields += $this->courtFieldSpec( $record );
				$fields += $this->jurisdictionFieldSpec( $record );
				$fields['caseNumber'] = $this->plainTextField(
					'libresciencetools-source-field-casenumber',
					(string)( $record['caseNumber'] ?? '' )
				);
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				break;
			case 'legislation':
			case 'bill':
				$fields += $this->jurisdictionFieldSpec( $record );
				$fields['legislationNumber'] = $this->plainTextField(
					'libresciencetools-source-field-legislationnumber',
					(string)( $record['legislationNumber'] ?? '' )
				);
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				break;
			case 'treaty':
				$fields += $this->jurisdictionFieldSpec( $record );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				break;
			case 'interview':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				break;
			case 'map':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'presentation':
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				break;
			case 'dataset':
				$fields['publisher'] = $this->publisherFieldSpec( $record );
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'transcript':
				// Metadata-only: title/description/language/authors come from the
				// shared base; a transcript has a date and an access link (URL,
				// download or self-hosted file) — no publisher/URL/Wikidata field.
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
			case 'text':
				// Catch-all: a free-form text — only the facts the editor
				// actually knows (title is the sole required field).
				$fields += $this->issuedYearFieldSpec( $record );
				$fields += $this->urlFieldSpec( $record );
				$fields += $this->accessFieldSpec( $record );
				break;
		}

		if ( in_array( $this->currentClassKey, self::TABLE_OF_CONTENTS_CLASSES, true ) ) {
			$fields['tableOfContents'] = [
				'type' => 'textarea',
				'rows' => 8,
				'label-message' => 'libresciencetools-source-field-tableofcontents',
				'help-message' => 'libresciencetools-source-field-tableofcontents-help',
				'default' => (string)( $record['tableOfContents'] ?? '' ),
			];
		}

		$fields += $this->externalIdFieldSpecs( $record );
		$fields += $this->parentFieldSpec( $record );
		return $fields;
	}

	/**
	 * The legal-provision field set (Special:AddSource/law): the parent
	 * legislation (entity combobox, validated), a reference code (e.g.
	 * "Article 5"), the clause text (monolingual; the language is inherited
	 * from the parent at create time) and the optional added translations
	 * (the AddQuotation cloner). No title / authors / language field.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	private function lawFieldSpecs( array $record ): array {
		$fields = $this->descriptionFieldSpec( (string)( $record['description'] ?? '' ) )
			+ $this->parentFieldSpec( $record )
			+ [ 'referenceCode' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-source-field-referencecode',
				'help-message' => 'libresciencetools-source-field-referencecode-help',
				'default' => (string)( $record['referenceCode'] ?? '' ),
				'maxlength' => 250,
				'required' => true,
			] ]
			+ [ 'content' => [
				'type' => 'textarea',
				'label-message' => 'libresciencetools-source-field-lawcontent',
				'help-message' => 'libresciencetools-source-field-lawcontent-help',
				'default' => (string)( $record['content'] ?? '' ),
				'rows' => 8,
				'required' => true,
			] ];

		if ( $this->config->translationPropertyId() !== null ) {
			$languageNames = \MediaWiki\MediaWikiServices::getInstance()
				->getLanguageNameUtils()
				->getLanguageNames();
			$cloner = \LibreScienceTools\Fields\TranslationCloner::spec(
				array_flip( $languageNames )
			);
			// Special:UpdateSource prefills the existing translation rows; a
			// create has none (reviewFieldSpecs([])).
			if ( isset( $record['translations'] ) && is_array( $record['translations'] ) ) {
				$cloner['default'] = $record['translations'];
			}
			$fields['translations'] = $cloner;
		}
		return $fields;
	}

	/** @return array<string,mixed> */
	private function authorsFieldSpec( array $record ): array {		$help = $this->msg( 'libresciencetools-source-field-authors-help' )->parse();
		// Free-text author name → fuzzy-matched agent item (autofill-confirm):
		// the banner rides in the help slot next to the prefilled Q-id.
		if ( isset( $record['authorsConfirm'] ) && is_array( $record['authorsConfirm'] ) ) {
			$confirm = $record['authorsConfirm'];
			$help .= ' ' . $this->entityConfirmHtml(
				'wpauthors',
				$this->msg( 'libresciencetools-source-field-authors-confirm' )->text(),
				(string)( $confirm['fetched'] ?? '' ),
				(string)( $confirm['label'] ?? '' ),
				(string)( $confirm['id'] ?? '' )
			);
		}
		// The shared person-name panel fields (names + Search + results +
		// decisions), the same builder the content Add* forms and
		// Special:Upload use — the JS contract lives in PersonPanelFields.
		$this->getOutput()->addJsConfigVars(
			'wbAuthorCollectiveClasses',
			\LibreScienceTools\Fields\PersonPanelFields::collectiveClasses(
				$this->config,
				fn ( string $key ): string => $this->msg( $key )->text()
			)
		);
		$fields = \LibreScienceTools\Fields\PersonPanelFields::spec(
			'author',
			'author',
			'wpauthors',
			[
				'names' => 'libresciencetools-source-field-authornames',
				'namesHelp' => 'libresciencetools-source-field-authornames-help',
				'search' => 'libresciencetools-source-field-authorsearch',
			],
			$this->getContext(),
			$record
		);
		$fields += $this->entityComboboxField(
			'authors',
			'libresciencetools-source-field-authors',
			$this->agentClassIds(),
			true,
			[
				'default' => (string)( $record['authors'] ?? '' ),
				'help' => $help,
				// Authors are optional: a text of unknown authorship is
				// legitimate (title is the only required field).
				'required' => false,
				// A picked group-of-humans is expanded to its members
				// client-side by entitysuggest.js (the server repeats the
				// expansion at save time).
				'cssclass' => 'wb-entity-combobox wb-entity-combobox-multi wb-entity-combobox-expand-groups',
			]
		);
		return $fields;
	}

	/**
	 * Source-language combobox (all MediaWiki-supported languages): the
	 * chosen BCP-47 code is written as a `language` statement AND is the
	 * term language the item label/description are stored under — a French
	 * source gets an `fr` label, not `en`. Defaults to `en` (the historical
	 * label language); every class exposes it (a source's language is
	 * optional metadata).
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	/**
	 * The language field group (all non-law classes):
	 *
	 *  - `language` — the PRIMARY source language, a combobox over the
	 *    committed ISO 639 catalog (ISO 639-1 + 639-2/B + 639-2/T, labelled
	 *    "en — English" so it partial-matches the code AND the English name),
	 *    plus an "Other" option revealing the free-text `otherLanguage`.
	 *  - `additionalLanguages` — a comma-separated multi-value combobox
	 *    (`wb-language-combobox-multi` + `resources/languagemulti.js`): one
	 *    `language` statement per picked code.
	 *  - `labelLanguage` — the term language the item label/description are
	 *    stored under, default `en` (a French-language book can carry an
	 *    English label). Kept SEPARATE from the source language(s).
	 *
	 * The `language` fields are citable metadata (CSL `language`); they never
	 * drive the term language.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function languageFieldSpec( array $record ): array {
		$catalog = \LibreScienceTools\Spec\LanguageCatalog::options();

		// Primary language: a stored value outside the catalog (a previous
		// "Other" free text) prefills the Other mode + the free-text box.
		$primary = trim( (string)( $record['language'] ?? '' ) );
		$otherDefault = '';
		if ( $primary === \LibreScienceTools\Flow\SourceFlowService::OTHER_LANGUAGE ) {
			$otherDefault = trim( (string)( $record['otherLanguage'] ?? '' ) );
		} elseif ( $primary !== '' && !\LibreScienceTools\Spec\LanguageCatalog::isKnown( $primary ) ) {
			$otherDefault = $primary;
			$primary = \LibreScienceTools\Flow\SourceFlowService::OTHER_LANGUAGE;
		}
		if ( $primary === '' ) {
			// The historical default: English.
			$primary = 'en';
		}

		$primaryOptions = $catalog;
		$primaryOptions[ $this->msg( 'libresciencetools-source-field-language-other' )->text() ]
			= \LibreScienceTools\Flow\SourceFlowService::OTHER_LANGUAGE;

		// The term language must be a language MediaWiki stores terms under —
		// the ISO catalog is broader (e.g. 639-2-only codes) and would not
		// necessarily be a valid term language. Offer MediaWiki's own set
		// (DEFINED), English names, code-labelled like the source catalog.
		$labelOptions = [];
		foreach ( \MediaWiki\MediaWikiServices::getInstance()
			->getLanguageNameUtils()->getLanguageNames( 'en' ) as $code => $name ) {
			$labelOptions[ $code . \LibreScienceTools\Spec\LanguageCatalog::LABEL_SEPARATOR . $name ] = $code;
		}

		return [
			'language' => [
				'type' => 'combobox',
				'label-message' => 'libresciencetools-source-field-language',
				'help-message' => 'libresciencetools-source-field-language-help',
				'options' => $primaryOptions,
				'default' => $primary,
			],
			'otherLanguage' => [
				'type' => 'text',
				'label-message' => 'libresciencetools-source-field-language-other-value',
				'default' => $otherDefault,
				'maxlength' => 100,
				'hide-if' => [ '!==', 'language', \LibreScienceTools\Flow\SourceFlowService::OTHER_LANGUAGE ],
			],
			'additionalLanguages' => [
				'type' => 'combobox',
				'label-message' => 'libresciencetools-source-field-additionallanguages',
				'help-message' => 'libresciencetools-source-field-additionallanguages-help',
				'options' => $catalog,
				'cssclass' => 'wb-language-combobox-multi',
				'default' => (string)( $record['additionalLanguages'] ?? '' ),
			],
			'labelLanguage' => [
				'type' => 'combobox',
				'label-message' => 'libresciencetools-source-field-labellanguage',
				'help-message' => 'libresciencetools-source-field-labellanguage-help',
				'options' => $labelOptions,
				'default' => (string)( $record['labelLanguage'] ?? 'en' ),
			],
		];
	}

	/** @return array<string,mixed> */
	private function issuedYearFieldSpec( array $record ): array {
		return [ 'issuedYear' => [
			'type' => 'text',
			'label-message' => 'libresciencetools-field-year',
			'default' => (string)( $record['issuedYear'] ?? '' ),
			'maxlength' => 4,
		] ];
	}

	/**
	 * Whether the current class exposes the authors field (the API contract
	 * in SourceFieldMap is the single source of truth). The legal texts do
	 * not — the court / jurisdiction carry the attribution.
	 */
	private function classExposesAuthors(): bool {
		return SourceFieldMap::acceptsField(
			SourceFieldMap::apiKey( (string)$this->currentClassKey ),
			'authors'
		);
	}

	/** Whether the class's contract exposes the abstract field. */
	protected function classExposesAbstract(): bool {
		return SourceFieldMap::acceptsField(
			SourceFieldMap::apiKey( (string)$this->currentClassKey ),
			'abstract'
		);
	}

	/** Whether the class's contract exposes the editors field. */
	private function classExposesEditors(): bool {
		return SourceFieldMap::acceptsField(
			SourceFieldMap::apiKey( (string)$this->currentClassKey ),
			'editors'
		);
	}

	/**
	 * The editors field: the same person-name panel as the authors, writing
	 * into `editors` (each confirmed editor becomes one statement). An
	 * entity combobox over agent-class items stays for direct Q-ids.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	private function editorsFieldSpec( array $record ): array {
		$fields = \LibreScienceTools\Fields\PersonPanelFields::spec(
			'editor',
			'editor',
			'wpeditors',
			[
				'names' => 'libresciencetools-source-field-editornames',
				'namesHelp' => 'libresciencetools-source-field-editornames-help',
				'search' => 'libresciencetools-source-field-editorsearch',
			],
			$this->getContext(),
			$record
		);
		$fields += $this->entityComboboxField(
			'editors',
			'libresciencetools-source-field-editors',
			$this->agentClassIds(),
			true,
			[
				'default' => (string)( $record['editors'] ?? '' ),
				'help-message' => 'libresciencetools-source-field-editors-help',
				'required' => false,
				'cssclass' => 'wb-entity-combobox wb-entity-combobox-multi',
			]
		);
		return $fields;
	}

	/**
	 * The abstract field: a language + text row list (the shared language-text
	 * cloner), submitted as `wpabstract[i][language|text]`. The rows become
	 * one monolingualtext statement per language; the Source: page section
	 * renders them. A fetched shorthand abstract prefills the source-language
	 * row.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	private function abstractFieldSpec( array $record ): array {
		if ( ( $this->config->sourcePropertyIds()['abstract'] ?? null ) === null ) {
			return [];
		}
		$languageNames = \MediaWiki\MediaWikiServices::getInstance()
			->getLanguageNameUtils()
			->getLanguageNames();
		$cloner = \LibreScienceTools\Fields\TranslationCloner::spec(
			array_flip( $languageNames ),
			[
				'add' => 'libresciencetools-add-abstract-add',
				'delete' => 'libresciencetools-add-abstract-delete',
				'language' => 'libresciencetools-add-abstract-language',
				'text' => 'libresciencetools-add-abstract-text',
			],
			'text'
		);
		$cloner['default'] = $this->abstractFormRows( $record );
		return [ 'abstract' => $cloner ];
	}

	/**
	 * The abstract cloner's prefill rows: the record's rows, or a fetched
	 * shorthand string as one row in the source language.
	 *
	 * @param array<string,mixed> $record
	 * @return array<int,array{language:string,text:string}>
	 */
	private function abstractFormRows( array $record ): array {
		$abstract = $record['abstract'] ?? null;
		if ( is_array( $abstract ) ) {
			$rows = [];
			foreach ( $abstract as $row ) {
				if ( !is_array( $row ) ) {
					continue;
				}
				$rows[] = [
					'language' => (string)( $row['language'] ?? '' ),
					'text' => (string)( $row['text'] ?? '' ),
				];
			}
			return $rows;
		}
		if ( is_string( $abstract ) && trim( $abstract ) !== '' ) {
			return [ [
				'language' => \LibreScienceTools\Spec\AbstractValue::defaultLanguage( $record ),
				'text' => trim( $abstract ),
			] ];
		}
		return [];
	}

	/**
	 * The source-language abstract text for the content step: the matching
	 * row's text when the record carries rows, else the shorthand string.
	 *
	 * @param array<string,mixed> $record
	 */
	private function abstractContentText( array $record ): string {
		$abstract = $record['abstract'] ?? null;
		if ( is_array( $abstract ) ) {
			$language = \LibreScienceTools\Spec\AbstractValue::defaultLanguage( $record );
			foreach ( $abstract as $row ) {
				if ( is_array( $row )
					&& strcasecmp( (string)( $row['language'] ?? '' ), $language ) === 0
				) {
					return (string)( $row['text'] ?? '' );
				}
			}
			return '';
		}
		return is_string( $abstract ) ? $abstract : '';
	}

	/**
	 * Court combobox (legalCase): an entity combobox over agent-class items
	 * (courts are organizations).
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	private function courtFieldSpec( array $record ): array {
		return $this->entityComboboxField(
			'court',
			'libresciencetools-source-field-court',
			$this->agentClassIds(),
			false,
			[
				'default' => (string)( $record['court'] ?? '' ),
				'help-message' => 'libresciencetools-source-field-court-help',
			]
		);
	}

	/**
	 * Territorial-jurisdiction fields (the legal texts): the OSM
	 * place-of-birth pattern, extended to MULTIPLE jurisdictions — a
	 * Nominatim search combobox (osmsuggest.js, cssclass wb-osm-combobox)
	 * whose value is a comma-separated list of `node|way|relation/<id>`
	 * external-ids, plus the parallel hidden JSON label map the JS fills on
	 * pick (id => display name; rendered by {{#osm-place:jurisdiction}}).
	 *
	 * The `international` checkbox REPLACES the jurisdiction: an
	 * international treaty/legislation/bill/legal case has no single
	 * territorial jurisdiction. Checking it hides (and server-side clears)
	 * the jurisdiction fields and writes the boolean marker instead.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	private function jurisdictionFieldSpec( array $record ): array {
		return [
			'international' => [
				'type' => 'check',
				// Per-class wording ("This is an international treaty", …).
				'label-message' => 'libresciencetools-source-field-international-' . $this->currentClassKey,
				'default' => !empty( $record['international'] ),
				'help-message' => 'libresciencetools-source-field-international-help',
			],
			'territorialJurisdiction' => [
				'type' => 'combobox',
				'options' => [],
				'label-message' => 'libresciencetools-source-field-jurisdiction',
				'cssclass' => 'wb-osm-combobox wb-osm-combobox-multi',
				'default' => (string)( $record['territorialJurisdiction'] ?? '' ),
				'help-message' => 'libresciencetools-source-field-jurisdiction-help',
				'hide-if' => [ '===', 'international', '1' ],
			],
			'territorialJurisdictionLabel' => [
				'type' => 'hidden',
				'default' => (string)( $record['territorialJurisdictionLabel'] ?? '' ),
				'maxlength' => 2000,
			],
		];
	}

	/** @return array<string,mixed> */
	private function durationFieldSpec( array $record ): array {
		$seconds = (int)( $record['durationSeconds'] ?? 0 );
		return [ 'duration' => [
			'type' => 'text',
			'label-message' => 'libresciencetools-source-field-duration',
			'default' => $seconds > 0 ? Duration::formatSeconds( $seconds ) : '',
			'placeholder' => 'MM:SS or HH:MM:SS',
			'maxlength' => 12,
			'help' => $this->msg( 'libresciencetools-source-field-duration-help' )->parse(),
		] ];
	}

	/** @return array<string,mixed> */
	private function urlFieldSpec( array $record ): array {
		return [ 'url' => [
			'type' => 'url',
			'label-message' => 'libresciencetools-source-field-url',
			'default' => (string)( $record['url'] ?? '' ),
			'maxlength' => 250,
		] ];
	}

	/**
	 * Journal field (entity-only, scholarlyArticle): an entity combobox
	 * referencing an existing journal item — the container-title analogue of
	 * the publisher field. A harvested STRING container title (e.g. "Nature"
	 * from Wikidata's P1433) is resolved to a local item — exact label match
	 * or a fuzzy match (autofill-confirm: the field is prefilled with a
	 * "we think this corresponds to …" banner); otherwise the string is
	 * shown as context with a "create the item first" hint. The submitted
	 * value must be an item id.
	 *
	 * @return array<string,mixed>
	 */
	private function journalFieldSpec( array $record ): array {
		$harvested = (string)( $record['containerTitle'] ?? '' );
		$default = '';
		$help = '';
		if ( $harvested !== '' && preg_match( '/^Q[1-9]\d*$/i', $harvested ) !== 1 ) {
			$resolved = $this->resolveEntityField( $harvested );
			if ( $resolved !== null ) {
				$default = $resolved['id'];
				$help = $this->entityConfirmHtml(
					'wpjournal',
					$this->msg( 'libresciencetools-source-field-journal' )->text(),
					$harvested,
					$resolved['label'],
					$resolved['id']
				);
			} else {
				// Plain text, HTML-escaped: the value comes from an external
				// API and must never inject markup.
				$help = htmlspecialchars(
					$this->msg( 'libresciencetools-source-field-journal-unresolved', $harvested )->text()
				);
			}
		} elseif ( $harvested !== '' ) {
			$default = $harvested;
		}
		// A journal is a periodical but the instance has no journal items
		// classified under the `scholarly journal` class (Q1731 was created
		// with the vocabulary, never used): include the source classes too,
		// so an existing periodical-like item can actually be picked. The
		// submitted value is validated as an item id by the flow service.
		$field = EntityCombobox::spec(
			'libresciencetools-source-field-journal',
			$this->mergedClassScope(
				$this->classScope( $this->config->scholarlyJournalClass() ),
				array_values( $this->config->sourceClasses() )
			),
			false,
			[
				'default' => $default,
				'help' => $this->msg( 'libresciencetools-source-field-journal-help' )->parse(),
			]
		);
		if ( $help !== '' ) {
			$field['help'] .= ' ' . $help;
		}
		return $field;
	}

	/**
	 * Publisher field (entity-only, issue #35): an entity combobox
	 * referencing an existing publisher item. A harvested STRING publisher
	 * (Open Library etc.) is resolved to a local item — exact label match
	 * or a fuzzy match (autofill-confirm: the field is prefilled with a
	 * "we think this corresponds to …" banner); otherwise the string is
	 * shown as context with a "create the item first" hint (AddSoftware
	 * harvested-fact pattern) — the submitted value must be an item id.
	 *
	 * @return array<string,mixed>
	 */
	private function publisherFieldSpec( array $record ): array {
		$harvested = (string)( $record['publisher'] ?? '' );
		$default = '';
		$help = '';
		if ( $harvested !== '' && preg_match( '/^Q[1-9]\d*$/i', $harvested ) !== 1 ) {
			$resolved = $this->resolveEntityField( $harvested );
			if ( $resolved !== null ) {
				$default = $resolved['id'];
				$help = $this->entityConfirmHtml(
					'wppublisher',
					$this->msg( 'libresciencetools-field-publisher' )->text(),
					$harvested,
					$resolved['label'],
					$resolved['id']
				);
			} else {
				// Plain text, HTML-escaped: the value comes from an external
				// API and must never inject markup.
				$help = htmlspecialchars(
					$this->msg( 'libresciencetools-source-field-publisher-unresolved', $harvested )->text()
				);
			}
		} elseif ( $harvested !== '' ) {
			$default = $harvested;
		}
		// Publishers in the current data are organizations (the publisher
		// class Q1730 has no items), so the scope must include the agent
		// classes as well — otherwise the combobox searches a class with
		// zero members and never suggests anything.
		$field = EntityCombobox::spec(
			'libresciencetools-field-publisher',
			$this->mergedClassScope(
				$this->classScope( $this->config->publisherClass() ),
				$this->agentClassIds()
			),
			false,
			[
				'default' => $default,
				'help' => $this->msg( 'libresciencetools-source-field-publisher-help' )->parse(),
			]
		);
		if ( $help !== '' ) {
			$field['help'] .= ' ' . $help;
		}
		return $field;
	}

	/**
	 * Union of several class scopes: empty ids dropped, order kept, deduped.
	 * The entitysearch filter accepts a pipe-separated list, so a field whose
	 * vocabulary class exists but has no items can also match the class(es)
	 * the existing items actually carry (e.g. publishers are organizations,
	 * journals are currently source classes).
	 *
	 * @param string[] ...$scopes
	 * @return string[]
	 */
	private function mergedClassScope( array ...$scopes ): array {
		return array_values( array_unique( array_filter( array_merge( ...$scopes ) ) ) );
	}

	/**
	 * Access field group (issue #35): an `accessMode` toggle between
	 *  - url      — a non-direct access URL (landing page), no license;
	 *  - download — a direct download link, auto-fetched and saved server-side;
	 *  - file     — a local file from the browser;
	 *  - na       — not applicable (access only via archives, physical
	 *               copies, …): no access statement is written.
	 * The download/file modes expand the `license` field (entity combobox,
	 * reusing the P275-aligned license property — options from the seed's
	 * known license items, Special:Upload-style) with the copyright warning.
	 * The `internalUse` checkbox ("No public licence (internal use only)")
	 * replaces that licence: the server records "All rights reserved" and
	 * gates the bytes to logged-in readers (Spec\InternalFile).
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function accessFieldSpec( array $record ): array {
		// Multi-access editor: a repeatable list of URL/file entries with a
		// per-entry licence or "No public access" flag and an optional
		// archived-text subpage for URL entries. The JS module owns the
		// dialog/list; the hidden field carries the JSON payload.
		$entries = \LibreScienceTools\Spec\AccessEntries::normalize(
			$record['accessEntries'] ?? []
		);
		$json = (string)json_encode( $entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$this->getOutput()->addJsConfigVars( 'wbAccessLicenseOptions', $this->config->licenseItems() );
		$this->getOutput()->addJsConfigVars( 'wbAccessLicenseClass', $this->config->softwareLicenseClass() ?? '' );
		$this->getOutput()->addJsConfigVars(
			'wbAccessLanguageOptions',
			\LibreScienceTools\Spec\LanguageCatalog::options()
		);
		$this->getOutput()->addModules( 'ext.libreScienceTools.accesseditor' );
		$html = '<div class="wb-access-editor" data-field="accessEntries">'
			. '<div class="wb-access-list"></div>'
			// The editor JS mounts an OOUI ButtonWidget here (the form's own
			// button primitive; a raw <button> did not match the form).
			. '<span class="wb-access-add-mount"></span>'
			. '</div>';
		return [
			'accessEntries' => [
				'type' => 'hidden',
				'id' => 'wpaccessEntries',
				'default' => $json,
			],
			'accessEditor' => [
				'type' => 'info',
				'raw' => true,
				'default' => $html,
			],
			// Compatibility: the pre-multi-access fields stay in the form's
			// field list (hidden) so older clients/E2E POSTs still reach
			// beforeCreate/flowRecord's legacy fallback. The new editor's
			// accessEntries takes precedence when non-empty.
			'accessMode' => [ 'type' => 'hidden', 'default' => (string)( $record['accessMode'] ?? '' ) ],
			'accessUrl' => [ 'type' => 'hidden', 'default' => (string)( $record['accessUrl'] ?? '' ) ],
			'downloadUrl' => [ 'type' => 'hidden', 'default' => (string)( $record['downloadUrl'] ?? '' ) ],
			'license' => [ 'type' => 'hidden', 'default' => (string)( $record['license'] ?? '' ) ],
			'internalUse' => [ 'type' => 'hidden', 'default' => !empty( $record['internalUse'] ) ? '1' : '' ],
		];
	}
	/**
	 * Parent-class combobox for child classes (bookExcerpt→book,
	 * youtubeVideo→youtubeChannel, webpage→website), with the
	 * "not yet imported? import it yourself" line.
	 *
	 * On the webpage URL-first flow the record may carry the site-root
	 * inference: parentConfirm (a match — the combobox is prefilled with a
	 * "we think this corresponds to …" banner) or parentUnresolved (no
	 * record — a "create the website first" hint; the field stays required).
	 *
	 * @return array<string,mixed>
	 */
	private function parentFieldSpec( array $record ): array {
		$parentKey = $this->config->sourceParents()[$this->currentClassKey] ?? null;
		if ( $parentKey === null ) {
			return [];
		}
		$parentLabel = $this->msg( 'libresciencetools-source-class-' . $parentKey )->text();
		$root = isset( $record['parentUnresolved'] ) && is_array( $record['parentUnresolved'] )
			? (string)( $record['parentUnresolved']['root'] ?? '' )
			: '';
		$help = $this->msg( 'libresciencetools-source-parent-help', $parentLabel )->parse();
		// "Create it now" is ALWAYS available: the pop-up runs the real
		// parent AddSource flow (website: root metadata auto-fetch; book/
		// YouTube: search first; legislation: manual) and fills the field
		// with the created Q-id.
		$help .= ' ' . $this->parentCreateLink( 'parent', $parentKey, $parentLabel, $root );

		if ( isset( $record['parentConfirm'] ) && is_array( $record['parentConfirm'] ) ) {
			$confirm = $record['parentConfirm'];
			$help .= ' ' . $this->entityConfirmHtml(
				'wpparent',
				$this->msg( 'libresciencetools-source-field-parent' )->text(),
				(string)( $confirm['fetched'] ?? '' ),
				(string)( $confirm['label'] ?? '' ),
				(string)( $confirm['id'] ?? '' )
			);
		}

		return $this->entityComboboxField(
			'parent',
			'libresciencetools-source-field-parent',
			$this->classScope( $this->config->sourceClasses()[$parentKey] ?? null ),
			// Multiple parents: an item can be part of several works
			// (comma-separated; one `part of` statement per id).
			true,
			[
				'default' => (string)( $record['parent'] ?? '' ),
				'help' => $help,
				'required' => true,
			]
		);
	}


	protected function classOptions(): array {
		$key = $this->currentClassKey;
		$id = $this->config->sourceClasses()[$key] ?? null;
		return $id === null ? [] : [ $key => $id ];
	}

	protected function defaultClassItemId( array $record ): ?string {
		return $this->config->sourceClasses()[$this->currentClassKey] ?? null;
	}

	protected function executeManual(): void {
		// The website-vs-webpage explanation lives on the URL entry page
		// (the /website and /webpage first step); the manual form itself is
		// reached from there (or directly via /manual) and needs no banner.
		parent::executeManual();
	}

	// ------------------------------------------------------------- "Add more"
	// The legal-provision form supports rapid clause entry: the "Add more"
	// button creates the provision + its Source: page, then reopens this form
	// with the PARENT legislation preserved (the reference code and the clause
	// text reset) and the success popup (the content pages' pattern).

	/** @return array<string,mixed> */
	protected function manualExtraSubmits(): array {
		if ( $this->currentClassKey !== 'law' ) {
			return [];
		}
		return [ 'addMore' => [
			'type' => 'submit',
			'buttonlabel-message' => 'libresciencetools-add-more',
			'buttonlabel' => $this->msg( 'libresciencetools-add-more' )->text(),
		] ];
	}

	protected function addMoreReturnStep(): ?string {
		return $this->currentClassKey === 'law' ? 'manual' : null;
	}

	/** @return string[] */
	protected function addMoreCarryFields(): array {
		return $this->currentClassKey === 'law' ? [ 'parent' ] : [];
	}

	protected function addMoreEditUrl( string $itemId ): ?string {
		if ( $this->currentClassKey !== 'law' ) {
			return parent::addMoreEditUrl( $itemId );
		}
		// The fromaddmore marker makes the Update form return to the reopened
		// law form (with the parent carried) on submit/cancel — the user keeps
		// adding after correcting the provision.
		$query = [ 'fromaddmore' => '1' ];
		$parent = trim( (string)$this->getRequest()->getVal( 'parent', '' ) );
		if ( $parent !== '' ) {
			$query['parent'] = $parent;
		}
		return \MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'UpdateSource', $itemId )->getFullURL( $query );
	}

	protected function addMoreEditLabelKey(): string {
		return $this->currentClassKey === 'law'
			? 'libresciencetools-update-button'
			: parent::addMoreEditLabelKey();
	}

	/**
	 * The popup's "Copy internal citation" action applies to the source
	 * classes (the Source: page action); the AddSource flow's class is a
	 * source class.
	 */
	protected function addMoreInternalCitation( string $itemId ): bool {
		return $this->currentClassKey !== null
			&& isset( $this->config->sourceClasses()[$this->currentClassKey] );
	}

	/**
	 * The Update form's addmore return: back to the reopened law form with
	 * the parent legislation carried (the create-time "Add more" URL shape).
	 *
	 * @param array<string,string> $carry
	 */
	protected function updateAddMoreReturnUrl( array $carry = [] ): ?string {
		if ( $this->currentClassKey !== 'law' ) {
			return null;
		}
		$params = [ 'addmore' => '1' ];
		$parent = trim( (string)( $carry['parent'] ?? '' ) );
		if ( $parent !== '' ) {
			$params['parent'] = $parent;
		}
		return \MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'AddSource', 'law/manual' )->getFullURL( $params );
	}

	// ------------------------------------------------------------- classic page
	// The base afterCreate() writes a sitelinked Source:<label> page (the
	// issue-#26 AddSoftware pattern); this class declares the page facts.
	// bookExcerpt gets NO page — it is part of a book.

	/** Per-class template transcluded by the Source: page skeleton. */
	private const SOURCE_PAGE_TEMPLATES = [
		'book' => 'Book',
		'scholarlyArticle' => 'ScholarlyArticle',
		'website' => 'Website',
		'song' => 'Song',
		'film' => 'Film',
		'video' => 'Video',
		'youtubeChannel' => 'YouTubeChannel',
		'youtubeVideo' => 'YouTubeVideo',
		'webpage' => 'Webpage',
		// Zotero-aligned batch.
		'newspaperArticle' => 'NewspaperArticle',
		'magazineArticle' => 'MagazineArticle',
		'conferencePaper' => 'ConferencePaper',
		'report' => 'Report',
		'document' => 'Document',
		'thesis' => 'Thesis',
		'manuscript' => 'Manuscript',
		'patent' => 'Patent',
		'legalCase' => 'LegalCase',
		'legislation' => 'Legislation',
		'bill' => 'Bill',
		'treaty' => 'Treaty',
		'interview' => 'Interview',
		'map' => 'Map',
		'presentation' => 'Presentation',
		'dataset' => 'Dataset',
		'transcript' => 'Transcript',
		'text' => 'Text',
		'law' => 'Law',
	];

	protected function pageNamespace(): ?int {
		return defined( 'NS_SOURCE' ) ? NS_SOURCE : null;
	}

	/**
	 * No classic page for bookExcerpt (a part of a book, not a standalone
	 * work); every other source class gets a Source: page.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function pageTitleForRecord( array $record ): ?Title {
		if ( $this->currentClassKey === 'bookExcerpt' ) {
			return null;
		}
		return parent::pageTitleForRecord( $record );
	}

	/**
	 * Whether the flow archives the fetched page text. Add-only: the Update
	 * pages have no afterCreate step, so the checkbox is suppressed there.
	 */
	protected function archivesPageText(): bool {
		return true;
	}

	/**
	 * A webpage (opt-in checkbox, default on) is fetched and its text
	 * archived as the `Source:<label>/archivedText` wikitext subpage.
	 * Best-effort: a failed fetch/conversion never blocks the item or its
	 * classic page (SourceArchive logs and returns false).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function afterCreate( string $itemId, array $record ): ?string {
		$redirect = parent::afterCreate( $itemId, $record );

		if ( $this->currentClassKey === 'webpage' && !empty( $record['archiveText'] ) ) {
			$url = trim( (string)( $record['url'] ?? '' ) );
			$sourceTitle = $this->pageTitleForRecord( $record );
			if ( $url !== '' && $sourceTitle !== null && $sourceTitle->exists() ) {
				\LibreScienceTools\SourceArchive\SourceArchive::create(
					$sourceTitle,
					$url,
					$this->getContext(),
					$this->getUser()
				);
			}
			if ( !empty( $record['accessEntries'] ) ) {
				try {
					$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $itemId ) );
					if ( $item instanceof Item ) {
						$this->archiveAccessEntries( $item, $record );
					}
				} catch ( \Throwable $e ) {
					\MediaWiki\Logger\LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
						'Access archive step failed for {id}: {error}',
						[ 'id' => $itemId, 'error' => $e->getMessage() ]
					);
				}
			}
		}
		// Reconcile the saved source's file access entries with the PDF
		// extraction state: attach an existing companion's `extracted text`
		// qualifier now, or enqueue an extraction job carrying this source
		// id (best-effort; never fails the save). Runs LAST so no later
		// item save in afterCreate can overwrite the qualifier.
		\LibreScienceTools\Pdf\PdfTextExtractor::reconcileSourceExtractions(
			$itemId,
			$this->config,
			$this->getUser()
		);
		return $redirect;
	}

	protected function pageTemplate(): string {
		return self::SOURCE_PAGE_TEMPLATES[$this->currentClassKey] ?? '';
	}

	/**
	 * Source: page skeleton — prose lives on the page, facts in the item.
	 * The shared Spec\SourcePageSkeleton owns the class→section map so the
	 * browser form and the API/MCP create path render the same body.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function pageSkeleton( array $record, bool $withMarker = false ): string {
		return \LibreScienceTools\Spec\SourcePageSkeleton::render(
			$this->currentClassKey,
			$record,
			$this->pageTemplate(),
			fn ( string $key ): string => $this->msg( $key )->text(),
			$withMarker ? $this->pagePendingMarker() : ''
		);
	}

	// ------------------------------------------------------------- validation

	/**
	 * Cross-field validation before creation (review AND manual paths):
	 * duration format, author entities (≥1, agent-class), parent item
	 * (child classes: exists and is instance of the parent class), and the
	 * YouTube id derived from the URL when not typed. Book excerpts also
	 * auto-generate their description and infer year/authors from the parent
	 * book when left blank (BEFORE the author validation, so an inferred
	 * author set passes). Returning a non-null string aborts the creation
	 * with the message as a form error.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function beforeCreate( array &$record ): ?string {
		// A legal provision: validate the added-translation rows up front so
		// a bad row surfaces as a form error (the flow service's prepare()
		// is the single normalizer; this is a read-only probe on a copy).
		if ( $this->currentClassKey === 'law' ) {
			$error = $this->validateLawField( $record );
			if ( $error !== null ) {
				return $error;
			}
		}
		$rawDuration = trim( (string)( $record['duration'] ?? '' ) );
		if ( $rawDuration !== '' ) {
			$seconds = Duration::parseSeconds( $rawDuration );
			if ( $seconds === null ) {
				return $this->msg( 'libresciencetools-source-error-duration' )->text();
			}
			$record['durationSeconds'] = $seconds;
		}

		// Legal texts: the international checkbox REPLACES the territorial
		// jurisdiction — an international text has no single jurisdiction, so
		// the fields are cleared (the boolean marker is written by the flow
		// service).
		$international = !empty( $record['international'] );
		$record['international'] = $international ? '1' : '';
		if ( $international ) {
			$record['territorialJurisdiction'] = '';
			$record['territorialJurisdictionLabel'] = '';
		} else {
			// Territorial jurisdiction: the multi combobox stores a
			// comma-separated list of node|way|relation/<id>; a raw place
			// name must not pass (the user must confirm suggestions). The
			// label map is pruned to the ids actually present.
			$rawJurisdiction = trim( (string)( $record['territorialJurisdiction'] ?? '' ) );
			if ( $rawJurisdiction !== '' && !JurisdictionList::allValid( $rawJurisdiction ) ) {
				return $this->msg( 'libresciencetools-source-error-jurisdiction' )->text();
			}
			$jurisdictionIds = JurisdictionList::split( $rawJurisdiction );
			$record['territorialJurisdiction'] = implode( ', ', $jurisdictionIds );
			$labels = JurisdictionList::labels(
				(string)( $record['territorialJurisdictionLabel'] ?? '' ),
				$jurisdictionIds
			);
			$record['territorialJurisdictionLabel'] = JurisdictionList::encodeLabels( $labels );
		}

		// Access: the multi-entry editor owns the access URL/file statements.
		// The JSON hidden field is normalized here; an invalid entry aborts
		// with a form error (never silent). The legacy single-access path is
		// kept for the API and older forms.
		$entries = \LibreScienceTools\Spec\AccessEntries::normalize( $record['accessEntries'] ?? [] );
		$useLegacyAccess = !$this->isUpdateFlow()
			&& $entries === []
			&& $this->hasLegacyAccessFields( $record );
		if ( array_key_exists( 'accessEntries', $record ) && !$useLegacyAccess ) {
			$record['accessEntries'] = $entries;
			$error = \LibreScienceTools\Spec\AccessEntries::validate( $entries, $this->config );
			if ( $error !== null ) {
				return $error;
			}
			$error = \LibreScienceTools\Spec\AccessEntries::applyFileMarkers( $entries, $this->getUser() );
			if ( $error !== null ) {
				return $error;
			}
			// Semantic access-file entities: create/reuse the sitelinked
			// item per file and stamp its id on the entry. The pure flow
			// service then writes `has access file`; without the vocabulary
			// it falls back to the legacy `file` URL statement.
			$error = \LibreScienceTools\Spec\AccessEntries::resolveFileItems(
				$entries,
				$this->config,
				$this->getUser(),
				$this->msg( 'libresciencetools-access-file-item-edit-summary' )->inContentLanguage()->text()
			);
			if ( $error !== null ) {
				return $error;
			}
			$record['accessEntries'] = $entries;
			foreach ( [ 'accessMode', 'accessUrl', 'downloadUrl', 'fileTitle', 'license', 'internalUse' ] as $legacyKey ) {
				$record[$legacyKey] = '';
			}
		} else {
			$error = $this->validateAccessField( $record );
			if ( $error !== null ) {
				return $error;
			}
		}

		// bookExcerpt: description autogen + year/authors from the parent
		// book when blank — before validateAuthors (blank authors must be
		// inferred, not rejected).
		if ( $this->currentClassKey === 'bookExcerpt' ) {
			$error = $this->fillBookExcerptFromParent( $record );
			if ( $error !== null ) {
				return $error;
			}
		}

		// Author-name panel: turn the confirmed names into Person items and
		// merge their ids into `authors` BEFORE the author validation. Every
		// name must carry an explicit reuse/create/skip/update decision; a
		// missing decision is a form error (never an inferred match).
		$error = $this->applyPersonPanel( 'author', $record, false );
		if ( $error !== null ) {
			return $error;
		}
		$error = $this->applyPersonPanel( 'editor', $record, false );
		if ( $error !== null ) {
			return $error;
		}
		$error = $this->expandAuthorGroups( $record );
		if ( $error !== null ) {
			return $error;
		}

		$error = $this->validateAuthors( $record );
		if ( $error !== null ) {
			return $error;
		}

		// Derive the YouTube identifier from the URL when not typed.
		if ( $this->currentClassKey === 'youtubeChannel' && empty( $record['youtubeChannelId'] ) ) {
			$record['youtubeChannelId'] = YouTubeProvider::extractChannelId( (string)( $record['url'] ?? '' ) ) ?? '';
		}
		if ( $this->currentClassKey === 'youtubeVideo' && empty( $record['youtubeVideoId'] ) ) {
			$record['youtubeVideoId'] = YouTubeProvider::extractVideoId( (string)( $record['url'] ?? '' ) ) ?? '';
		}

		$parentError = $this->validateParent( $record );
		if ( $parentError !== null ) {
			return $parentError;
		}

		// Early flow-service validation: the systematic abstract/summary
		// step must not defer a FACT error (bad year, bad duration, unknown
		// author class, …) to the final create. This is a read-only probe on
		// a copy — the create path runs prepare() again on the real record.
		$probe = $this->flowRecord( $record );
		$classKey = \LibreScienceTools\Flow\SourceFieldMap::apiKey( $this->currentClassKey );
		$flowError = $this->sourceFlow()->prepare( $classKey, $probe, true );
		if ( $flowError !== null ) {
			// Same wrapper the final create path uses, so the record form
			// shows the familiar "Creating the item failed (…)" message.
			return $this->msg( 'libresciencetools-extcreate-error', 'InvalidArgumentException', $flowError )->text();
		}
		return null;
	}

	/**
	 * Access field validation + upload (issue #35): in the `url` mode only
	 * the URL field exists (validated by the form's url type); the
	 * `download` and `file` modes require a license entity and produce the
	 * uploaded file (server-side fetch for download, browser file for file),
	 * stored as File:<label>.<ext> with auto-generated page text — the
	 * original filename is ignored. Mutates $record: accessMode normalized,
	 * license serialized, fileTitle set on upload.
	 *
	 * @param array<string,mixed> $record
	 * @return string|null error message, or null to proceed
	 */
	protected function validateAccessField( array &$record ): ?string {
		$mode = (string)( $record['accessMode'] ?? 'url' );
		if ( !in_array( $mode, [ 'url', 'download', 'file', 'na' ], true ) ) {
			$mode = 'url';
		}
		$record['accessMode'] = $mode;
		// The 'na' mode (access only via archives, physical copies, …) and
		// the plain 'url' mode need no license and no upload. A leftover
		// internal checkbox value from an earlier file-mode step is ignored.
		if ( $mode === 'url' || $mode === 'na' ) {
			$record['internalUse'] = '';
			return null;
		}

		// Copyright-restricted copy: no public licence. The licence fact is
		// "All rights reserved" (resolved from the seeded licence map), not a
		// user choice; the media gate uses the filesystem marker written by
		// performAccessUpload().
		$internal = !empty( $record['internalUse'] );
		$record['internalUse'] = $internal ? '1' : '';
		if ( $internal ) {
			$allRights = InternalFile::allRightsReservedLicenseId( $this->config );
			if ( $allRights === null ) {
				return $this->msg( 'libresciencetools-source-error-internal-license' )->text();
			}
			$record['license'] = $allRights;
		} else {
			$licenseId = trim( (string)( $record['license'] ?? '' ) );
			$licenseItem = $this->parseItemId( $licenseId );
			if ( $licenseItem === null ) {
				return $this->msg( 'libresciencetools-source-error-license' )->text();
			}
			$record['license'] = $licenseItem->getSerialization();
		}

		try {
			if ( $mode === 'file' ) {
				$title = $this->uploadAccessFileFromRequest( $record );
				if ( $title === null ) {
					$upload = $this->getRequest()->getUpload( 'wpaccessFile' );
					if ( $upload instanceof \MediaWiki\Request\WebRequestUpload && $upload->getSize() > 0 ) {
						return $this->msg( 'libresciencetools-source-error-access-upload', 'unsupported file type' )->text();
					}
					// No file in THIS request — the browser file was already
					// uploaded when the record-review step ran (the content
					// review step re-runs beforeCreate without re-posting the
					// file, and the record stored in the session keeps the
					// uploaded fileTitle). Keep the previous upload instead of
					// erroring — beforeCreate is idempotent across steps.
					$title = $this->sessionAccessTitle( $record );
					if ( $title === null ) {
						return $this->msg( 'libresciencetools-source-error-access-file-required' )->text();
					}
				}
			} else {
				$url = ( new FragmentSanitizer() )->validateUrl( (string)( $record['downloadUrl'] ?? '' ) );
				if ( $url === null ) {
					return $this->msg( 'libresciencetools-source-error-access-upload', 'invalid or unreachable URL' )->text();
				}
				$title = $this->uploadAccessFileFromUrl( $url, $record );
				if ( $title === null ) {
					return $this->msg( 'libresciencetools-source-error-access-upload', 'unreachable or unsupported URL' )->text();
				}
			}
		} catch ( \Throwable $e ) {
			return $this->msg( 'libresciencetools-source-error-access-upload', $e->getMessage() )->text();
		}
		if ( $title !== null ) {
			$record['fileTitle'] = $title->getDBkey();
		}
		return null;
	}

	/**
	 * The access file title recorded on an EARLIER review step (the content
	 * step re-runs beforeCreate without re-posting the browser file): the
	 * uploaded File: title, or null when the recorded title is missing or no
	 * longer exists (the caller surfaces the file-required error then).
	 *
	 * @param array<string,mixed> $record
	 */
	private function sessionAccessTitle( array $record ): ?\MediaWiki\Title\Title {
		$stored = trim( (string)( $record['fileTitle'] ?? '' ) );
		if ( $stored === '' ) {
			return null;
		}
		try {
			$title = \MediaWiki\Title\Title::makeTitle( NS_FILE, $stored );
		} catch ( \Throwable $e ) {
			return null;
		}
		return ( $title !== null && $title->exists() ) ? $title : null;
	}

	/**
	 * Local-file access upload (accessMode=file). Returns the file title, or
	 * null when no file was provided (the caller distinguishes "no file"
	 * from a failed verification).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function uploadAccessFileFromRequest( array $record ): ?\MediaWiki\Title\Title {
		$request = $this->getRequest();
		$upload = $request->getUpload( 'wpaccessFile' );
		if ( !$upload instanceof \MediaWiki\Request\WebRequestUpload
			|| $upload->getSize() <= 0 || $upload->getTempName() === ''
		) {
			return null;
		}
		$tempPath = $upload->getTempName();
		$mime = \MediaWiki\MediaWikiServices::getInstance()
			->getMimeAnalyzer()->guessMimeType( $tempPath, false );
		$destName = $this->accessDestName( $record, $upload->getName(), $mime );
		if ( $destName === '' ) {
			return null;
		}
		$base = new \MediaWiki\Upload\UploadFromFile();
		$base->initializePathInfo( $destName, $tempPath, $upload->getSize() );
		return $this->performAccessUpload( $base, $record );
	}

	/**
	 * Direct-download access upload (accessMode=download) — goes through
	 * UploadFromUrl so the instance's SSRF guards (IsUploadAllowedFromUrl)
	 * apply. Returns the file title, or null when the fetch failed.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function uploadAccessFileFromUrl( string $url, array $record ): ?\MediaWiki\Title\Title {
		if ( !\MediaWiki\Upload\UploadFromUrl::isAllowed( $this->getUser() ) ) {
			return null;
		}
		$path = parse_url( $url, PHP_URL_PATH );
		$name = $path !== false && $path !== null && $path !== '' ? basename( $path ) : 'file';
		$mime = $this->mimeFromUrl( $url );
		$destName = $this->accessDestName( $record, $name, $mime );
		if ( $destName === '' ) {
			return null;
		}
		$base = new \MediaWiki\Upload\UploadFromUrl();
		$base->initialize( $destName, $url );
		// initialize() only creates the EMPTY temp file — the download
		// itself happens in fetchFile() (UploadFromUrl streams the body and
		// follows redirects, SSRF-validating each hop). Without it
		// verifyUpload() sees a zero-size file and rejects the upload as
		// EMPTY_FILE (status 3) — the "The file could not be uploaded:
		// verifyUpload rejected (3)" regression.
		$status = $base->fetchFile();
		$tempPath = $base->getTempPath();
		if ( !$status->isGood() || $tempPath === '' || !is_file( $tempPath ) ) {
			return null;
		}
		return $this->performAccessUpload( $base, $record );
	}

	/**
	 * Best-effort remote MIME probe (HEAD) for download-mode files; '' when
	 * the probe fails (the destination-name extension fallback applies).
	 */
	private function mimeFromUrl( string $url ): string {
		try {
			$http = \MediaWiki\MediaWikiServices::getInstance()->getHttpRequestFactory()
				->create( $url, [], __METHOD__ );
			$http->execute();
			return (string)$http->getResponseHeader( 'Content-Type' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Computes the destination file name "<label>.<ext>" for the access
	 * upload: the extension comes from the original name, restricted to the
	 * instance's configured $wgFileExtensions allow-list, with a fallback to
	 * the MIME type's canonical extension. The original filename is
	 * otherwise IGNORED (the file is named after the item, issue #35).
	 * Returns '' when the format is unsupported or the label is unusable.
	 *
	 * @param array<string,mixed> $record
	 */
	private function accessDestName( array $record, string $originalName, string $mime ): string {
		$allowed = \MediaWiki\MediaWikiServices::getInstance()
			->getMainConfig()->get( 'FileExtensions' );
		$allowed = is_array( $allowed ) ? array_map( 'strtolower', $allowed ) : [];
		$ext = strtolower( (string)pathinfo( $originalName, PATHINFO_EXTENSION ) );
		if ( !in_array( $ext, $allowed, true ) ) {
			$ext = strtolower( (string)( \MediaWiki\MediaWikiServices::getInstance()
				->getMimeAnalyzer()->getExtensionFromMimeTypeOrNull( $mime ) ?? '' ) );
		}
		if ( $ext === '' || !in_array( $ext, $allowed, true ) ) {
			return '';
		}
		$label = (string)preg_replace( '/[#<>\[\]|{}:]/', '', trim( $this->primaryLabel( $record ) ) );
		$label = trim( (string)preg_replace( '/\s+/', '-', $label ) );
		if ( $label === '' ) {
			return '';
		}
		return "{$label}.{$ext}";
	}

	/**
	 * Runs verifyUpload + performUpload on a prepared UploadBase for the
	 * access file; the File: page text is auto-generated from the item label
	 * and description (the original filename is not used). Returns the file
	 * title, or null when the target already exists. A FAILED verification
	 * or upload throws — the caller (validateAccessField) surfaces the
	 * reason as a form error instead of silently dropping the file.
	 *
	 * @param array<string,mixed> $record
	 * @throws \RuntimeException when the upload is rejected
	 */
	private function performAccessUpload( \MediaWiki\Upload\UploadBase $base, array $record ): ?\MediaWiki\Title\Title {
		$title = $base->getTitle();
		if ( $title === null ) {
			return null;
		}
		$internal = !empty( $record['internalUse'] );
		if ( $title->exists() ) {
			// Idempotent: already uploaded on an earlier step — still make
			// sure the marker/category match the current record (an earlier
			// step may have failed after the upload).
			InternalFile::setInternal( $title, $internal, $this->getUser() );
			return $title;
		}
		$verify = $base->verifyUpload();
		if ( ( $verify['status'] ?? null ) !== \MediaWiki\Upload\UploadBase::OK ) {
			$details = $verify['details'] ?? [];
			$detail = is_array( $details ) && $details !== []
				? (string)( $details[0] ?? '' )
				: (string)( $verify['status'] ?? 'rejected' );
			throw new \RuntimeException( 'verifyUpload rejected (' . $detail . ')' );
		}
		$label = $this->primaryLabel( $record );
		$description = trim( (string)( $record['description'] ?? '' ) );
		// Auto-generated File: page text — description/meta-data/file name
		// come from the item, never from the original filename (issue #35).
		$pageText = $this->msg( 'libresciencetools-source-access-file-page', $label, $description )->text();
		if ( $internal ) {
			// Human-readable marker; the nginx gate uses the filesystem
			// marker written by InternalFile::setInternal() below.
			$pageText .= "\n\n[[Category:" . InternalFile::categoryName() . "]]\n";
		}
		$status = $base->performUpload(
			$this->msg( 'libresciencetools-source-access-file-edit-summary', $label )->inContentLanguage()->text(),
			$pageText,
			false,
			$this->getUser()
		);
		if ( !$status->isOK() ) {
			throw new \RuntimeException( 'performUpload: ' . ( $status->getMessage()->getParams()[0] ?? 'rejected' ) );
		}
		// The File: page now exists; write/remove the marker + category.
		InternalFile::setInternal( $title, $internal, $this->getUser() );
		return $title;
	}

	/**
	 * Book-excerpt conveniences (the parent book item is validated by
	 * validateParent, which runs after this): when the description is blank,
	 * auto-generate "Pages a-b (Volume c) of {book}" from the pages/volume
	 * fields and the parent's label; when the year or the authors are blank,
	 * copy them from the parent book's own `date` / `attributed to`
	 * statements. Never errors (the parent was validated) — returns null.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function fillBookExcerptFromParent( array &$record ): ?string {
		// Multiple parents are allowed; the first one supplies the
		// year/authors inference (a book excerpt normally has one book).
		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		$parentId = $parentIds[0] ?? '';
		if ( preg_match( '/^Q[1-9]\d*$/', $parentId ) !== 1 ) {
			return null; // missing/invalid parent is validateParent's error
		}
		$parent = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $parentId ) );
		if ( !$parent instanceof Item ) {
			return null;
		}

		if ( trim( (string)( $record['description'] ?? '' ) ) === '' ) {
			$parts = [];
			$pages = trim( (string)( $record['pages'] ?? '' ) );
			if ( $pages !== '' ) {
				$parts[] = $this->msg( 'libresciencetools-source-bookexcerpt-desc-pages', $pages )->text();
			}
			$volume = trim( (string)( $record['volume'] ?? '' ) );
			if ( $volume !== '' ) {
				$parts[] = $this->msg( 'libresciencetools-source-bookexcerpt-desc-volume', $volume )->text();
			}
			$parentLabel = EntityLabelText::of( $parent ) ?? '';
			if ( $parts !== [] && $parentLabel !== '' ) {
				$record['description'] = $this->msg(
					'libresciencetools-source-bookexcerpt-desc',
					implode( ' ', $parts ),
					$parentLabel
				)->text();
			}
		}

		if ( empty( $record['issuedYear'] ) ) {
			$year = $this->itemYear( $parent );
			if ( $year !== null ) {
				$record['issuedYear'] = $year;
			}
		}
		if ( empty( $record['authors'] ) ) {
			$attributedTo = $this->config->provenancePropertyIds()['attributedTo'] ?? null;
			if ( $attributedTo !== null ) {
				$parentAuthors = $this->itemEntityValues( $parent, $attributedTo );
				if ( $parentAuthors !== [] ) {
					$record['authors'] = implode( ', ', $parentAuthors );
				}
			}
		}
		return null;
	}

	/**
	 * bookExcerpt only: default the language fields from the parent BOOK at
	 * FORM-LOAD time, when the parent is already known — the record carries it
	 * (a previous submit) or the URL does (the `?parent=Q…` deep-link prefill,
	 * the flow's "GUI as a web API"). The parent's `language` statement(s)
	 * become the source language(s) and its label term language becomes
	 * `labelLanguage`; a field the record already provides is kept (the
	 * user's/URL's value wins). Best-effort: a missing/invalid parent, an
	 * unavailable item or no language statement leaves the historical `en`
	 * default. (`law` inherits server-side elsewhere; `youtubeVideo` is out of
	 * scope — the parent is not known at form-load there.)
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed> the record with the language defaults filled
	 */
	private function inheritBookExcerptLanguage( array $record ): array {
		if ( ( $this->config->sourceParents()[$this->currentClassKey] ?? null ) !== 'book' ) {
			return $record;
		}
		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		if ( $parentIds === [] ) {
			$parentIds = ItemIdList::split( (string)$this->getRequest()->getVal( 'parent', '' ) );
		}
		$parentId = $parentIds[0] ?? '';
		if ( preg_match( '/^Q[1-9]\d*$/', $parentId ) !== 1 ) {
			return $record;
		}
		try {
			$parent = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $parentId ) );
		} catch ( \Throwable $e ) {
			return $record;
		}
		if ( !$parent instanceof Item ) {
			return $record;
		}

		$property = $this->config->sourcePropertyIds()['language'] ?? null;
		if ( $property !== null && trim( (string)( $record['language'] ?? '' ) ) === '' ) {
			$languages = [];
			foreach ( $parent->getStatements()->getByPropertyId( new NumericPropertyId( $property ) ) as $statement ) {
				$value = $statement->getMainSnak()->getDataValue();
				if ( $value instanceof StringValue && $value->getValue() !== '' ) {
					$languages[] = $value->getValue();
				}
			}
			if ( $languages !== [] ) {
				$record['language'] = $languages[0];
				if ( count( $languages ) > 1 && trim( (string)( $record['additionalLanguages'] ?? '' ) ) === '' ) {
					$record['additionalLanguages'] = implode( ', ', array_slice( $languages, 1 ) );
				}
			}
		}

		if ( trim( (string)( $record['labelLanguage'] ?? '' ) ) === '' ) {
			$labelLanguage = array_key_first( $parent->getLabels()->toTextArray() );
			if ( is_string( $labelLanguage ) && $labelLanguage !== '' ) {
				$record['labelLanguage'] = $labelLanguage;
			}
		}
		return $record;
	}

	/** Year of an item's `date` (P577-aligned) statement, or null. */
	private function itemYear( Item $item ): ?int {
		$dateProp = $this->config->provenancePropertyIds()['date'] ?? null;
		if ( $dateProp === null ) {
			return null;
		}
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $dateProp ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof TimeValue ) {
				// "+2020-00-00T00:00:00Z" → 2020
				return (int)substr( $value->getTime(), 1, 4 );
			}
		}
		return null;
	}

	/** Entity ids of an item's statements on the given property. */
	private function itemEntityValues( Item $item, string $propertyId ): array {
		$out = [];
		foreach ( $item->getStatements()->getByPropertyId( new NumericPropertyId( $propertyId ) ) as $statement ) {
			$value = $statement->getMainSnak()->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$out[] = $value->getEntityId()->getSerialization();
			}
		}
		return $out;
	}

	/** Label of the current class's parent class (e.g. "book"), or ''. */
	private function parentClassLabel(): string {
		$parentKey = $this->config->sourceParents()[$this->currentClassKey] ?? null;
		return $parentKey !== null
			? $this->msg( 'libresciencetools-source-class-' . $parentKey )->text()
			: '';
	}

	/**
	 * Expands a group-of-humans author to its `has member` Persons. A group
	 * with members is replaced by the members; a group without members is
	 * blocked when its label is a person-name list unless the Q-id came
	 * from an explicit ORG: row. Other authors pass through.
	 *
	 * @param array<string,mixed> $record
	 */
	private function expandAuthorGroups( array &$record ): ?string {
		$expansion = $this->groupMembers()->expand(
			ItemIdList::split( (string)( $record['authors'] ?? '' ) ),
			ItemIdList::split( (string)( $record['collectiveAuthorIds'] ?? '' ) )
		);
		if ( $expansion['blocked'] !== [] ) {
			$blocked = $expansion['blocked'][0];
			return $this->msg(
				'libresciencetools-source-error-author-collective-namelist',
				$blocked['label'],
				$blocked['qid']
			)->text();
		}
		$record['authors'] = implode( ', ', $expansion['ids'] );
		return null;
	}

	/** @var \LibreScienceTools\Spec\GroupMembers|null */
	private $groupMembers = null;

	private function groupMembers(): \LibreScienceTools\Spec\GroupMembers {
		if ( $this->groupMembers === null ) {
			$this->groupMembers = \MediaWiki\MediaWikiServices::getInstance()
				->get( 'LibreScienceTools.GroupMembers' );
		}
		return $this->groupMembers;
	}

	/**
	 * @param array<string,mixed> $record
	 */
	protected function validateAuthors( array $record ): ?string {
		if ( !$this->classExposesAuthors() ) {
			return null; // legal texts: the court / jurisdiction carry attribution
		}
		// Authors are optional (title is the only required field) — validate
		// only the ids actually provided; an empty list is legitimate.
		$ids = ItemIdList::split( (string)( $record['authors'] ?? '' ) );
		$agentIds = array_values( $this->config->agentClasses() );
		$groupClass = $this->config->agentClasses()['groupOfHumans'] ?? null;
		$collectiveIds = ItemIdList::split( (string)( $record['collectiveAuthorIds'] ?? '' ) );
		foreach ( $ids as $id ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $id ) !== 1 ) {
				return $this->msg( 'libresciencetools-add-error-baditemid', $id )->text();
			}
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $id ) );
			if ( !$item instanceof Item ) {
				return $this->msg( 'libresciencetools-source-error-author-entity', $id )->text();
			}
			if ( !$this->itemHasClass( $item, $agentIds ) ) {
				return $this->msg( 'libresciencetools-source-error-author-class', $id )->text();
			}
			// The legacy shortcut: a "Group of humans" item whose label is a
			// list of person names. Do not let a new source bind it as an
			// author unless the Q-id was explicitly declared as a collective
			// (an ORG: row in the author panel).
			if ( !in_array( $id, $collectiveIds, true )
				&& $groupClass !== null
				&& $this->itemHasClass( $item, [ $groupClass ] )
			) {
				$label = EntityLabelText::of( $item ) ?? $id;
				$parsed = AuthorNameList::parse( $label );
				if ( count( $parsed['names'] ) >= 2 ) {
					return $this->msg(
						'libresciencetools-source-error-author-collective-namelist',
						$label,
						$id
					)->text();
				}
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $record
	 */
	/**
	 * Validates a legal provision's flow record (reference code, content,
	 * translations, parent) through the shared SourceFlowService on a COPY —
	 * the same single normalizer the Add and Update paths run, surfaced here
	 * as a form error. The copy keeps the caller's record untouched (the
	 * create path re-runs prepare() on the real record).
	 *
	 * @param array<string,mixed> $record
	 */
	protected function validateLawField( array $record ): ?string {
		$classKey = \LibreScienceTools\Flow\SourceFieldMap::apiKey( 'law' );
		$probe = $this->flowRecord( $record );
		$error = $this->sourceFlow()->prepare( $classKey, $probe, false );
		return is_string( $error ) ? $error : null;
	}

	/** Whether this is the Update* flow (blank no-clobber semantics). */
	protected function isUpdateFlow(): bool {
		return false;
	}

	protected function validateParent( array $record ): ?string {
		$parentKey = $this->config->sourceParents()[$this->currentClassKey] ?? null;
		if ( $parentKey === null ) {
			return null; // not a child class
		}
		$parentClassId = $this->config->sourceClasses()[$parentKey] ?? null;
		$parentIds = ItemIdList::split( (string)( $record['parent'] ?? '' ) );
		if ( $parentClassId === null ) {
			return $this->msg( 'libresciencetools-source-error-parent-required' )->text();
		}
		if ( $parentIds === [] ) {
			// An update without a parent keeps the existing `part of`
			// statements (no-clobber); a create requires at least one.
			return $this->isUpdateFlow()
				? null
				: $this->msg( 'libresciencetools-source-error-parent-required' )->text();
		}
		foreach ( $parentIds as $parentId ) {
			if ( preg_match( '/^Q[1-9]\d*$/', $parentId ) !== 1 ) {
				return $this->msg( 'libresciencetools-source-error-parent-required' )->text();
			}
			$item = WikibaseRepo::getEntityLookup()->getEntity( new ItemId( $parentId ) );
			if ( !$item instanceof Item || !$this->itemHasClass( $item, [ $parentClassId ] ) ) {
				return $this->msg( 'libresciencetools-source-error-parent-class', $parentId )->text();
			}
		}
		return null;
	}

	/** @param string[] $classItemIds */
	private function itemHasClass( Item $item, array $classItemIds ): bool {
		return EntityClassFilter::hasAnyClass( $item, $classItemIds, $this->config->instanceOfPropertyId() );
	}

	// ------------------------------------------------------------- creation

	/**
	 * The publisher and the journal are written as ENTITY values (entity-only,
	 * issue #35 + follow-up) — exclude them from the base string citation
	 * metadata.
	 *
	 * @return string[]
	 */
	protected function citationMetadataFieldExclusions(): array {
		return [ 'publisher', 'publishedIn' ];
	}

	/**
	 * Class-aware statement specs (base-class contract): external ids +
	 * citation metadata + duration (seconds, quantity) + item URL + YouTube
	 * identifiers + author entities (attributed to) + the child→parent
	 * `part of` link + the entity publisher + the access facts.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed> property id => DataValue | DataValue[]
	 */
	/**
	 * The review and manual creation paths delegate to the shared
	 * SourceFlowService: statement building and the item save live in one
	 * place (the action=addsource contract), while this form keeps the
	 * browser-only steps around them — beforeCreate's access uploads and
	 * validation, the harvest enrichment, and afterCreate's page machinery.
	 * Direct EntityStore::saveEntity does NOT assign statement GUIDs (that
	 * is ChangeOp territory — wbeditentity goes through ChangeOps, this
	 * flow does not), so the create saves twice: the first save assigns the
	 * item id, GUIDs are generated from it, the second save persists them.
	 * Without GUIDs the entity page renders every statement as an empty
	 * edit-mode row for logged-in users (the client matches statements to
	 * the DOM by GUID).
	 *
	 * @param bool $forceCreate skip the silent exact-label reuse (the user
	 *        confirmed a duplicate warning and wants a second item)
	 */
	protected function createFromRecord( array $record, string $classItemId, bool $forceCreate = false ): string {
		$record = $this->enrichRecord( $record );
		// The duplicate/collision guards have passed: now it is safe to
		// create/reuse the decided author Persons (the read-only pre-flight
		// ran in beforeCreate).
		$error = $this->applyPersonPanel( 'author', $record, true );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		$error = $this->applyPersonPanel( 'editor', $record, true );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		$error = $this->expandAuthorGroups( $record );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		return $this->createViaFlow( $record, $forceCreate );
	}

	protected function manualCreate( string $label, string $classItemId, array $record, bool $forceCreate = false ): string {
		$error = $this->applyPersonPanel( 'author', $record, true );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		$error = $this->applyPersonPanel( 'editor', $record, true );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		$error = $this->expandAuthorGroups( $record );
		if ( $error !== null ) {
			throw new \RuntimeException( $error );
		}
		return $this->createViaFlow( $record, $forceCreate );
	}

	/**
	 * Builds and saves the item through SourceFlowService. The record is
	 * adapted from the form vocabulary (issuedYear → year, the uploaded
	 * file's URL) to the shared one; the service's prepare is the safety
	 * net after beforeCreate (the form's own validation already ran).
	 * Create-or-skip by label is preserved, and the import reference is
	 * attached to every statement but the instance-of one.
	 *
	 * @param array<string,mixed> $record
	 * @param bool $forceCreate skip the silent exact-label reuse (the user
	 *        confirmed a duplicate warning and wants a second item)
	 */
	private function createViaFlow( array $record, bool $forceCreate = false ): string {
		// The form keys are camelCase (scholarlyArticle); the service takes
		// the API keys (scholarly-article).
		$classKey = \LibreScienceTools\Flow\SourceFieldMap::apiKey( $this->currentClassKey );
		$flowRecord = $this->flowRecord( $record );
		$error = $this->sourceFlow()->prepare( $classKey, $flowRecord, true );
		if ( $error !== null ) {
			// The form's own validation should have caught this; surface it
			// as a form error via createItemAndRedirect's catch rather than
			// silently proceeding (or feeding a string to new ItemId).
			throw new \RuntimeException( $error );
		}
		$label = $this->sourceFlow()->labelFor( $classKey, $flowRecord );
		$labelSuffix = (string)( $record['labelSuffix'] ?? '' );
		$labelWithSuffix = $labelSuffix !== ''
			? $this->labelWithDuplicateSuffix( $record, $labelSuffix )
			: $label;

		if ( !$forceCreate ) {
			$existing = $this->findItemIdByLabel(
				$labelWithSuffix,
				\LibreScienceTools\Flow\SourceFlowService::termLanguage( $flowRecord )
			);
			if ( $existing !== null ) {
				return $existing;
			}
		}

		$item = $this->sourceFlow()->buildItem( $classKey, $flowRecord );
		if ( $labelSuffix !== '' ) {
			$item->setLabel(
				\LibreScienceTools\Flow\SourceFlowService::termLanguage( $flowRecord ),
				$labelWithSuffix
			);
		}

		// Import reference (harvested records): every statement but the
		// instance-of one carries the authority URL + retrieval date.
		$referenceSnaks = $this->importReferenceSnaks( $record );
		if ( $referenceSnaks !== null ) {
			foreach ( $item->getStatements() as $statement ) {
				if ( $statement->getPropertyId()->getSerialization() !== $this->config->instanceOfPropertyId() ) {
					$statement->addNewReference( ...$referenceSnaks );
				}
			}
		}

		$store = WikibaseRepo::getEntityStore();
		$store->saveEntity(
			$item,
			$this->msg( 'libresciencetools-extcreate-edit-summary', $labelWithSuffix )->inContentLanguage()->text(),
			$this->getUser(),
			EDIT_NEW
		);
		// The first save assigns the item id; statements must carry GUIDs or
		// the entity page renders them as empty edit-mode rows for logged-in
		// users (the client matches statements to the DOM by GUID).
		\LibreScienceTools\Flow\StatementGuidAssigner::ensureGuids( $item, new \Wikibase\DataModel\Services\Statement\GuidGenerator() );
		$store->saveEntity(
			$item,
			$this->msg( 'libresciencetools-extcreate-edit-summary', $labelWithSuffix )->inContentLanguage()->text(),
			$this->getUser(),
			EDIT_UPDATE
		);
		$itemId = $item->getId()->getSerialization();

		// A newly created CHILD item (bookExcerpt/webpage/youtubeVideo) joins
		// its parent's child-items listing — the parent's revision did not
		// change, so the parser-cache dependency never fires; invalidate the
		// parent's classic page explicitly (best-effort).
		if ( !empty( $flowRecord['parent'] ) ) {
			\LibreScienceTools\Spec\ChildItemLookup::invalidateParentPages( [ $flowRecord['parent'] ] );
		}
		return $itemId;
	}

	/**
	 * The form record → the shared service vocabulary: only the service's
	 * fields, with issuedYear folded into year and the uploaded access file
	 * resolved to its URL.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	protected function flowRecord( array $record ): array {
		$classKey = \LibreScienceTools\Flow\SourceFieldMap::apiKey( $this->currentClassKey );
		$out = [];
		// Only the fields the class's contract exposes reach the service — a
		// harvested extra (e.g. the direct `url` of a scholarly article,
		// whose contract field is accessUrl) is dropped rather than rejected.
		foreach ( \LibreScienceTools\Flow\SourceFieldMap::fieldsForClass( $classKey ) as $field ) {
			if ( $field === 'year' ) {
				$year = (string)( $record['issuedYear'] ?? '' );
				if ( $year !== '' ) {
					$out['year'] = $year;
				}
				continue;
			}
			if ( $field === 'international' ) {
				// A checkbox: '' (unchecked) is a MEANINGFUL value, not
				// "absent" — always carry it so an update can clear a
				// previously-set marker (the no-clobber rule applies to
				// facts the user did not touch, not to a boolean).
				$out['international'] = !empty( $record['international'] ) ? '1' : '';
				continue;
			}
			$value = $record[$field] ?? null;
			// A cloner field (the law translations) is an ARRAY — carry it
			// as-is; only scalars are stringified.
			if ( is_array( $value ) ) {
				$out[$field] = $value;
				continue;
			}
			if ( $value !== null && $value !== '' ) {
				$out[$field] = (string)$value;
			}
		}
		// The abstract: stamp the fetched provider (the `content source`
		// qualifier) on the language rows the form carries, so the
		// attribution line survives the statement write.
		if ( array_key_exists( 'abstract', $out ) ) {
			$normalized = \LibreScienceTools\Spec\AbstractValue::normalize(
				$out['abstract'],
				\LibreScienceTools\Spec\AbstractValue::defaultLanguage( $out )
			);
			if ( is_array( $normalized ) ) {
				$provider = trim( (string)( $record['contentSources']['abstract'] ?? '' ) );
				foreach ( $normalized as &$abstractRow ) {
					if ( $abstractRow['source'] === '' && $provider !== '' ) {
						$abstractRow['source'] = $provider;
					}
				}
				unset( $abstractRow );
				$out['abstract'] = $normalized;
			}
		}
		$entries = \LibreScienceTools\Spec\AccessEntries::normalize( $record['accessEntries'] ?? [] );
		$useLegacyAccess = !$this->isUpdateFlow()
			&& $entries === []
			&& $this->hasLegacyAccessFields( $record );
		if ( array_key_exists( 'accessEntries', $record ) && !$useLegacyAccess ) {
			// Multi-access: the JSON/hidden list owns the access statements.
			$out['accessEntries'] = $entries;
		} else {
			if ( !empty( $record['fileTitle'] ) ) {
				$fileTitle = \MediaWiki\Title\Title::makeTitle( NS_FILE, (string)$record['fileTitle'] );
				if ( $fileTitle !== null ) {
					$out['accessFileUrl'] = $fileTitle->getFullURL();
				}
			}
			if ( !empty( $record['license'] ) ) {
				$out['license'] = (string)$record['license'];
			}
		}
		if ( isset( $record['additionalStatements'] ) && is_array( $record['additionalStatements'] ) ) {
			$out['additionalStatements'] = $record['additionalStatements'];
		}
		return $out;
	}

	/**
	 * Whether the record carries the legacy single-access fields (API/older
	 * forms). The new editor always submits `accessEntries` (possibly empty);
	 * on ADD an empty list with legacy fields falls back to the old path.
	 * Updates always use the new path so an empty list clears access.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function hasLegacyAccessFields( array $record ): bool {
		foreach ( [ 'accessMode', 'accessUrl', 'downloadUrl', 'fileTitle', 'license', 'internalUse' ] as $key ) {
			if ( !empty( $record[$key] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Archive the text of every URL access entry marked for archiving.
	 * Each entry gets its own `Source:<label>/archivedText[/n]` subpage; the
	 * page title is persisted as the statement's `archivedText` qualifier.
	 * Best-effort: a failed fetch/convert never blocks the item/page.
	 *
	 * @param array<string,mixed> $record
	 */
	protected function archiveAccessEntries( Item $item, array $record, ?Title $sourceTitle = null ): void {
		$entries = \LibreScienceTools\Spec\AccessEntries::normalize( $record['accessEntries'] ?? [] );
		if ( $entries === [] ) {
			return;
		}
		if ( $sourceTitle === null ) {
			$links = $item->getSiteLinkList();
			if ( $links->hasLinkWithSiteId( 'wikibase' ) ) {
				$sourceTitle = Title::newFromText( $links->getBySiteId( 'wikibase' )->getPageName() );
			}
		}
		if ( $sourceTitle === null ) {
			return;
		}
		$used = [];
		foreach ( $entries as $entry ) {
			if ( !empty( $entry['archivedTitle'] ) ) {
				$used[$entry['archivedTitle']] = true;
			}
		}
		$nextIndex = 1;
		$changed = false;
		foreach ( $entries as $i => $entry ) {
			if ( $entry['type'] !== \LibreScienceTools\Spec\AccessEntries::TYPE_URL
				|| empty( $entry['archive'] )
			) {
				continue;
			}
			$archiveTitle = null;
			if ( !empty( $entry['archivedTitle'] ) ) {
				$archiveTitle = Title::newFromText( (string)$entry['archivedTitle'] );
			}
			while ( $archiveTitle === null ) {
				$candidate = \LibreScienceTools\SourceArchive\SourceArchive::titleForIndex( $sourceTitle, $nextIndex++ );
				if ( $candidate === null ) {
					break;
				}
				if ( !isset( $used[$candidate->getPrefixedText()] ) ) {
					$archiveTitle = $candidate;
				}
			}
			if ( $archiveTitle === null ) {
				continue;
			}
			if ( !\LibreScienceTools\SourceArchive\SourceArchive::createAt(
				$archiveTitle,
				(string)$entry['url'],
				$this->getContext(),
				$this->getUser()
			) ) {
				continue;
			}
			$used[$archiveTitle->getPrefixedText()] = true;
			if ( ( $entry['archivedTitle'] ?? '' ) !== $archiveTitle->getPrefixedText() ) {
				$entries[$i]['archivedTitle'] = $archiveTitle->getPrefixedText();
				$changed = true;
			}
		}
		if ( !$changed ) {
			return;
		}
		\LibreScienceTools\Spec\AccessEntries::setArchivedTitles( $item, $entries, $this->config );
		try {
			WikibaseRepo::getEntityStore()->saveEntity(
				$item,
				$this->msg( 'libresciencetools-source-access-archive-summary', $sourceTitle->getText() )
					->inContentLanguage()->text(),
				$this->getUser(),
				EDIT_UPDATE
			);
			$sourceTitle->invalidateCache();
		} catch ( \Throwable $e ) {
			\MediaWiki\Logger\LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'Access archive title persist failed for {title}: {error}',
				[ 'title' => $sourceTitle->getPrefixedText(), 'error' => $e->getMessage() ]
			);
		}
	}

	// ------------------------------------------------------------- duration helpers

	/**
	 * Parses "(HH):MM:SS" (or "MM:SS") into seconds; null on a malformed
	 * value, so the caller can surface a form error.
	 */
	
}
